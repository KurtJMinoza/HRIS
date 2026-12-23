<?php

namespace Database\Seeders;

use App\Models\AccountingComponent;
use App\Models\PayComponent;
use App\Models\PayrollVariableMapping;
use App\Models\PayrollVariableMappingHistory;
use App\Services\PayrollAccountingVariableService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds Payroll Accounting variable mappings from the hardcoded SBU accounting entry
 * (PayrollAccountingEntryService). Replaces every existing mapping and its history.
 *
 * Run: php artisan db:seed --class=PayrollAccountingMappingSeeder
 */
class PayrollAccountingMappingSeeder extends Seeder
{
    /** accounting component slug => payroll variable codes (fixed lines of the SBU entry). */
    private const FIXED = [
        'employee_basic_pay' => ['report.regular_basic_pay'],
        'consultant_gross_pay' => ['payslip.gross_pay'],
        'supplemental_income' => [
            'line.overtime_pay',
            'report.night_differential',
            'line.rest_day_pay_total',
            'line.special_holiday_worked',
            'line.regular_holiday_worked',
        ],
        'allowances' => ['report.allowance'],
        '13th_month_pay' => ['snapshot.thirteenth_month_pay_this_period'],
        'sss_employee_share' => ['report.sss'],
        'pagibig_employee_share' => ['report.pagibig'],
        'philhealth_employee_share' => ['report.philhealth'],
        'adjustment_refund' => ['report.non_basic_pay_refund_total'],
        'sss_employer_share' => ['snapshot.sss_employer_amount', 'snapshot.sss_ec_amount'],
        'pagibig_employer_share' => ['snapshot.pagibig_employer_amount'],
        'philhealth_employer_share' => ['snapshot.philhealth_employer_amount'],
        'sss_employer_expense' => ['snapshot.sss_employer_amount', 'snapshot.sss_ec_amount'],
        'pagibig_employer_expense' => ['snapshot.pagibig_employer_amount'],
        'philhealth_employer_expense' => ['snapshot.philhealth_employer_amount'],
        'withholding_tax' => ['report.withholding_tax'],
        'accrued_13th_month' => ['snapshot.thirteenth_month_pay_this_period'],
        'payroll_net_pay_payable' => ['report.net_pay'],
    ];

    public function run(): void
    {
        $components = AccountingComponent::query()->pluck('id', 'slug');
        $validCodes = collect(app(PayrollAccountingVariableService::class)->discoverVariablesUnique())
            ->pluck('code')->flip();

        $plan = self::FIXED;
        foreach (PayComponent::query()->where('is_active', true)->where('type', PayComponent::TYPE_DEDUCTION)->orderBy('name')->get(['code', 'name']) as $pc) {
            $plan[self::classifyDeduction($pc->name)][] = PayrollAccountingVariableService::PAY_COMPONENT_PREFIX.$pc->code;
        }

        DB::transaction(function () use ($plan, $components, $validCodes) {
            PayrollVariableMappingHistory::query()->delete();
            PayrollVariableMapping::query()->delete();

            foreach ($plan as $slug => $codes) {
                $componentId = $components[$slug] ?? null;
                if ($componentId === null) {
                    continue;
                }
                foreach (array_unique($codes) as $code) {
                    if (! isset($validCodes[$code])) {
                        continue;
                    }
                    PayrollVariableMapping::query()->create([
                        'accounting_component_id' => $componentId,
                        'variable_code' => $code,
                        'aggregation_method' => 'sum',
                        'is_active' => true,
                    ]);
                }
                AccountingComponent::query()->whereKey($componentId)->update(['updated_at' => now()]);
            }
        });
    }

    /**
     * Mirrors PayrollAccountingEntryService::classifyOtherDeduction (SBU layout), collapsed onto the 28 components.
     */
    public static function classifyDeduction(string $name): string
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
}
