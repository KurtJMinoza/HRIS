<?php

namespace App\Services;

use App\Models\Company;
use App\Models\EmployeeBankAccount;
use App\Support\PayslipGovernmentDeductionBuckets;
use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\RefundRequest;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PayrollReportService
{
    public function __construct(
        private readonly PayslipService $payslipService,
    ) {}

    /**
     * Resolve which company a payroll report belongs to when the batch run has no company_id
     * (e.g. EXECOM generated for all companies).
     */
    public function resolveReportCompany(PayrollBatchRun $run, ?int $requestedCompanyId = null): Company
    {
        if ($requestedCompanyId !== null) {
            $company = Company::query()->find($requestedCompanyId);
            if (! $company) {
                throw new \RuntimeException('Company not found.');
            }
            if ($run->company_id !== null && (int) $run->company_id !== (int) $company->id) {
                throw new \RuntimeException('Company does not match this payroll batch.');
            }

            return $company;
        }

        if ($run->company_id !== null) {
            return Company::query()->findOrFail((int) $run->company_id);
        }

        $companyIds = $this->distinctPayslipCompanyIdsForRun($run);
        if ($companyIds->count() === 1) {
            $companyId = (int) $companyIds->first();
            PayrollBatchRun::query()
                ->whereKey($run->id)
                ->whereNull('company_id')
                ->update(['company_id' => $companyId]);

            return Company::query()->findOrFail($companyId);
        }

        if ($companyIds->count() > 1) {
            throw new \RuntimeException(
                'This EXECOM batch spans multiple companies. Pass company_id when downloading the report, or regenerate the batch with a company filter.'
            );
        }

        throw new \RuntimeException('Company not found for this EXECOM batch.');
    }

    /**
     * @return Collection<int, int>
     */
    private function distinctPayslipCompanyIdsForRun(PayrollBatchRun $run): Collection
    {
        $query = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->whereNull('voided_at')
            ->whereNotNull('company_id')
            ->whereIn('status', Payslip::lockingStatuses());

        $module = trim((string) ($run->payroll_module ?? ''));
        if ($module !== '') {
            $query->where('payroll_module', $module);
        }

        return $query->distinct()->pluck('company_id')->map(fn ($id): int => (int) $id)->values();
    }

    /**
     * @return array{filename:string, employee_count:int, write:callable(): void}
     */
    public function excelForRunCompany(PayrollBatchRun $run, Company $company, User $actor, bool $deductionOnly = false): array
    {
        $payload = $this->buildReportPayload($run, $company, $actor, $deductionOnly);
        if (! $deductionOnly) {
            $payload = $this->expandOtherExcelColumns($payload);
            $payload = $this->removeDeductionColumnsFromPayrollExcel($payload);
            $payload = $this->appendIncorrectLeavePayRefundColumn($payload);
            $payload = $this->appendBasicPayAttendanceRefundColumns($payload);
            $payload = $this->appendRefundTotalColumns($payload);
        }
        $columns = $payload['columns'];
        $rows = $payload['rows'];
        $totals = $payload['totals'];

        $write = $this->excelWriteClosure($columns, $rows, $totals, $deductionOnly);

        return [
            'filename' => $this->excelFilename($company, $run, $deductionOnly),
            'employee_count' => count($rows),
            'write' => $write,
        ];
    }

    /**
     * Build an accounting entry workbook for exactly one finalized company payroll run.
     * Account labels follow the supplied accounting-entry example; all amounts are read from
     * frozen finalized payslip data so this export does not alter payroll computation.
     *
     * @return array{filename:string,employee_count:int,write:callable():void}
     */
    public function accountingEntryExcelForRunCompany(PayrollBatchRun $run, Company $company, User $actor): array
    {
        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Accounting entries are only available for finalized payroll runs.');
        }

        $payslips = $this->finalizedPayslipsForRunCompany($run, $company);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }

        $payload = $this->buildReportPayloadFromPayslips($run, $company, $actor, $payslips);
        $rows = $payload['rows'];
        $companyCounterparties = Company::query()->orderBy('id')->get(['id', 'name'])->all();
        $debits = [];
        $credits = [];
        $otherDeductionCredits = [];
        $otherDeductionRemarks = [];
        $add = static function (array &$target, string $label, int $cents): void {
            if ($cents <= 0) {
                return;
            }
            $target[$label] = ($target[$label] ?? 0) + $cents;
        };
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);

        $grossPayCents = 0;
        $allowancesCents = 0;
        $nonBasicRefundCents = 0;
        $employerSssCents = 0;
        $employerPagibigCents = 0;
        $employerPhilhealthCents = 0;
        foreach ($rows as $row) {
            $grossPayCents += $cents($row['gross_earnings'] ?? 0);
            $allowancesCents += $cents($row['allowance'] ?? 0);
            $nonBasicRefundCents += $cents($row['non_basic_pay_refund_total'] ?? 0);
            foreach ($row['other_deduction_details'] ?? [] as $key => $amount) {
                $sourceLabel = trim((string) ($row['other_deduction_detail_labels'][$key] ?? '')) ?: 'Other deductions';
                [$accountLabel, $remark] = $this->accountingDeductionAccount($company, $sourceLabel, $companyCounterparties);
                $otherDeductionCredits[$accountLabel] = ($otherDeductionCredits[$accountLabel] ?? 0) + $cents($amount);
                if ($remark !== '') {
                    $otherDeductionRemarks[$accountLabel] = $remark;
                }
            }
        }
        // Keep debit earnings tied to the same gross-pay source as the finalized payroll report.
        // Non-basic refunds are already inside that gross. Show them on their own debit
        // and take the same cents out of salaries so the refund is not posted twice.
        $earningsCents = max(0, $grossPayCents - $allowancesCents);
        $nonBasicRefundCents = min($nonBasicRefundCents, $earningsCents);
        $earningsCents -= $nonBasicRefundCents;

        foreach ($payslips as $payslip) {
            $snapshot = is_array($payslip->snapshot)
                ? $payslip->snapshot
                : (is_string($payslip->snapshot) ? json_decode($payslip->snapshot, true) : []);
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
            $employerSssCents += $cents((float) data_get($statutory, 'sss.employer_amount', 0) * $periodFactor)
                + $cents((float) data_get($statutory, 'sss.ec_amount', 0) * $periodFactor);
            $employerPagibigCents += $cents((float) data_get($statutory, 'pagibig.employer_amount', 0) * $periodFactor);
            $employerPhilhealthCents += $cents((float) data_get($statutory, 'philhealth.employer_amount', 0) * $periodFactor);
        }

        $add($debits, 'Salaries and wages', $earningsCents);
        $add($debits, 'Adjustment (refund)', $nonBasicRefundCents);
        $add($debits, 'Allowances', $allowancesCents);
        $add($debits, "SSS employer's share", $employerSssCents);
        $add($debits, 'Pag-IBIG employer share payable', $employerPagibigCents);
        $add($debits, 'PhilHealth employer share', $employerPhilhealthCents);

        $totals = $payload['totals'];
        $add($credits, 'Withholding tax compensation', $cents($totals['withholding_tax'] ?? 0));
        $add($credits, 'SSS payable employee share', $cents($totals['sss'] ?? 0));
        $add($credits, 'Pag-IBIG employee share', $cents($totals['pagibig'] ?? 0));
        $add($credits, 'PhilHealth payable employee share', $cents($totals['philhealth'] ?? 0));
        foreach ($otherDeductionCredits as $label => $amount) {
            $add($credits, $label, $amount);
        }

        // Keep the payroll report's authoritative other-deduction total even if legacy snapshots
        // contain unnamed detail lines or minor per-line rounding differences.
        $detailedOtherCents = array_sum(array_values($otherDeductionCredits));
        $expectedOtherCents = $cents($totals['other_deductions'] ?? 0);
        $actualOtherCents = $detailedOtherCents;
        if ($expectedOtherCents > $actualOtherCents) {
            $add($credits, 'Other deductions', $expectedOtherCents - $actualOtherCents);
        } elseif ($actualOtherCents > $expectedOtherCents) {
            // Suppress a duplicate amount when detail keys repeat a label already used above.
            $excess = $actualOtherCents - $expectedOtherCents;
            foreach (array_reverse(array_keys($otherDeductionCredits)) as $label) {
                if (in_array($label, [
                    'Withholding tax compensation', 'SSS payable employee share',
                    'Pag-IBIG employee share', 'PhilHealth payable employee share', 'Other deductions',
                ], true)) {
                    continue;
                }
                $take = min($otherDeductionCredits[$label], $excess);
                $otherDeductionCredits[$label] -= $take;
                $excess -= $take;
                if ($excess === 0) {
                    break;
                }
            }
            foreach ($otherDeductionCredits as $label => $amount) {
                if ($amount > 0) {
                    $credits[$label] = $amount;
                } else {
                    unset($credits[$label]);
                }
            }
        }

        $add($credits, 'SSS employer share payable', $employerSssCents);
        $add($credits, 'Pag-IBIG employer share payable', $employerPagibigCents);
        $add($credits, 'PhilHealth employer share payable', $employerPhilhealthCents);

        $netPayCents = $cents($totals['net_pay'] ?? 0);
        $isAciParent = $this->isAciParentCompany($company);
        $creditRemarks = $otherDeductionRemarks;
        if ($isAciParent) {
            $add($credits, 'Payroll net pay payable', $netPayCents);
        } else {
            // Cash uses the payroll-report net. Leave adjustments are already in that net
            // through Regular Pay, so they are not added again here.
            $bankByUser = EmployeeBankAccount::query()
                ->whereIn('user_id', $payslips->pluck('user_id')->filter()->unique()->values())
                ->get(['user_id', 'bank_code'])
                ->keyBy('user_id');
            $bankByEmployeeCode = [];
            foreach ($payslips as $payslip) {
                $employeeCode = trim((string) ($payslip->employee->employee_code ?? ''));
                if ($employeeCode === '') {
                    continue;
                }
                $bankByEmployeeCode[$employeeCode] = strtoupper(trim((string) ($bankByUser->get((int) $payslip->user_id)->bank_code ?? '')));
            }
            $netCentsByBank = [];
            foreach ($rows as $row) {
                $employeeCode = trim((string) ($row['employee_id'] ?? ''));
                $bankCode = $bankByEmployeeCode[$employeeCode] ?? '';
                $netCentsByBank[$bankCode] = ($netCentsByBank[$bankCode] ?? 0) + $cents($row['net_pay'] ?? 0);
            }
            $settlement = $this->accountingBankSettlementCents($netCentsByBank);
            $allocated = array_sum($settlement);
            $residual = $netPayCents - $allocated;
            if ($residual !== 0 && $settlement !== []) {
                $largest = array_key_first($settlement);
                foreach ($settlement as $label => $amount) {
                    if ($amount > $settlement[$largest]) {
                        $largest = $label;
                    }
                }
                $settlement[$largest] += $residual;
            }
            foreach ($settlement as $label => $amount) {
                $add($credits, $label, $amount);
            }
        }

        $accountRows = [];
        foreach ($debits as $label => $amount) {
            $accountRows[] = [$label, $amount / 100, null, ''];
        }
        foreach ($credits as $label => $amount) {
            $remark = $creditRemarks[$label] ?? '';
            $accountRows[] = [$label, null, $amount / 100, $remark];
        }

        $start = $run->pay_period_start?->toDateString() ?? 'unknown';
        $end = $run->pay_period_end?->toDateString() ?? 'unknown';
        $companySlug = Str::slug($company->name, '_') ?: 'company';
        $filename = 'ACCOUNTING_ENTRY_'.$companySlug.'_'.$start.'_'.$end.'.xlsx';
        $companyName = (string) $company->name;
        $rawPayDate = $payload['reportPayDate'] ?? $run->reference_date;
        $payDate = $rawPayDate ? \Illuminate\Support\Carbon::parse($rawPayDate)->format('F j, Y') : '';

        $write = static function () use ($accountRows, $companyName, $start, $end, $payDate): void {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getProperties()
                ->setCreator('AGCTEK HRIS')
                ->setTitle('Accounting Entry - '.$companyName)
                ->setSubject('Finalized payroll accounting entry');
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Accounting Entry');
            $sheet->mergeCells('A1:D1');
            $sheet->setCellValue('A1', 'ACCOUNTING ENTRY');
            $sheet->mergeCells('A2:D2');
            $sheet->setCellValue('A2', $companyName);
            $sheet->mergeCells('A3:D3');
            $sheet->setCellValue('A3', $start.' to '.$end.($payDate !== '' ? '  |  Pay date: '.$payDate : ''));
            $sheet->setCellValue('A4', 'Account');
            $sheet->setCellValue('B4', 'DR');
            $sheet->setCellValue('C4', 'CR');
            $sheet->setCellValue('D4', 'Remarks');

            $rowIndex = 5;
            foreach ($accountRows as [$label, $debit, $credit, $remark]) {
                $sheet->setCellValue('A'.$rowIndex, $label);
                if ($debit !== null) {
                    $sheet->setCellValue('B'.$rowIndex, $debit);
                }
                if ($credit !== null) {
                    $sheet->setCellValue('C'.$rowIndex, $credit);
                }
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
            $sheet->getStyle('A4:D'.($totalRow + 1))->getBorders()->getBottom()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_HAIR);
            $sheet->getColumnDimension('A')->setWidth(46);
            $sheet->getColumnDimension('B')->setWidth(18);
            $sheet->getColumnDimension('C')->setWidth(18);
            $sheet->getColumnDimension('D')->setWidth(20);
            $sheet->freezePane('A5');
            $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
            $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(1);
            $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
            $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.4)->setRight(0.4);
            $sheet->getPageSetup()->setPrintArea('A1:D'.($totalRow + 1));
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 4);

            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        };

        return [
            'filename' => $filename,
            'employee_count' => count($rows),
            'write' => $write,
        ];
    }

    /**
     * Finalized net credited to the bank that will pay it. Employees with no AUB or EWB
     * account stay on hold so their net is not added to another bank.
     *
     * @param  array<string, int>  $netCentsByBankCode
     * @return array<string, int>
     */
    private function accountingBankSettlementCents(array $netCentsByBankCode): array
    {
        $accounts = [];
        foreach ($netCentsByBankCode as $bankCode => $netCents) {
            if ($netCents <= 0) {
                continue;
            }
            $label = $this->accountingCashCreditLabel((string) $bankCode);
            $accounts[$label] = ($accounts[$label] ?? 0) + $netCents;
        }

        return $accounts;
    }

    private function accountingCashCreditLabel(string $bankCode): string
    {
        return match (strtoupper(trim($bankCode))) {
            'AUB' => 'CIB AUB',
            'EWB' => 'CIB EWB',
            default => 'Salaries payable hold (under clearance)',
        };
    }

    private function isAciParentCompany(Company $company): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $company->name));

        return in_array($normalized, ['aci', 'amalgatedcapitalinc', 'amalgamatedcapitalinc'], true);
    }

    /**
     * Convert cross-company deductions into the account line for the SBU that owns the balance.
     * The workbook identifies the established counterparties; other company names in a
     * deduction label are resolved dynamically so new SBU transactions do not become generic rows.
     *
     * @return array{0:string,1:string}
     */
    private function accountingDeductionAccount(Company $company, string $sourceLabel, array $companyCounterparties): array
    {
        $normalizedCompany = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $company->name));
        $normalizedLabel = strtoupper((string) preg_replace('/[^a-z0-9]+/i', ' ', $sourceLabel));

        if (preg_match('/\bLENDING\b/', $normalizedLabel)) {
            if (in_array($normalizedCompany, ['ali', 'amalgatedlending', 'amalgatedlendinginc', 'amalgamatedlending', 'amalgamatedlendinginc'], true)) {
                return ['Accounts receive (loan lending)', ''];
            }

            return ['DUE TO ALI', 'ACCT OF ALI - AMALGATED LENDING'];
        }

        $knownCounterparties = [
            ['pattern' => '/\bAWIC\b/', 'account' => 'Due to AWIC (deducted items)', 'remark' => 'ACCT OF AWIC'],
            ['pattern' => '/\bFAMES\b/', 'account' => 'Due to FAMES (items deducted)', 'remark' => 'ACCT OF MCHISI FAMES'],
            ['pattern' => '/\bLPG\b/', 'account' => 'Due to LPG (shortages)', 'remark' => 'ACCT OF MCHISI LPG'],
        ];
        foreach ($knownCounterparties as $counterparty) {
            if (preg_match($counterparty['pattern'], $normalizedLabel)) {
                return [$counterparty['account'], $counterparty['remark']];
            }
        }

        foreach ($companyCounterparties as $counterparty) {
            if ((int) $counterparty->id === (int) $company->id) {
                continue;
            }
            $counterpartyName = trim((string) $counterparty->name);
            $normalizedCounterparty = strtoupper((string) preg_replace('/[^a-z0-9]+/i', ' ', $counterpartyName));
            $tokens = array_values(array_filter(explode(' ', $normalizedCounterparty), static fn (string $token): bool => ! in_array($token, ['INC', 'CORP', 'CORPORATION', 'COMPANY'], true)));
            foreach ($tokens as $token) {
                if (strlen($token) < 3 || ! preg_match('/\b'.preg_quote($token, '/').'\b/', $normalizedLabel)) {
                    continue;
                }
                $accountName = strtoupper($counterpartyName);

                return ['Due to '.$accountName, 'ACCT OF '.$accountName];
            }
        }

        return [$sourceLabel, ''];
    }

    /**
     * @return array{filename:string, employee_count:int, write:callable(): void}
     */
    public function excelForRun(PayrollBatchRun $run, User $actor, bool $deductionOnly = false): array
    {
        $payload = $this->buildReportPayloadForRun($run, $actor, $deductionOnly);
        if (! $deductionOnly) {
            $payload = $this->expandOtherExcelColumns($payload);
            $payload = $this->removeDeductionColumnsFromPayrollExcel($payload);
            $payload = $this->appendIncorrectLeavePayRefundColumn($payload);
            $payload = $this->appendBasicPayAttendanceRefundColumns($payload);
            $payload = $this->appendRefundTotalColumns($payload);
        }
        $columns = $payload['columns'];
        $rows = $payload['rows'];
        $totals = $payload['totals'];

        return [
            'filename' => preg_replace('/\.pdf$/', '.xlsx', $this->runFilename($run, $deductionOnly)),
            'employee_count' => count($rows),
            'write' => $this->excelWriteClosure($columns, $rows, $totals, $deductionOnly),
        ];
    }

    /**
     * Build a company/run-specific workbook listing each refund applied to that finalized payroll.
     * Type is `basic_pay` or `non_basic_pay`; non-basic includes every reason outside the Basic Pay set.
     *
     * @return array{filename:string, employee_count:int, refund_count:int, write:callable(): void}
     */
    public function excelRefundListForRunCompany(PayrollBatchRun $run, Company $company, string $type): array
    {
        if (! in_array($type, ['basic_pay', 'non_basic_pay'], true)) {
            throw new \InvalidArgumentException('Unknown refund list type.');
        }
        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Refund lists are only available for finalized payroll runs.');
        }

        $payslips = $this->finalizedPayslipsForRunCompany($run, $company);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }
        $employeeIds = $payslips->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values();
        $appliedRefundIds = $payslips->flatMap(function (Payslip $payslip): array {
            $snapshot = is_array($payslip->snapshot)
                ? $payslip->snapshot
                : (is_string($payslip->snapshot) ? json_decode($payslip->snapshot, true) : []);
            $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
            $ids = [];
            foreach ([
                $summary['payroll_adjustment_lines'] ?? [],
                $summary['payslip_earning_lines'] ?? [],
                $summary['payslip_deduction_lines'] ?? [],
                $summary['payslip_custom_deduction_lines'] ?? [],
            ] as $lines) {
                foreach (is_array($lines) ? $lines : [] as $line) {
                    if (! is_array($line) || ! $this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                        continue;
                    }
                    $id = (int) data_get($line, 'refund_request_id', data_get($line, 'metadata.refund_request_id', 0));
                    if ($id > 0) {
                        $ids[] = $id;
                    }
                }
            }

            return $ids;
        })->unique()->values();

        $refundQuery = RefundRequest::query()
            ->with(['employee:id,first_name,middle_name,last_name,suffix,employee_code'])
            ->whereIn('employee_id', $employeeIds);
        if ($appliedRefundIds->isNotEmpty()) {
            $refundQuery->whereIn('id', $appliedRefundIds);
        } else {
            // Legacy finalized snapshots may predate embedded adjustment IDs; use the settlement link.
            $refundQuery->where('processed_batch_run_id', (int) $run->id)
                ->where('status', RefundRequest::STATUS_PROCESSED);
        }

        $refunds = $refundQuery
            ->orderBy('affected_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (RefundRequest $refund): bool => $type === 'basic_pay'
                ? RefundRequest::isBasicPayConnectedRefundReason($refund->reason)
                : ! RefundRequest::isBasicPayConnectedRefundReason($refund->reason))
            ->sortBy(fn (RefundRequest $refund): string => implode('|', [
                mb_strtolower((string) ($refund->employee?->last_name ?? '')),
                mb_strtolower((string) ($refund->employee?->first_name ?? '')),
                mb_strtolower((string) ($refund->employee?->middle_name ?? '')),
                $refund->affected_date?->toDateString() ?? '',
                str_pad((string) $refund->id, 12, '0', STR_PAD_LEFT),
            ]))
            ->values();

        $isBasicPay = $type === 'basic_pay';
        $sheetTitle = $isBasicPay ? 'Basic Pay Refunds' : 'Non-Basic Refunds';
        $filename = Str::slug($company->name, '_').'_'.($isBasicPay ? 'BASIC_PAY' : 'NON_BASIC_PAY')
            .'_REFUND_LIST_Run_'.$run->id.'.xlsx';
        $rows = $refunds->map(function (RefundRequest $refund) use ($company): array {
            $employee = $refund->employee;
            $name = $employee
                ? trim(implode(' ', array_filter([
                    $employee->first_name,
                    $employee->middle_name,
                    $employee->last_name,
                    $employee->suffix,
                ])))
                : 'Unknown employee';

            return [
                $refund->refund_number,
                (string) ($employee?->employee_code ?? ''),
                $name,
                $company->name,
                $refund->reasonLabel(),
                (string) ($refund->reason_notes ?? ''),
                $refund->directionLabel(),
                $refund->affected_date?->toDateString() ?? '',
                $refund->cutoff_start_date?->toDateString() ?? '',
                $refund->cutoff_end_date?->toDateString() ?? '',
                (float) $refund->refund_amount,
                $refund->statusLabel(),
            ];
        })->all();

        $write = static function () use ($rows, $sheetTitle, $refunds): void {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle($sheetTitle);
            $headers = ['Refund #', 'Employee ID', 'Full Name', 'Company', 'Refund Reason', 'Reason Notes', 'Direction', 'Affected Date', 'Cutoff Start', 'Cutoff End', 'Total Refund', 'Status'];
            $sheet->fromArray($headers, null, 'A1');

            $row = 2;
            foreach ($rows as $values) {
                $sheet->fromArray($values, null, 'A'.$row);
                $row++;
            }
            $totalRow = $row;
            $sheet->setCellValue('A'.$totalRow, 'Total');
            $sheet->setCellValue('K'.$totalRow, round((float) $refunds->sum('refund_amount'), 2));

            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        };

        return [
            'filename' => $filename,
            'employee_count' => $refunds->pluck('employee_id')->unique()->count(),
            'refund_count' => $refunds->count(),
            'write' => $write,
        ];
    }

    /** Add the Basic Pay and non-Basic Pay refund totals to Excel only. */
    private function appendRefundTotalColumns(array $payload): array
    {
        $newColumns = [
            ['key' => 'basic_pay_refund_total', 'label' => 'Basic Pay Refund / Recovery', 'group' => 'Totals', 'class' => 'num'],
            ['key' => 'non_basic_pay_refund_total', 'label' => 'Non-Basic Pay Refund / Recovery', 'group' => 'Totals', 'class' => 'num'],
        ];
        $columns = $payload['columns'] ?? [];
        $netPayIndex = array_search('net_pay', array_column($columns, 'key'), true);
        array_splice($columns, $netPayIndex === false ? count($columns) : $netPayIndex + 1, 0, $newColumns);

        $rows = $payload['rows'] ?? [];
        $totals = $payload['totals'] ?? [];
        foreach (['basic_pay_refund_total', 'non_basic_pay_refund_total'] as $key) {
            $totals[$key] = round(collect($rows)->sum(fn (array $row): float => (float) ($row[$key] ?? 0)), 2);
        }

        $payload['columns'] = $columns;
        $payload['totals'] = $totals;

        return $payload;
    }

    /** Show the leave-pay refund detail beside the Basic Pay breakdown in the Payroll Excel. */
    private function appendIncorrectLeavePayRefundColumn(array $payload): array
    {
        $rows = $payload['rows'] ?? [];
        $amount = round(collect($rows)->sum(
            fn (array $row): float => (float) ($row['incorrect_leave_pay_refund'] ?? 0),
        ), 2);
        if ($amount <= 0.004) {
            return $payload;
        }

        $columns = $payload['columns'] ?? [];
        $basicPayIndex = array_search('regular_basic_pay', array_column($columns, 'key'), true);
        $column = [
            'key' => 'incorrect_leave_pay_refund',
            'label' => 'Refund - Incorrect Leave Pay',
            'subtitle' => 'Included in Basic Pay',
            'group' => 'Earnings',
            'class' => 'num earnings',
        ];
        array_splice($columns, $basicPayIndex === false ? count($columns) : $basicPayIndex, 0, [$column]);

        $totals = $payload['totals'] ?? [];
        $totals['incorrect_leave_pay_refund'] = $amount;
        $payload['columns'] = $columns;
        $payload['totals'] = $totals;

        return $payload;
    }

    /** Show each basic-pay attendance refund type on its own Payroll Excel column. */
    private function appendBasicPayAttendanceRefundColumns(array $payload): array
    {
        $columnsToAdd = [];
        foreach (RefundRequest::basicPayAttendanceRefundReportColumns() as $meta) {
            $key = $meta['key'];
            $amount = round(collect($payload['rows'] ?? [])->sum(
                fn (array $row): float => (float) ($row[$key] ?? 0),
            ), 2);
            if ($amount <= 0.004) {
                continue;
            }
            $columnsToAdd[] = [
                'key' => $key,
                'label' => $meta['label'],
                'subtitle' => 'Included in Basic Pay',
                'group' => 'Earnings',
                'class' => 'num earnings',
            ];
        }
        if ($columnsToAdd === []) {
            return $payload;
        }

        $columns = array_values(array_filter(
            $payload['columns'] ?? [],
            static fn (array $column): bool => ($column['key'] ?? '') !== 'attendance_refund',
        ));
        $basicPayIndex = array_search('regular_basic_pay', array_column($columns, 'key'), true);
        array_splice($columns, $basicPayIndex === false ? count($columns) : $basicPayIndex, 0, $columnsToAdd);

        $totals = $payload['totals'] ?? [];
        unset($totals['attendance_refund']);
        foreach ($columnsToAdd as $column) {
            $key = $column['key'];
            $totals[$key] = round(collect($payload['rows'] ?? [])->sum(
                fn (array $row): float => (float) ($row[$key] ?? 0),
            ), 2);
        }

        $payload['columns'] = $columns;
        $payload['totals'] = $totals;

        return $payload;
    }

    /** Keep deduction details in the dedicated Deductions export, not the standard Payroll Excel. */
    private function removeDeductionColumnsFromPayrollExcel(array $payload): array
    {
        $deductionKeys = ['sss', 'philhealth', 'pagibig', 'withholding_tax', 'other_deductions', 'total_deductions'];
        $payload['columns'] = array_values(array_filter(
            $payload['columns'] ?? [],
            static function (array $column) use ($deductionKeys): bool {
                $key = strtolower(trim((string) ($column['key'] ?? '')));
                $group = strtolower(trim((string) ($column['group'] ?? '')));
                $class = strtolower(trim((string) ($column['class'] ?? '')));

                return ! in_array($key, $deductionKeys, true)
                    && ! str_contains($group, 'deduction')
                    && ! preg_match('/(?:^|\\s)deductions?(?:\\s|$)/', $class);
            },
        ));

        return $payload;
    }

    /** Replace generic Other columns in Excel with columns named from the actual payslip lines. */
    private function expandOtherExcelColumns(array $payload): array
    {
        $rows = $payload['rows'] ?? [];
        $earningLabels = [];
        $deductionLabels = [];

        foreach ($rows as &$row) {
            $row['other_earning_details'] = is_array($row['other_earning_details'] ?? null)
                ? $row['other_earning_details']
                : [];
            $row['other_earning_detail_labels'] = is_array($row['other_earning_detail_labels'] ?? null)
                ? $row['other_earning_detail_labels']
                : [];
            $row['other_deduction_details'] = is_array($row['other_deduction_details'] ?? null)
                ? $row['other_deduction_details']
                : [];
            $row['other_deduction_detail_labels'] = is_array($row['other_deduction_detail_labels'] ?? null)
                ? $row['other_deduction_detail_labels']
                : [];

            $this->fillDetailAmountGap(
                $row['other_earning_details'],
                $row['other_earning_detail_labels'],
                'other_earning_unclassified',
                'Unclassified payroll earning',
                (float) ($row['other_earnings'] ?? 0),
            );
            $this->fillDetailAmountGap(
                $row['other_deduction_details'],
                $row['other_deduction_detail_labels'],
                'other_deduction_unclassified',
                'Unclassified payroll deduction',
                (float) ($row['other_deductions'] ?? 0),
            );

            foreach ($row['other_earning_detail_labels'] as $key => $label) {
                $earningLabels[$key] ??= $label;
                $row[$key] = round((float) ($row['other_earning_details'][$key] ?? 0), 2);
            }
            foreach ($row['other_deduction_detail_labels'] as $key => $label) {
                $deductionLabels[$key] ??= $label;
                $row[$key] = round((float) ($row['other_deduction_details'][$key] ?? 0), 2);
            }
        }
        unset($row);

        $earningColumns = [];
        foreach ($earningLabels as $key => $label) {
            $earningColumns[] = ['key' => $key, 'label' => $label, 'group' => 'Earnings', 'class' => 'num earnings'];
        }
        $deductionColumns = [];
        foreach ($deductionLabels as $key => $label) {
            $deductionColumns[] = ['key' => $key, 'label' => $label, 'group' => 'Deductions', 'class' => 'num deductions'];
        }

        $columns = [];
        foreach ($payload['columns'] ?? [] as $column) {
            if (($column['key'] ?? null) === 'other_earnings') {
                array_push($columns, ...$earningColumns);
            } elseif (($column['key'] ?? null) === 'other_deductions') {
                array_push($columns, ...$deductionColumns);
            } else {
                $columns[] = $column;
            }
        }

        $totals = $payload['totals'] ?? [];
        foreach (array_keys($earningLabels + $deductionLabels) as $key) {
            $totals[$key] = round(collect($rows)->sum(fn (array $row): float => (float) ($row[$key] ?? 0)), 2);
        }

        $payload['rows'] = $rows;
        $payload['columns'] = $columns;
        $payload['totals'] = $totals;

        return $payload;
    }

    /** Preserve each existing Other total if a frozen line has no usable description. */
    private function fillDetailAmountGap(array &$amounts, array &$labels, string $key, string $label, float $expected): void
    {
        $expected = round(max(0.0, $expected), 2);
        $actual = round(array_sum(array_map(static fn ($amount): float => (float) $amount, $amounts)), 2);
        $gap = round($expected - $actual, 2);
        if ($gap > 0.004) {
            $amounts[$key] = round(($amounts[$key] ?? 0.0) + $gap, 2);
            $labels[$key] = $label;
        }
    }

    /**
     * @param  list<array{key:string,label:string,group:string,class:string,format?:string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     * @return callable(): void
     */
    private function excelWriteClosure(array $columns, array $rows, array $totals, bool $deductionOnly): callable
    {
        $reportTitle = $deductionOnly ? 'Payroll Deductions Report' : 'Payroll Report';
        $sheetTitle = $deductionOnly ? 'Deductions' : 'Payroll';

        return function () use ($columns, $rows, $totals, $reportTitle, $sheetTitle): void {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getProperties()
                ->setCreator((string) config('app.name', 'HR'))
                ->setTitle($reportTitle);

            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle($sheetTitle);
            $sheet->fromArray(array_map(
                fn (array $column): string => $this->excelColumnHeading($column),
                $columns,
            ), null, 'A1');

            $rowIndex = 2;
            foreach ($rows as $row) {
                $sheet->fromArray($this->excelRowValues($columns, $row), null, 'A'.$rowIndex);
                $rowIndex++;
            }

            $sheet->fromArray($this->excelTotalRowValues($columns, $totals), null, 'A'.$rowIndex);

            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        };
    }

    /**
     * @param  list<array{key:string,label:string,group:string,class:string,format?:string}>  $columns
     * @param  array<string, mixed>  $row
     * @return list<int|float|string>
     */
    private function excelRowValues(array $columns, array $row): array
    {
        return array_map(function (array $column) use ($row): int|float|string {
            $key = (string) ($column['key'] ?? '');
            if (
                $key === 'row_number'
                || $key === 'employee_id'
                || $key === 'employee_name'
                || ($column['format'] ?? '') === 'text'
            ) {
                return (string) ($row[$key] ?? '');
            }

            return round((float) ($row[$key] ?? 0), 2);
        }, $columns);
    }

    /**
     * @param  list<array{key:string,label:string,group:string,class:string,format?:string}>  $columns
     * @param  array<string, mixed>  $totals
     * @return list<int|float|string>
     */
    private function excelTotalRowValues(array $columns, array $totals): array
    {
        return array_map(function (array $column) use ($totals): int|float|string {
            $key = (string) ($column['key'] ?? '');
            if ($key === 'row_number') {
                return '';
            }
            if ($key === 'employee_id') {
                return 'Total';
            }
            if ($key === 'employee_name' || ($column['format'] ?? '') === 'text') {
                return '';
            }

            return round((float) ($totals[$key] ?? 0), 2);
        }, $columns);
    }

    /**
     * @return array{pdf:\Barryvdh\DomPDF\PDF, filename:string, employee_count:int}
     */
    public function pdfForRunCompany(PayrollBatchRun $run, Company $company, User $actor, bool $deductionOnly = false): array
    {
        $payload = $this->buildReportPayload($run, $company, $actor, $deductionOnly);
        if (! $deductionOnly) {
            $payload = $this->appendIncorrectLeavePayRefundColumn($payload);
            $payload = $this->appendBasicPayAttendanceRefundColumns($payload);
        }
        $pdf = Pdf::loadView('reports.payroll_report_pdf', $payload)
            ->setPaper($payload['layout']['paper_size'], $payload['layout']['orientation']);

        return [
            'pdf' => $pdf,
            'filename' => $this->filename($company, $run, $deductionOnly),
            'employee_count' => count($payload['rows']),
        ];
    }

    /**
     * @return array{pdf:\Barryvdh\DomPDF\PDF, filename:string, employee_count:int}
     */
    public function pdfForRun(PayrollBatchRun $run, User $actor, bool $deductionOnly = false): array
    {
        $payload = $this->buildReportPayloadForRun($run, $actor, $deductionOnly);
        if (! $deductionOnly) {
            $payload = $this->appendIncorrectLeavePayRefundColumn($payload);
            $payload = $this->appendBasicPayAttendanceRefundColumns($payload);
        }
        $pdf = Pdf::loadView('reports.payroll_report_pdf', $payload)
            ->setPaper($payload['layout']['paper_size'], $payload['layout']['orientation']);

        return [
            'pdf' => $pdf,
            'filename' => $this->runFilename($run, $deductionOnly),
            'employee_count' => count($payload['rows']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildReportPayload(PayrollBatchRun $run, Company $company, User $actor, bool $deductionOnly = false): array
    {
        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Payroll Report PDF is only available for finalized payroll runs.');
        }

        $payslips = $this->finalizedPayslipsForRunCompany($run, $company);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this company and payroll run.');
        }

        return $this->buildReportPayloadFromPayslips($run, $company, $actor, $payslips, $deductionOnly);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildReportPayloadForRun(PayrollBatchRun $run, User $actor, bool $deductionOnly = false): array
    {
        if ((string) $run->status !== PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Payroll Report PDF is only available for finalized payroll runs.');
        }

        $payslips = $this->finalizedPayslipsForRun($run);
        if ($payslips->isEmpty()) {
            throw new \RuntimeException('No finalized payslips were found for this payroll run.');
        }

        return $this->buildReportPayloadFromPayslips($run, null, $actor, $payslips, $deductionOnly);
    }

    /**
     * @param  Collection<int, Payslip>  $payslips
     * @return array<string, mixed>
     */
    private function buildReportPayloadFromPayslips(
        PayrollBatchRun $run,
        ?Company $company,
        User $actor,
        Collection $payslips,
        bool $deductionOnly = false,
    ): array
    {
        $rows = $payslips
            ->map(fn (Payslip $payslip): array => $this->rowForPayslip($payslip))
            ->sortBy('employee_sort_key')
            ->values()
            ->map(function (array $row, int $index): array {
                $row['row_number'] = $index + 1;

                return $row;
            })
            ->all();

        $dynamicColumns = [];

        $totals = [];
        foreach ([
            'attendance_refund',
            'leave_with_pay',
            'regular_basic_pay',
            'overtime_pay',
            'night_differential',
            'other_earnings',
            'allowance',
            'sss',
            'philhealth',
            'pagibig',
            'withholding_tax',
            'other_deductions',
            'gross_earnings',
            'total_deductions',
            'net_pay',
        ] as $key) {
            $totals[$key] = round(collect($rows)->sum($key), 2);
        }
        $deductionColumnLabels = [];
        if ($deductionOnly) {
            foreach ($rows as $row) {
                foreach (($row['deduction_detail_labels'] ?? []) as $key => $label) {
                    $deductionColumnLabels[$key] ??= $label;
                }
            }
            foreach ($deductionColumnLabels as $key => $_label) {
                $totals[$key] = round(collect($rows)->sum(
                    fn (array $row): float => (float) ($row['deduction_details'][$key] ?? 0),
                ), 2);
            }
        }
        $isExecom = strtolower(trim((string) ($run->payroll_module ?? ''))) === PayrollBatchRun::MODULE_EXECOM;
        $isConsultant = strtolower(trim((string) ($run->payroll_module ?? ''))) === PayrollBatchRun::MODULE_CONSULTANT;
        $includeCompanyColumn = $isExecom || $isConsultant;
        $rollupBreakdownIntoBasicPay = $this->payslipsUsePayrollReportV2BasicPayRollup($payslips);

        $columns = $deductionOnly
            ? $this->deductionReportColumns($deductionColumnLabels, $includeCompanyColumn)
            : $this->reportColumns($dynamicColumns, $includeCompanyColumn, $rollupBreakdownIntoBasicPay);
        $layout = $this->layoutForColumnCount(count($columns));

        return [
            'company' => $company,
            'reportCompanyName' => $isExecom ? 'Execom' : ($isConsultant ? 'Consultant' : ($company?->name ?? 'Company')),
            'reportCompanyAddress' => $isExecom || $isConsultant ? null : $company?->address,
            'isExecomPayroll' => $isExecom,
            'isConsultantPayroll' => $isConsultant,
            'isDeductionOnly' => $deductionOnly,
            'run' => $run,
            'rows' => $rows,
            'columns' => $columns,
            'dynamicColumns' => $dynamicColumns,
            'layout' => $layout,
            'totals' => $totals,
            'reportPayDate' => $payslips->first()?->pay_date ?? $run->reference_date,
            'generatedAt' => now(),
            'generatedBy' => $actor->name ?? $actor->email ?? 'System',
            'logoLocalPath' => $isExecom || ! $company ? null : $this->logoLocalPath($company),
        ];
    }

    /**
     * @param  array<string, bool>  $dynamicColumns
     * @return list<array{key:string,label:string,group:string,class:string}>
     */
    private function reportColumns(array $dynamicColumns, bool $includeCompanyColumn = false, bool $rollupBreakdownIntoBasicPay = true): array
    {
        $columns = [
            ['key' => 'employee_id', 'label' => 'Employee ID', 'group' => 'Employee', 'class' => 'employee', 'format' => 'text'],
            ['key' => 'employee_name', 'label' => 'Employee Name', 'group' => 'Employee', 'class' => 'employee'],
        ];
        if ($includeCompanyColumn) {
            $columns[] = ['key' => 'company_name', 'label' => 'Company', 'group' => 'Employee', 'class' => 'employee', 'format' => 'text'];
        }
        $columns[] = [
            'key' => 'total_attendance',
            'label' => 'Total Attendance',
            'group' => 'Employee',
            'class' => 'employee',
            'format' => 'text',
        ];
        $breakdownSubtitle = $rollupBreakdownIntoBasicPay ? 'Included in Basic Pay' : '';
        $columns[] = [
            'key' => 'attendance_refund',
            'label' => 'Attendance Refund',
            'subtitle' => $breakdownSubtitle,
            'group' => 'Earnings',
            'class' => 'num earnings',
        ];
        $columns[] = [
            'key' => 'leave_with_pay',
            'label' => 'Leave With Pay',
            'subtitle' => $breakdownSubtitle,
            'group' => 'Earnings',
            'class' => 'num earnings',
        ];
        $columns[] = ['key' => 'regular_basic_pay', 'label' => 'Basic Pay', 'group' => 'Earnings', 'class' => 'num earnings'];
        $columns[] = ['key' => 'overtime_pay', 'label' => 'Overtime', 'group' => 'Earnings', 'class' => 'num earnings'];
        $columns[] = ['key' => 'night_differential', 'label' => 'Night Differential', 'group' => 'Earnings', 'class' => 'num earnings'];
        $columns[] = ['key' => 'other_earnings', 'label' => 'Other Earnings', 'group' => 'Earnings', 'class' => 'num earnings'];

        return array_merge($columns, [
            ['key' => 'allowance', 'label' => 'Allowance', 'group' => 'Allowance', 'class' => 'num'],
            ['key' => 'sss', 'label' => 'SSS', 'group' => 'Govt. Deductions', 'class' => 'num'],
            ['key' => 'philhealth', 'label' => 'PHIC', 'group' => 'Govt. Deductions', 'class' => 'num'],
            ['key' => 'pagibig', 'label' => 'HDMF', 'group' => 'Govt. Deductions', 'class' => 'num'],
            ['key' => 'withholding_tax', 'label' => 'WHT', 'group' => 'Govt. Deductions', 'class' => 'num'],
            ['key' => 'other_deductions', 'label' => 'Other Ded.', 'group' => 'Other Ded.', 'class' => 'num deductions'],
            ['key' => 'gross_earnings', 'label' => 'Gross Pay', 'group' => 'Totals', 'class' => 'num gross'],
            ['key' => 'total_deductions', 'label' => 'Total Deductions', 'group' => 'Totals', 'class' => 'num deductions'],
            ['key' => 'net_pay', 'label' => 'Net Pay', 'group' => 'Totals', 'class' => 'num net'],
        ]);
    }

    /**
     * @return list<array{key:string,label:string,group:string,class:string}>
     */
    private function deductionReportColumns(array $deductionColumnLabels, bool $includeCompanyColumn = false): array
    {
        $columns = [
            ['key' => 'row_number', 'label' => 'No.', 'group' => '#', 'class' => 'num row-number'],
            ['key' => 'employee_name', 'label' => 'Employee', 'group' => 'Employee', 'class' => 'employee'],
        ];
        if ($includeCompanyColumn) {
            $columns[] = ['key' => 'company_name', 'label' => 'Company', 'group' => 'Employee', 'class' => 'employee', 'format' => 'text'];
        }

        foreach ($deductionColumnLabels as $key => $label) {
            $columns[] = [
                'key' => $key,
                'label' => $label,
                'group' => 'Deductions',
                'class' => 'num deductions',
            ];
        }

        $columns[] = ['key' => 'total_deductions', 'label' => 'Total Ded.', 'group' => 'Totals', 'class' => 'num deductions'];

        return $columns;
    }

    /**
     * @return array{paper_size:string,orientation:string,body_font:string,header_font:string,cell_padding:string,row_number_width:float,employee_width:float,numeric_width:float,content_width:string,table_width:string}
     */
    private function layoutForColumnCount(int $columnCount): array
    {
        // Landscape gives payroll reports enough room for readable totals without
        // pushing the table all the way to the paper edge.
        $rowNumberWidth = 3.8;
        $employeeWidth = match (true) {
            $columnCount >= 21 => 22.0,
            $columnCount >= 17 => 24.0,
            $columnCount >= 13 => 27.0,
            $columnCount >= 10 => 30.0,
            default => 36.0,
        };
        $numericWidth = round((100.0 - $rowNumberWidth - $employeeWidth) / max(1, $columnCount - 2), 4);

        return [
            'paper_size' => 'a4',
            'orientation' => 'landscape',
            'body_font' => match (true) {
                $columnCount >= 21 => '7.2px',
                $columnCount >= 17 => '7.8px',
                $columnCount >= 13 => '8.5px',
                $columnCount >= 10 => '9.2px',
                default => '10.2px',
            },
            'header_font' => match (true) {
                $columnCount >= 21 => '6.0px',
                $columnCount >= 17 => '6.5px',
                $columnCount >= 13 => '7.1px',
                $columnCount >= 10 => '7.7px',
                default => '8.6px',
            },
            'cell_padding' => match (true) {
                $columnCount >= 21 => '1.1px 1.35px',
                $columnCount >= 17 => '1.25px 1.5px',
                $columnCount >= 13 => '1.45px 1.75px',
                $columnCount >= 10 => '1.7px 2px',
                default => '2.4px 2.6px',
            },
            'row_number_width' => $rowNumberWidth,
            'employee_width' => $employeeWidth,
            'numeric_width' => $numericWidth,
            'content_width' => '98.5%',
            'table_width' => '99%',
        ];
    }

    /**
     * Finalized payslips for a payroll report. When scoped to a batch run, the batch id is the
     * source of truth so legacy rows with a clamped computation start date still appear.
     *
     * @return Collection<int, Payslip>
     */
    private function finalizedPayslipsForBatchRun(PayrollBatchRun $run, ?int $companyId = null): Collection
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
        if ($companyId !== null && $companyId > 0) {
            $query->where('company_id', $companyId);
        }

        return $query->get()->unique('user_id')->values();
    }

    /**
     * @return Collection<int, Payslip>
     */
    private function finalizedPayslipsForRunCompany(PayrollBatchRun $run, Company $company): Collection
    {
        return $this->finalizedPayslipsForBatchRun($run, (int) $company->id);
    }

    /**
     * @return Collection<int, Payslip>
     */
    private function finalizedPayslipsForRun(PayrollBatchRun $run): Collection
    {
        return $this->finalizedPayslipsForBatchRun($run);
    }

    /**
     * @return array<string, mixed>
     */
    private function rowForPayslip(Payslip $payslip): array
    {
        $employee = $payslip->employee;
        $metrics = $this->payslipService->frozenPayslipLineMetrics($payslip);
        $snapshot = is_array($payslip->snapshot)
            ? $payslip->snapshot
            : (is_string($payslip->snapshot) ? json_decode($payslip->snapshot, true) : []);
        $viewSnapshot = is_array($snapshot) && $snapshot !== []
            ? $this->payslipService->frozenSnapshotForPayslipView($snapshot, $payslip)
            : [];
        $summary = is_array($viewSnapshot['summary'] ?? null)
            ? $viewSnapshot['summary']
            : (is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : []);
        $isConsultantModule = strtolower(trim((string) ($payslip->payroll_module ?? ''))) === PayrollBatchRun::MODULE_CONSULTANT;
        $isConsultant = $this->isConsultantRow($employee, $summary) || $isConsultantModule;
        $attendanceDrivenPayroll = $this->usesAttendanceDrivenPayrollReport($employee, $summary, is_array($snapshot) ? $snapshot : []);
        $earningLines = ($isConsultant && ! $attendanceDrivenPayroll)
            ? $this->lineList($summary['payslip_earning_lines'] ?? [])
            : array_values(array_merge(
                $this->lineList($summary['daily_computation_earning_lines'] ?? []),
                $this->lineList($summary['payslip_earning_lines'] ?? [])
            ));
        $rawSummary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $rawEarningLines = array_values(array_merge(
            $this->lineList($rawSummary['daily_computation_earning_lines'] ?? []),
            $this->lineList($rawSummary['payslip_earning_lines'] ?? [])
        ));
        $deductionLines = array_values(array_merge(
            $this->lineList($summary['payslip_deduction_lines'] ?? []),
            $this->lineList($summary['payslip_custom_deduction_lines'] ?? [])
        ));
        $refundTotals = $this->refundTotalsByBasicPayConnection($earningLines, $deductionLines);

        $earnings = [
            'regular_basic_pay' => 0.0,
            'holiday_pay' => 0.0,
            'overtime_pay' => 0.0,
            'night_differential' => 0.0,
            'paid_leave' => 0.0,
            'other_earnings' => 0.0,
            'allowance' => 0.0,
        ];
        $unworkedHolidayPay = 0.0;
        $workedHolidayPremium = 0.0;
        $otherPremiumPay = 0.0;
        $workedHolidayBase = round((float) ($summary['worked_holiday_base_pay_total'] ?? 0), 2);
        $dailyRate = (float) ($summary['daily_rate'] ?? ($snapshot['daily_rate'] ?? 0));
        $refundBucketTotals = [
            'regular_basic_pay' => 0.0,
            'salary_refund' => 0.0,
            'basic_pay_leave_refund' => 0.0,
            'holiday_pay' => 0.0,
            'overtime_pay' => 0.0,
            'night_differential' => 0.0,
            'paid_leave' => 0.0,
            'other_earnings' => 0.0,
        ];
        $basicPayAttendanceRefundAmounts = RefundRequest::emptyBasicPayAttendanceRefundReportAmounts();
        $otherEarningDetails = [];
        $otherEarningDetailLabels = [];
        foreach ($rawEarningLines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }
            if ($this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            if ($this->payslipService->isUnworkedHolidayPayLine($line)) {
                $unworkedHolidayPay += $amount;
            }
        }
        foreach ($earningLines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }
            if ($this->payslipService->isWorkedHolidayPayLine($line)
                || $this->payslipService->isRestDayWorkedPremiumLine($line)) {
                $split = $this->payslipService->resolveWorkedHolidayDisplaySplit($line, $dailyRate);
                if ($this->reportThirtyPercentPremiumLine($line)) {
                    $premium = $split['premium'] > 0.0001 ? $split['premium'] : $amount;
                    $otherPremiumPay += $premium;
                    if (! $this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                        $this->accumulateOtherEarningDetail($otherEarningDetails, $otherEarningDetailLabels, $line, $premium);
                    }
                } else {
                    $premium = $split['premium'] > 0.0001 ? $split['premium'] : $amount;
                    $workedHolidayPremium += $premium;
                    if (! $this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                        $this->accumulateOtherEarningDetail($otherEarningDetails, $otherEarningDetailLabels, $line, $premium);
                    }
                }
                if ($workedHolidayBase <= 0.0001 && $split['rolls_base_into_regular']) {
                    $workedHolidayBase += $split['base'];
                }
            }
        }
        foreach ($earningLines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }
            if ($this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                if (! $this->payslipService->refundLineCountsTowardDisplayGross($line, $summary)) {
                    continue;
                }
                $isBasicPayLeaveRefund = $this->isBasicPayLeaveRefundLine($line);
                if (! $isBasicPayLeaveRefund
                    && ! $this->refundLineIncludedInFrozenPayslipGross($payslip, $earningLines, $summary, $line)) {
                    continue;
                }
                $bucket = $this->refundEarningBucket($line);
                $refundBucketTotals[$bucket] = round($refundBucketTotals[$bucket] + $amount, 2);
                if (in_array($bucket, ['regular_basic_pay', 'salary_refund'], true)) {
                    $detailKey = RefundRequest::basicPayAttendanceRefundReportRowKey($this->refundReasonFromLine($line));
                    if ($detailKey !== null) {
                        $basicPayAttendanceRefundAmounts[$detailKey] = round(
                            $basicPayAttendanceRefundAmounts[$detailKey] + $amount,
                            2,
                        );
                    }
                }
                if (in_array($bucket, ['other_earnings', 'holiday_pay'], true)) {
                    $this->accumulateOtherEarningDetail($otherEarningDetails, $otherEarningDetailLabels, $line, $amount);
                }

                continue;
            }
            if ($isConsultant && ! $attendanceDrivenPayroll && $this->isConsultantBasicPayReportLine($line)) {
                continue;
            }
            if ($this->payslipService->isUnworkedHolidayPayLine($line)
                || $this->payslipService->isWorkedHolidayPayLine($line)
                || $this->payslipService->isRestDayWorkedPremiumLine($line)) {
                continue;
            }
            $bucket = $this->earningBucket($line);
            $earnings[$bucket] += $amount;
            if ($bucket === 'other_earnings') {
                $this->accumulateOtherEarningDetail($otherEarningDetails, $otherEarningDetailLabels, $line, $amount);
            }
        }
        $reportMetrics = $this->metricsExcludingRefundAdjustments($metrics, $earningLines);
        $categoryTotals = is_array($reportMetrics['category_totals'] ?? null)
            ? $reportMetrics['category_totals']
            : [];
        $paidLeaveBucket = round(
            $this->preferLineBucketAmount($earnings['paid_leave'], $reportMetrics, $categoryTotals, 'paid_leave')
                + $refundBucketTotals['paid_leave'],
            2
        );
        $leaveAmounts = $this->payslipService->paidLeaveAmountsForPayrollReport(
            $summary,
            $paidLeaveBucket,
        );
        $leaveWithPay = (float) $leaveAmounts['breakdown'];
        $attendanceRefund = round((float) ($refundBucketTotals['regular_basic_pay'] ?? 0), 2);
        $salaryRefund = round((float) ($refundBucketTotals['salary_refund'] ?? 0), 2);
        $basicPayLeaveRefund = round((float) ($refundBucketTotals['basic_pay_leave_refund'] ?? 0), 2);

        $rollupReportBasicPay = $this->usesPayrollReportV2BasicPayRollup($payslip, $snapshot);
        if ($isConsultant && ! $attendanceDrivenPayroll) {
            $baseBasicPay = $this->payslipService->consultantBasicPayAmountForDisplay($summary, $snapshot);
            $earnings['regular_basic_pay'] = $rollupReportBasicPay
                ? round($baseBasicPay + $attendanceRefund + $salaryRefund + $leaveWithPay + $basicPayLeaveRefund, 2)
                : round($baseBasicPay + $salaryRefund + $basicPayLeaveRefund, 2);
        } else {
            $baseBasicPay = round(
                $this->regularBasicPayForReport(
                    $summary,
                    round(
                        $this->preferLineBucketAmount($earnings['regular_basic_pay'], $reportMetrics, $categoryTotals, 'regular_pay')
                            + $unworkedHolidayPay
                            + $workedHolidayBase,
                        2
                    ),
                ),
                2
            );
            $earnings['regular_basic_pay'] = $rollupReportBasicPay
                ? round($baseBasicPay + $attendanceRefund + $salaryRefund + $leaveWithPay + $basicPayLeaveRefund, 2)
                : round($baseBasicPay + $salaryRefund + $basicPayLeaveRefund, 2);
        }
        $earnings['holiday_pay'] = round(max(0.0, $workedHolidayPremium + $refundBucketTotals['holiday_pay']), 2);
        $earnings['overtime_pay'] = round(
            $this->preferLineBucketAmount($earnings['overtime_pay'], $reportMetrics, $categoryTotals, 'overtime_pay')
                + $refundBucketTotals['overtime_pay'],
            2
        );
        $earnings['night_differential'] = round(
            $this->preferLineBucketAmount($earnings['night_differential'], $reportMetrics, $categoryTotals, 'night_differential')
                + $refundBucketTotals['night_differential'],
            2
        );
        $earnings['leave_with_pay'] = $leaveWithPay;
        $earnings['paid_leave'] = $leaveWithPay;
        $earnings['allowance'] = $this->preferLineBucketAmount($earnings['allowance'], $reportMetrics, $categoryTotals, 'allowances', 'allowance');
        // Other earnings come only from explicit report buckets (uncategorized lines).
        // Refund lines are routed to their source component columns (Basic Pay, OT, etc.).
        $earnings['other_earnings'] = round(
            max(0.0, $earnings['other_earnings'] + $refundBucketTotals['other_earnings'] + $otherPremiumPay + $earnings['holiday_pay']),
            2
        );
        $earnings['holiday_pay'] = 0.0;

        $deductions = [
            'sss' => 0.0,
            'philhealth' => 0.0,
            'pagibig' => 0.0,
            'withholding_tax' => 0.0,
            'other_deductions' => 0.0,
        ];
        foreach ($deductionLines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }
            $deductions[$this->deductionBucket($line)] += $amount;
        }
        $detailedDeductions = $this->detailedDeductionAmounts($deductionLines);
        $otherDeductionDetails = $this->detailedOtherDeductionAmounts($deductionLines);

        $name = $employee instanceof User
            ? $employee->display_name
            : trim((string) data_get($snapshot, 'employee.name', 'Employee '.$payslip->user_id));

        $attendanceSummary = is_array($viewSnapshot['summary'] ?? null)
            ? (array) $viewSnapshot['summary']
            : $summary;
        if (is_array($viewSnapshot['daily_computation_days'] ?? null)) {
            $attendanceSummary['daily_computation_days'] = $viewSnapshot['daily_computation_days'];
        } elseif (is_array($snapshot['daily_computation_days'] ?? null)) {
            $attendanceSummary['daily_computation_days'] = $snapshot['daily_computation_days'];
        }

        $displayTotals = is_array($snapshot) && $snapshot !== []
            ? $this->payslipService->payslipTotalsForDisplay($payslip)
            : [
                'gross_pay' => $this->reportGrossEarnings($earnings, $summary, $metrics),
                'total_deductions' => round((float) $metrics['total_deductions'], 2),
                'net_pay' => $this->reportNetPay($summary, $this->reportGrossEarnings($earnings, $summary, $metrics), round((float) $metrics['total_deductions'], 2), $metrics),
            ];
        $grossEarnings = round((float) $displayTotals['gross_pay'], 2);
        $totalDeductions = round((float) $displayTotals['total_deductions'], 2);
        $netPay = round((float) $displayTotals['net_pay'], 2);

        $employeeCode = $employee instanceof User
            ? trim((string) ($employee->employee_code ?? ''))
            : trim((string) data_get($snapshot, 'employee.employee_code', ''));

        return array_merge($earnings, $deductions, $detailedDeductions['amounts'], $basicPayAttendanceRefundAmounts, [
            'attendance_refund' => $attendanceRefund,
            'leave_with_pay' => $leaveWithPay,
            'employee_id' => $employeeCode !== '' ? $employeeCode : '—',
            'employee_name' => $name !== '' ? $name : 'Employee '.$payslip->user_id,
            'employee_sort_key' => $employee instanceof User ? $employee->employeeListingSortKey() : mb_strtolower($name),
            'company_name' => $this->resolvePayslipCompanyName($payslip),
            'total_attendance' => $this->isConsultantRow($employee, $summary)
                ? '—'
                : ($this->payslipService->regularPayAttendanceLabel($attendanceSummary) ?? '—'),
            'deduction_details' => $detailedDeductions['amounts'],
            'deduction_detail_labels' => $detailedDeductions['labels'],
            'other_earning_details' => $otherEarningDetails,
            'other_earning_detail_labels' => $otherEarningDetailLabels,
            'other_deduction_details' => $otherDeductionDetails['amounts'],
            'other_deduction_detail_labels' => $otherDeductionDetails['labels'],
            'gross_earnings' => $grossEarnings,
            'total_deductions' => $totalDeductions,
            'net_pay' => $netPay,
            'incorrect_leave_pay_refund' => $basicPayLeaveRefund,
            'basic_pay_refund_total' => $refundTotals['basic_pay'],
            'non_basic_pay_refund_total' => $refundTotals['non_basic_pay'],
        ]);
    }

    /**
     * Sum actual refund adjustments from the frozen payslip lines. Earning refunds are positive;
     * payroll recoveries are negative in the report so the figures show each type's net effect.
     *
     * @param  list<array<string, mixed>>  $earningLines
     * @param  list<array<string, mixed>>  $deductionLines
     * @return array{basic_pay:float,non_basic_pay:float}
     */
    private function refundTotalsByBasicPayConnection(array $earningLines, array $deductionLines): array
    {
        $totals = ['basic_pay' => 0.0, 'non_basic_pay' => 0.0];
        foreach ([[$earningLines, 1.0], [$deductionLines, -1.0]] as [$lines, $sign]) {
            foreach ($lines as $line) {
                if (! $this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                    continue;
                }
                $reason = $this->refundReasonFromLine($line);
                $isBasicPay = RefundRequest::isBasicPayConnectedRefundReason($reason);
                if (! $isBasicPay && $reason === null) {
                    $source = strtolower(trim((string) ($line['source'] ?? $line['category'] ?? '')));
                    $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));
                    $isBasicPay = in_array($source, ['basic_pay', 'paid_leave'], true)
                        || str_contains($component, 'refund_basic_pay')
                        || str_contains($component, 'refund_leave');
                }
                $bucket = $isBasicPay ? 'basic_pay' : 'non_basic_pay';
                $totals[$bucket] = round($totals[$bucket] + ($sign * $this->lineAmount($line)), 2);
            }
        }

        return $totals;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lineList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, fn ($line): bool => is_array($line)));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineAmount(array $line): float
    {
        foreach (['amount', 'resolved_amount', 'total_amount', 'value'] as $field) {
            if (array_key_exists($field, $line) && is_numeric($line[$field])) {
                return round(max(0.0, (float) $line[$field]), 2);
            }
        }

        return 0.0;
    }

    /**
     * Preserve each finalized deduction line as its own report column.
     * Stable line keys keep the same deduction aligned across employees.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{amounts:array<string, float>,labels:array<string, string>}
     */
    private function detailedDeductionAmounts(array $lines): array
    {
        $amounts = [];
        $labels = [];

        foreach ($lines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }

            $label = $this->deductionDetailLabel($line);
            $identity = trim((string) ($line['key'] ?? ''));
            if ($identity === '') {
                $identity = strtolower($label);
            }
            $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $identity), '_'));
            $key = 'deduction_'.($slug !== '' ? $slug : 'line');

            $amounts[$key] = round(($amounts[$key] ?? 0.0) + $amount, 2);
            $labels[$key] ??= $label;
        }

        return [
            'amounts' => $amounts,
            'labels' => $labels,
        ];
    }

    /** @return array{amounts:array<string,float>,labels:array<string,string>} */
    private function detailedOtherDeductionAmounts(array $lines): array
    {
        $amounts = [];
        $labels = [];
        foreach ($lines as $line) {
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0 || $this->deductionBucket($line) !== 'other_deductions') {
                continue;
            }
            $this->accumulateDetailedReportAmount($amounts, $labels, 'other_deduction', $this->deductionDetailLabel($line), $amount);
        }

        return ['amounts' => $amounts, 'labels' => $labels];
    }

    /** @param array<string,float> $amounts @param array<string,string> $labels */
    private function accumulateOtherEarningDetail(array &$amounts, array &$labels, array $line, float $amount): void
    {
        $label = $this->earningDetailLabel($line);
        $this->accumulateDetailedReportAmount($amounts, $labels, 'other_earning', $label, $amount);
    }

    /** @param array<string,float> $amounts @param array<string,string> $labels */
    private function accumulateDetailedReportAmount(
        array &$amounts,
        array &$labels,
        string $prefix,
        string $label,
        float $amount,
    ): void {
        if ($amount <= 0.0) {
            return;
        }
        $label = trim($label) !== '' ? trim($label) : 'Unclassified payroll item';
        $slug = Str::slug($label, '_');
        $key = $prefix.'_'.($slug !== '' ? $slug : 'unclassified');
        $amounts[$key] = round(($amounts[$key] ?? 0.0) + $amount, 2);
        $labels[$key] ??= $label;
    }

    /** @param array<string,mixed> $line */
    private function earningDetailLabel(array $line): string
    {
        $genericLabels = ['other', 'other earning', 'other earnings', 'earning', 'payroll adjustment'];
        foreach (['label', 'name', 'component_name', 'description', 'component_code', 'code', 'key'] as $field) {
            $label = trim((string) ($line[$field] ?? ''));
            $label = trim((string) preg_replace('/\s*\(employee\)\s*/i', '', $label));
            $label = trim((string) preg_replace('/\s*\(Remaining:.*$/i', '', $label));
            if ($label !== '' && ! in_array(mb_strtolower($label), $genericLabels, true)) {
                return $label;
            }
        }

        return 'Unclassified payroll earning';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function deductionDetailLabel(array $line): string
    {
        $genericLabels = ['other', 'other deduction', 'other deductions', 'deduction', 'payroll deduction'];
        foreach (['label', 'name', 'component_name', 'description', 'component_code', 'code', 'key'] as $field) {
            $label = trim((string) ($line[$field] ?? ''));
            if ($label !== '') {
                $label = trim((string) preg_replace('/\s*\(employee\)\s*/i', '', $label));
                $label = trim((string) preg_replace('/\s*\(Remaining:.*$/i', '', $label));
                if ($label !== '' && ! in_array(mb_strtolower($label), $genericLabels, true)) {
                    return $label;
                }
            }
        }

        return 'Unclassified payroll deduction';
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $categoryTotals
     */
    private function metricAmount(array $metrics, array $categoryTotals, string $metricKey, float $fallback, ?string $categoryKey = null): float
    {
        if (array_key_exists($metricKey, $metrics) && is_numeric($metrics[$metricKey])) {
            $amount = round(max(0.0, (float) $metrics[$metricKey]), 2);
            if ($amount > 0.004) {
                return $amount;
            }
        }

        $categoryKey ??= $metricKey;
        if (array_key_exists($categoryKey, $categoryTotals) && is_numeric($categoryTotals[$categoryKey])) {
            $amount = round(max(0.0, (float) $categoryTotals[$categoryKey]), 2);
            if ($amount > 0.004) {
                return $amount;
            }
        }

        return round($fallback, 2);
    }

    /**
     * Prefer normalized payslip-view line buckets over raw frozen metrics, which can misclassify
     * holiday pay as other earnings or fold refund lines into regular pay.
     *
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $categoryTotals
     */
    private function preferLineBucketAmount(
        float $bucketTotal,
        array $metrics,
        array $categoryTotals,
        string $metricKey,
        ?string $categoryKey = null,
    ): float {
        if ($bucketTotal > 0.004) {
            return round($bucketTotal, 2);
        }

        return $this->metricAmount($metrics, $categoryTotals, $metricKey, 0.0, $categoryKey);
    }

    /**
     * @param  array<string, float>  $earnings
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $metrics
     */
    private function reportGrossEarnings(array $earnings, array $summary, array $metrics): float
    {
        $fromBuckets = round(
            (float) ($earnings['regular_basic_pay'] ?? 0)
            + (float) ($earnings['overtime_pay'] ?? 0)
            + (float) ($earnings['night_differential'] ?? 0)
            + (float) ($earnings['other_earnings'] ?? 0)
            + (float) ($earnings['allowance'] ?? 0),
            2
        );
        $metricsGross = round(max(0.0, (float) ($metrics['gross_pay'] ?? 0)), 2);

        if (isset($summary['display_gross_pay']) && is_numeric($summary['display_gross_pay'])) {
            $displayGross = round(max(0.0, (float) $summary['display_gross_pay']), 2);
            if ($displayGross > 0.0001) {
                if (
                    $fromBuckets > 0.0001
                    && $metricsGross > 0.0001
                    && $displayGross > $fromBuckets + 0.015
                    && abs($fromBuckets - $metricsGross) <= 0.015
                ) {
                    return $fromBuckets;
                }

                return $displayGross;
            }
        }

        if ($fromBuckets > 0.0001) {
            return $fromBuckets;
        }

        return $metricsGross;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $metrics
     */
    private function reportNetPay(array $summary, float $grossEarnings, float $totalDeductions, array $metrics): float
    {
        if (isset($summary['display_net_pay']) && is_numeric($summary['display_net_pay'])) {
            return round((float) $summary['display_net_pay'], 2);
        }

        if ($grossEarnings > 0.0001) {
            return round($grossEarnings - $totalDeductions, 2);
        }

        return round((float) ($metrics['net_pay'] ?? 0), 2);
    }

    /**
     * New payroll export rolls Attendance Refund + Leave With Pay into Basic Pay. Already-finalized
     * payslips without {@see summary.payroll_report_v2} keep the legacy Basic Pay base only.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function usesPayrollReportV2BasicPayRollup(Payslip $payslip, array $snapshot): bool
    {
        if (! in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return true;
        }

        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];

        return ! empty($summary['payroll_report_v2']);
    }

    /**
     * @param  Collection<int, Payslip>  $payslips
     */
    private function payslipsUsePayrollReportV2BasicPayRollup(Collection $payslips): bool
    {
        foreach ($payslips as $payslip) {
            $snapshot = is_array($payslip->snapshot)
                ? $payslip->snapshot
                : (is_string($payslip->snapshot) ? json_decode($payslip->snapshot, true) : []);
            if (! $this->usesPayrollReportV2BasicPayRollup($payslip, is_array($snapshot) ? $snapshot : [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{key?:string,label?:string,subtitle?:string}  $column
     */
    private function excelColumnHeading(array $column): string
    {
        $label = (string) ($column['label'] ?? '');
        $subtitle = trim((string) ($column['subtitle'] ?? ''));
        if ($subtitle === '') {
            return $label;
        }

        return $label.' ('.$subtitle.')';
    }

    /**
     * Match payslip "Regular pay after reductions" in payroll reports. When present, this already
     * includes unworked holiday pay rolled into Regular pay. The fallback adds unworked pay only
     * when the attendance breakdown is unavailable.
     *
     * @param  array<string, mixed>  $summary
     */
    private function regularBasicPayForReport(array $summary, float $fallback): float
    {
        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        if (is_array($breakdown) && is_numeric($breakdown['regular_pay_after_reductions'] ?? null)) {
            return round(max(0.0, (float) $breakdown['regular_pay_after_reductions']), 2);
        }

        return round($fallback, 2);
    }

    /**
     * Finalized payslips may retain orphan refund lines that are not part of frozen gross_pay.
     *
     * @param  list<array<string, mixed>>  $earningLines
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $line
     */
    private function refundLineIncludedInFrozenPayslipGross(
        Payslip $payslip,
        array $earningLines,
        array $summary,
        array $line,
    ): bool {
        if (! in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return true;
        }

        $storedGross = round((float) ($payslip->gross_pay ?? 0), 2);
        if ($storedGross <= 0.0001) {
            return true;
        }

        $refundId = (int) data_get($line, 'metadata.refund_request_id', 0);
        if ($refundId <= 0) {
            return true;
        }

        $filtered = array_values(array_filter(
            $earningLines,
            fn ($candidate) => is_array($candidate)
                && (int) data_get($candidate, 'metadata.refund_request_id', 0) !== $refundId
        ));
        $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        $sumMethod = new \ReflectionMethod($this->payslipService, 'sumPayslipLineDisplayAmounts');
        $sumMethod->setAccessible(true);
        $grossWithout = round((float) $sumMethod->invoke(
            $this->payslipService,
            $filtered,
            $attendanceBreakdown
        ), 2);

        return abs($grossWithout - $storedGross) > 0.02;
    }

    /**
     * Route payroll-adjustment refund earnings to report columns.
     *
     * @param  array<string, mixed>  $line
     */
    private function refundEarningBucket(array $line): string
    {
        if ($this->refundReasonFromLine($line) === RefundRequest::REASON_SALARY_REFUND) {
            return 'salary_refund';
        }

        if ($this->isBasicPayLeaveRefundLine($line)) {
            return 'basic_pay_leave_refund';
        }

        if ($this->refundRoutesToBasicPayReport($line)) {
            return 'regular_basic_pay';
        }

        $reason = $this->refundReasonFromLine($line);
        if ($reason === RefundRequest::REASON_MISSING_HOLIDAY_PAY) {
            return 'other_earnings';
        }
        if ($reason !== null && in_array($reason, RefundRequest::HOLIDAY_PAY_REPORT_REASONS, true)) {
            return 'holiday_pay';
        }

        $source = strtolower(trim((string) ($line['source'] ?? $line['category'] ?? '')));
        $componentCode = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));

        $bySource = [
            'overtime_pay' => 'overtime_pay',
            'night_differential' => 'night_differential',
            'holiday_premium' => 'holiday_pay',
            'paid_leave' => 'paid_leave',
            'rest_day_worked_pay' => 'holiday_pay',
        ];
        if (isset($bySource[$source])) {
            return $bySource[$source];
        }

        if (str_contains($componentCode, 'refund_overtime')) {
            return 'overtime_pay';
        }
        if (str_contains($componentCode, 'refund_night')) {
            return 'night_differential';
        }
        if (str_contains($componentCode, 'refund_holiday') || str_contains($componentCode, 'refund_rest_day')) {
            return 'holiday_pay';
        }
        if (str_contains($componentCode, 'refund_leave')) {
            return 'paid_leave';
        }

        return 'other_earnings';
    }

    /** Incorrect Leave Pay is Basic Pay connected, including older payslip lines without a reason slug. */
    private function isBasicPayLeaveRefundLine(array $line): bool
    {
        if ($this->refundReasonFromLine($line) === RefundRequest::REASON_INCORRECT_LEAVE_PAY) {
            return true;
        }

        if ($this->refundReasonFromLine($line) !== null) {
            return false;
        }

        $source = strtolower(trim((string) ($line['source'] ?? $line['category'] ?? '')));
        $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));

        return $source === 'paid_leave' || str_contains($component, 'refund_leave_pay');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function refundRoutesToBasicPayReport(array $line): bool
    {
        $reason = $this->refundReasonFromLine($line);

        return $reason !== null
            && in_array($reason, RefundRequest::BASIC_PAY_REPORT_REASONS, true);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function refundReasonFromLine(array $line): ?string
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $reason = strtolower(trim((string) ($metadata['reason'] ?? $line['reason'] ?? '')));
        if ($reason !== '' && $reason !== 'null') {
            return $reason;
        }

        $label = trim((string) ($line['label'] ?? $line['name'] ?? ''));
        $separator = ' — ';
        $separatorPos = strpos($label, $separator);
        if ($separatorPos !== false) {
            $reasonLabel = trim(substr($label, $separatorPos + strlen($separator)));
            foreach (RefundRequest::reasonOptionsIncludingRetired() as $option) {
                if (strcasecmp($option['label'], $reasonLabel) === 0) {
                    return $option['value'];
                }
            }
        }

        foreach (RefundRequest::reasonOptionsIncludingRetired() as $option) {
            if (strcasecmp($option['label'], $label) === 0) {
                return $option['value'];
            }
        }

        return null;
    }

    /**
     * Refund lines are routed separately; strip them from frozen metrics used as report fallbacks.
     *
     * @param  array<string, mixed>  $metrics
     * @param  list<array<string, mixed>>  $earningLines
     * @return array<string, mixed>
     */
    private function metricsExcludingRefundAdjustments(array $metrics, array $earningLines): array
    {
        $categoryTotals = is_array($metrics['category_totals'] ?? null)
            ? $metrics['category_totals']
            : [];

        foreach ($earningLines as $line) {
            if (! $this->payslipService->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            $amount = $this->lineAmount($line);
            if ($amount <= 0.0) {
                continue;
            }
            $categoryKey = $this->refundMetricCategoryKey($line);
            if ($categoryKey === null || ! array_key_exists($categoryKey, $categoryTotals)) {
                continue;
            }
            $categoryTotals[$categoryKey] = round(max(0.0, (float) $categoryTotals[$categoryKey] - $amount), 2);
        }

        $adjusted = $metrics;
        $adjusted['category_totals'] = $categoryTotals;
        foreach (['regular_pay', 'holiday_pay', 'overtime_pay', 'night_differential', 'paid_leave', 'allowances'] as $metricKey) {
            if (! array_key_exists($metricKey, $adjusted)) {
                continue;
            }
            $categoryKey = $metricKey === 'allowances' ? 'allowance' : $metricKey;
            if (array_key_exists($categoryKey, $categoryTotals)) {
                $adjusted[$metricKey] = round(max(0.0, (float) $categoryTotals[$categoryKey]), 2);
            }
        }

        return $adjusted;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function refundMetricCategoryKey(array $line): ?string
    {
        $reason = $this->refundReasonFromLine($line);
        if ($reason !== null && in_array($reason, RefundRequest::HOLIDAY_PAY_REPORT_REASONS, true)) {
            return 'holiday_pay';
        }

        $category = strtolower(trim((string) ($line['category'] ?? '')));
        if ($category === 'basic_pay') {
            return 'regular_pay';
        }
        if ($category !== '') {
            return $category;
        }

        $componentCode = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));
        if (str_contains($componentCode, 'refund_overtime')) {
            return 'overtime_pay';
        }
        if (str_contains($componentCode, 'refund_night')) {
            return 'night_differential';
        }
        if (str_contains($componentCode, 'refund_holiday') || str_contains($componentCode, 'refund_rest_day')) {
            return 'holiday_pay';
        }
        if (str_contains($componentCode, 'refund_leave')) {
            return 'paid_leave';
        }
        if (str_contains($componentCode, 'refund_basic')) {
            return 'regular_pay';
        }

        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));
        if (str_contains($label, 'overtime')) {
            return 'overtime_pay';
        }
        if (str_contains($label, 'night')) {
            return 'night_differential';
        }
        if (str_contains($label, 'holiday') || str_contains($label, 'rest day') || str_contains($label, 'rest-day')) {
            return 'holiday_pay';
        }
        if (str_contains($label, 'leave')) {
            return 'paid_leave';
        }

        return 'other_earning';
    }

    /**
     * Special non-working and rest-day statutory increments (30%) belong in Other, not Holiday.
     *
     * @param  array<string, mixed>  $line
     */
    private function reportThirtyPercentPremiumLine(array $line): bool
    {
        if ($this->payslipService->isRestDayWorkedPremiumLine($line)) {
            return true;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));
        if (
            str_contains($componentCode, 'SPECIAL')
            && str_contains($componentCode, 'WORKED')
            && ! str_contains($componentCode, 'RESTDAY')
        ) {
            return true;
        }

        if (str_contains($label, '30% additional')) {
            return true;
        }

        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $multiplier = (float) ($metadata['multiplier'] ?? 0);

        return $multiplier >= 1.29 && $multiplier <= 1.31;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function earningBucket(array $line): string
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $componentCode = strtolower(trim((string) ($line['component_code'] ?? '')));
        if ($this->payslipService->isPayrollAdjustmentRefundLine($line)) {
            return $this->refundEarningBucket($line);
        }
        if (str_starts_with($key, 'refund_') || str_contains($componentCode, 'refund_')) {
            return $this->refundEarningBucket($line);
        }

        $text = $this->lineSearchText($line);
        if (str_contains($text, 'holiday') || str_contains($componentCode, 'holiday')) {
            return 'holiday_pay';
        }
        if (str_contains($text, 'allowance')) {
            return 'allowance';
        }
        if (str_contains($text, 'overtime') || str_contains($text, 'ot_pay') || preg_match('/\bot\b/', $text)) {
            return 'overtime_pay';
        }
        if (str_contains($text, 'night') || str_contains($text, 'nd_pay') || str_contains($text, 'night_diff')) {
            return 'night_differential';
        }
        if (str_contains($text, 'paid_leave') || str_contains($text, 'paid leave') || str_contains($text, 'leave adjustment') || str_contains($text, 'leave adjustments')) {
            return 'paid_leave';
        }
        if (str_contains($text, 'regular') || str_contains($text, 'basic')) {
            return 'regular_basic_pay';
        }

        return 'other_earnings';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function deductionBucket(array $line): string
    {
        return PayslipGovernmentDeductionBuckets::payrollReportBucket($line) ?? 'other_deductions';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineSearchText(array $line): string
    {
        return strtolower(trim(implode(' ', array_filter([
            (string) ($line['category'] ?? ''),
            (string) ($line['component'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['code'] ?? ''),
            (string) ($line['key'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
            (string) ($line['component_name'] ?? ''),
            (string) ($line['description'] ?? ''),
            (string) ($line['source_type'] ?? ''),
            (string) ($line['calculation_standard'] ?? ''),
            (string) ($line['type'] ?? ''),
        ]))));
    }

    private function logoLocalPath(Company $company): ?string
    {
        $logoRaw = is_string($company->logo ?? null) ? trim((string) $company->logo) : '';
        if ($logoRaw === '') {
            return null;
        }

        $normalized = ltrim($logoRaw, '/');
        if (str_starts_with($normalized, 'storage/')) {
            $normalized = ltrim(substr($normalized, strlen('storage/')), '/');
        }

        $candidate = storage_path('app/public/'.$normalized);
        if (! is_file($candidate)) {
            Log::info('Payroll Report logo file missing', [
                'company_id' => (int) $company->id,
                'logo' => $logoRaw,
            ]);

            return null;
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isConsultantBasicPayReportLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $code = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));

        return str_starts_with($key, 'consultant_basic')
            || str_starts_with($key, 'consultant:basic')
            || $code === 'BASIC_SALARY'
            || str_contains($code, 'BASIC_SALARY')
            || $label === 'basic pay'
            || $label === 'basic salary';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    /**
     * Consultant payroll batch runs include attendance-driven consultants (no work, no pay).
     * Those rows follow the regular payslip/report basic-pay path, not flat Basic Salary.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     */
    private function usesAttendanceDrivenPayrollReport(?User $employee, array $summary, array $snapshot): bool
    {
        if ($this->payslipService->isConsultantNoWorkNoPaySnapshot($snapshot, $summary)) {
            return true;
        }

        if (! $this->isConsultantRow($employee, $summary)) {
            return true;
        }

        return ! empty($summary['consultant_no_work_no_pay']);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function isConsultantRow(?User $employee, array $summary): bool
    {
        if (! empty($summary['consultant_fixed_payroll'])) {
            return true;
        }
        foreach (['employment_status', 'employment_type'] as $key) {
            $value = strtolower(trim(str_replace(['-', ' '], '_', (string) ($summary[$key] ?? ''))));
            if ($value === 'consultant') {
                return true;
            }
        }
        if (! $employee instanceof User) {
            return false;
        }
        $status = strtolower(trim(str_replace(['-', ' '], '_', (string) ($employee->employment_status ?? ''))));
        $type = strtolower(trim(str_replace(['-', ' '], '_', (string) ($employee->employment_type ?? ''))));

        return $status === 'consultant' || $type === 'consultant';
    }

    private function resolvePayslipCompanyName(Payslip $payslip): string
    {
        $company = $payslip->company;
        if ($company instanceof Company) {
            $name = trim((string) $company->name);
            if ($name !== '') {
                return $name;
            }
        }

        $employee = $payslip->employee;
        if ($employee instanceof User) {
            $employeeCompany = $employee->company;
            if ($employeeCompany instanceof Company) {
                $name = trim((string) $employeeCompany->name);
                if ($name !== '') {
                    return $name;
                }
            }

            $effectiveCompanyId = $employee->getEffectiveCompanyId();
            if ($effectiveCompanyId) {
                $resolved = Company::query()->find($effectiveCompanyId);
                if ($resolved instanceof Company) {
                    $name = trim((string) $resolved->name);
                    if ($name !== '') {
                        return $name;
                    }
                }
            }
        }

        return '—';
    }

    private function filename(Company $company, PayrollBatchRun $run, bool $deductionOnly = false): string
    {
        return $this->reportBasename($company, $run, $deductionOnly, 'pdf');
    }

    private function excelFilename(Company $company, PayrollBatchRun $run, bool $deductionOnly = false): string
    {
        return $this->reportBasename($company, $run, $deductionOnly, 'xlsx');
    }

    private function reportBasename(Company $company, PayrollBatchRun $run, bool $deductionOnly, string $extension): string
    {
        $companyName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $company->name) ?: 'Company';
        $start = $run->pay_period_start?->format('Ymd') ?? 'period';
        $end = $run->pay_period_end?->format('Ymd') ?? 'end';
        $prefix = $deductionOnly ? 'Payroll_Deductions_Report' : 'Payroll_Report';

        return "{$prefix}_{$companyName}_{$start}_{$end}_Run_{$run->id}.{$extension}";
    }

    private function runFilename(PayrollBatchRun $run, bool $deductionOnly = false): string
    {
        $module = match (strtolower(trim((string) ($run->payroll_module ?? '')))) {
            PayrollBatchRun::MODULE_EXECOM => 'EXECOM',
            PayrollBatchRun::MODULE_CONSULTANT => 'Consultant',
            default => 'Payroll',
        };
        $start = $run->pay_period_start?->format('Ymd') ?? 'period';
        $end = $run->pay_period_end?->format('Ymd') ?? 'end';

        $prefix = $deductionOnly ? 'Payroll_Deductions_Report' : 'Payroll_Report';

        return "{$prefix}_{$module}_All_Companies_{$start}_{$end}_Run_{$run->id}.pdf";
    }
}
