<?php

namespace App\Services;

use App\Models\DeductionType;
use App\Models\PayComponent;
use App\Models\PayrollBatchRun;
use App\Models\PayrollLine;
use App\Models\Payslip;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Finalized-only deduction alphalist read model and Excel export.
 *
 * The frozen payroll line is the source of truth: active loan balances and
 * configured installments must never be substituted for what was withheld.
 */
final class DeductionAlphalistService
{
    public const CATEGORY_FAMES = 'FAMES';

    public const CATEGORY_LENDING = 'LENDING';

    public const CATEGORY_AWIC = 'AWIC';

    /** @var list<string> */
    public const CATEGORIES = [
        self::CATEGORY_FAMES,
        self::CATEGORY_LENDING,
        self::CATEGORY_AWIC,
    ];

    private const CACHE_VERSION_KEY = 'payroll:deduction-alphalist:version:v2';

    private const CACHE_TTL_SECONDS = 300;

    /**
     * Finalized lines and employee-deduction assignments can change the data
     * this report reads. A versioned key makes all cutoff/category entries stale
     * without a wildcard cache delete.
     */
    public static function invalidateCache(): void
    {
        Cache::add(self::CACHE_VERSION_KEY, 1);
        Cache::increment(self::CACHE_VERSION_KEY);
    }

    /**
     * @return list<array{key:string,from_date:string,to_date:string,company_count:int}>
     */
    public function listFinalizedCutoffs(): array
    {
        return Cache::remember($this->cacheKey('cutoffs'), self::CACHE_TTL_SECONDS, function (): array {
            $runs = PayrollBatchRun::query()
                ->where('status', PayrollBatchRun::STATUS_FINALIZED)
                ->whereNotNull('pay_period_start')
                ->whereNotNull('pay_period_end')
                ->orderByDesc('pay_period_end')
                ->orderByDesc('pay_period_start')
                ->get(['pay_period_start', 'pay_period_end', 'company_id']);

            /** @var array<string, array{from_date:string,to_date:string,company_ids:array<int, true>}> $grouped */
            $grouped = [];
            foreach ($runs as $run) {
                $fromDate = $run->pay_period_start?->toDateString();
                $toDate = $run->pay_period_end?->toDateString();
                if ($fromDate === null || $toDate === null) {
                    continue;
                }

                $key = $fromDate.'|'.$toDate;
                if (! isset($grouped[$key])) {
                    $grouped[$key] = [
                        'from_date' => $fromDate,
                        'to_date' => $toDate,
                        'company_ids' => [],
                    ];
                }

                if ($run->company_id !== null && (int) $run->company_id > 0) {
                    $grouped[$key]['company_ids'][(int) $run->company_id] = true;
                }
            }

            return array_values(array_map(
                static fn (array $cutoff): array => [
                    'key' => $cutoff['from_date'].'|'.$cutoff['to_date'],
                    'from_date' => $cutoff['from_date'],
                    'to_date' => $cutoff['to_date'],
                    'company_count' => count($cutoff['company_ids']),
                ],
                $grouped
            ));
        });
    }

    /**
     * @return array{
     *   category:string,
     *   from_date:string,
     *   to_date:string,
     *   cutoff_label:string,
     *   employees:list<array{row_key:string,employee_id:int,full_name:string,company_name:string,loan_name:string,total_deduction:string}>,
     *   employee_count:int,
     *   loan_count:int,
     *   grand_total:string
     * }
     */
    public function report(string $category, string $fromDate, string $toDate): array
    {
        $category = $this->normalizeCategory($category);
        [$fromDate, $toDate] = $this->normalizeCutoff($fromDate, $toDate);

        return Cache::remember(
            $this->cacheKey('report:'.$category.':'.$fromDate.':'.$toDate),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->buildReport($category, $fromDate, $toDate),
        );
    }

    /**
     * @return array{filename:string,employee_count:int,write:callable(): void}
     */
    public function xlsx(string $category, string $fromDate, string $toDate): array
    {
        $report = $this->report($category, $fromDate, $toDate);

        return [
            'filename' => sprintf(
                '%s_ALPHALIST_%s_%s.xlsx',
                $report['category'],
                $report['from_date'],
                $report['to_date'],
            ),
            'employee_count' => $report['employee_count'],
            'write' => function () use ($report): void {
                $this->writeSpreadsheet($report);
            },
        ];
    }

