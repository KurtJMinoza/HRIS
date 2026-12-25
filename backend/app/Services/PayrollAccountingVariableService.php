<?php

namespace App\Services;

use App\Models\AccountingComponent;
use App\Models\DeductionScheduleSetting;
use App\Models\DeductionType;
use App\Models\PayComponent;
use App\Models\Company;
use App\Models\PayrollBatchRun;
use App\Models\PayrollVariableMapping;
use App\Models\PayrollVariableMappingHistory;
use App\Models\Payslip;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Payroll Accounting Variable Mapping — read-only discovery of existing HRIS payroll
 * variables and CRUD for accountant-configured component → variable assignments.
 *
 * Does NOT modify payroll computation. Treats existing payroll data as read-only.
 */
class PayrollAccountingVariableService
{
    public const PAY_COMPONENT_PREFIX = 'pay_component.';


    // ──────────────────────────────────────────────────────────────
    // Variable discovery — introspects existing payroll structures
    // ──────────────────────────────────────────────────────────────

    /**
     * Returns all discoverable payroll variables from existing HRIS payroll code.
     *
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    public function discoverVariables(): array
    {
        return array_values(array_merge(
            $this->payslipModelVariables(),
            $this->payrollReportRowVariables(),
            $this->payslipSnapshotStatutoryVariables(),
            $this->payslipEarningLineVariables(),
            $this->payrollAdjustmentVariables(),
            $this->payComponentVariables(),
        ));
    }

    /**
     * One variable per active Pay Component (loans, deductions, allowances) — payslip lines carry key `pay_component:{id}`.
     *
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payComponentVariables(): array
    {
        $components = PayComponent::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('component_type')->orWhere('component_type', '!=', PayComponent::COMPONENT_SYSTEM))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'is_loan']);

        $loanTypesByPayComponent = DeductionType::query()
            ->where('type', DeductionType::TYPE_LOAN)
            ->whereIn('pay_component_id', $components->pluck('id'))
            ->with('company:id,name')
            ->get()
            ->groupBy('pay_component_id');

        return $components->map(function (PayComponent $c) use ($loanTypesByPayComponent) {
            $isDeduction = $c->type === PayComponent::TYPE_DEDUCTION;
            $isLoan = $c->is_loan || str_contains(strtoupper($c->name), 'LOAN');
            $lenderCompanyId = null;
            $lenderCompanyName = null;
            foreach ($loanTypesByPayComponent->get($c->id, []) as $loanType) {
                if ($loanType->company_id !== null) {
                    $lenderCompanyId = (int) $loanType->company_id;
                    $lenderCompanyName = $loanType->company?->name;
                    break;
                }
            }
            $suggestion = $this->suggestAccountingComponentForPayComponent(
                (string) $c->name,
                $isLoan,
                $lenderCompanyId,
                $lenderCompanyName,
            );

            $row = [
                'code' => self::PAY_COMPONENT_PREFIX.$c->code,
                'label' => trim($c->name),
                'description' => ($isDeduction ? 'Deduction' : 'Earning').' lines for Pay Component '.$c->code.' on the finalized payslip',
                'source' => 'Pay Components',
                'data_type' => 'decimal',
                'category' => match (true) {
                    $isLoan => 'Pay Components — Loans',
                    $isDeduction => 'Pay Components — Deductions',
                    default => 'Pay Components — Earnings',
                },
            ];
            if ($suggestion !== null) {
                $row['suggested_accounting_component_slug'] = $suggestion['slug'];
                $row['suggested_accounting_component_label'] = $suggestion['label'];
            }

            return $row;
        })
            ->values()
            ->all();
    }

    /**
     * Name-based routing for SBU accounting (mirrors PayrollAccountingEntryService::classifyOtherDeduction).
     */
    public static function classifyDeductionComponentSlug(string $name): string
    {
        $text = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', ' ', $name));

        return match (true) {
            (bool) preg_match('/EYE\s*GLASS|IDEAL\s*VISION|OPTICAL/', $text) => 'eyeglass_deductions',
            (bool) preg_match('/\bSSS\b.*\bCALAMITY\b|\bCALAMITY\b.*\bSSS\b/', $text) => 'sss_calamity_loan',
            (bool) preg_match('/\bSSS\b.*\bLOAN\b|\bLOAN\b.*\bSSS\b/', $text) => 'sss_loan',
            (bool) preg_match('/\b(HDMF|PAG\s?IBIG)\b.*\bLOAN\b/', $text) => 'pagibig_loan',
            str_contains($text, 'CASH BOND') => 'cash_bond',
            str_contains($text, 'ADVANCE') => 'advances_to_employees',
            (bool) preg_match('/\bRECEIVABLE\b|\bSALARY\s+LOAN\b/', $text) => 'accounts_receivables',
            (bool) preg_match('/\bLENDING\b/', $text) => 'due_to_ali',
            (bool) preg_match('/\bFAMES\b/', $text) => 'due_to_fames',
            (bool) preg_match('/\bAWIC\b/', $text) => 'due_to_awic',
            (bool) preg_match('/\bACI\b/', $text) && ! preg_match('/\bAWIC\b/', $text) => 'due_to_aci',
            (bool) preg_match('/\bLPG\b/', $text) => 'due_to_lpg',
            (bool) preg_match('/\bINDUSTRIES\b/', $text) => 'due_to_industries',
            (bool) preg_match('/\bEAZZY\s?GAS\b|\bEAZZY\b/', $text) => 'due_to_eazzygas',
            (bool) preg_match('/\b(CHARGE|CHARGES|APMC|LOAN)\b/', $text) => 'accounts_receivables',
            default => 'adjustment_deduction',
        };
    }

