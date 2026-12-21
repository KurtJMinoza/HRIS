<?php

namespace App\Services;

use App\Models\Company;
use App\Models\EmployeeBankAccount;
use App\Models\PayrollBatchRun;
use App\Models\Payslip;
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

        $payslips = $this->finalizedPayslipsForRunCompany($run, $company);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }

        $payslips->load(['employee.company:id,name']);
        $payload = $this->payrollReportService->buildReportPayload($run, $company, $actor);
        $slug = Str::slug($company->name, '_') ?: 'company';

        return $this->buildAccountingEntryExcel(
            $run,
            $company,
            $payslips,
            $payload,
            (string) $company->name,
            'PAYROLL_ACCOUNTING_ENTRY_'.$slug.'_%s_%s.xlsx',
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

        $add($debits, 'SALARIES AND WAGES', $basicCents, 'Basic Salary (Semi Monthly)');
        $add($debits, 'SUPPLEMENTAL INCOME', $supplementalCents, 'Overtime, Night Differential, Rest Day OT, Spl/Hol Pay');
        $add($debits, 'ALLOWANCES/DE MENIMES', $allowanceCents + $deMinimisCents, 'De Minimis');
        $includeThirteenthRun = (bool) $run->include_13th_month_pay || (bool) $run->include_thirteenth_month;
        $thirteenthMonthPayDebitCents = $includeThirteenthRun ? $thirteenthPaidCents : $accrued13thCents;
        $add($debits, '13TH MONTH PAY', $thirteenthMonthPayDebitCents, 'This cutoff payout');
        $add($debits, 'Adjustment (refund)', $nonBasicRefundCents, 'Non-basic pay refund grossed into earnings');
        $add($debits, 'SALARIES & WAGES SHARED EXPENSE', $employerStatutoryCents, 'Employer SSS, PHIC, HDMF');

        if ($includeThirteenthRun) {
            $add($credits, 'ACCRUED 13TH MONTH PAY', $thirteenthPaidCents, 'Clear accrual on 13th month payout');
        }
        $add($debits, 'ACCRUED 13TH MONTH PAY', 0, 'Amt base on total 13th mo pay');

        $totals = $payload['totals'];
        $employeeSssCents = $cents($totals['sss'] ?? 0);
        $employeePhilhealthCents = $cents($totals['philhealth'] ?? 0);
        $employeePagibigCents = $cents($totals['pagibig'] ?? 0);
        $withholdingCents = $cents($totals['withholding_tax'] ?? 0);

        $add($credits, 'SSS CONTRI PAYABLE', $employeeSssCents + $this->employerShareCents($payslips, 'sss', $cents), 'Employee/Employer Share');
        $add($credits, 'PHIC CONTRI PAYABLE', $employeePhilhealthCents + $this->employerShareCents($payslips, 'philhealth', $cents), 'Employee/Employer Share');
        $add($credits, 'HDMF CONTRI PAYABLE', $employeePagibigCents + $this->employerShareCents($payslips, 'pagibig', $cents), 'Employee/Employer Share');
        $add($credits, 'WITHHOLDING TAX PAYABLE', $withholdingCents, '');

        $otherDeductionCredits = [];
        foreach ($rows as $row) {
            foreach ($row['other_deduction_details'] ?? [] as $key => $amount) {
                $sourceLabel = trim((string) ($row['other_deduction_detail_labels'][$key] ?? '')) ?: 'Other deductions';
                [$accountLabel, $remark] = $this->classifyOtherDeduction($sourceLabel, $company, $companies->all());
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
            $add($credits, 'SALARY DEDUCTION', $expectedOtherCents - $detailedOtherCents, 'Employee SD within assigned company');
        }

        $isConsultantRun = $this->isConsultantPayrollRun($run);
        if (! $isConsultantRun) {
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

        $this->reconcileDifference($debits, $credits, $netPayCents, $cents($totals['gross_earnings'] ?? 0));

        $this->seedChartAccountSlots($debits, $credits);
        $accountRows = $this->buildAccountRowsFromChart($debits, $credits);

        $start = $run->pay_period_start?->toDateString() ?? 'unknown';
        $end = $run->pay_period_end?->toDateString() ?? 'unknown';

        $filename = sprintf($filenamePattern, $start, $end);
        $rawPayDate = $payload['reportPayDate'] ?? $run->reference_date;
        $payDate = $rawPayDate ? \Illuminate\Support\Carbon::parse($rawPayDate)->format('F j, Y') : '';

        $write = static function () use ($accountRows, $entryTitle, $start, $end, $payDate): void {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getProperties()
                ->setCreator('AGCTEK HRIS')
                ->setTitle('Payroll Accounting Entry - '.$entryTitle)
                ->setSubject('Finalized payroll accounting entry');

            $entrySheet = $spreadsheet->getActiveSheet();
            $entrySheet->setTitle('Accounting Entry');
            self::writeAccountingEntrySheet($entrySheet, $accountRows, $entryTitle, $start, $end, $payDate);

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
    private function payrollEntryAccountChart(): array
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
            ['label' => 'IDEAL VISION PAYABLE', 'side' => 'credit', 'remark' => 'Employee Payable to Ideal Vision'],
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
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $debits
     * @param  array<string, array{amount:int,remarks?:array<string,bool>}>  $credits
     */
    private function seedChartAccountSlots(array &$debits, array &$credits): void
    {
        foreach ($this->payrollEntryAccountChart() as $entry) {
            if ($this->isDueToFromChartLabel($entry['label'])) {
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
     * @return list<array{0:string,1:?float,2:?float,3:string}>
     */
    private function buildAccountRowsFromChart(array $debits, array $credits): array
    {
        $rows = [];
        $seenDueToFrom = [];
        foreach ($this->payrollEntryAccountChart() as $entry) {
            $label = $entry['label'];
            $meta = $entry['side'] === 'debit' ? ($debits[$label] ?? ['amount' => 0, 'remarks' => []]) : ($credits[$label] ?? ['amount' => 0, 'remarks' => []]);
            $amountCents = (int) ($meta['amount'] ?? 0);
            if ($this->isDueToFromChartLabel($label)) {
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
            if (! $this->isDueToFromChartLabel((string) $label) || isset($seenDueToFrom[$label])) {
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
    ): void {
        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', 'PAYROLL ENTRY');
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

        $detail = [];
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
            $detail[] = [
                $row['employee_id'] ?? '—',
                $row['employee_name'] ?? 'Employee',
                $start,
                $end,
                $figures['basis'],
                $figures['accrued'],
                $figures['paid'],
                $figures['basis_type_label'] !== '' ? $figures['basis_type_label'] : $basisTypeLabel,
            ];
        }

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
                : $this->cutoffBasisFromReportRow($row, $setting);
            if ($basis <= 0.0001 && $paid > 0.0001) {
                $basis = $this->cutoffBasisFromReportRow($row, $setting);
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

        $basis = $this->cutoffBasisFromReportRow($row, $setting);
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
    private function cutoffBasisFromReportRow(array $row, ?ThirteenthMonthSetting $setting): float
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
    private function reconcileDifference(array &$debits, array &$credits, int $netPayCents, int $grossCents): void
    {
        $debitTotal = array_sum(array_column($debits, 'amount'));
        $creditTotal = array_sum(array_column($credits, 'amount'));
        $diff = $debitTotal - $creditTotal;
        if ($diff === 0) {
            return;
        }
        if ($diff > 0) {
            $credits['SALARIES & WAGES PAYABLE']['amount'] = ($credits['SALARIES & WAGES PAYABLE']['amount'] ?? 0) + $diff;
            $credits['SALARIES & WAGES PAYABLE']['remarks']['Balance plug'] = true;
        } else {
            $debits['SALARIES AND WAGES']['amount'] = ($debits['SALARIES AND WAGES']['amount'] ?? 0) + abs($diff);
            $debits['SALARIES AND WAGES']['remarks']['Balance plug'] = true;
        }
        unset($grossCents, $netPayCents);
    }

    /**
     * @param  list<Company>  $companies
     * @return array{0:string,1:string}
     */
    private function classifyOtherDeduction(string $sourceLabel, Company $payingCompany, array $companies): array
    {
        $text = strtoupper((string) preg_replace('/[^A-Z0-9]+/i', ' ', $sourceLabel));

        if (preg_match('/\bSSS\b.*\bLOAN\b|\bLOAN\b.*\bSSS\b/', $text)) {
            return ['SSS LOAN PAYABLE', 'Employee SSS Loan'];
        }
        if (preg_match('/\b(HDMF|PAG[\s-]?IBIG|HDMF)\b.*\bLOAN\b|\bLOAN\b.*\b(HDMF|PAG[\s-]?IBIG)\b/', $text)) {
            return ['HDMF LOAN PAYABLE', 'Employee Pag-ibig/HDMF Loan'];
        }
        if (str_contains($text, 'IDEAL') && str_contains($text, 'VISION')) {
            return ['IDEAL VISION PAYABLE', 'Employee Payable to Ideal Vision'];
        }
        if (str_contains($text, 'CASH BOND')) {
            return ['CASH BOND', ''];
        }
        if (str_contains($text, 'ADVANCE')) {
            return ['ADVANCES TO EMPLOYEES', ''];
        }
        if (str_contains($text, 'RECEIVABLE')) {
            return ['ACCOUNTS RECEIVABLE', ''];
        }

        foreach ($companies as $candidate) {
            if ((int) $candidate->id === (int) $payingCompany->id) {
                continue;
            }
            $token = strtoupper($this->companyAccountingShortName($candidate));
            if ($token !== '' && str_contains($text, str_replace(' - ', ' ', $token))) {
                return [$this->dueToFromLabel($candidate), 'Company Receivable from '.$this->companyAccountingShortName($candidate)];
            }
        }

        return ['SALARY DEDUCTION', 'Employee SD within assigned company'];
    }

    public function companyAccountingShortName(Company $company): string
    {
        if ($this->isAciParentCompany($company)) {
            return 'ACI';
        }

        $normalized = strtoupper((string) preg_replace('/[^A-Z0-9]+/', ' ', (string) $company->name));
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
                'employee:id,name,first_name,middle_name,last_name,suffix,employee_code,company_id',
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
                'employee:id,name,first_name,middle_name,last_name,suffix,employee_code,company_id',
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