    /**
     * @return array{
     *   category:string,
     *   from_date:string,
     *   to_date:string,
     *   cutoff_label:string,
     *   employees:list<array{row_key:string,employee_id:int,full_name:string,company_name:string,loan_name:string,total_deduction:string}>,
     *   employee_count:int,
     *   loan_count:int,
     *   grand_total:string
     * }
     */
    private function buildReport(string $category, string $fromDate, string $toDate): array
    {
        $context = $this->categoryContext($category);
        // Start at the selected cutoff so the existing batch/employee/line indexes
        // constrain the historical line scan before category matching in PHP.
        $transactions = DB::table('payroll_batch_runs as batch')
            ->join('payroll_employees as payroll_employee', 'payroll_employee.payroll_batch_run_id', '=', 'batch.id')
            ->join('payroll_lines as line', 'line.payroll_employee_id', '=', 'payroll_employee.id')
            ->join('payslips as payslip', 'payslip.id', '=', 'line.payslip_id')
            ->join('users as employee', 'employee.id', '=', 'payroll_employee.user_id')
            ->leftJoin('companies as payroll_company', 'payroll_company.id', '=', 'payroll_employee.company_id')
            ->leftJoin('companies as payslip_company', 'payslip_company.id', '=', 'payslip.company_id')
            ->leftJoin('companies as employee_company', 'employee_company.id', '=', 'employee.company_id')
            ->where('line.type', PayrollLine::TYPE_DEDUCTION)
            ->where('batch.status', PayrollBatchRun::STATUS_FINALIZED)
            ->whereIn('payslip.status', Payslip::lockingStatuses())
            ->whereDate('batch.pay_period_start', $fromDate)
            ->whereDate('batch.pay_period_end', $toDate)
            // Legacy finalizations preserve their payroll employee and line rows
            // with a "draft" status. The finalized batch and locked payslip are
            // the authoritative finalization boundary for this report.
            ->orderBy('line.id')
            ->get([
                'line.id as transaction_id',
                'line.line_key',
                'line.component_code',
                'line.component_name',
                'line.source_type',
                'line.source_id',
                'line.amount',
                'line.metadata',
                'payroll_employee.user_id as employee_id',
                'employee.name as legacy_name',
                'employee.first_name',
                'employee.middle_name',
                'employee.last_name',
                'employee.suffix',
                'payroll_company.name as payroll_company_name',
                'payslip_company.name as payslip_company_name',
                'employee_company.name as employee_company_name',
            ]);

        /** @var array<string, array{row_key:string,loan_key:string,loan_name:string,employee_id:int,legacy_name:string,first_name:string,middle_name:string,last_name:string,suffix:string,company_name:string,total_cents:int}> $loanEntries */
        $loanEntries = [];
        /** @var array<int, true> $seenTransactionIds */
        $seenTransactionIds = [];

        foreach ($transactions as $transaction) {
            $transactionId = (int) $transaction->transaction_id;
            if ($transactionId <= 0 || isset($seenTransactionIds[$transactionId])) {
                continue;
            }
            $seenTransactionIds[$transactionId] = true;

            $metadata = $this->decodeMetadata($transaction->metadata);
            $amountCents = $this->decimalToCents($transaction->amount);
            if ($amountCents === 0
                || $this->isExcludedTransaction($metadata, $amountCents)
                || ! $this->matchesCategory($transaction, $metadata, $category, $context)) {
                continue;
            }

            $employeeId = (int) $transaction->employee_id;
            if ($employeeId <= 0) {
                continue;
            }

            $loan = $this->resolveLoanDetail($transaction, $metadata, $context);
            $entryKey = $employeeId.'|'.$loan['key'];
            if (! isset($loanEntries[$entryKey])) {
                $loanEntries[$entryKey] = [
                    'row_key' => $entryKey,
                    'loan_key' => $loan['key'],
                    'loan_name' => $loan['name'],
                    'employee_id' => $employeeId,
                    'legacy_name' => trim((string) $transaction->legacy_name),
                    'first_name' => trim((string) $transaction->first_name),
                    'middle_name' => trim((string) $transaction->middle_name),
                    'last_name' => trim((string) $transaction->last_name),
                    'suffix' => trim((string) $transaction->suffix),
                    // PayrollEmployee captures the organization at finalization; only legacy rows fall back.
                    'company_name' => $this->resolveCompanyName($transaction),
                    'total_cents' => 0,
                ];
            }

            $loanEntries[$entryKey]['total_cents'] += $amountCents;
        }

        $loanEntries = array_filter(
            $loanEntries,
            static fn (array $entry): bool => $entry['total_cents'] > 0,
        );
        uasort($loanEntries, fn (array $left, array $right): int => $this->compareLoanEntries($left, $right));

        $grandTotalCents = 0;
        $employeeIds = [];
        $rows = [];
        foreach ($loanEntries as $entry) {
            $grandTotalCents += $entry['total_cents'];
            $employeeIds[$entry['employee_id']] = true;
            $rows[] = [
                'row_key' => $entry['row_key'],
                'employee_id' => $entry['employee_id'],
                'full_name' => $this->formatEmployeeName($entry),
                'company_name' => $entry['company_name'] !== '' ? $entry['company_name'] : 'Unassigned',
                'loan_name' => $entry['loan_name'],
                'total_deduction' => $this->centsToDecimal($entry['total_cents']),
            ];
        }

        return [
            'category' => $category,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'cutoff_label' => $this->formatCutoffLabel($fromDate, $toDate),
            'employees' => $rows,
            'employee_count' => count($employeeIds),
            'loan_count' => count($rows),
            'grand_total' => $this->centsToDecimal($grandTotalCents),
        ];
    }