    /**
     * Label-only hint for mapping UI: company/SBU loans and same-SBU charges route to receivables.
     *
     * @return array{slug:string,label:string}|null
     */
    private function suggestAccountingComponentForPayComponent(
        string $payComponentName,
        bool $isLoan,
        ?int $lenderCompanyId,
        ?string $lenderCompanyName,
    ): ?array {
        unset($lenderCompanyName);
        $entryService = app(PayrollAccountingEntryService::class);

        if ($isLoan && $lenderCompanyId !== null) {
            $lender = Company::query()->find($lenderCompanyId);

            return [
                'slug' => 'accounts_receivables',
                'label' => $lender instanceof Company
                    ? $entryService->sbuAccountsReceivablesCreditLabel($lender)
                    : 'ACCOUNTS RECEIVABLES (SBU)',
            ];
        }

        if (! $isLoan) {
            return null;
        }

        if (self::classifyDeductionComponentSlug($payComponentName) !== 'accounts_receivables') {
            return null;
        }

        return ['slug' => 'accounts_receivables', 'label' => 'ACCOUNTS RECEIVABLES (own SBU)'];
    }

    private function resolvePayComponentValue(Payslip $payslip, array $summary, string $variableCode): float
    {
        $code = substr($variableCode, strlen(self::PAY_COMPONENT_PREFIX));
        $id = PayComponent::withTrashed()->where('code', $code)->value('id');
        $total = 0.0;
        foreach (['daily_computation_earning_lines', 'payslip_earning_lines', 'payslip_deduction_lines', 'payslip_custom_deduction_lines'] as $key) {
            foreach ((is_array($summary[$key] ?? null) ? $summary[$key] : []) as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $matches = ($id !== null && ($line['key'] ?? null) === 'pay_component:'.$id)
                    || strcasecmp((string) ($line['component_code'] ?? ''), $code) === 0;
                if ($matches) {
                    $total += (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0);
                }
            }
        }

        return round($total, 2);
    }

