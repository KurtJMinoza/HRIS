<?php

namespace App\Services;

use App\Models\Company;
use App\Models\EmployeeBankAccount;
use App\Models\PayrollBatchRun;
use App\Models\PayrollVariableMapping;
use App\Models\Payslip;
use App\Models\RefundRequest;
use App\Models\ThirteenthMonthSetting;
use App\Models\User;
use App\Support\PayslipGovernmentDeductionBuckets;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Finalized payroll accounting entry workbook (chart-of-accounts layout).
 * All amounts are derived from frozen payslip snapshots; this export does not change payroll math.
 */
class PayrollAccountingEntryService
{
    private const SBU_SSS_EMPLOYER_SHARE_CREDIT_LABEL = 'SSS employer\'s share';

    private const SBU_PAGIBIG_EMPLOYER_SHARE_CREDIT_LABEL = 'Pag-IBIG employer share payable';

    private const SBU_PHILHEALTH_EMPLOYER_SHARE_CREDIT_LABEL = 'PhilHealth employer share';

    private const SBU_CONSULTANT_GROSS_PAY_LINE_LABEL = 'CONSULTANT SALARIES AND WAGES (GROSS PAY)';

    public function __construct(
        private readonly PayrollReportService $payrollReportService,
        private readonly ThirteenthMonthPayComputationService $thirteenthMonthPay,
    ) {}

    /**
     * @return array{filename:string,employee_count:int,write:callable():void}
     */
    public function excelForRunCompany(PayrollBatchRun $run, Company $company, User $actor): array
    {
        if ($this->isConsultantPayrollRun($run)) {
            throw new \RuntimeException('Consultant payroll uses the Consultant accounting entry export (all SBUs in one workbook).');
        }

        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Accounting entries are only available for finalized payroll runs.');
        }