    /**
     * @return array{component_ids:array<int, true>,component_names:array<int, string>,deduction_type_ids:array<int, true>,deduction_type_names:array<int, string>}
     */
    private function categoryContext(string $category): array
    {
        $prefix = $category.'%';
        $components = PayComponent::withTrashed()
            ->where('type', PayComponent::TYPE_DEDUCTION)
            ->where(function ($query) use ($prefix): void {
                $query
                    ->whereRaw("UPPER(COALESCE(code, '')) LIKE ?", [$prefix])
                    ->orWhereRaw("UPPER(COALESCE(name, '')) LIKE ?", [$prefix]);
            })
            ->get(['id', 'name']);
        $componentIds = $components
            ->mapWithKeys(static fn (PayComponent $component): array => [(int) $component->id => true])
            ->all();
        $componentNames = $components
            ->mapWithKeys(static fn (PayComponent $component): array => [(int) $component->id => trim((string) $component->name)])
            ->all();

        $deductionTypes = DeductionType::query()
            ->where(function ($query) use ($prefix): void {
                $query
                    ->whereRaw("UPPER(COALESCE(name, '')) LIKE ?", [$prefix])
                    ->orWhereRaw("UPPER(COALESCE(slug, '')) LIKE ?", [$prefix]);
            })
            ->get(['id', 'name']);
        $deductionTypeIds = $deductionTypes
            ->mapWithKeys(static fn (DeductionType $type): array => [(int) $type->id => true])
            ->all();
        $deductionTypeNames = $deductionTypes
            ->mapWithKeys(static fn (DeductionType $type): array => [(int) $type->id => trim((string) $type->name)])
            ->all();

        return [
            'component_ids' => $componentIds,
            'component_names' => $componentNames,
            'deduction_type_ids' => $deductionTypeIds,
            'deduction_type_names' => $deductionTypeNames,
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array{component_ids:array<int, true>,component_names:array<int, string>,deduction_type_ids:array<int, true>,deduction_type_names:array<int, string>}  $context
     */
    private function matchesCategory(object $transaction, array $metadata, string $category, array $context): bool
    {
        foreach ([$transaction->component_code, $transaction->component_name, $transaction->line_key] as $value) {
            if ($this->startsWithCategory((string) $value, $category)) {
                return true;
            }
        }

        if (strtolower(trim((string) $transaction->source_type)) === 'pay_component'
            && isset($context['component_ids'][(int) $transaction->source_id])) {
            return true;
        }

        if (isset($context['deduction_type_ids'][(int) ($metadata['deduction_type_id'] ?? 0)])) {
            return true;
        }

        foreach (['deduction_type_name', 'deduction_type_slug', 'deduction_category'] as $key) {
            if ($this->startsWithCategory((string) ($metadata[$key] ?? ''), $category)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep distinct employee loans on separate alphalist rows while still
     * combining duplicate transaction rows for the same underlying loan.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array{component_ids:array<int, true>,component_names:array<int, string>,deduction_type_ids:array<int, true>,deduction_type_names:array<int, string>}  $context
     * @return array{key:string,name:string}
     */
    private function resolveLoanDetail(object $transaction, array $metadata, array $context): array
    {
        foreach ([
            'employee_deduction_id' => 'employee_deduction',
            'loan_request_id' => 'loan_request',
            'loan_id' => 'loan',
            'deduction_id' => 'deduction',
        ] as $metadataKey => $prefix) {
            $id = (int) ($metadata[$metadataKey] ?? 0);
            if ($id > 0) {
                return [
                    'key' => $prefix.':'.$id,
                    'name' => $this->resolveLoanName($transaction, $metadata, $context),
                ];
            }
        }

        $sourceType = strtolower(trim((string) $transaction->source_type));
        $sourceId = (int) $transaction->source_id;
        if ($sourceType !== '' && $sourceId > 0) {
            return [
                'key' => $sourceType.':'.$sourceId,
                'name' => $this->resolveLoanName($transaction, $metadata, $context),
            ];
        }

        $componentId = (int) ($metadata['pay_component_id'] ?? 0);
        if ($componentId > 0) {
            return [
                'key' => 'pay_component:'.$componentId,
                'name' => $this->resolveLoanName($transaction, $metadata, $context),
            ];
        }

        $componentCode = strtoupper(trim((string) $transaction->component_code));
        if ($componentCode !== '') {
            return [
                'key' => 'component_code:'.$componentCode,
                'name' => $this->resolveLoanName($transaction, $metadata, $context),
            ];
        }

        $lineKey = strtoupper(trim((string) $transaction->line_key));

        return [
            'key' => $lineKey !== '' ? 'line_key:'.$lineKey : 'transaction:'.(int) $transaction->transaction_id,
            'name' => $this->resolveLoanName($transaction, $metadata, $context),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array{component_ids:array<int, true>,component_names:array<int, string>,deduction_type_ids:array<int, true>,deduction_type_names:array<int, string>}  $context
     */
    private function resolveLoanName(object $transaction, array $metadata, array $context): string
    {
        foreach (['loan_name', 'loan_type_name', 'deduction_name', 'deduction_type_name'] as $key) {
            $value = trim((string) ($metadata[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        $componentName = trim((string) $transaction->component_name);
        if ($componentName !== '' && ! preg_match('/^EMP(?:LOYEE)?[ _-]?DED(?:UCTION)?(?:[ _-]|$)/i', $componentName)) {
            return $componentName;
        }

        $deductionTypeId = (int) ($metadata['deduction_type_id'] ?? 0);
        $deductionTypeName = trim((string) ($context['deduction_type_names'][$deductionTypeId] ?? ''));
        if ($deductionTypeName !== '') {
            return $deductionTypeName;
        }

        $componentId = (int) ($metadata['pay_component_id'] ?? 0);
        if ($componentId <= 0 && strtolower(trim((string) $transaction->source_type)) === 'pay_component') {
            $componentId = (int) $transaction->source_id;
        }
        $configuredComponentName = trim((string) ($context['component_names'][$componentId] ?? ''));
        if ($configuredComponentName !== '') {
            return $configuredComponentName;
        }

        foreach ([$componentName, $transaction->component_code, $transaction->line_key] as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return 'Unspecified loan';
    }

    /** @param array<string, mixed> $metadata */
    private function isExcludedTransaction(array $metadata, int $amountCents): bool
    {
        $status = strtolower(trim((string) (
            $metadata['transaction_status']
            ?? $metadata['status']
            ?? ''
        )));
        if (in_array($status, ['cancelled', 'canceled', 'voided'], true)
            || (bool) ($metadata['is_cancelled'] ?? false)
            || (bool) ($metadata['is_canceled'] ?? false)
            || (bool) ($metadata['is_voided'] ?? false)) {
            return true;
        }

        // A negative finalized reversal offsets its original line. A positive row explicitly
        // marked reversed is not an amount actually withheld and must not be counted.
        $reversed = in_array($status, ['reversed', 'reversal'], true)
            || (bool) ($metadata['is_reversed'] ?? false);

        return $reversed && $amountCents >= 0;
    }

    private function startsWithCategory(string $value, string $category): bool
    {
        $value = strtoupper(trim($value));
        if ($value === '') {
            return false;
        }

        return preg_match('/^'.preg_quote($category, '/').'(?=$|[^A-Z0-9])/', $value) === 1;
    }

    /** @return array<string, mixed> */
    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }
        if (! is_string($metadata) || trim($metadata) === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function resolveCompanyName(object $transaction): string
    {
        foreach ([
            $transaction->payroll_company_name ?? null,
            $transaction->payslip_company_name ?? null,
            $transaction->employee_company_name ?? null,
        ] as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                return $name;
            }
        }

        return '';
    }

    /**
     * @param array{last_name:string,first_name:string,middle_name:string,legacy_name:string,employee_id:int} $left
     * @param array{last_name:string,first_name:string,middle_name:string,legacy_name:string,employee_id:int} $right
     */
    private function compareEmployees(array $left, array $right): int
    {
        foreach (['last_name', 'first_name', 'middle_name'] as $field) {
            $comparison = strcasecmp($left[$field], $right[$field]);
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        $comparison = strcasecmp($left['legacy_name'], $right['legacy_name']);

        return $comparison !== 0 ? $comparison : $left['employee_id'] <=> $right['employee_id'];
    }

    /**
     * @param array{loan_key:string,loan_name:string,last_name:string,first_name:string,middle_name:string,legacy_name:string,employee_id:int} $left
     * @param array{loan_key:string,loan_name:string,last_name:string,first_name:string,middle_name:string,legacy_name:string,employee_id:int} $right
     */
    private function compareLoanEntries(array $left, array $right): int
    {
        $employeeComparison = $this->compareEmployees($left, $right);
        if ($employeeComparison !== 0) {
            return $employeeComparison;
        }

        $loanComparison = strcasecmp($left['loan_name'], $right['loan_name']);

        return $loanComparison !== 0 ? $loanComparison : strcasecmp($left['loan_key'], $right['loan_key']);
    }

    /** @param array{legacy_name:string,first_name:string,middle_name:string,last_name:string,suffix:string} $employee */
    private function formatEmployeeName(array $employee): string
    {
        $middle = trim($employee['middle_name']);
        $middleInitial = $middle !== '' ? mb_substr($middle, 0, 1).'.' : '';
        $given = trim(implode(' ', array_filter([$employee['first_name'], $middleInitial])));
        $name = trim(implode(', ', array_filter([$employee['last_name'], $given])));
        if ($name === '') {
            $name = $employee['legacy_name'];
        }
        if ($name !== '' && $employee['suffix'] !== '') {
            $name .= ' '.$employee['suffix'];
        }

        return $name !== '' ? $name : 'Employee #'.$employee['employee_id'];
    }

    private function normalizeCategory(string $category): string
    {
        $category = strtoupper(trim($category));
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Unsupported deduction category.');
        }

        return $category;
    }

    /** @return array{0:string,1:string} */
    private function normalizeCutoff(string $fromDate, string $toDate): array
    {
        try {
            $from = CarbonImmutable::parse($fromDate)->startOfDay();
            $to = CarbonImmutable::parse($toDate)->startOfDay();
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('A valid payroll cutoff is required.', previous: $exception);
        }

        if ($to->lessThan($from)) {
            throw new InvalidArgumentException('The payroll cutoff end date must not precede its start date.');
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private function formatCutoffLabel(string $fromDate, string $toDate): string
    {
        $from = CarbonImmutable::parse($fromDate);
        $to = CarbonImmutable::parse($toDate);
        if ($from->isSameDay($to)) {
            return $from->format('F j, Y');
        }
        if ($from->isSameMonth($to)) {
            return $from->format('F j').'–'.$to->format('j, Y');
        }
        if ($from->isSameYear($to)) {
            return $from->format('F j').'–'.$to->format('F j, Y');
        }

        return $from->format('F j, Y').'–'.$to->format('F j, Y');
    }

    private function cacheKey(string $suffix): string
    {
        $version = max(1, (int) Cache::get(self::CACHE_VERSION_KEY, 1));

        return 'payroll:deduction-alphalist:v'.$version.':'.$suffix;
    }

    private function decimalToCents(mixed $amount): int
    {
        $amount = trim((string) $amount);
        if ($amount === '' || ! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $amount, $matches)) {
            return 0;
        }

        $fraction = str_pad(substr((string) ($matches[3] ?? ''), 0, 2), 2, '0');
        $cents = ((int) $matches[2] * 100) + (int) $fraction;

        return $matches[1] === '-' ? -$cents : $cents;
    }

    private function centsToDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param array{
     *   category:string,
     *   from_date:string,
     *   to_date:string,
     *   cutoff_label:string,
     *   employees:list<array{employee_id:int,full_name:string,company_name:string,total_deduction:string}>,
     *   employee_count:int,
     *   grand_total:string
     * } $report
     */
    private function writeSpreadsheet(array $report): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator((string) config('app.name', 'AGCTEK HRIS'))
            ->setTitle($report['category'].' Deduction Alphalist');

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr($report['category'].' Alphalist', 0, 31));
        $sheet->mergeCells('A1:D1');
        $sheet->mergeCells('A2:D2');
        $sheet->setCellValue('A1', $report['category'].' DEDUCTION ALPHALIST');
        $sheet->setCellValue('A2', $report['cutoff_label']);
        $sheet->fromArray(['Full Name', 'Company', 'Loan', 'Total '.$report['category']], null, 'A4');

        $sheet->getStyle('A1:D1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('FF1F1F1F'));
        $sheet->getStyle('A1:D2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A2:D2')->getFont()->setItalic(true)->setSize(10);
        $sheet->getStyle('A4:D4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => 'E86F13']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '1F1F1F']]],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->getColumnDimension('B')->setWidth(30);
        $sheet->getColumnDimension('C')->setWidth(38);
        $sheet->getColumnDimension('D')->setWidth(20);

        $dataStartRow = 5;
        $currentRow = $dataStartRow;
        foreach ($report['employees'] as $employee) {
            $sheet->setCellValue('A'.$currentRow, $employee['full_name']);
            $sheet->setCellValue('B'.$currentRow, $employee['company_name']);
            $sheet->setCellValue('C'.$currentRow, $employee['loan_name']);
            $sheet->setCellValue('D'.$currentRow, $this->decimalToCents($employee['total_deduction']) / 100);
            $currentRow++;
        }

        $lastDataRow = $currentRow - 1;
        $grandTotalRow = $currentRow;
        $sheet->setCellValue('A'.$grandTotalRow, 'GRAND TOTAL');
        $sheet->setCellValue('D'.$grandTotalRow, $lastDataRow >= $dataStartRow
            ? '=SUM(D'.$dataStartRow.':D'.$lastDataRow.')'
            : '=0');
        $sheet->getStyle('A'.$grandTotalRow.':D'.$grandTotalRow)->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => 'FFF0E4']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '1F1F1F']]],
        ]);

        $countRow = $grandTotalRow + 2;
        $sheet->mergeCells('A'.$countRow.':D'.$countRow);
        $sheet->setCellValue('A'.$countRow, 'Total employees: '.$report['employee_count'].' | Loan entries: '.$report['loan_count']);
        $sheet->getStyle('A'.$countRow)->getFont()->setBold(true);

        $tableEndRow = max($grandTotalRow, $dataStartRow);
        $sheet->getStyle('A'.$dataStartRow.':D'.$tableEndRow)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_HAIR)
            ->setColor(new Color('FFD1D5DB'));
        $sheet->getStyle('D'.$dataStartRow.':D'.$grandTotalRow)->getNumberFormat()
            ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
        $sheet->getStyle('D'.$dataStartRow.':D'.$grandTotalRow)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->freezePane('A5');
        $sheet->setAutoFilter('A4:D4');
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageMargins()->setTop(0.5)->setRight(0.35)->setLeft(0.35)->setBottom(0.5);
        $sheet->getPageSetup()->setPrintArea('A1:D'.$countRow);

        try {
            (new Xlsx($spreadsheet))->save('php://output');
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }
}