    /**
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payslipModelVariables(): array
    {
        return [
            [
                'code' => 'payslip.gross_pay',
                'label' => 'Gross Pay',
                'description' => 'Stored gross pay on finalized payslip (payslips.gross_pay)',
                'source' => 'Payslip model',
                'data_type' => 'decimal',
                'category' => 'Payroll Summary',
            ],
            [
                'code' => 'payslip.total_deductions',
                'label' => 'Total Deductions',
                'description' => 'Stored total deductions on finalized payslip (payslips.total_deductions)',
                'source' => 'Payslip model',
                'data_type' => 'decimal',
                'category' => 'Payroll Summary',
            ],
            [
                'code' => 'payslip.net_pay',
                'label' => 'Net Pay',
                'description' => 'Stored net pay on finalized payslip (payslips.net_pay)',
                'source' => 'Payslip model',
                'data_type' => 'decimal',
                'category' => 'Payroll Summary',
            ],
        ];
    }

    /**
     * Variables from the payroll report row (PayrollReportService::rowForPayslip).
     *
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payrollReportRowVariables(): array
    {
        return [
            ['code' => 'report.regular_basic_pay', 'label' => 'Regular Basic Pay', 'description' => 'Basic salary for the cutoff (may include attendance refund and leave with pay in V2)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.overtime_pay', 'label' => 'Overtime Pay', 'description' => 'Overtime earnings for the cutoff', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.night_differential', 'label' => 'Night Differential', 'description' => 'Night differential earnings', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.holiday_pay', 'label' => 'Holiday Pay', 'description' => 'Holiday pay (combined worked + unworked)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.paid_leave', 'label' => 'Paid Leave', 'description' => 'Paid leave amount', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.other_earnings', 'label' => 'Other Earnings', 'description' => 'Miscellaneous earnings (rest day premium, special holiday, etc.)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.allowance', 'label' => 'Allowances', 'description' => 'All allowance amounts (de minimis + taxable)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.attendance_refund', 'label' => 'Attendance Refund', 'description' => 'Refund of attendance-related deductions from prior cutoffs', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Adjustments'],
            ['code' => 'report.leave_with_pay', 'label' => 'Leave With Pay', 'description' => 'Leave with pay amount rolled into basic pay (V2 report)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Earnings'],
            ['code' => 'report.gross_earnings', 'label' => 'Gross Earnings', 'description' => 'Total gross earnings for the cutoff (from payroll report)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Payroll Summary'],
            ['code' => 'report.total_deductions', 'label' => 'Total Deductions (Report)', 'description' => 'Sum of all deductions on the payroll report', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Payroll Summary'],
            ['code' => 'report.net_pay', 'label' => 'Net Pay (Report)', 'description' => 'Net pay from payroll report (gross − deductions)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Payroll Summary'],
            ['code' => 'report.sss', 'label' => 'SSS Employee Deduction', 'description' => 'SSS employee share deducted this period', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'report.philhealth', 'label' => 'PhilHealth Employee Deduction', 'description' => 'PhilHealth employee share deducted this period', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'report.pagibig', 'label' => 'Pag-IBIG Employee Deduction', 'description' => 'Pag-IBIG employee share deducted this period', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'report.withholding_tax', 'label' => 'Withholding Tax', 'description' => 'Withholding tax deducted this period', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'report.other_deductions', 'label' => 'Other Deductions', 'description' => 'Sum of non-statutory deductions (loans, cash advances, etc.)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Deductions'],
            ['code' => 'report.basic_pay_refund_total', 'label' => 'Basic Pay Refund Total', 'description' => 'Sum of refunds connected to basic pay adjustments', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Adjustments'],
            ['code' => 'report.non_basic_pay_refund_total', 'label' => 'Non-Basic Pay Refund Total', 'description' => 'Sum of refunds for non-basic pay items (OT, holiday, etc.)', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Adjustments'],
        ];
    }

    /**
     * Employer statutory contributions from payslip snapshot.
     *
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payslipSnapshotStatutoryVariables(): array
    {
        return [
            ['code' => 'snapshot.sss_employer_amount', 'label' => 'SSS Employer Share', 'description' => 'SSS employer contribution for this cutoff per Deduction Schedule Settings (e.g. End of month = second cutoff only)', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Employer Contributions'],
            ['code' => 'snapshot.sss_ec_amount', 'label' => 'SSS EC', 'description' => 'SSS Employees Compensation (EC) employer amount', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Employer Contributions'],
            ['code' => 'snapshot.pagibig_employer_amount', 'label' => 'Pag-IBIG Employer Share', 'description' => 'Pag-IBIG employer contribution for this cutoff per Deduction Schedule Settings (e.g. End of month = second cutoff only)', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Employer Contributions'],
            ['code' => 'snapshot.philhealth_employer_amount', 'label' => 'PhilHealth Employer Share', 'description' => 'PhilHealth employer contribution for this cutoff per Deduction Schedule Settings (e.g. End of month = second cutoff only)', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Employer Contributions'],
            ['code' => 'snapshot.employee_statutory_total', 'label' => 'Employee Statutory Total (Monthly)', 'description' => 'Full monthly employee statutory deduction total from snapshot', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'snapshot.employee_statutory_this_period', 'label' => 'Employee Statutory This Period', 'description' => 'Employee statutory deduction actually withheld this cutoff', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Statutory Deductions'],
            ['code' => 'snapshot.thirteenth_month_pay_this_period', 'label' => '13th Month Pay This Period', 'description' => '13th month for this cutoff: payout on 13th-month runs, accrual (basis ÷ 12) on regular cutoffs — consultants included', 'source' => 'Payslip snapshot', 'data_type' => 'decimal', 'category' => 'Earnings'],
        ];
    }

    /**
     * Payslip earning-line buckets: line `key` (daily:*) or `component_code` (holiday engine).
     *
     * @var array<string, array{label:string,description:string,category:string,keys?:list<string>,codes?:list<string>}>
     */
    private const EARNING_LINE_VARIABLES = [
        'line.rest_day_worked_base' => ['label' => 'Rest Day Worked Pay (Base)', 'description' => 'Base pay for rest days worked (daily:rest_day_worked_base)', 'category' => 'Rest Day Pay', 'keys' => ['daily:rest_day_worked_base']],
        'line.rest_day_premium' => ['label' => 'Rest Day Premium (Additional %)', 'description' => 'Rest day additional premium (daily:rest_day_worked_pay)', 'category' => 'Rest Day Pay', 'keys' => ['daily:rest_day_worked_pay']],
        'line.rest_day_pay_total' => ['label' => 'Rest Day Pay (Total)', 'description' => 'Rest day worked base + rest day premium', 'category' => 'Rest Day Pay', 'keys' => ['daily:rest_day_worked_base', 'daily:rest_day_worked_pay']],
        'line.overtime_pay' => ['label' => 'Overtime Pay (Payslip lines)', 'description' => 'Overtime earning lines on the payslip (daily:ot_pay)', 'category' => 'Overtime', 'keys' => ['daily:ot_pay']],
        'line.regular_holiday_worked' => ['label' => 'Regular Holiday — Worked Pay', 'description' => 'REGULAR_HOLIDAY_WORKED_PAY / REGULAR_HOLIDAY_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['REGULAR_HOLIDAY_WORKED_PAY', 'REGULAR_HOLIDAY_PAY']],
        'line.regular_holiday_unworked' => ['label' => 'Regular Holiday — Unworked Pay', 'description' => 'REGULAR_HOLIDAY_UNWORKED_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['REGULAR_HOLIDAY_UNWORKED_PAY']],
        'line.regular_holiday_rest_day_worked' => ['label' => 'Regular Holiday — Rest Day Worked Pay', 'description' => 'RESTDAY_REGULAR_HOLIDAY_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['RESTDAY_REGULAR_HOLIDAY_PAY']],
        'line.regular_holiday_rest_day_unworked' => ['label' => 'Regular Holiday — Rest Day Unworked Pay', 'description' => 'RESTDAY_REGULAR_HOLIDAY_UNWORKED_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['RESTDAY_REGULAR_HOLIDAY_UNWORKED_PAY']],
        'line.special_holiday_worked' => ['label' => 'Special Holiday — Worked Pay', 'description' => 'SPECIAL_HOLIDAY_WORKED_PAY / SPECIAL_HOLIDAY_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['SPECIAL_HOLIDAY_WORKED_PAY', 'SPECIAL_HOLIDAY_PAY']],
        'line.special_holiday_unworked' => ['label' => 'Special Holiday — Unworked Pay', 'description' => 'SPECIAL_HOLIDAY_UNWORKED_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['SPECIAL_HOLIDAY_UNWORKED_PAY']],
        'line.special_holiday_rest_day_worked' => ['label' => 'Special Holiday — Rest Day Worked Pay', 'description' => 'RESTDAY_SPECIAL_HOLIDAY_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['RESTDAY_SPECIAL_HOLIDAY_PAY']],
        'line.special_holiday_rest_day_unworked' => ['label' => 'Special Holiday — Rest Day Unworked Pay', 'description' => 'RESTDAY_SPECIAL_HOLIDAY_UNWORKED_PAY lines', 'category' => 'Holiday Pay', 'codes' => ['RESTDAY_SPECIAL_HOLIDAY_UNWORKED_PAY']],
        'line.holiday_premium' => ['label' => 'Holiday Premium (Execom)', 'description' => 'HOLIDAY_PREMIUM lines (Execom payroll)', 'category' => 'Holiday Pay', 'codes' => ['HOLIDAY_PREMIUM']],
    ];

    // ponytail: consultant earnings post as one gross line, so these slugs split the population by payroll module.
    // Slug-keyed; promote to a per-component column if accountants need to scope custom components.
    private const CONSULTANT_GROSS_SLUG = 'consultant_gross_pay';

    private const EMPLOYEE_ONLY_SLUGS = ['employee_basic_pay', 'supplemental_income', 'allowances'];

    /** Variables that may be mapped to more than one accounting component. */
    public const SHAREABLE_VARIABLE_CODES = [
        'snapshot.thirteenth_month_pay_this_period',
        'snapshot.sss_employer_amount',
        'snapshot.sss_ec_amount',
        'snapshot.pagibig_employer_amount',
        'snapshot.philhealth_employer_amount',
    ];

    /**
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payslipEarningLineVariables(): array
    {
        $vars = [];
        foreach (self::EARNING_LINE_VARIABLES as $code => $def) {
            $vars[] = ['code' => $code, 'label' => $def['label'], 'description' => $def['description'], 'source' => 'Payslip earning lines', 'data_type' => 'decimal', 'category' => $def['category']];
        }

        return $vars;
    }

    private function resolveEarningLineValue(array $summary, string $variableCode): float
    {
        $def = self::EARNING_LINE_VARIABLES[$variableCode];
        $keys = $def['keys'] ?? [];
        $codes = $def['codes'] ?? [];
        $total = 0.0;
        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $bucket) {
            foreach ((is_array($summary[$bucket] ?? null) ? $summary[$bucket] : []) as $line) {
                if (! is_array($line)) {
                    continue;
                }
                if (in_array($line['key'] ?? null, $keys, true)
                    || in_array(strtoupper((string) ($line['component_code'] ?? '')), $codes, true)) {
                    $total += (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0);
                }
            }
        }

        return round($total, 2);
    }

    /**
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    private function payrollAdjustmentVariables(): array
    {
        return [
            ['code' => 'report.non_basic_pay_refund_total', 'label' => 'Non-Basic Pay Refund Total', 'description' => 'Sum of refund adjustments for non-basic items', 'source' => 'PayrollReportService', 'data_type' => 'decimal', 'category' => 'Adjustments'],
        ];
    }

    /**
     * De-duplicate by code (some variables appear in multiple discovery methods).
     *
     * @return list<array{code:string,label:string,description:string,source:string,data_type:string,category:string}>
     */
    public function discoverVariablesUnique(): array
    {
        $seen = [];
        $result = [];
        foreach ($this->discoverVariables() as $v) {
            if (isset($seen[$v['code']])) {
                continue;
            }
            $seen[$v['code']] = true;
            $v['shareable'] = in_array($v['code'], self::SHAREABLE_VARIABLE_CODES, true);
            $result[] = $v;
        }

        return $result;
    }

    // ──────────────────────────────────────────────────────────────
    // Value retrieval — extracts actual amounts from finalized data
    // ──────────────────────────────────────────────────────────────

    /**
     * Resolve the amount for a single variable code from a finalized payslip.
     */
    public function resolveVariableValue(Payslip $payslip, string $variableCode, ?array $reportRow = null): ?float
    {
        $snapshot = is_array($payslip->snapshot)
            ? $payslip->snapshot
            : (is_string($payslip->snapshot) ? json_decode($payslip->snapshot, true) : []);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $statutory = $summary['statutory_breakdown']
            ?? data_get($summary, 'compensation_breakdown.statutory', []);
        if (! is_array($statutory)) {
            $statutory = [];
        }

        return match ($variableCode) {
            'payslip.gross_pay' => round((float) ($payslip->gross_pay ?? 0), 2),
            'payslip.total_deductions' => round((float) ($payslip->total_deductions ?? 0), 2),
            'payslip.net_pay' => round((float) ($payslip->net_pay ?? 0), 2),

            'report.regular_basic_pay' => $reportRow !== null ? round((float) ($reportRow['regular_basic_pay'] ?? 0), 2) : null,
            'report.overtime_pay' => $reportRow !== null ? round((float) ($reportRow['overtime_pay'] ?? 0), 2) : null,
            'report.night_differential' => $reportRow !== null ? round((float) ($reportRow['night_differential'] ?? 0), 2) : null,
            'report.holiday_pay' => $reportRow !== null ? round((float) ($reportRow['holiday_pay'] ?? 0), 2) : null,
            'report.paid_leave' => $reportRow !== null ? round((float) ($reportRow['paid_leave'] ?? 0), 2) : null,
            'report.other_earnings' => $reportRow !== null ? round((float) ($reportRow['other_earnings'] ?? 0), 2) : null,
            'report.allowance' => $reportRow !== null ? round((float) ($reportRow['allowance'] ?? 0), 2) : null,
            'report.attendance_refund' => $reportRow !== null ? round((float) ($reportRow['attendance_refund'] ?? 0), 2) : null,
            'report.leave_with_pay' => $reportRow !== null ? round((float) ($reportRow['leave_with_pay'] ?? 0), 2) : null,
            'report.gross_earnings' => $reportRow !== null ? round((float) ($reportRow['gross_earnings'] ?? 0), 2) : null,
            'report.total_deductions' => $reportRow !== null ? round((float) ($reportRow['total_deductions'] ?? 0), 2) : null,
            'report.net_pay' => $reportRow !== null ? round((float) ($reportRow['net_pay'] ?? 0), 2) : null,
            'report.sss' => $reportRow !== null ? round((float) ($reportRow['sss'] ?? 0), 2) : null,
            'report.philhealth' => $reportRow !== null ? round((float) ($reportRow['philhealth'] ?? 0), 2) : null,
            'report.pagibig' => $reportRow !== null ? round((float) ($reportRow['pagibig'] ?? 0), 2) : null,
            'report.withholding_tax' => $reportRow !== null ? round((float) ($reportRow['withholding_tax'] ?? 0), 2) : null,
            'report.other_deductions' => $reportRow !== null ? round((float) ($reportRow['other_deductions'] ?? 0), 2) : null,
            'report.basic_pay_refund_total' => $reportRow !== null ? round((float) ($reportRow['basic_pay_refund_total'] ?? 0), 2) : null,
            'report.non_basic_pay_refund_total' => $reportRow !== null ? round((float) ($reportRow['non_basic_pay_refund_total'] ?? 0), 2) : null,

            'snapshot.sss_employer_amount' => round((float) data_get($statutory, 'sss.employer_amount', 0) * $this->governmentScheduleFactor($payslip, $summary, DeductionScheduleSetting::GOV_SSS), 2),
            'snapshot.sss_ec_amount' => round((float) data_get($statutory, 'sss.ec_amount', 0) * $this->governmentScheduleFactor($payslip, $summary, DeductionScheduleSetting::GOV_SSS), 2),
            'snapshot.pagibig_employer_amount' => round((float) data_get($statutory, 'pagibig.employer_amount', 0) * $this->governmentScheduleFactor($payslip, $summary, DeductionScheduleSetting::GOV_PAGIBIG), 2),
            'snapshot.philhealth_employer_amount' => round((float) data_get($statutory, 'philhealth.employer_amount', 0) * $this->governmentScheduleFactor($payslip, $summary, DeductionScheduleSetting::GOV_PHILHEALTH), 2),
            'snapshot.employee_statutory_total' => round((float) ($summary['employee_statutory_total'] ?? data_get($statutory, 'totals.employee_deduction', 0)), 2),
            'snapshot.employee_statutory_this_period' => round((float) ($summary['employee_statutory_this_period'] ?? 0), 2),
            'snapshot.thirteenth_month_pay_this_period' => round((float) ($summary['thirteenth_month_pay_this_period'] ?? 0), 2),

            default => match (true) {
                isset(self::EARNING_LINE_VARIABLES[$variableCode]) => $this->resolveEarningLineValue($summary, $variableCode),
                str_starts_with($variableCode, self::PAY_COMPONENT_PREFIX) => $this->resolvePayComponentValue($payslip, $summary, $variableCode),
                default => null,
            },
        };
    }

    /**
     * Share of the monthly employer contribution that belongs to this cutoff, per Deduction Schedule Settings
     * (e.g. "End of month" → 0 on the first half, 1 on the second). Schedule and period are read from the
     * frozen payslip; the live setting is the fallback for the schedule.
     */
    private function governmentScheduleFactor(Payslip $payslip, array $summary, string $govKey): float
    {
        $gov = data_get($summary, 'deduction_schedule.government', []);
        $segment = is_array($gov) ? ($gov['period'] ?? null) : null;
        if (! in_array($segment, ['first', 'second'], true)) {
            $monthly = (float) ($summary['employee_statutory_total'] ?? 0);

            return $monthly > 0 ? min(1.0, max(0.0, (float) ($summary['employee_statutory_this_period'] ?? 0) / $monthly)) : 0.0;
        }
        $schedules = app(DeductionScheduleService::class);
        $schedule = collect($gov['lines'] ?? [])->firstWhere('key', $govKey)['schedule_type']
            ?? $schedules->resolveGlobalDeductionScheduleType($govKey, $payslip->company_id ? (int) $payslip->company_id : null);

        return $schedules->prorationFactorForMonthlyAmountBySegment((string) $schedule, $segment);
    }

    // ──────────────────────────────────────────────────────────────
    // Mapping CRUD
    // ──────────────────────────────────────────────────────────────

    /**
     * @return Collection<int, AccountingComponent>
     */
    public function listComponentsWithMappings(): Collection
    {
        return AccountingComponent::query()
            ->with(['variableMappings' => fn ($q) => $q->orderBy('id')])
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * @param  list<array{variable_code:string,aggregation_method?:string}>  $variables
     */
    public function saveMapping(AccountingComponent $component, array $variables, User $actor): void
    {
        $validCodes = collect($this->discoverVariablesUnique())->pluck('code')->all();

        $requested = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim($v['variable_code'] ?? ''),
            $variables,
        ))));
        $conflicts = PayrollVariableMapping::query()
            ->with('accountingComponent:id,label')
            ->whereIn('variable_code', array_diff($requested, self::SHAREABLE_VARIABLE_CODES))
            ->where('accounting_component_id', '!=', $component->id)
            ->get();
        if ($conflicts->isNotEmpty()) {
            $labels = collect($this->discoverVariablesUnique())->pluck('label', 'code');
            throw ValidationException::withMessages([
                'variables' => $conflicts->map(fn (PayrollVariableMapping $m) => sprintf(
                    '"%s" is already mapped to "%s".',
                    $labels[$m->variable_code] ?? $m->variable_code,
                    $m->accountingComponent?->label ?? 'another component',
                ))->all(),
            ]);
        }

        $previous = $component->variableMappings()
            ->pluck('variable_code')
            ->all();

        $component->variableMappings()->delete();

        $seen = [];
        foreach ($variables as $v) {
            $code = trim($v['variable_code'] ?? '');
            if ($code === '' || isset($seen[$code]) || ! in_array($code, $validCodes, true)) {
                continue;
            }
            $seen[$code] = true;
            PayrollVariableMapping::create([
                'accounting_component_id' => $component->id,
                'variable_code' => $code,
                'aggregation_method' => trim($v['aggregation_method'] ?? 'sum') ?: 'sum',
                'is_active' => true,
            ]);
        }

        $newCodes = array_keys($seen);

        PayrollVariableMappingHistory::create([
            'accounting_component_id' => $component->id,
            'action' => match (true) {
                $newCodes === [] => 'cleared',
                count($previous) === 0 => 'created',
                default => 'updated',
            },
            'previous_variables' => $previous,
            'new_variables' => $newCodes,
            'changed_by' => $actor->id,
            'changed_at' => now(),
        ]);

        $component->touch();
    }

    public function clearMapping(AccountingComponent $component, User $actor): void
    {
        $previous = $component->variableMappings()->pluck('variable_code')->all();
        $component->variableMappings()->delete();

        PayrollVariableMappingHistory::create([
            'accounting_component_id' => $component->id,
            'action' => 'cleared',
            'previous_variables' => $previous,
            'new_variables' => [],
            'changed_by' => $actor->id,
            'changed_at' => now(),
        ]);

        $component->touch();
    }

    /**
     * @return Collection<int, PayrollVariableMappingHistory>
     */
    public function mappingHistory(AccountingComponent $component): Collection
    {
        return $component->mappingHistory()
            ->with('changedByUser:id,name,email')
            ->orderByDesc('changed_at')
            ->limit(50)
            ->get();
    }

    /**
     * Build the full accounting entry from mappings for a finalized payroll run + company.
     *
     * @return list<array{label:string,debit:?float,credit:?float,entry_type:string,amount:float}>
     */
    public function mappingBasedEntry(PayrollBatchRun $run, Company $company, User $actor, ?array $population = null): array
    {
        $entryService = app(PayrollAccountingEntryService::class);
        $population ??= $entryService->entryPopulation($run, $company, $actor);
        $payslips = $population['payslips'] ?? collect();
        $rows = $population['payload']['rows'] ?? [];
        $reportRows = collect($rows)->keyBy(fn ($r) => trim((string) ($r['employee_id'] ?? '')));
        $thirteenthByCode = $population !== null
            ? $entryService->thirteenthCutoffAmountsByEmployeeCode($run, $company, $payslips, $rows)
            : [];

        $components = $this->listComponentsWithMappings();
        $centsBySlug = [];
        $ownChargeCents = 0;
        $ownDueTo = $entryService->ownDueToComponentSlug($company);

        foreach ($components as $component) {
            $mappings = $component->variableMappings->where('is_active', true);
            if ($mappings->isEmpty()) {
                continue;
            }

            $totalCents = 0;
            foreach ($payslips as $payslip) {
                $isConsultant = strtolower((string) $payslip->payroll_module) === Payslip::MODULE_CONSULTANT;
                if ($isConsultant ? in_array($component->slug, self::EMPLOYEE_ONLY_SLUGS, true) : $component->slug === self::CONSULTANT_GROSS_SLUG) {
                    continue;
                }
                $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                $reportRow = $code !== '' ? ($reportRows[$code] ?? null) : null;
                $reportRow = is_array($reportRow) ? $reportRow : null;

                foreach ($mappings as $mapping) {
                    $value = $mapping->variable_code === 'snapshot.thirteenth_month_pay_this_period' && isset($thirteenthByCode[$code])
                        ? $thirteenthByCode[$code]
                        : $this->resolveVariableValue($payslip, $mapping->variable_code, $reportRow);
                    if ($value === null) {
                        continue;
                    }
                    $cents = (int) round($value * 100, 0, PHP_ROUND_HALF_UP);
                    // Own-SBU pay components map to due_to_* in seed data but post to ACCOUNTS RECEIVABLES (SBU) on that SBU's entry.
                    if ($component->slug === $ownDueTo) {
                        $ownChargeCents += $cents;
                    } else {
                        $totalCents += $cents;
                    }
                }
            }

            $centsBySlug[$component->slug] = $totalCents;
        }

        if ($ownChargeCents !== 0) {
            $centsBySlug['accounts_receivables'] = ($centsBySlug['accounts_receivables'] ?? 0) + $ownChargeCents;
        }

        $sbuReceivablesLabel = $entryService->sbuAccountsReceivablesCreditLabel($company);

        $rows = $components
            ->filter(fn (AccountingComponent $component) => $component->slug !== $ownDueTo)
            ->map(function (AccountingComponent $component) use ($centsBySlug, $sbuReceivablesLabel): array {
                $entryType = $component->entry_type ?? 'debit';
                $amount = isset($centsBySlug[$component->slug]) ? round($centsBySlug[$component->slug] / 100, 2) : null;

                return [
                    'label' => $component->slug === 'accounts_receivables' ? $sbuReceivablesLabel : $component->label,
                    'entry_type' => $entryType,
                    'debit' => $entryType === 'debit' ? $amount : null,
                    'credit' => $entryType === 'credit' ? $amount : null,
                    'amount' => $amount ?? 0,
                ];
            })
            ->values()
            ->all();

        return $this->mergeMappingEntryRowsByLabel($rows);
    }

    /**
     * @param  list<array{label:string,entry_type:string,debit:?float,credit:?float,amount:float}>  $rows
     * @return list<array{label:string,entry_type:string,debit:?float,credit:?float,amount:float}>
     */
    private function mergeMappingEntryRowsByLabel(array $rows): array
    {
        $merged = [];
        foreach ($rows as $row) {
            $label = $row['label'];
            if (! isset($merged[$label])) {
                $merged[$label] = $row;

                continue;
            }
            $existing = $merged[$label];
            $entryType = $existing['entry_type'] ?? 'debit';
            $debit = round((float) ($existing['debit'] ?? 0) + (float) ($row['debit'] ?? 0), 2);
            $credit = round((float) ($existing['credit'] ?? 0) + (float) ($row['credit'] ?? 0), 2);
            $merged[$label] = [
                'label' => $label,
                'entry_type' => $entryType,
                'debit' => $entryType === 'debit' ? ($debit !== 0.0 ? $debit : null) : null,
                'credit' => $entryType === 'credit' ? ($credit !== 0.0 ? $credit : null) : null,
                'amount' => round((float) $existing['amount'] + (float) $row['amount'], 2),
            ];
        }

        return array_values($merged);
    }

    /**
     * Resolve the aggregate amount for one accounting component on one payslip.
     */
    public function resolveComponentValue(AccountingComponent $component, Payslip $payslip, ?array $reportRow = null): ?float
    {
        $mappings = $component->variableMappings()->where('is_active', true)->get();
        if ($mappings->isEmpty()) {
            return null;
        }

        $total = 0.0;
        foreach ($mappings as $mapping) {
            $value = $this->resolveVariableValue($payslip, $mapping->variable_code, $reportRow);
            if ($value === null) {
                continue;
            }
            $total = round($total + $value, 2);
        }

        return $total;
    }

    /**
     * Check if a variable code exists in the current variable registry.
     */
    public function variableExists(string $code): bool
    {
        static $cache = null;
        if ($cache === null) {
            $cache = collect($this->discoverVariablesUnique())->pluck('code')->flip()->all();
        }

        return isset($cache[$code]);
    }
}