        $standardPayslips = $this->finalizedPayslipsForRunCompany($run, $company);
        $consultantOverlay = $this->finalizedConsultantOverlayForCompany($run, $company, $actor);
        $payslips = $standardPayslips;
        if ($consultantOverlay !== null) {
            $payslips = $payslips
                ->concat($consultantOverlay['payslips'])
                ->unique('user_id')
                ->values();
        }

        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }

        $payslips->load(['employee.company:id,name']);
        if ($standardPayslips->isNotEmpty()) {
            $payload = $this->payrollReportService->buildReportPayload($run, $company, $actor);
            if ($consultantOverlay !== null) {
                $payload = $this->mergeReportPayloads($payload, $consultantOverlay['payload']);
            }
        } elseif ($consultantOverlay !== null) {
            $payload = $consultantOverlay['payload'];
        } else {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }
        $slug = Str::slug($company->name, '_') ?: 'company';

        return $this->buildAccountingEntryExcel(
            $run,
            $company,
            $payslips,
            $payload,
            (string) $company->name,
            'PAYROLL_ACCOUNTING_ENTRY_'.$slug.'_%s_%s.xlsx',
            $this->mappedAccountRows($run, $company, $actor, $payslips, $payload),
        );
    }

    /**
     * Account rows from Admin → Payroll Accounting mappings; null (hardcoded entry) until any component is mapped.
     *
     * @return list<array{0:string,1:?float,2:?float,3:string}>|null
     */
    private function mappedAccountRows(PayrollBatchRun $run, Company $company, User $actor, Collection $payslips, array $payload): ?array
    {
        if (! PayrollVariableMapping::query()->where('is_active', true)->exists()) {
            return null;
        }

        return array_map(
            fn (array $r): array => [$r['label'], $r['debit'], $r['credit'], ''],
            app(PayrollAccountingVariableService::class)->mappingBasedEntry($run, $company, $actor, ['payslips' => $payslips, 'payload' => $payload]),
        );
    }

    /**
     * Consultant batches: one workbook for every SBU on the run, header labeled Consultant.
     *
     * @return array{filename:string,employee_count:int,write:callable():void}
     */
    public function excelForConsultantRun(PayrollBatchRun $run, User $actor): array
    {
        if (! $this->isConsultantPayrollRun($run)) {
            throw new \RuntimeException('Consultant accounting entry is only available for consultant payroll runs.');
        }

        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Accounting entries are only available for finalized payroll runs.');
        }

        $payslips = $this->finalizedPayslipsForRun($run);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this consultant payroll run.');
        }

        $payslips->load(['employee.company:id,name']);
        $payload = $this->payrollReportService->buildReportPayloadForRun($run, $actor);
        $settlementCompany = $this->aciParentCompany();

        return $this->buildAccountingEntryExcel(
            $run,
            $settlementCompany,
            $payslips,
            $payload,
            'Consultant',
            'PAYROLL_ACCOUNTING_ENTRY_Consultant_%s_%s.xlsx',
        );
    }

    /**
     * Return the hardcoded accounting entry as structured data (no Excel).
     *
     * @return list<array{label:string,debit:?float,credit:?float,remark:string}>
     */
    public function hardcodedEntryRows(PayrollBatchRun $run, Company $company, User $actor): array
    {
        $population = $this->entryPopulation($run, $company, $actor);
        if ($population === null) {
            return [];
        }

        return $this->computeAccountRows($run, $company, $population['payslips'], $population['payload']);
    }

    /**
     * Finalized payslips + report payload an SBU entry covers: the company's own payslips plus
     * consultant payslips (same cutoff) whose home company is this SBU.
     *
     * @return array{payslips:Collection<int, Payslip>, payload:array<string, mixed>}|null
     */
    public function entryPopulation(PayrollBatchRun $run, Company $company, User $actor): ?array
    {
        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Only finalized runs produce accounting entries.');
        }
        $standardPayslips = $this->finalizedPayslipsForRunCompany($run, $company);
        $consultantOverlay = $this->finalizedConsultantOverlayForCompany($run, $company, $actor);
        $payslips = $standardPayslips;
        if ($consultantOverlay !== null) {
            $payslips = $payslips->concat($consultantOverlay['payslips'])->unique('user_id')->values();
        }
        if ($payslips->isEmpty()) {
            return null;
        }
        $payslips->load(['employee.company:id,name']);
        if ($standardPayslips->isNotEmpty()) {
            $payload = $this->payrollReportService->buildReportPayload($run, $company, $actor);
            if ($consultantOverlay !== null) {
                $payload = $this->mergeReportPayloads($payload, $consultantOverlay['payload']);
            }
        } elseif ($consultantOverlay !== null) {
            $payload = $consultantOverlay['payload'];
        } else {
            return null;
        }

        return ['payslips' => $payslips, 'payload' => $payload];
    }

    /**
     * 13th month debit per employee code for this cutoff: payout on 13th-month runs, accrual otherwise.
     *
     * @param  Collection<int, Payslip>  $payslips
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float>
     */
    public function thirteenthCutoffAmountsByEmployeeCode(PayrollBatchRun $run, Company $company, Collection $payslips, array $rows): array
    {
        $setting = $this->thirteenthMonthPay->activeSettingForCompany((int) $company->id);
        $detail = $this->buildThirteenthCutoffDetail($run, $payslips, $rows, $setting)['detail'];

        return collect($detail)->mapWithKeys(fn (array $row): array => [trim((string) $row[0]) => (float) $row[6]])->all();
    }

    /**
     * Core computation shared by Excel export and the comparison endpoint.
     *
     * @return list<array{label:string,debit:?float,credit:?float,remark:string}>
     */
    private function computeAccountRows(PayrollBatchRun $run, Company $company, Collection $payslips, array $payload): array
    {
        return $this->buildAccountRowsInternal($run, $company, $payslips, $payload);
    }

    /**
     * Internal: compute only the account rows array without building Excel.
     *
     * @return list<array{label:string,debit:?float,credit:?float,remark:string}>
     */
    private function buildAccountRowsInternal(PayrollBatchRun $run, Company $company, Collection $payslips, array $payload): array
    {
        $rows = $payload['rows'];
        $rowsByEmployeeCode = collect($rows)->keyBy(fn (array $row): string => trim((string) ($row['employee_id'] ?? '')));
        $companies = Company::query()->orderBy('id')->get(['id', 'name']);
        $companyById = $companies->keyBy('id');
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
        $add = static function (array &$target, string $label, int $amountCents, string $remark = ''): void {
            if ($amountCents === 0) return;
            $target[$label]['amount'] = ($target[$label]['amount'] ?? 0) + $amountCents;
            if ($remark !== '') $target[$label]['remarks'][$remark] = true;
        };

        $debits = [];
        $credits = [];
        $sbuOperating = $this->usesSbuOperatingLayout($company, $run);
        $chartEntries = $this->payrollEntryAccountChart($company, $run);

        // Replay the same computation as buildAccountingEntryExcel.
        // ponytail: duplicates the loop body from buildAccountingEntryExcel.
        // A larger refactor would extract a shared method; this keeps the diff small.
        $basicCents = 0; $supplementalCents = 0; $allowanceCents = 0; $deMinimisCents = 0;
        $thirteenthPaidCents = 0; $nonBasicRefundCents = 0; $employerStatutoryCents = 0;

        foreach ($rows as $row) {
            $nonBasicRefundCents += $cents($row['non_basic_pay_refund_total'] ?? 0);
            $payslip = $payslips->first(function (Payslip $candidate) use ($row): bool {
                $code = trim((string) ($candidate->employee?->employee_code ?? ''));
                return $code !== '' && $code === trim((string) ($row['employee_id'] ?? ''));
            });
            $thirteenth = $payslip ? $this->thirteenthMonthPayAmount($payslip) : 0.0;
            $thirteenthCents = $cents($thirteenth);
            $thirteenthPaidCents += $thirteenthCents;
            $supplementalRowCents = $cents($row['overtime_pay'] ?? 0)
                + $cents($row['night_differential'] ?? 0)
                + $cents($row['other_earnings'] ?? 0)
                - $thirteenthCents;
            $supplementalRowCents = max(0, $supplementalRowCents);
            $supplementalCents += $supplementalRowCents;
            $basicRowCents = $cents($row['regular_basic_pay'] ?? 0);
            $basicCents += max(0, $basicRowCents);
        }

        foreach ($payslips as $payslip) {
            [$deMinimis, $taxableAllowance] = $this->allowanceSplitCents($payslip, $cents);
            $deMinimisCents += $deMinimis;
            $allowanceCents += $taxableAllowance;
            if ($deMinimis === 0 && $taxableAllowance === 0) {
                $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                $allowanceCents += $cents(is_array($row) ? ($row['allowance'] ?? 0) : 0);
            }
            $snapshot = $this->snapshotArray($payslip);
            $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
            $statutory = $summary['statutory_breakdown'] ?? data_get($summary, 'compensation_breakdown.statutory', []);
            if (! is_array($statutory)) continue;
            $employeeMonthly = (float) ($summary['employee_statutory_total'] ?? data_get($statutory, 'totals.employee_deduction', 0));
            $employeeThisPeriod = (float) ($summary['employee_statutory_this_period'] ?? 0);
            $periodFactor = $employeeMonthly > 0 ? min(1.0, max(0.0, $employeeThisPeriod / $employeeMonthly)) : 0.0;
            $employerStatutoryCents += $cents((float) data_get($statutory, 'sss.employer_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'sss.ec_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'pagibig.employer_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'philhealth.employer_amount', 0) * $periodFactor);
        }

        $nonBasicRefundCents = min($nonBasicRefundCents, max(0, $basicCents + $supplementalCents + $thirteenthPaidCents));
        $thirteenthSetting = $this->thirteenthMonthPay->activeSettingForCompany((int) $company->id);
        $thirteenthCutoff = $this->buildThirteenthCutoffDetail($run, $payslips, $rows, $thirteenthSetting);
        $accrued13thCents = $thirteenthCutoff['accrued_cents'];
        $includeThirteenthRun = (bool) $run->include_13th_month_pay || (bool) $run->include_thirteenth_month;
        $thirteenthMonthPayDebitCents = $includeThirteenthRun ? $thirteenthPaidCents : $accrued13thCents;
        $totals = $payload['totals'];
        $employeeSssCents = $cents($totals['sss'] ?? 0);
        $employeePhilhealthCents = $cents($totals['philhealth'] ?? 0);
        $employeePagibigCents = $cents($totals['pagibig'] ?? 0);
        $withholdingCents = $cents($totals['withholding_tax'] ?? 0);
        $employerSssCents = $this->employerShareCents($payslips, 'sss', $cents);
        $employerPhilhealthCents = $this->employerShareCents($payslips, 'philhealth', $cents);
        $employerPagibigCents = $this->employerShareCents($payslips, 'pagibig', $cents);

        if ($sbuOperating) {
            $homeSupplementalCents = 0; $homeRefundCents = 0; $homeAdjustmentRefundCents = 0;
            $consultantHomeSupplementalCents = 0; $consultantHomeRefundCents = 0; $consultantHomeAdjustmentRefundCents = 0;
            foreach ($rows as $row) {
                $code = trim((string) ($row['employee_id'] ?? ''));
                $payslip = $payslips->first(fn (Payslip $c) => trim((string) ($c->employee?->employee_code ?? '')) === $code);
                if ((int) ($payslip?->employee?->company_id ?? 0) !== (int) $company->id) continue;
                if ($payslip) {
                    [$supplementalRefundOffset, $adjustmentRefund] = $this->sbuRefundSplitCentsFromPayslip($payslip, $run, $cents);
                } else {
                    $supplementalRefundOffset = $cents($row['non_basic_pay_refund_total'] ?? 0);
                    $adjustmentRefund = $supplementalRefundOffset;
                }
                $thirteenth = $payslip ? $this->thirteenthMonthPayAmount($payslip) : 0.0;
                $thirteenthCents = $cents($thirteenth);
                $suppC = max(0, $cents($row['overtime_pay'] ?? 0) + $cents($row['night_differential'] ?? 0) + $cents($row['other_earnings'] ?? 0) - $thirteenthCents);
                if ($payslip && $this->payslipIsConsultantPayroll($payslip)) {
                    $consultantHomeRefundCents += $supplementalRefundOffset;
                    $consultantHomeAdjustmentRefundCents += $adjustmentRefund;
                    $consultantHomeSupplementalCents += $suppC;
                } else {
                    $homeRefundCents += $supplementalRefundOffset;
                    $homeAdjustmentRefundCents += $adjustmentRefund;
                    $homeSupplementalCents += $suppC;
                }
            }
            $homeAllowanceCents = 0; $consultantHomeAllowanceCents = 0;
            foreach ($payslips as $payslip) {
                if ((int) ($payslip->employee?->company_id ?? 0) !== (int) $company->id) continue;
                [$deMinimis, $taxableAllowance] = $this->allowanceSplitCents($payslip, $cents);
                $allowC = $deMinimis + $taxableAllowance;
                if ($deMinimis === 0 && $taxableAllowance === 0) {
                    $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                    $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                    $allowC += $cents(is_array($row) ? ($row['allowance'] ?? 0) : 0);
                }
                if ($this->payslipIsConsultantPayroll($payslip)) { $consultantHomeAllowanceCents += $allowC; }
                else { $homeAllowanceCents += $allowC; }
            }
            $sbuSupplementalCents = max(0, $homeSupplementalCents - $homeRefundCents);
            $sbuRefundCents = $homeAdjustmentRefundCents + $consultantHomeAdjustmentRefundCents;
            $employeeNetCents = 0; $consultantGrossPayLineCents = 0;
            foreach ($payslips as $payslip) {
                if ((int) ($payslip->employee?->company_id ?? 0) !== (int) $company->id) continue;
                $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                $rowArray = is_array($row) ? $row : null;
                if ($this->payslipIsConsultantPayroll($payslip)) {
                    $consultantGrossPayLineCents += $this->reportGrossPayCents($payslip, $rowArray, $cents);
                    continue;
                }
                $employeeNetCents += $this->takeHomeNetPayCents($payslip, $rowArray, $cents);
            }
            $employeeNetPayLineCents = max(0, $employeeNetCents - max(0, $homeSupplementalCents - $homeRefundCents) - $homeAllowanceCents);
            $allowanceLineCents = $homeAllowanceCents;
            $add($debits, 'EMPLOYEE Salaries and wages (NET PAY)', $employeeNetPayLineCents, '');
            $add($debits, self::SBU_CONSULTANT_GROSS_PAY_LINE_LABEL, $consultantGrossPayLineCents, '');
            $add($debits, 'SUPLEMENTAL INCOME (OT,RD,ND,HP)', $sbuSupplementalCents, '');
            $add($debits, 'ALLOWANCES', $allowanceLineCents, '');
            $add($debits, '13 MONTH PAY', $thirteenthMonthPayDebitCents, '');
            $add($debits, 'SSS employee share', $employeeSssCents, '');
            $add($debits, 'Pag-IBIG employee share', $employeePagibigCents, '');
            $add($debits, 'PhilHealth employee share', $employeePhilhealthCents, '');
            $add($debits, 'ADJUSTMENT (REFUND)', $sbuRefundCents, '');
            if ($includeThirteenthRun) { $add($credits, 'ACCRUED 13TH MONTH', $thirteenthPaidCents, ''); }
            elseif ($accrued13thCents > 0) { $add($credits, 'ACCRUED 13TH MONTH', $accrued13thCents, ''); }
            $add($credits, self::SBU_SSS_EMPLOYER_SHARE_CREDIT_LABEL, $employerSssCents, '');
            $add($credits, self::SBU_PAGIBIG_EMPLOYER_SHARE_CREDIT_LABEL, $employerPagibigCents, '');
            $add($credits, self::SBU_PHILHEALTH_EMPLOYER_SHARE_CREDIT_LABEL, $employerPhilhealthCents, '');
            $add($credits, 'Withholding tax compensation', $withholdingCents, '');
        } else {
            $add($debits, 'SALARIES AND WAGES', $basicCents, 'Basic Salary');
            $add($debits, 'SUPPLEMENTAL INCOME', $supplementalCents, 'Overtime, ND, RD OT, Hol Pay');
            $add($debits, 'ALLOWANCES/DE MENIMES', $allowanceCents + $deMinimisCents, 'De Minimis');
            $add($debits, '13TH MONTH PAY', $thirteenthMonthPayDebitCents, '');
            $add($debits, 'Adjustment (refund)', $nonBasicRefundCents, '');
            $add($debits, 'SALARIES & WAGES SHARED EXPENSE', $employerStatutoryCents, '');
            if ($includeThirteenthRun) { $add($credits, 'ACCRUED 13TH MONTH PAY', $thirteenthPaidCents, ''); }
            $add($debits, 'ACCRUED 13TH MONTH PAY', 0, '');
            $add($credits, 'SSS CONTRI PAYABLE', $employeeSssCents + $employerSssCents, '');
            $add($credits, 'PHIC CONTRI PAYABLE', $employeePhilhealthCents + $employerPhilhealthCents, '');
            $add($credits, 'HDMF CONTRI PAYABLE', $employeePagibigCents + $employerPagibigCents, '');
            $add($credits, 'WITHHOLDING TAX PAYABLE', $withholdingCents, '');
        }

        $otherDeductionCredits = [];
        foreach ($rows as $row) {
            foreach ($row['other_deduction_details'] ?? [] as $key => $amount) {
                $sourceLabel = trim((string) ($row['other_deduction_detail_labels'][$key] ?? '')) ?: 'Other deductions';
                [$accountLabel, $remark] = $this->classifyOtherDeduction($sourceLabel, $company, $companies->all(), $sbuOperating);
                $add($otherDeductionCredits, $accountLabel, $cents($amount), $remark);
            }
        }
        foreach ($otherDeductionCredits as $label => $meta) {
            $remarks = array_keys($meta['remarks'] ?? []);
            $add($credits, $label, (int) $meta['amount'], $remarks[0] ?? '');
        }
        $detailedOtherCents = array_sum(array_map(fn (array $m): int => (int) ($m['amount'] ?? 0), $otherDeductionCredits));
        $expectedOtherCents = $cents($totals['other_deductions'] ?? 0);
        if ($expectedOtherCents > $detailedOtherCents) {
            $fallback = $sbuOperating ? 'ADJUSTMENT (DEDUCTION)' : 'SALARY DEDUCTION';
            $add($credits, $fallback, $expectedOtherCents - $detailedOtherCents, '');
        }

        $isConsultantRun = $this->isConsultantPayrollRun($run);
        if ($sbuOperating) {
            $this->applySbuIntercompanySettlementCredits($credits, $add, $payslips, $rowsByEmployeeCode, $company, $companyById, $cents);
            $this->applySbuBankSettlementCredits($credits, $add, $payslips, $rows, $company, $cents);
        } elseif (! $isConsultantRun) {
            $this->applyIntercompanySettlementCredits($credits, $add, $payslips, $rowsByEmployeeCode, $company, $companyById, $cents);
        }

        $netPayCents = $cents($totals['net_pay'] ?? 0);
        if (! $sbuOperating) {
            if ($isConsultantRun) {
                if (! $includeThirteenthRun && $accrued13thCents > 0) { $add($credits, 'ACCRUED 13TH MONTH PAY', $accrued13thCents, ''); }
                $add($credits, 'SALARIES & WAGES PAYABLE', $netPayCents, '');
            } elseif ($this->isAciParentCompany($company)) {
                $homeNetCents = 0;
                foreach ($payslips as $payslip) {
                    $homeCompanyId = (int) ($payslip->employee?->company_id ?? 0);
                    if ($homeCompanyId > 0 && $homeCompanyId !== (int) $company->id) {
                        $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                        $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                        $homeNetCents += $cents(is_array($row) ? ($row['net_pay'] ?? 0) : ($payslip->net_pay ?? 0));
                    }
                }
                $add($credits, 'SALARIES & WAGES PAYABLE', max(0, $netPayCents - $homeNetCents), '');
            } else {
                $this->applyBankSettlementCredits($credits, $add, $payslips, $rows, $company, $companyById, $cents, $netPayCents);
            }
        }

        $this->reconcileDifference($debits, $credits, $netPayCents, $cents($totals['gross_earnings'] ?? 0), $sbuOperating);
        $this->seedChartAccountSlots($debits, $credits, $chartEntries);
        $rawRows = $this->buildAccountRowsFromChart($debits, $credits, $chartEntries);

        return array_map(fn (array $r) => [
            'label' => $r[0],
            'debit' => $r[1],
            'credit' => $r[2],
            'remark' => $r[3] ?? '',
        ], $rawRows);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{filename:string,employee_count:int,write:callable():void}
     */
    private function buildAccountingEntryExcel(
        PayrollBatchRun $run,
        Company $company,
        Collection $payslips,
        array $payload,
        string $entryTitle,
        string $filenamePattern,
        ?array $accountRowsOverride = null,
    ): array {
        $rows = $payload['rows'];
        $rowsByEmployeeCode = collect($rows)->keyBy(fn (array $row): string => trim((string) ($row['employee_id'] ?? '')));

        $companies = Company::query()->orderBy('id')->get(['id', 'name']);
        $companyById = $companies->keyBy('id');

        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
        $add = static function (array &$target, string $label, int $amountCents, string $remark = ''): void {
            if ($amountCents === 0) {
                return;
            }
            $target[$label]['amount'] = ($target[$label]['amount'] ?? 0) + $amountCents;
            if ($remark !== '') {
                $target[$label]['remarks'][$remark] = true;
            }
        };

        $debits = [];
        $credits = [];
        $thirteenthDetailRows = [];
        $sbuOperating = $this->usesSbuOperatingLayout($company, $run);
        $chartEntries = $this->payrollEntryAccountChart($company, $run);
        $accountingSheetTitle = $sbuOperating ? 'ACCOUNTING ENTRY' : 'PAYROLL ENTRY';

        $basicCents = 0;
        $supplementalCents = 0;
        $allowanceCents = 0;
        $deMinimisCents = 0;
        $thirteenthPaidCents = 0;
        $nonBasicRefundCents = 0;
        $employerStatutoryCents = 0;

        foreach ($rows as $row) {
            $nonBasicRefundCents += $cents($row['non_basic_pay_refund_total'] ?? 0);

            $payslip = $payslips->first(function (Payslip $candidate) use ($row): bool {
                $code = trim((string) ($candidate->employee?->employee_code ?? ''));
                return $code !== '' && $code === trim((string) ($row['employee_id'] ?? ''));
            });
            $thirteenth = $payslip ? $this->thirteenthMonthPayAmount($payslip) : 0.0;
            $thirteenthCents = $cents($thirteenth);
            $thirteenthPaidCents += $thirteenthCents;

            $supplementalRowCents = $cents($row['overtime_pay'] ?? 0)
                + $cents($row['night_differential'] ?? 0)
                + $cents($row['other_earnings'] ?? 0)
                - $thirteenthCents;
            $supplementalRowCents = max(0, $supplementalRowCents);
            $supplementalCents += $supplementalRowCents;

            $basicRowCents = $cents($row['regular_basic_pay'] ?? 0);
            $basicCents += max(0, $basicRowCents);

        }

        foreach ($payslips as $payslip) {
            [$deMinimis, $taxableAllowance] = $this->allowanceSplitCents($payslip, $cents);
            $deMinimisCents += $deMinimis;
            $allowanceCents += $taxableAllowance;
            if ($deMinimis === 0 && $taxableAllowance === 0) {
                $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                $allowanceCents += $cents(is_array($row) ? ($row['allowance'] ?? 0) : 0);
            }

            $snapshot = $this->snapshotArray($payslip);
            $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
            $statutory = $summary['statutory_breakdown']
                ?? data_get($summary, 'compensation_breakdown.statutory', []);
            if (! is_array($statutory)) {
                continue;
            }
            $employeeMonthly = (float) ($summary['employee_statutory_total']
                ?? data_get($statutory, 'totals.employee_deduction', 0));
            $employeeThisPeriod = (float) ($summary['employee_statutory_this_period'] ?? 0);
            $periodFactor = $employeeMonthly > 0 ? min(1.0, max(0.0, $employeeThisPeriod / $employeeMonthly)) : 0.0;
            $employerStatutoryCents += $cents((float) data_get($statutory, 'sss.employer_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'sss.ec_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'pagibig.employer_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'philhealth.employer_amount', 0) * $periodFactor);
        }

        $nonBasicRefundCents = min($nonBasicRefundCents, max(0, $basicCents + $supplementalCents + $thirteenthPaidCents));

        $thirteenthSetting = $this->thirteenthMonthPay->activeSettingForCompany((int) $company->id);
        $thirteenthCutoff = $this->buildThirteenthCutoffDetail($run, $payslips, $rows, $thirteenthSetting);
        $accrued13thCents = $thirteenthCutoff['accrued_cents'];

        $includeThirteenthRun = (bool) $run->include_13th_month_pay || (bool) $run->include_thirteenth_month;
        $thirteenthMonthPayDebitCents = $includeThirteenthRun ? $thirteenthPaidCents : $accrued13thCents;

        $totals = $payload['totals'];
        $employeeSssCents = $cents($totals['sss'] ?? 0);
        $employeePhilhealthCents = $cents($totals['philhealth'] ?? 0);
        $employeePagibigCents = $cents($totals['pagibig'] ?? 0);
        $withholdingCents = $cents($totals['withholding_tax'] ?? 0);
        $employerSssCents = $this->employerShareCents($payslips, 'sss', $cents);
        $employerPhilhealthCents = $this->employerShareCents($payslips, 'philhealth', $cents);
        $employerPagibigCents = $this->employerShareCents($payslips, 'pagibig', $cents);

        if ($sbuOperating) {
            $homeSupplementalCents = 0;
            $homeRefundCents = 0;
            $homeAdjustmentRefundCents = 0;
            $consultantHomeSupplementalCents = 0;
            $consultantHomeRefundCents = 0;
            $consultantHomeAdjustmentRefundCents = 0;
            foreach ($rows as $row) {
                $code = trim((string) ($row['employee_id'] ?? ''));
                $payslip = $payslips->first(function (Payslip $candidate) use ($code): bool {
                    $employeeCode = trim((string) ($candidate->employee?->employee_code ?? ''));

                    return $employeeCode !== '' && $employeeCode === $code;
                });
                $homeCompanyId = (int) ($payslip?->employee?->company_id ?? 0);
                if ($homeCompanyId !== (int) $company->id) {
                    continue;
                }
                if ($payslip) {
                    [$supplementalRefundOffset, $adjustmentRefund] = $this->sbuRefundSplitCentsFromPayslip($payslip, $run, $cents);
                } else {
                    $supplementalRefundOffset = $cents($row['non_basic_pay_refund_total'] ?? 0);
                    $adjustmentRefund = $supplementalRefundOffset;
                }
                $thirteenth = $payslip ? $this->thirteenthMonthPayAmount($payslip) : 0.0;
                $thirteenthCents = $cents($thirteenth);
                $suppC = max(0, $cents($row['overtime_pay'] ?? 0)
                    + $cents($row['night_differential'] ?? 0)
                    + $cents($row['other_earnings'] ?? 0)
                    - $thirteenthCents);
                if ($payslip && $this->payslipIsConsultantPayroll($payslip)) {
                    $consultantHomeRefundCents += $supplementalRefundOffset;
                    $consultantHomeAdjustmentRefundCents += $adjustmentRefund;
                    $consultantHomeSupplementalCents += $suppC;
                } else {
                    $homeRefundCents += $supplementalRefundOffset;
                    $homeAdjustmentRefundCents += $adjustmentRefund;
                    $homeSupplementalCents += $suppC;
                }
            }
            $homeAllowanceCents = 0;
            $consultantHomeAllowanceCents = 0;
            foreach ($payslips as $payslip) {
                if ((int) ($payslip->employee?->company_id ?? 0) !== (int) $company->id) {
                    continue;
                }
                [$deMinimis, $taxableAllowance] = $this->allowanceSplitCents($payslip, $cents);
                $allowC = $deMinimis + $taxableAllowance;
                if ($deMinimis === 0 && $taxableAllowance === 0) {
                    $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                    $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                    $allowC += $cents(is_array($row) ? ($row['allowance'] ?? 0) : 0);
                }
                if ($this->payslipIsConsultantPayroll($payslip)) {
                    $consultantHomeAllowanceCents += $allowC;
                } else {
                    $homeAllowanceCents += $allowC;
                }
            }
            $sbuSupplementalCents = max(0, $homeSupplementalCents - $homeRefundCents);
            $sbuRefundCents = $homeAdjustmentRefundCents + $consultantHomeAdjustmentRefundCents;

            $employeeNetCents = 0;
            $consultantGrossPayLineCents = 0;
            foreach ($payslips as $payslip) {
                if ((int) ($payslip->employee?->company_id ?? 0) !== (int) $company->id) {
                    continue;
                }
                $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                $rowArray = is_array($row) ? $row : null;
                if ($this->payslipIsConsultantPayroll($payslip)) {
                    $consultantGrossPayLineCents += $this->reportGrossPayCents($payslip, $rowArray, $cents);

                    continue;
                }
                $employeeNetCents += $this->takeHomeNetPayCents($payslip, $rowArray, $cents);
            }
            // ponytail: net payslip already includes supplemental/allowance; break them out on separate DR lines.
            $employeeNetPayLineCents = max(
                0,
                $employeeNetCents
                - max(0, $homeSupplementalCents - $homeRefundCents)
                - $homeAllowanceCents,
            );
            $allowanceLineCents = $homeAllowanceCents;
            $add($debits, 'EMPLOYEE Salaries and wages (NET PAY)', $employeeNetPayLineCents, '');
            $add($debits, self::SBU_CONSULTANT_GROSS_PAY_LINE_LABEL, $consultantGrossPayLineCents, '');
            $add($debits, 'SUPLEMENTAL INCOME (OT,RD,ND,HP)', $sbuSupplementalCents, '');
            $add($debits, 'ALLOWANCES', $allowanceLineCents, '');
            $add($debits, '13 MONTH PAY', $thirteenthMonthPayDebitCents, '');
            $add($debits, 'SSS employee share', $employeeSssCents, '');
            $add($debits, 'Pag-IBIG employee share', $employeePagibigCents, '');
            $add($debits, 'PhilHealth employee share', $employeePhilhealthCents, '');
            $add($debits, 'ADJUSTMENT (REFUND)', $sbuRefundCents, '');

            if ($includeThirteenthRun) {
                $add($credits, 'ACCRUED 13TH MONTH', $thirteenthPaidCents, '');
            } elseif ($accrued13thCents > 0) {
                $add($credits, 'ACCRUED 13TH MONTH', $accrued13thCents, '');
            }

            $add($credits, self::SBU_SSS_EMPLOYER_SHARE_CREDIT_LABEL, $employerSssCents, '');
            $add($credits, self::SBU_PAGIBIG_EMPLOYER_SHARE_CREDIT_LABEL, $employerPagibigCents, '');
            $add($credits, self::SBU_PHILHEALTH_EMPLOYER_SHARE_CREDIT_LABEL, $employerPhilhealthCents, '');
            $add($credits, 'Withholding tax compensation', $withholdingCents, '');
        } else {
            $add($debits, 'SALARIES AND WAGES', $basicCents, 'Basic Salary (Semi Monthly)');
            $add($debits, 'SUPPLEMENTAL INCOME', $supplementalCents, 'Overtime, Night Differential, Rest Day OT, Spl/Hol Pay');
            $add($debits, 'ALLOWANCES/DE MENIMES', $allowanceCents + $deMinimisCents, 'De Minimis');
            $add($debits, '13TH MONTH PAY', $thirteenthMonthPayDebitCents, 'This cutoff payout');
            $add($debits, 'Adjustment (refund)', $nonBasicRefundCents, 'Non-basic pay refund grossed into earnings');
            $add($debits, 'SALARIES & WAGES SHARED EXPENSE', $employerStatutoryCents, 'Employer SSS, PHIC, HDMF');

            if ($includeThirteenthRun) {
                $add($credits, 'ACCRUED 13TH MONTH PAY', $thirteenthPaidCents, 'Clear accrual on 13th month payout');
            }
            $add($debits, 'ACCRUED 13TH MONTH PAY', 0, 'Amt base on total 13th mo pay');

            $add($credits, 'SSS CONTRI PAYABLE', $employeeSssCents + $employerSssCents, 'Employee/Employer Share');
            $add($credits, 'PHIC CONTRI PAYABLE', $employeePhilhealthCents + $employerPhilhealthCents, 'Employee/Employer Share');
            $add($credits, 'HDMF CONTRI PAYABLE', $employeePagibigCents + $employerPagibigCents, 'Employee/Employer Share');
            $add($credits, 'WITHHOLDING TAX PAYABLE', $withholdingCents, '');
        }

        $otherDeductionCredits = [];
        foreach ($rows as $row) {
            foreach ($row['other_deduction_details'] ?? [] as $key => $amount) {
                $sourceLabel = trim((string) ($row['other_deduction_detail_labels'][$key] ?? '')) ?: 'Other deductions';
                [$accountLabel, $remark] = $this->classifyOtherDeduction($sourceLabel, $company, $companies->all(), $sbuOperating);
                $add($otherDeductionCredits, $accountLabel, $cents($amount), $remark);
            }
        }
        foreach ($otherDeductionCredits as $label => $meta) {
            $remarks = array_keys($meta['remarks'] ?? []);
            $add($credits, $label, (int) $meta['amount'], $remarks[0] ?? '');
        }

        $detailedOtherCents = array_sum(array_map(fn (array $m): int => (int) ($m['amount'] ?? 0), $otherDeductionCredits));
        $expectedOtherCents = $cents($totals['other_deductions'] ?? 0);
        if ($expectedOtherCents > $detailedOtherCents) {
            $fallback = $sbuOperating ? 'ADJUSTMENT (DEDUCTION)' : 'SALARY DEDUCTION';
            $fallbackRemark = $sbuOperating ? '' : 'Employee SD within assigned company';
            $add($credits, $fallback, $expectedOtherCents - $detailedOtherCents, $fallbackRemark);
        }

        $isConsultantRun = $this->isConsultantPayrollRun($run);
        if ($sbuOperating) {
            $this->applySbuIntercompanySettlementCredits($credits, $add, $payslips, $rowsByEmployeeCode, $company, $companyById, $cents);
            $this->applySbuBankSettlementCredits($credits, $add, $payslips, $rows, $company, $cents);
        } elseif (! $isConsultantRun) {
            $this->applyIntercompanySettlementCredits(
                $credits,
                $add,
                $payslips,
                $rowsByEmployeeCode,
                $company,
                $companyById,
                $cents,
            );
        }

        $netPayCents = $cents($totals['net_pay'] ?? 0);
        if (! $sbuOperating) {
            if ($isConsultantRun) {
                if (! $includeThirteenthRun && $accrued13thCents > 0) {
                    $add($credits, 'ACCRUED 13TH MONTH PAY', $accrued13thCents, 'Amt base on total 13th mo pay');
                }
                $add($credits, 'SALARIES & WAGES PAYABLE', $netPayCents, 'Net Salaries and Wages (Payroll bank name)');
            } elseif ($this->isAciParentCompany($company)) {
                $homeNetCents = 0;
                foreach ($payslips as $payslip) {
                    $homeCompanyId = (int) ($payslip->employee?->company_id ?? 0);
                    if ($homeCompanyId > 0 && $homeCompanyId !== (int) $company->id) {
                        $code = trim((string) ($payslip->employee?->employee_code ?? ''));
                        $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
                        $homeNetCents += $cents(is_array($row) ? ($row['net_pay'] ?? 0) : ($payslip->net_pay ?? 0));
                    }
                }
                $add($credits, 'SALARIES & WAGES PAYABLE', max(0, $netPayCents - $homeNetCents), 'Net Salaries and Wages (Payroll bank name)');
            } else {
                $this->applyBankSettlementCredits($credits, $add, $payslips, $rows, $company, $companyById, $cents, $netPayCents);
            }
        }

        $this->reconcileDifference($debits, $credits, $netPayCents, $cents($totals['gross_earnings'] ?? 0), $sbuOperating);

        $this->seedChartAccountSlots($debits, $credits, $chartEntries);
        $accountRows = $accountRowsOverride ?? $this->buildAccountRowsFromChart($debits, $credits, $chartEntries);

        $start = $run->pay_period_start?->toDateString() ?? 'unknown';
        $end = $run->pay_period_end?->toDateString() ?? 'unknown';

        $filename = sprintf($filenamePattern, $start, $end);
        $rawPayDate = $payload['reportPayDate'] ?? $run->reference_date;
        $payDate = $rawPayDate ? \Illuminate\Support\Carbon::parse($rawPayDate)->format('F j, Y') : '';

        $thirteenthCutoffDetail = $thirteenthCutoff['detail'] ?? [];

        $write = static function () use ($accountRows, $entryTitle, $start, $end, $payDate, $accountingSheetTitle, $thirteenthCutoffDetail, $thirteenthCutoff): void {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getProperties()
                ->setCreator('AGCTEK HRIS')
                ->setTitle('Payroll Accounting Entry - '.$entryTitle)
                ->setSubject('Finalized payroll accounting entry');

            if ($thirteenthCutoffDetail !== []) {
                $entrySheet = $spreadsheet->getActiveSheet();
                $entrySheet->setTitle('Accounting Entry');
                self::writeAccountingEntrySheet($entrySheet, $accountRows, $entryTitle, $start, $end, $payDate, $accountingSheetTitle);
                $thirteenthSheet = $spreadsheet->createSheet();
                $thirteenthSheet->setTitle('13th Month');
                self::writeThirteenthMonthDetailSheet(
                    $thirteenthSheet,
                    $thirteenthCutoffDetail,
                    is_array($thirteenthCutoff['totals'] ?? null) ? $thirteenthCutoff['totals'] : [],
                    $entryTitle,
                    $start,
                    $end,
                    $payDate,
                );
                $spreadsheet->setActiveSheetIndex(0);
            } else {
                $entrySheet = $spreadsheet->getActiveSheet();
                $entrySheet->setTitle('Accounting Entry');
                self::writeAccountingEntrySheet($entrySheet, $accountRows, $entryTitle, $start, $end, $payDate, $accountingSheetTitle);
            }

            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        };

        return [
            'filename' => $filename,
            'employee_count' => count($rows),
            'write' => $write,
        ];
    }

    public function dueToFromLabel(Company $company): string
    {
        return 'DUE TO/FROM - '.$this->companyAccountingShortName($company);
    }

    /**
     * @return list<array{label:string,side:string,remark:string}>
     */
    private function payrollEntryAccountChart(Company $company, PayrollBatchRun $run): array
    {
        if ($this->usesSbuOperatingLayout($company, $run)) {
            return $this->sbuOperatingAccountChart($company);
        }

        return $this->groupPayrollEntryAccountChart();
    }

    /**
     * @return list<array{label:string,side:string,remark:string}>
     */
    private function groupPayrollEntryAccountChart(): array
    {
        $dueToCompanies = [
            'ACI', 'ALI', 'APMC', 'AWIC', 'EAZZYGAS', 'MCHISI - FAMES', 'MCHISI - LPG',
            'MCHISI - CYCLEHOUSE', 'AGC', 'INDUSTRIES',
        ];

        $rows = [
            ['label' => 'SALARIES AND WAGES', 'side' => 'debit', 'remark' => 'Basic Salary (Semi Monthly)'],
            ['label' => 'SUPPLEMENTAL INCOME', 'side' => 'debit', 'remark' => 'Overtime, Night Differential, Rest Day OT, Spl/Hol Pay'],
            ['label' => 'ALLOWANCES/DE MENIMES', 'side' => 'debit', 'remark' => 'De Minimis'],
            ['label' => '13TH MONTH PAY', 'side' => 'debit', 'remark' => 'This cutoff payout'],
            ['label' => 'SSS CONTRIBUTION', 'side' => 'debit', 'remark' => 'Employee SSS Contribution'],
            ['label' => 'PHIC CONTRIBUTION', 'side' => 'debit', 'remark' => 'Employee PHIC Contribution'],
            ['label' => 'HDMF CONTRIBUTION', 'side' => 'debit', 'remark' => 'Employee HDMF Contribution'],
            ['label' => 'Adjustment (refund)', 'side' => 'debit', 'remark' => 'Non-basic pay refund grossed into earnings'],
            ['label' => 'SALARIES & WAGES SHARED EXPENSE', 'side' => 'debit', 'remark' => 'Employer SSS, PHIC, HDMF'],
            ['label' => 'ACCRUED 13TH MONTH PAY', 'side' => 'debit', 'remark' => 'Amt base on total 13th mo pay'],
            ['label' => 'SSS CONTRI PAYABLE', 'side' => 'credit', 'remark' => 'Employee/Employer Share'],
            ['label' => 'PHIC CONTRI PAYABLE', 'side' => 'credit', 'remark' => 'Employee/Employer Share'],
            ['label' => 'HDMF CONTRI PAYABLE', 'side' => 'credit', 'remark' => 'Employee/Employer Share'],
            ['label' => 'SSS LOAN PAYABLE', 'side' => 'credit', 'remark' => 'Employee SSS Loan'],
            ['label' => 'HDMF LOAN PAYABLE', 'side' => 'credit', 'remark' => 'Employee Pag-ibig/HDMF Loan'],
            ['label' => 'WITHHOLDING TAX PAYABLE', 'side' => 'credit', 'remark' => ''],
            ['label' => 'SALARY DEDUCTION', 'side' => 'credit', 'remark' => 'Employee SD within assigned company'],
            ['label' => 'EYEGLASS DEDUCTIONS', 'side' => 'credit', 'remark' => ''],
            ['label' => 'ADVANCES TO EMPLOYEES', 'side' => 'credit', 'remark' => ''],
            ['label' => 'ACCOUNTS RECEIVABLE', 'side' => 'credit', 'remark' => ''],
            ['label' => 'CASH BOND', 'side' => 'credit', 'remark' => ''],
            ['label' => 'ACCRUED 13TH MONTH PAY', 'side' => 'credit', 'remark' => 'Clear accrual on 13th month payout'],
            ['label' => 'SALARIES & WAGES PAYABLE', 'side' => 'credit', 'remark' => 'Net Salaries and Wages (Payroll bank name)'],
        ];

        foreach ($dueToCompanies as $code) {
            $rows[] = [
                'label' => 'DUE TO/FROM - '.$code,
                'side' => 'credit',
                'remark' => 'Employee payable to '.$code.' / Company receivable',
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{label:string,side:string,remark:string}>
     */
    /**
     * @return list<array{label:string,side:string,remark:string}>
     */
    private function sbuOperatingAccountChart(Company $company): array
    {
        $rows = [
            ['label' => 'EMPLOYEE Salaries and wages (NET PAY)', 'side' => 'debit', 'remark' => ''],
            ['label' => self::SBU_CONSULTANT_GROSS_PAY_LINE_LABEL, 'side' => 'debit', 'remark' => ''],
            ['label' => 'SUPLEMENTAL INCOME (OT,RD,ND,HP)', 'side' => 'debit', 'remark' => ''],
            ['label' => 'ALLOWANCES', 'side' => 'debit', 'remark' => ''],
            ['label' => '13 MONTH PAY', 'side' => 'debit', 'remark' => ''],
            ['label' => 'SSS employee share', 'side' => 'debit', 'remark' => ''],
            ['label' => 'Pag-IBIG employee share', 'side' => 'debit', 'remark' => ''],
            ['label' => 'PhilHealth employee share', 'side' => 'debit', 'remark' => ''],
            ['label' => 'SSS LOAN', 'side' => 'debit', 'remark' => ''],
            ['label' => 'SSS CALAMITY LOAN', 'side' => 'debit', 'remark' => ''],
            ['label' => 'PAG IBIG LOAN', 'side' => 'debit', 'remark' => ''],
            ['label' => 'ADJUSTMENT (REFUND)', 'side' => 'debit', 'remark' => ''],
            ['label' => 'ADJUSTMENT (DEDUCTION)', 'side' => 'credit', 'remark' => ''],
            ['label' => self::SBU_SSS_EMPLOYER_SHARE_CREDIT_LABEL, 'side' => 'credit', 'remark' => ''],
            ['label' => self::SBU_PAGIBIG_EMPLOYER_SHARE_CREDIT_LABEL, 'side' => 'credit', 'remark' => ''],
            ['label' => self::SBU_PHILHEALTH_EMPLOYER_SHARE_CREDIT_LABEL, 'side' => 'credit', 'remark' => ''],
            ['label' => 'Withholding tax compensation', 'side' => 'credit', 'remark' => ''],
            ['label' => 'EYEGLASS DEDUCTIONS', 'side' => 'credit', 'remark' => ''],
            ['label' => 'ADVANCES TO EMPLOYEES', 'side' => 'credit', 'remark' => ''],
            ['label' => 'CASH BOND', 'side' => 'credit', 'remark' => ''],
            ['label' => $this->sbuAccountsReceivablesCreditLabel($company), 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO AWIC', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO ACI', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO LPG', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO INDUSTRIES', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO ALI', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO APMC', 'side' => 'credit', 'remark' => ''],
            ['label' => 'DUE TO FAMES', 'side' => 'credit', 'remark' => ''],
            ['label' => 'ACCRUED 13TH MONTH', 'side' => 'credit', 'remark' => ''],
            ['label' => 'SALARIES PAYABLE HOLD (UNDER CLEARANCE)', 'side' => 'credit', 'remark' => ''],
            ['label' => 'CASH (NO ATM)', 'side' => 'credit', 'remark' => ''],
            ['label' => 'Payroll net pay payable', 'side' => 'credit', 'remark' => ''],
        ];

        return $rows;
    }

    private function usesSbuOperatingLayout(Company $company, PayrollBatchRun $run): bool
    {
        unset($company);

        // ponytail: ACI is an operating SBU on company payroll exports; group chart stays for consultant-only runs.
        return ! $this->isConsultantPayrollRun($run);
    }

    /**
     * @param  list<array{label:string,side:string,remark:string}>  $chartEntries
     */
    private function seedChartAccountSlots(array &$debits, array &$credits, array $chartEntries): void
    {
        foreach ($chartEntries as $entry) {
            if ($this->isOptionalIntercompanyChartLabel($entry['label'])) {
                continue;
            }
            if ($entry['side'] === 'debit') {
                $debits[$entry['label']] ??= ['amount' => 0, 'remarks' => []];
            } else {
                $credits[$entry['label']] ??= ['amount' => 0, 'remarks' => []];
            }
        }
    }

    /**
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $debits
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $credits
     * @param  list<array{label:string,side:string,remark:string}>  $chartEntries
     * @return list<array{0:string,1:?float,2:?float,3:string}>
     */
    private function buildAccountRowsFromChart(array $debits, array $credits, array $chartEntries): array
    {
        $rows = [];
        $seenDueToFrom = [];
        foreach ($chartEntries as $entry) {
            $label = $entry['label'];
            $meta = $entry['side'] === 'debit' ? ($debits[$label] ?? ['amount' => 0, 'remarks' => []]) : ($credits[$label] ?? ['amount' => 0, 'remarks' => []]);
            $amountCents = (int) ($meta['amount'] ?? 0);
            if ($this->isOptionalIntercompanyChartLabel($label)) {
                if ($amountCents === 0) {
                    continue;
                }
                $seenDueToFrom[$label] = true;
            }
            $remarks = implode('; ', array_keys($meta['remarks'] ?? []));
            if ($remarks === '' && ($entry['remark'] ?? '') !== '') {
                $remarks = (string) $entry['remark'];
            }
            $amount = round($amountCents / 100, 2);
            $rows[] = $entry['side'] === 'debit'
                ? [$label, $amount, null, $remarks]
                : [$label, null, $amount, $remarks];
        }

        foreach ($credits as $label => $meta) {
            if (! $this->isOptionalIntercompanyChartLabel((string) $label) || isset($seenDueToFrom[$label])) {
                continue;
            }
            $amountCents = (int) ($meta['amount'] ?? 0);
            if ($amountCents === 0) {
                continue;
            }
            $remarks = implode('; ', array_keys($meta['remarks'] ?? []));
            $rows[] = [(string) $label, null, round($amountCents / 100, 2), $remarks];
        }

        return $rows;
    }

    private function isDueToFromChartLabel(string $label): bool
    {
        return str_starts_with($label, 'DUE TO/FROM - ');
    }

    private function isOptionalIntercompanyChartLabel(string $label): bool
    {
        if ($this->isDueToFromChartLabel($label)) {
            return true;
        }

        return str_starts_with($label, 'DUE TO ') || str_starts_with($label, 'DUE FROM ');
    }

    /**
     * @param  list<array{0:string,1:?float,2:?float,3:string}>  $accountRows
     */
    private static function writeAccountingEntrySheet(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        array $accountRows,
        string $companyName,
        string $start,
        string $end,
        string $payDate,
        string $sheetTitle = 'PAYROLL ENTRY',
    ): void {
        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', $sheetTitle);
        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A2', $companyName);
        $sheet->mergeCells('A3:D3');
        $sheet->setCellValue('A3', $start.' to '.$end.($payDate !== '' ? '  |  Pay date: '.$payDate : ''));
        $sheet->setCellValue('A4', 'ACCOUNT TITLE');
        $sheet->setCellValue('B4', 'DR');
        $sheet->setCellValue('C4', 'CR');
        $sheet->setCellValue('D4', 'Remarks');

        $rowIndex = 5;
        foreach ($accountRows as [$label, $debit, $credit, $remark]) {
            $sheet->setCellValue('A'.$rowIndex, $label);
            $sheet->setCellValue('B'.$rowIndex, $debit !== null ? $debit : 0);
            $sheet->setCellValue('C'.$rowIndex, $credit !== null ? $credit : 0);
            if ($remark !== '') {
                $sheet->setCellValue('D'.$rowIndex, $remark);
            }
            $rowIndex++;
        }
        $totalRow = $rowIndex;
        $lastDataRow = max(5, $totalRow - 1);
        $sheet->setCellValue('A'.$totalRow, 'TOTAL');
        $sheet->setCellValue('B'.$totalRow, '=SUM(B5:B'.$lastDataRow.')');
        $sheet->setCellValue('C'.$totalRow, '=SUM(C5:C'.$lastDataRow.')');
        $sheet->setCellValue('A'.($totalRow + 1), 'Difference');
        $sheet->setCellValue('C'.($totalRow + 1), '=B'.$totalRow.'-C'.$totalRow);

        $sheet->getStyle('A1:D1')->getFont()->setBold(true)->setSize(15);
        $sheet->getStyle('A2:D3')->getFont()->setBold(true);
        $sheet->getStyle('A4:D4')->getFont()->setBold(true);
        $sheet->getStyle('A'.$totalRow.':D'.$totalRow)->getFont()->setBold(true);
        $sheet->getStyle('A4:D4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE8E8E8');
        $sheet->getStyle('B5:C'.($totalRow + 1))->getNumberFormat()->setFormatCode('#,##0.00;[Red](#,##0.00);-');
        $sheet->getStyle('B4:C'.($totalRow + 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getColumnDimension('A')->setWidth(50);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension('C')->setWidth(18);
        $sheet->getColumnDimension('D')->setWidth(28);
        $sheet->freezePane('A5');
    }

    /**
     * @param  list<array<int|string|float>>  $detailRows
     * @param  array{paid?:float,accrued?:float,basis?:float,employees?:int}  $totals
     */
    private static function writeThirteenthMonthDetailSheet(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        array $detailRows,
        array $totals,
        string $companyName,
        string $start,
        string $end,
        string $payDate,
    ): void {
        $sheet->mergeCells('A1:I1');
        $sheet->setCellValue('A1', '13TH MONTH PAY — THIS CUTOFF');
        $sheet->mergeCells('A2:I2');
        $sheet->setCellValue('A2', $companyName);
        $sheet->mergeCells('A3:I3');
        $sheet->setCellValue('A3', $start.' to '.$end.($payDate !== '' ? '  |  Pay date: '.$payDate : ''));

        $headers = ['Employee ID', 'Employee Name', 'Type', 'Cutoff Start', 'Cutoff End', 'Basis', 'Accrued', 'Paid', 'Basis Method'];
        foreach ($headers as $index => $header) {
            $column = chr(ord('A') + $index);
            $sheet->setCellValue($column.'4', $header);
        }

        $rowIndex = 5;
        foreach ($detailRows as $detailRow) {
            foreach ($detailRow as $index => $value) {
                $column = chr(ord('A') + $index);
                $sheet->setCellValue($column.$rowIndex, $value);
            }
            $rowIndex++;
        }

        $totalRow = $rowIndex;
        $lastDataRow = max(5, $totalRow - 1);
        $sheet->setCellValue('A'.$totalRow, 'TOTAL');
        $sheet->setCellValue('F'.$totalRow, round((float) ($totals['basis'] ?? 0), 2));
        $sheet->setCellValue('G'.$totalRow, round((float) ($totals['accrued'] ?? 0), 2));
        $sheet->setCellValue('H'.$totalRow, round((float) ($totals['paid'] ?? 0), 2));

        $sheet->getStyle('A1:I1')->getFont()->setBold(true)->setSize(15);
        $sheet->getStyle('A2:I3')->getFont()->setBold(true);
        $sheet->getStyle('A4:I4')->getFont()->setBold(true);
        $sheet->getStyle('A'.$totalRow.':I'.$totalRow)->getFont()->setBold(true);
        $sheet->getStyle('A4:I4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE8E8E8');
        $sheet->getStyle('F5:H'.$totalRow)->getNumberFormat()->setFormatCode('#,##0.00;[Red](#,##0.00);-');
        $sheet->getStyle('F5:H'.$totalRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getColumnDimension('A')->setWidth(14);
        $sheet->getColumnDimension('B')->setWidth(34);
        $sheet->getColumnDimension('C')->setWidth(12);
        $sheet->getColumnDimension('D')->setWidth(14);
        $sheet->getColumnDimension('E')->setWidth(14);
        $sheet->getColumnDimension('F')->setWidth(14);
        $sheet->getColumnDimension('G')->setWidth(14);
        $sheet->getColumnDimension('H')->setWidth(14);
        $sheet->getColumnDimension('I')->setWidth(14);
        $sheet->freezePane('A5');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *   detail: list<array<int|string|float>>,
     *   paid_cents: int,
     *   accrued_cents: int,
     *   totals: array{paid: float, accrued: float, basis: float, employees: int}
     * }
     */
    private function buildThirteenthCutoffDetail(
        PayrollBatchRun $run,
        Collection $payslips,
        array $rows,
        ?ThirteenthMonthSetting $setting,
    ): array {
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
        $start = $run->pay_period_start?->toDateString() ?? '';
        $end = $run->pay_period_end?->toDateString() ?? '';
        $includePayout = (bool) $run->include_13th_month_pay || (bool) $run->include_thirteenth_month;
        $basisTypeLabel = $setting?->basis_type === ThirteenthMonthSetting::BASIS_GROSS ? 'Gross' : 'Basic';

        $sortedDetail = [];
        $paidTotal = 0.0;
        $accruedTotal = 0.0;
        $basisTotal = 0.0;

        foreach ($rows as $row) {
            $payslip = $payslips->first(function (Payslip $candidate) use ($row): bool {
                $code = trim((string) ($candidate->employee?->employee_code ?? ''));
                return $code !== '' && $code === trim((string) ($row['employee_id'] ?? ''));
            });
            $figures = $this->thirteenthEmployeeCutoffFigures($row, $payslip, $run, $setting, $includePayout);
            $basisTotal += $figures['basis'];
            $accruedTotal += $figures['accrued'];
            $paidTotal += $figures['paid'];
            $employee = $payslip?->employee;
            $sortKey = $employee instanceof User
                ? $employee->employeeListingSortKey()
                : mb_strtolower(trim((string) ($row['employee_name'] ?? '')));
            $sortedDetail[] = [
                'sort' => $sortKey,
                'row' => [
                    $row['employee_id'] ?? '—',
                    $row['employee_name'] ?? 'Employee',
                    $payslip && $this->payslipIsConsultantPayroll($payslip) ? 'Consultant' : 'Employee',
                    $start,
                    $end,
                    $figures['basis'],
                    $figures['accrued'],
                    $figures['paid'],
                    $figures['basis_type_label'] !== '' ? $figures['basis_type_label'] : $basisTypeLabel,
                ],
            ];
        }

        usort($sortedDetail, fn (array $a, array $b): int => strcmp((string) $a['sort'], (string) $b['sort']));
        $detail = array_values(array_map(fn (array $entry): array => $entry['row'], $sortedDetail));

        return [
            'detail' => $detail,
            'paid_cents' => $cents($paidTotal),
            'accrued_cents' => $includePayout ? $cents($paidTotal) : $cents($accruedTotal),
            'totals' => [
                'paid' => round($paidTotal, 2),
                'accrued' => round($includePayout ? $paidTotal : $accruedTotal, 2),
                'basis' => round($basisTotal, 2),
                'employees' => count($rows),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{basis: float, accrued: float, paid: float, basis_type_label: string}
     */
    private function thirteenthEmployeeCutoffFigures(
        array $row,
        ?Payslip $payslip,
        PayrollBatchRun $run,
        ?ThirteenthMonthSetting $setting,
        bool $includePayoutRun,
    ): array {
        $paid = $payslip ? $this->thirteenthMonthPayAmount($payslip) : 0.0;
        $meta = $payslip ? $this->thirteenthMonthMetadata($payslip) : [];
        $basisTypeLabel = $setting?->basis_type === ThirteenthMonthSetting::BASIS_GROSS ? 'Gross' : 'Basic';

        if ($includePayoutRun) {
            $basis = $paid > 0.0001
                ? (float) ($meta['basis_total'] ?? 0)
                : $this->cutoffBasisFromReportRow($row, $setting, $payslip);
            if ($basis <= 0.0001 && $paid > 0.0001) {
                $basis = $this->cutoffBasisFromReportRow($row, $setting, $payslip);
            }

            return [
                'basis' => round($basis, 2),
                'accrued' => round($paid, 2),
                'paid' => round($paid, 2),
                'basis_type_label' => (string) ($meta['basis_type'] ?? $basisTypeLabel),
            ];
        }

        if (! $setting) {
            return ['basis' => 0.0, 'accrued' => 0.0, 'paid' => 0.0, 'basis_type_label' => ''];
        }

        $basis = $this->cutoffBasisFromReportRow($row, $setting, $payslip);
        $accrued = $this->thirteenthMonthPay->amountFromBasisTotal($basis);

        return [
            'basis' => round($basis, 2),
            'accrued' => $accrued,
            'paid' => 0.0,
            'basis_type_label' => $basisTypeLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function cutoffBasisFromReportRow(array $row, ?ThirteenthMonthSetting $setting, ?Payslip $payslip = null): float
    {
        if (! $setting) {
            return 0.0;
        }
        if ($setting->basis_type === ThirteenthMonthSetting::BASIS_GROSS) {
            return max(0.0, (float) ($row['gross_earnings'] ?? 0));
        }

        return max(0.0, (float) ($row['regular_basic_pay'] ?? 0));
    }

    /**
     * @param  Collection<int, Payslip>  $payslips
     */
    private function employerShareCents(Collection $payslips, string $fund, callable $cents): int
    {
        $total = 0;
        foreach ($payslips as $payslip) {
            $snapshot = $this->snapshotArray($payslip);
            $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
            $statutory = $summary['statutory_breakdown']
                ?? data_get($summary, 'compensation_breakdown.statutory', []);
            if (! is_array($statutory)) {
                continue;
            }
            $employeeMonthly = (float) ($summary['employee_statutory_total']
                ?? data_get($statutory, 'totals.employee_deduction', 0));
            $employeeThisPeriod = (float) ($summary['employee_statutory_this_period'] ?? 0);
            $periodFactor = $employeeMonthly > 0 ? min(1.0, max(0.0, $employeeThisPeriod / $employeeMonthly)) : 0.0;
            if ($fund === 'sss') {
                $total += $cents((float) data_get($statutory, 'sss.employer_amount', 0) * $periodFactor)
                    + $cents((float) data_get($statutory, 'sss.ec_amount', 0) * $periodFactor);
            } elseif ($fund === 'pagibig') {
                $total += $cents((float) data_get($statutory, 'pagibig.employer_amount', 0) * $periodFactor);
            } else {
                $total += $cents((float) data_get($statutory, 'philhealth.employer_amount', 0) * $periodFactor);
            }
        }

        return $total;
    }

    /**
     * @return array{0:int,1:int}
     */
    /**
     * SBU supplemental vs adjustment refund split from frozen payslip lines.
     *
     * Supplemental offset: every non-basic refund plus basic-pay refund lines in {@see PayslipService::isPayrollAdjustmentRefundLine()}
     * (including prior-cycle "Other" carried on this check). Adjustment debit: only non-basic refunds whose
     * {@see RefundRequest::cutoff_start_date}/{@see RefundRequest::cutoff_end_date} match this run — never
     * {@see RefundRequest::processed_batch_run_id} alone (LPG Nov'26: ₱2,490.54 prior-cycle Other must not inflate ADJUSTMENT).
     *
     * @return array{0:int,1:int} supplementalOffsetCents, current-run non-basic adjustmentCents
     */
    private function sbuRefundSplitCentsFromPayslip(Payslip $payslip, PayrollBatchRun $run, callable $cents): array
    {
        $payslipService = app(PayslipService::class);
        $snapshot = $this->snapshotArray($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $lines = array_merge(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [],
        );

        $supplementalOffsetCents = 0;
        $adjustmentRefundCents = 0;
        foreach ($lines as $line) {
            if (! is_array($line) || ! $payslipService->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            $amountCents = $cents((float) ($line['amount'] ?? $line['resolved_amount'] ?? 0));
            if ($amountCents === 0) {
                continue;
            }
            $isBasicPayRefund = $this->isBasicPayConnectedRefundLine($payslipService, $line);
            if ($isBasicPayRefund) {
                $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));
                if (str_contains($component, 'refund_basic_pay')) {
                    $supplementalOffsetCents += $amountCents;
                }

                continue;
            }
            $supplementalOffsetCents += $amountCents;
            if ($this->refundLineMatchesPayrollRun($line, $run)) {
                $adjustmentRefundCents += $amountCents;
            }
        }

        return [$supplementalOffsetCents, $adjustmentRefundCents];
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function refundLineMatchesPayrollRun(array $line, PayrollBatchRun $run): bool
    {
        $runStart = $run->pay_period_start?->toDateString();
        $runEnd = $run->pay_period_end?->toDateString();
        if ($runStart === null || $runEnd === null) {
            return false;
        }

        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $refundId = (int) ($metadata['refund_request_id'] ?? 0);
        if ($refundId <= 0) {
            return false;
        }

        $refund = RefundRequest::query()->find($refundId);
        if (! $refund instanceof RefundRequest) {
            return false;
        }

        // Selected payroll cycle on the refund request, not the batch that finally settled it.
        return $refund->cutoff_start_date?->toDateString() === $runStart
            && $refund->cutoff_end_date?->toDateString() === $runEnd;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isBasicPayConnectedRefundLine(PayslipService $payslipService, array $line): bool
    {
        $reason = $payslipService->refundReasonFromLine($line);
        if (RefundRequest::isBasicPayConnectedRefundReason($reason)) {
            return true;
        }

        $source = strtolower(trim((string) ($line['source'] ?? $line['category'] ?? '')));
        $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));

        return in_array($source, ['basic_pay', 'paid_leave'], true)
            || str_contains($component, 'refund_basic_pay')
            || str_contains($component, 'refund_leave');
    }

    private function allowanceSplitCents(Payslip $payslip, callable $cents): array
    {
        $snapshot = $this->snapshotArray($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $lines = array_merge(
            is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [],
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
        );
        $deMinimis = 0;
        $taxable = 0;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $text = PayslipGovernmentDeductionBuckets::lineSearchText($line);
            if (! str_contains($text, 'allowance')) {
                continue;
            }
            $amount = (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            if (str_contains($text, 'de minimis') || str_contains($text, 'deminimis')) {
                $deMinimis += $cents($amount);
            } else {
                $taxable += $cents($amount);
            }
        }

        return [$deMinimis, $taxable];
    }

    private function thirteenthMonthPayAmount(Payslip $payslip): float
    {
        $snapshot = $this->snapshotArray($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $fromSummary = (float) ($summary['thirteenth_month_pay_this_period'] ?? 0);
        if ($fromSummary > 0.0001) {
            return round($fromSummary, 2);
        }
        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (strtoupper((string) ($line['component_code'] ?? '')) !== '13TH_MONTH_PAY') {
                continue;
            }

            return round((float) ($line['amount'] ?? $line['resolved_amount'] ?? 0), 2);
        }

        return 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    private function thirteenthMonthMetadata(Payslip $payslip): array
    {
        $snapshot = $this->snapshotArray($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        if (is_array($summary['thirteenth_month_metadata'] ?? null)) {
            return $summary['thirteenth_month_metadata'];
        }
        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (strtoupper((string) ($line['component_code'] ?? '')) !== '13TH_MONTH_PAY') {
                continue;
            }
            $meta = $line['metadata'] ?? [];
            return is_array($meta) ? $meta : [];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotArray(Payslip $payslip): array
    {
        $snapshot = $payslip->snapshot;

        return is_array($snapshot)
            ? $snapshot
            : (is_string($snapshot) ? json_decode($snapshot, true) : []);
    }

    /**
     * @param  callable(array<string, array{amount:int,remarks?:array<string,bool>}>, string, int, string): void  $add
     * @param  Collection<int, Company>  $companyById
     */
    private function applyIntercompanySettlementCredits(
        array &$credits,
        callable $add,
        Collection $payslips,
        Collection $rowsByEmployeeCode,
        Company $payingCompany,
        Collection $companyById,
        callable $cents,
    ): void {
        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            if (! $employee instanceof User) {
                continue;
            }
            $homeCompanyId = (int) ($employee->company_id ?? 0);
            if ($homeCompanyId <= 0 || $homeCompanyId === (int) $payingCompany->id) {
                continue;
            }
            $home = $companyById->get($homeCompanyId);
            if (! $home instanceof Company) {
                continue;
            }
            $code = trim((string) ($employee->employee_code ?? ''));
            $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
            $net = is_array($row) ? (float) ($row['net_pay'] ?? 0) : (float) ($payslip->net_pay ?? 0);
            if ($net <= 0.0001) {
                continue;
            }
            $label = $this->dueToFromLabel($home);
            $add($credits, $label, $cents($net), 'Employee payable to '.$this->companyAccountingShortName($home));
        }
    }

    /**
     * @param  callable(array<string, array{amount:int,remarks?:array<string,bool>}>, string, int, string): void  $add
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, Company>  $companyById
     */
    private function applyBankSettlementCredits(
        array &$credits,
        callable $add,
        Collection $payslips,
        array $rows,
        Company $payingCompany,
        Collection $companyById,
        callable $cents,
        int $netPayCents,
    ): void {
        $bankByUser = EmployeeBankAccount::query()
            ->whereIn('user_id', $payslips->pluck('user_id')->filter()->unique()->values())
            ->get(['user_id', 'bank_code'])
            ->keyBy('user_id');

        $netCentsByBank = [];
        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            $homeCompanyId = (int) ($employee?->company_id ?? 0);
            if ($homeCompanyId > 0 && $homeCompanyId !== (int) $payingCompany->id) {
                continue;
            }
            $code = trim((string) ($employee?->employee_code ?? ''));
            $row = collect($rows)->first(fn (array $candidate): bool => trim((string) ($candidate['employee_id'] ?? '')) === $code);
            $net = is_array($row) ? (float) ($row['net_pay'] ?? 0) : (float) ($payslip->net_pay ?? 0);
            $bankCode = strtoupper(trim((string) ($bankByUser->get((int) $payslip->user_id)->bank_code ?? '')));
            $netCentsByBank[$bankCode] = ($netCentsByBank[$bankCode] ?? 0) + $cents($net);
        }

        foreach ($netCentsByBank as $bankCode => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $bankName = $bankCode !== '' ? $bankCode : 'Hold';
            $add($credits, 'SALARIES & WAGES PAYABLE', $amount, 'Net Salaries and Wages ('.$bankName.')');
        }

        $allocated = array_sum($netCentsByBank);
        $residual = $netPayCents - $allocated;
        if ($residual !== 0 && $netCentsByBank !== []) {
            $add($credits, 'SALARIES & WAGES PAYABLE', $residual, 'Net Salaries and Wages (rounding)');
        }
    }

    /**
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $debits
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $credits
     */
    private function reconcileDifference(array &$debits, array &$credits, int $netPayCents, int $grossCents, bool $sbuOperating = false): void
    {
        $debitTotal = array_sum(array_column($debits, 'amount'));
        $creditTotal = array_sum(array_column($credits, 'amount'));
        $diff = $debitTotal - $creditTotal;
        if ($diff === 0) {
            return;
        }
        if ($diff > 0) {
            $plugCredit = $sbuOperating ? 'Payroll net pay payable' : 'SALARIES & WAGES PAYABLE';
            $credits[$plugCredit]['amount'] = ($credits[$plugCredit]['amount'] ?? 0) + $diff;
            $credits[$plugCredit]['remarks']['Balance plug'] = true;
        } else {
            $plugDebit = $sbuOperating ? 'EMPLOYEE Salaries and wages (NET PAY)' : 'SALARIES AND WAGES';
            $debits[$plugDebit]['amount'] = ($debits[$plugDebit]['amount'] ?? 0) + abs($diff);
            $debits[$plugDebit]['remarks']['Balance plug'] = true;
        }
        unset($grossCents, $netPayCents);
    }

    /**
     * @param  list<Company>  $companies
     * @return array{0:string,1:string}
     */
    private function classifyOtherDeduction(string $sourceLabel, Company $payingCompany, array $companies, bool $sbuOperating = false): array
    {
        $text = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', ' ', $sourceLabel));

        if (preg_match('/EYE\s*GLASS|IDEAL\s*VISION|OPTICAL/', $text) || (str_contains($text, 'IDEAL') && str_contains($text, 'VISION'))) {
            return ['EYEGLASS DEDUCTIONS', ''];
        }
        $sbuReceivableCredit = $sbuOperating
            ? $this->sbuAccountsReceivablesCreditLabel($payingCompany)
            : 'ACCOUNTS RECEIVABLE';
        if (preg_match('/\bSSS\b.*\bCALAMITY\b|\bCALAMITY\b.*\bSSS\b/', $text)) {
            return $sbuOperating ? [$sbuReceivableCredit, ''] : ['SSS LOAN PAYABLE', 'Employee SSS Loan'];
        }
        if (preg_match('/\bSSS\b.*\bLOAN\b|\bLOAN\b.*\bSSS\b/', $text)) {
            return $sbuOperating ? [$sbuReceivableCredit, ''] : ['SSS LOAN PAYABLE', 'Employee SSS Loan'];
        }
        if (preg_match('/\b(HDMF|PAG[\s-]?IBIG|HDMF)\b.*\bLOAN\b|\bLOAN\b.*\b(HDMF|PAG[\s-]?IBIG)\b/', $text)) {
            return $sbuOperating ? [$sbuReceivableCredit, ''] : ['HDMF LOAN PAYABLE', 'Employee Pag-ibig/HDMF Loan'];
        }
        if (str_contains($text, 'CASH BOND')) {
            return ['CASH BOND', ''];
        }
        if (str_contains($text, 'ADVANCE')) {
            return ['ADVANCES TO EMPLOYEES', ''];
        }
        if (str_contains($text, 'RECEIVABLE')) {
            return [$sbuOperating ? $sbuReceivableCredit : 'ACCOUNTS RECEIVABLE', ''];
        }

        if ($sbuOperating) {
            if ($this->isSbuInternalReceivableDeduction($payingCompany, $text)) {
                return [$sbuReceivableCredit, ''];
            }
            $ownSbuToken = $this->sbuOperatingDueToToken($payingCompany);
            if ($ownSbuToken !== '' && str_contains($text, $ownSbuToken)) {
                return [$sbuReceivableCredit, ''];
            }
            if (preg_match('/\bLENDING\b|AMALGAMATED LENDING/', $text)) {
                if ($this->companyAccountingShortName($payingCompany) === 'ALI') {
                    return [$sbuReceivableCredit, ''];
                }

                return ['DUE TO ALI', ''];
            }
            if (preg_match('/\bFAMES\b/', $text)) {
                return ['DUE TO FAMES', ''];
            }
            if (preg_match('/\bINDUSTRIES\b/', $text)) {
                return ['DUE TO INDUSTRIES', ''];
            }
            if (preg_match('/\bAWIC\b/', $text)) {
                return ['DUE TO AWIC', ''];
            }
            if (preg_match('/\bAPMC\b/', $text)) {
                return ['DUE TO APMC', ''];
            }
            if (preg_match('/\bACI\b/', $text) && ! preg_match('/\bAWIC\b/', $text)) {
                return ['DUE TO ACI', ''];
            }
        }

        foreach ($companies as $candidate) {
            if ((int) $candidate->id === (int) $payingCompany->id) {
                continue;
            }
            $token = strtoupper($this->companyAccountingShortName($candidate));
            $tokenFlat = str_replace([' - ', '-'], ' ', $token);
            $sbuDue = $sbuOperating ? strtoupper($this->dueToSbuCreditLabel($candidate)) : '';
            if ($sbuDue !== '' && str_contains($text, str_replace('DUE TO ', '', $sbuDue))) {
                return [$this->dueToSbuCreditLabel($candidate), ''];
            }
            if ($token !== '' && (str_contains($text, $tokenFlat) || str_contains($text, str_replace('MCHISI ', '', $tokenFlat)))) {
                $label = $sbuOperating
                    ? $this->dueToSbuCreditLabel($candidate)
                    : $this->dueToFromLabel($candidate);
                $remark = $sbuOperating ? '' : 'Company Receivable from '.$this->companyAccountingShortName($candidate);

                return [$label, $remark];
            }
        }

        if ($sbuOperating
            && preg_match('/\bLOAN\b/', $text)
            && ! preg_match('/\bLENDING\b/', $text)) {
            return [$sbuReceivableCredit, ''];
        }

        return $sbuOperating
            ? ['ADJUSTMENT (DEDUCTION)', '']
            : ['SALARY DEDUCTION', 'Employee SD within assigned company'];
    }

    public function dueToSbuCreditLabel(Company $company): string
    {
        $short = $this->companyAccountingShortName($company);
        if ($short === 'INDUSTRIES') {
            return 'DUE TO INDUSTRIES';
        }
        if (str_starts_with($short, 'MCHISI - ')) {
            return 'DUE TO '.substr($short, 9);
        }

        return 'DUE TO '.$short;
    }

    /** SBU operating chart: receivables from employees/consultants on this company's own loans/charges. */
    public function sbuAccountsReceivablesCreditLabel(Company $company): string
    {
        $suffix = $this->sbuOperatingDueToToken($company);

        return 'ACCOUNTS RECEIVABLES ('.$suffix.')';
    }

    public function sbuOperatingDueToToken(Company $company): string
    {
        $short = strtoupper($this->companyAccountingShortName($company));

        return str_starts_with($short, 'MCHISI - ') ? trim(substr($short, 9)) : $short;
    }

    public function ownDueToComponentSlug(Company $company): string
    {
        return 'due_to_'.strtolower(str_replace('MCHISI - ', '', $this->companyAccountingShortName($company)));
    }

    /**
     * @param  callable(array<string, array{amount:int,remarks?:array<string,bool>}>, string, int, string): void  $add
     * @param  Collection<int, Payslip>  $payslips
     * @param  Collection<int, Company>  $companyById
     */
    private function applySbuIntercompanySettlementCredits(
        array &$credits,
        callable $add,
        Collection $payslips,
        Collection $rowsByEmployeeCode,
        Company $payingCompany,
        Collection $companyById,
        callable $cents,
    ): void {
        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            if (! $employee instanceof User) {
                continue;
            }
            $homeCompanyId = (int) ($employee->company_id ?? 0);
            if ($homeCompanyId <= 0 || $homeCompanyId === (int) $payingCompany->id) {
                continue;
            }
            $home = $companyById->get($homeCompanyId);
            if (! $home instanceof Company) {
                continue;
            }
            $code = trim((string) ($employee->employee_code ?? ''));
            $row = $code !== '' ? $rowsByEmployeeCode->get($code) : null;
            $net = is_array($row) ? (float) ($row['net_pay'] ?? 0) : (float) ($payslip->net_pay ?? 0);
            if ($net <= 0.0001) {
                continue;
            }
            $add($credits, $this->dueToSbuCreditLabel($home), $cents($net), '');
        }
    }

    /**
     * @param  callable(array<string, array{amount:int,remarks?:array<string,bool>}>, string, int, string): void  $add
     * @param  Collection<int, Payslip>  $payslips
     * @param  list<array<string, mixed>>  $rows
     */
    private function applySbuBankSettlementCredits(
        array &$credits,
        callable $add,
        Collection $payslips,
        array $rows,
        Company $payingCompany,
        callable $cents,
    ): void {
        $homeNetPayCents = 0;
        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            $homeCompanyId = (int) ($employee?->company_id ?? 0);
            if ($homeCompanyId > 0 && $homeCompanyId !== (int) $payingCompany->id) {
                continue;
            }
            $code = trim((string) ($employee?->employee_code ?? ''));
            $row = collect($rows)->first(fn (array $candidate): bool => trim((string) ($candidate['employee_id'] ?? '')) === $code);
            $rowArray = is_array($row) ? $row : null;
            $homeNetPayCents += $this->takeHomeNetPayCents($payslip, $rowArray, $cents);
        }

        if ($homeNetPayCents > 0) {
            $add($credits, 'Payroll net pay payable', $homeNetPayCents, '');
        }
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function takeHomeNetPayCents(Payslip $payslip, ?array $row, callable $cents): int
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $cents($payslip->net_pay ?? 0);
        }

        if ($row !== null && array_key_exists('net_pay', $row)) {
            return $cents($row['net_pay']);
        }

        return $cents($payslip->net_pay ?? 0);
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function reportGrossPayCents(Payslip $payslip, ?array $row, callable $cents): int
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $cents($payslip->gross_pay ?? 0);
        }

        if ($row !== null && array_key_exists('gross_earnings', $row)) {
            return $cents($row['gross_earnings']);
        }

        return $cents($payslip->gross_pay ?? 0);
    }

    private function consultantUsesAttendanceDrivenNetSplit(Payslip $payslip): bool
    {
        if (! $this->payslipIsConsultantPayroll($payslip)) {
            return false;
        }

        $snapshot = $this->snapshotArray($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];

        if (! empty($summary['consultant_no_work_no_pay'])) {
            return true;
        }

        if (! empty($summary['consultant_fixed_payroll'])) {
            return false;
        }

        return false;
    }

    private function isSbuInternalReceivableDeduction(Company $payingCompany, string $text): bool
    {
        if (! preg_match('/\b(CHARGE|CHARGES|SALARY\s+LOAN|RECEIVABLE)\b|LPG\s+CHARGE/', $text)) {
            return false;
        }

        // ponytail: legacy SBU export posts unlabeled salary-loan payroll deductions to AR (e.g. LPG EMP-1695).
        if (preg_match('/\bSALARY\s+LOAN\b/', $text)) {
            return true;
        }

        foreach ($this->sbuInternalReceivableMatchTokens($payingCompany) as $token) {
            if (str_contains($text, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function sbuInternalReceivableMatchTokens(Company $company): array
    {
        $short = strtoupper($this->companyAccountingShortName($company));
        $tokens = [];
        if (str_starts_with($short, 'MCHISI - ')) {
            $tokens[] = strtoupper(trim(substr($short, 9)));
        }
        foreach (preg_split('/\s+/', str_replace([' - ', '-'], ' ', $short)) ?: [] as $part) {
            $part = trim($part);
            if (strlen($part) >= 3) {
                $tokens[] = $part;
            }
        }
        if (str_contains($short, 'EAZZY')) {
            $tokens[] = 'EAZZY';
        }

        return array_values(array_unique(array_filter($tokens)));
    }

    public function companyAccountingShortName(Company $company): string
    {
        if ($this->isAciParentCompany($company)) {
            return 'ACI';
        }

        $normalized = trim(strtoupper((string) preg_replace('/[^A-Z0-9]+/i', ' ', (string) $company->name)));
        return match (true) {
            str_contains($normalized, 'AWIC') => 'AWIC',
            str_contains($normalized, 'EAZZY') => 'EAZZYGAS',
            str_contains($normalized, 'FAMES') => 'MCHISI - FAMES',
            str_contains($normalized, 'CYCLE') => 'MCHISI - CYCLEHOUSE',
            str_contains($normalized, 'LPG') => 'MCHISI - LPG',
            str_contains($normalized, 'APMC') => 'APMC',
            str_contains($normalized, 'LENDING') || $normalized === 'ALI' || str_contains($normalized, 'AMALGAMATED LENDING') => 'ALI',
            str_contains($normalized, 'INDUSTRI') => 'INDUSTRIES',
            str_contains($normalized, 'ACI') && ! str_contains($normalized, 'AWIC') => 'ACI',
            str_contains($normalized, 'AGC') && ! str_contains($normalized, 'AMALGATED') && ! str_contains($normalized, 'AGCTEK') => 'AGC',
            default => strtoupper(trim((string) $company->name)),
        };
    }

    private function isAciParentCompany(Company $company): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $company->name));

        return in_array($normalized, ['aci', 'amalgatedcapitalinc', 'amalgamatedcapitalinc'], true);
    }

    /**
     * @return Collection<int, Payslip>
     */
    private function isConsultantPayrollRun(PayrollBatchRun $run): bool
    {
        return strtolower(trim((string) ($run->payroll_module ?? ''))) === PayrollBatchRun::MODULE_CONSULTANT;
    }

    private function payslipIsConsultantPayroll(Payslip $payslip): bool
    {
        return strtolower(trim((string) ($payslip->payroll_module ?? ''))) === Payslip::MODULE_CONSULTANT;
    }

    /**
     * Finalized consultant payroll for the same cutoff, allocated by employee home company (SBU or ACI).
     *
     * @return array{payslips:Collection<int, Payslip>, payload:array<string, mixed>}|null
     */
    private function finalizedConsultantOverlayForCompany(PayrollBatchRun $run, Company $company, User $actor): ?array
    {
        if ($this->isConsultantPayrollRun($run)) {
            return null;
        }

        $consultantRun = $this->matchingFinalizedConsultantRun($run);
        if (! $consultantRun instanceof PayrollBatchRun) {
            return null;
        }

        $consultantPayslips = $this->finalizedPayslipsForRun($consultantRun)
            ->filter(fn (Payslip $payslip): bool => (int) ($payslip->employee?->company_id ?? 0) === (int) $company->id)
            ->values();
        if ($consultantPayslips->isEmpty()) {
            return null;
        }

        $consultantPayslips->load(['employee.company:id,name']);

        return [
            'payslips' => $consultantPayslips,
            'payload' => $this->payrollReportService->buildReportPayloadForPayslips(
                $consultantRun,
                $company,
                $actor,
                $consultantPayslips,
            ),
        ];
    }

    private function matchingFinalizedConsultantRun(PayrollBatchRun $run): ?PayrollBatchRun
    {
        $start = $run->pay_period_start?->toDateString();
        $end = $run->pay_period_end?->toDateString();
        if ($start === null || $end === null) {
            return null;
        }

        return PayrollBatchRun::query()
            ->where('payroll_module', PayrollBatchRun::MODULE_CONSULTANT)
            ->where('status', PayrollBatchRun::STATUS_FINALIZED)
            ->whereDate('pay_period_start', $start)
            ->whereDate('pay_period_end', $end)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    private function mergeReportPayloads(array $base, array $overlay): array
    {
        $merged = $base;
        $mergedRows = array_merge($base['rows'] ?? [], $overlay['rows'] ?? []);
        usort($mergedRows, fn (array $a, array $b): int => strcmp((string) ($a['employee_sort_key'] ?? ''), (string) ($b['employee_sort_key'] ?? '')));
        $merged['rows'] = array_values(array_map(function (array $row, int $index): array {
            $row['row_number'] = $index + 1;

            return $row;
        }, $mergedRows, array_keys($mergedRows)));

        $numericKeys = array_unique(array_merge(
            array_keys($base['totals'] ?? []),
            array_keys($overlay['totals'] ?? []),
        ));
        foreach ($numericKeys as $key) {
            if (! is_string($key)) {
                continue;
            }
            $merged['totals'][$key] = round((float) ($base['totals'][$key] ?? 0) + (float) ($overlay['totals'][$key] ?? 0), 2);
        }

        return $merged;
    }

    private function aciParentCompany(): Company
    {
        $candidate = Company::query()
            ->orderBy('id')
            ->get(['id', 'name'])
            ->first(fn (Company $company): bool => $this->isAciParentCompany($company));

        if (! $candidate instanceof Company) {
            throw new \RuntimeException('ACI parent company is not configured for consultant payroll accounting.');
        }

        return $candidate;
    }

    /**
     * @return Collection<int, Payslip>
     */
    private function finalizedPayslipsForRun(PayrollBatchRun $run): Collection
    {
        $query = Payslip::query()
            ->with([
                'employee:id,name,first_name,middle_name,last_name,suffix,employee_code,company_id,employment_status',
                'employee.company:id,name',
                'company:id,name',
            ])
            ->where('payroll_batch_run_id', (int) $run->id)
            ->whereNull('voided_at')
            ->where('period_slot', 0)
            ->whereIn('status', Payslip::lockingStatuses())
            ->whereNotNull('snapshot')
            ->orderBy('user_id')
            ->orderByDesc('id');

        $module = trim((string) ($run->payroll_module ?? ''));
        if ($module !== '') {
            $query->where('payroll_module', $module);
        }

        return $query->get()->unique('user_id')->values();
    }

    /**
     * @return Collection<int, Payslip>
     */
    private function finalizedPayslipsForRunCompany(PayrollBatchRun $run, Company $company): Collection
    {
        $query = Payslip::query()
            ->with([
                'employee:id,name,first_name,middle_name,last_name,suffix,employee_code,company_id,employment_status',
                'employee.company:id,name',
                'company:id,name',
            ])
            ->where('payroll_batch_run_id', (int) $run->id)
            ->whereNull('voided_at')
            ->where('period_slot', 0)
            ->whereIn('status', Payslip::lockingStatuses())
            ->whereNotNull('snapshot')
            ->where('company_id', (int) $company->id)
            ->orderBy('user_id')
            ->orderByDesc('id');

        $module = trim((string) ($run->payroll_module ?? ''));
        if ($module !== '') {
            $query->where('payroll_module', $module);
        }

        return $query->get()->unique('user_id')->values();
    }
}