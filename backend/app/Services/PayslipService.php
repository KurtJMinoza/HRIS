<?php

namespace App\Services;

use App\Contracts\PayrollBulkComputation;
use App\Enums\EmploymentStatus;
use App\Models\Company;
use App\Models\DeductionScheduleSetting;
use App\Models\EmployeeGovernmentIdDocument;
use App\Models\ExecomEmployeeProfile;
use App\Models\ExecomPayrollSetting;
use App\Models\EmploymentPayrollSetting;
use App\Models\PayCycle;
use App\Models\PayrollBatchRun;
use App\Models\PayrollEmployee;
use App\Models\PayrollLine;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\RefundRequest;
use App\Models\ThirteenthMonthSetting;
use App\Models\User;
use App\Support\BulkPayrollDraftContext;
use App\Support\PayslipGovernmentDeductionBuckets;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\Tcpdf\Fpdi;
use Spatie\Browsershot\Browsershot;
use Throwable;

/**
 * Payslip generation — single pipeline from HR master data to PDF.
 *
 * Integration chain (all reads flow through {@see PayrollComputationService::computeEmployeePayroll}):
 * - **Pay components & assignments** — resolved inside {@see PayrollCalculatorService} / rules engine from employee compensation.
 * - **Automated deductions & loans** — {@see DeductionApplicationService} / loan amortization in payroll calculator snapshot (`summary`).
 * - **Government deductions (SSS, PhilHealth, Pag-IBIG, WHT)** — {@see PayrollCalculatorService} statutory split; schedule alignment via {@see DeductionScheduleService}.
 * - **Pay cycles & cut-offs** — {@see PayCycleService::resolveForUser} / {@see PayCycleService::buildCyclePreview}; dates drive the `$from`–`to` window passed to daily computation.
 * - **Schedules & attendance** — {@see PayrollComputationService} uses {@see ScheduleRateService}, attendance logs, holidays, OT/ND per day (same engine as Admin Daily Computation).
 * - **Daily computation** — never recomputed differently for payslip; one `computeEmployeePayroll()` call per period builds `snapshot.summary` stored on the payslip.
 *
 * Self-service: persisted payslips are listed under {@see \App\Http\Controllers\EmployeePayslipController} (own `user_id` only).
 *
 * RBAC: only Laravel `admin` role may call generation from HTTP — enforced in {@see \App\Http\Controllers\Admin\PayslipController}.
 */
class PayslipService
{
    /**
     * Employees per draft-generation chunk. Kept small so the transient memory
     * spike of the per-chunk payslip upsert stays bounded for data-heavy
     * companies (a 50-employee chunk peaked ~576M for ACI; 10 keeps it ~250M).
     */
    private const DRAFT_GENERATION_CHUNK_SIZE = 10;

    /** @var list<string>|null */
    private static ?array $payrollBatchRunColumns = null;

    /** @var array<string, bool> */
    private static array $orgForeignKeyExistsCache = [];

    public function __construct(
        private readonly BrowsershotEnvironment $browsershotEnvironment,
        private readonly PayrollBulkComputation $payrollComputation,
        private readonly ExecomPayrollComputationService $execomPayrollComputation,
        private readonly PayCycleService $payCycleService,
        private readonly DataScopeService $dataScopeService,
        private readonly PayrollEmployeeEligibilityService $payrollEligibility,
        private readonly ThirteenthMonthPayComputationService $thirteenthMonthPay,
        private readonly ?EmploymentPayrollPolicyApplicator $employmentPayrollPolicyApplicator = null,
    ) {}

    /**
     * YTD balances for the calendar year of $periodEnd, excluding the current period (caller adds current).
     *
     * @return array{ytd_gross: float, ytd_deductions: float, ytd_tax: float}
     */
    public function calculateYtd(User $employee, Carbon $periodStart): array
    {
        $yearStart = Carbon::create((int) $periodStart->year, 1, 1)->startOfDay();

        $prior = Payslip::query()
            ->where('user_id', $employee->id)
            ->whereDate('pay_period_end', '>=', $yearStart->toDateString())
            ->whereDate('pay_period_end', '<', $periodStart->toDateString())
            ->orderBy('pay_period_end')
            ->get(['gross_pay', 'total_deductions', 'snapshot']);

        $ytdGross = (float) $prior->sum('gross_pay');
        $ytdDed = (float) $prior->sum('total_deductions');
        $ytdTax = 0.0;
        foreach ($prior as $p) {
            $ytdTax += (float) data_get($p->snapshot, 'summary.withholding_tax_this_period_estimate', 0);
        }

        return [
            'ytd_gross' => round($ytdGross, 2),
            'ytd_deductions' => round($ytdDed, 2),
            'ytd_tax' => round($ytdTax, 2),
        ];
    }

    /**
     * Batch-load YTD totals for many employees in one query (draft payroll generation hot path).
     *
     * @param  list<int>  $userIds
     * @return array<int, array{ytd_gross: float, ytd_deductions: float, ytd_tax: float}>
     */
    public function bulkYtdPriorBalances(array $userIds, Carbon $periodStart): array
    {
        $byUser = [];
        foreach ($userIds as $uid) {
            $byUser[(int) $uid] = ['ytd_gross' => 0.0, 'ytd_deductions' => 0.0, 'ytd_tax' => 0.0];
        }
        if ($userIds === []) {
            return $byUser;
        }

        $yearStart = Carbon::create((int) $periodStart->year, 1, 1)->startOfDay();
        $prior = Payslip::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('pay_period_end', '>=', $yearStart->toDateString())
            ->whereDate('pay_period_end', '<', $periodStart->toDateString())
            ->orderBy('pay_period_end')
            ->get(['user_id', 'gross_pay', 'total_deductions', 'snapshot']);

        foreach ($prior as $p) {
            $uid = (int) $p->user_id;
            if (! isset($byUser[$uid])) {
                continue;
            }
            $byUser[$uid]['ytd_gross'] += (float) $p->gross_pay;
            $byUser[$uid]['ytd_deductions'] += (float) $p->total_deductions;
            $snap = $p->snapshot;
            if (is_string($snap)) {
                $snap = json_decode($snap, true);
            }
            if (is_array($snap)) {
                $byUser[$uid]['ytd_tax'] += (float) data_get($snap, 'summary.withholding_tax_this_period_estimate', 0);
            }
        }

        foreach ($byUser as &$row) {
            $row['ytd_gross'] = round($row['ytd_gross'], 2);
            $row['ytd_deductions'] = round($row['ytd_deductions'], 2);
            $row['ytd_tax'] = round($row['ytd_tax'], 2);
        }
        unset($row);

        return $byUser;
    }

    /**
     * @param  array<string, mixed>  $input
     *                                       from_date, to_date, pay_cycle_id?, reference_date?, payroll_period_id?,
     *                                       is_final_pay?, password_protect?
     * @param  bool  $withPdf  When false, persist the payslip row + snapshot but skip PDF generation (fast, non-blocking UI).
     * @return array{payslip: Payslip, pdf_password: ?string}
     */
    public function generatePayslip(User $employee, array $input, bool $withPdf = true): array
    {
        $gen = $this->computePayslipGenerationData($employee, $input, true);
        $plainPassword = $gen['plain_password'];

        $payslip = DB::transaction(function () use ($employee, $gen, $plainPassword, $withPdf) {
            /** @var Payslip $payslip */
            $payslip = $this->upsertPayslipRow($gen['unique'], $gen['attributes']);
            if ($withPdf) {
                $pdfPath = $this->generatePdf($payslip->fresh(), $employee->fresh(), $plainPassword);
                $payslip->update([
                    'pdf_path' => $pdfPath,
                    'pdf_password_protected' => $plainPassword !== null,
                ]);
            }

            return $payslip->fresh();
        });

        return [
            'payslip' => $payslip,
            'pdf_password' => $plainPassword,
        ];
    }

    /**
     * Persist a payslip from payroll data already computed by finalize/payroll flows.
     *
     * This avoids recomputing attendance, premiums, deductions, tax, and contributions immediately
     * after payroll computation has produced the same summary.
     *
     * @param  array<string, mixed>  $computed
     * @param  array<string, mixed>|null  $preview
     * @return array{payslip: Payslip, pdf_password: ?string}
     */
    public function generatePayslipFromComputedPayroll(
        User $employee,
        array $input,
        array $computed,
        ?array $preview = null,
        ?PayCycle $cycle = null,
        bool $withPdf = false
    ): array {
        $gen = $this->computePayslipGenerationData($employee, $input, true, $computed, $preview, $cycle);
        $plainPassword = $gen['plain_password'];

        $payslip = DB::transaction(function () use ($employee, $gen, $plainPassword, $withPdf) {
            /** @var Payslip $payslip */
            $payslip = $this->upsertPayslipRow($gen['unique'], $gen['attributes']);
            if ($withPdf) {
                $pdfPath = $this->generatePdf($payslip->fresh(), $employee->fresh(), $plainPassword);
                $payslip->update([
                    'pdf_path' => $pdfPath,
                    'pdf_password_protected' => $plainPassword !== null,
                ]);
            }

            return $payslip->fresh();
        });

        return [
            'payslip' => $payslip,
            'pdf_password' => $plainPassword,
        ];
    }

    /**
     * Link a payslip to a payroll period while respecting {@code pg_payslips_user_period_unique}.
     * Supersedes duplicate draft rows that already hold the same period link.
     */
    public function assignPayrollPeriodId(Payslip $payslip, int $payrollPeriodId): Payslip
    {
        $payrollPeriodId = (int) $payrollPeriodId;
        if ($payrollPeriodId <= 0) {
            return $payslip;
        }

        if ((int) ($payslip->payroll_period_id ?? 0) === $payrollPeriodId) {
            return $payslip;
        }

        return DB::transaction(function () use ($payslip, $payrollPeriodId): Payslip {
            /** @var Payslip $locked */
            $locked = Payslip::query()->whereKey($payslip->id)->lockForUpdate()->firstOrFail();
            $this->releaseConflictingPayrollPeriodLinks($locked, $payrollPeriodId);

            try {
                $locked->forceFill(['payroll_period_id' => $payrollPeriodId])->save();
            } catch (QueryException $e) {
                if (! $this->isDuplicateUserPayrollPeriodException($e)) {
                    throw $e;
                }
                $this->forceReleasePayrollPeriodSlot((int) $locked->user_id, $payrollPeriodId, (int) $locked->id);
                $locked->forceFill(['payroll_period_id' => $payrollPeriodId])->save();
            }

            return $locked->fresh();
        });
    }

    /**
     * Clear payroll_period_id from voided/archived payslips that still block pg_payslips_user_period_unique.
     *
     * @param  list<int>  $userIds
     */
    public function clearBlockingPayrollPeriodLinksForUsers(array $userIds): int
    {
        $ids = array_values(array_unique(array_map(static fn ($id) => (int) $id, $userIds)));
        if ($ids === []) {
            return 0;
        }

        return Payslip::query()
            ->whereIn('user_id', $ids)
            ->whereNotNull('payroll_period_id')
            ->where(function ($q): void {
                $q->where('status', Payslip::STATUS_VOIDED)
                    ->orWhereNotNull('voided_at');
            })
            ->update(['payroll_period_id' => null]);
    }

    /**
     * @param  array<string, mixed>  $unique
     * @param  array<string, mixed>  $attributes
     */
    private function upsertPayslipRow(array $unique, array $attributes): Payslip
    {
        $periodId = isset($attributes['payroll_period_id']) ? (int) $attributes['payroll_period_id'] : 0;
        $attrs = $attributes;
        if ($periodId > 0) {
            unset($attrs['payroll_period_id']);
        }
        $attrs['period_slot'] = (int) ($attrs['period_slot'] ?? 0);

        $lookup = array_merge($unique, ['period_slot' => 0]);

        /** @var Payslip|null $payslip */
        $payslip = Payslip::query()
            ->where($lookup)
            ->where('status', '!=', Payslip::STATUS_VOIDED)
            ->orderByDesc('id')
            ->first();

        if ($payslip instanceof Payslip) {
            $payslip->fill($attrs);
            $payslip->save();
        } else {
            $payslip = Payslip::query()->create(array_merge($lookup, $attrs));
        }

        if ($periodId > 0) {
            return $this->assignPayrollPeriodId($payslip, $periodId);
        }

        return $payslip;
    }

    private function releaseConflictingPayrollPeriodLinks(Payslip $keeper, int $payrollPeriodId): void
    {
        $userId = (int) $keeper->user_id;
        $keeperId = (int) $keeper->id;

        $this->forceReleasePayrollPeriodSlot($userId, $payrollPeriodId, $keeperId);

        // Voided rows are excluded from active conflict scans but still occupy pg_payslips_user_period_unique.
        $voidedCleared = Payslip::query()
            ->where('user_id', $userId)
            ->where('payroll_period_id', $payrollPeriodId)
            ->whereKeyNot($keeperId)
            ->where(function ($q): void {
                $q->where('status', Payslip::STATUS_VOIDED)
                    ->orWhereNotNull('voided_at');
            })
            ->update(['payroll_period_id' => null]);

        if ($voidedCleared > 0) {
            Log::info('payslip: cleared payroll_period_id from voided duplicates', [
                'keeper_payslip_id' => (int) $keeper->id,
                'user_id' => $userId,
                'payroll_period_id' => $payrollPeriodId,
                'rows_cleared' => $voidedCleared,
            ]);
        }

        $conflicts = Payslip::query()
            ->where('user_id', $userId)
            ->where('payroll_period_id', $payrollPeriodId)
            ->whereKeyNot($keeper->id)
            ->where('status', '!=', Payslip::STATUS_VOIDED)
            ->orderByDesc('id')
            ->get();

        foreach ($conflicts as $conflict) {
            if ($this->shouldArchivePayrollPeriodConflict($keeper, $conflict)) {
                $this->archiveSupersededPayslip($conflict);

                continue;
            }

            throw new \RuntimeException(
                'Payslip '.(int) $conflict->id.' ('.$conflict->status.') already uses payroll period '.$payrollPeriodId
                .' for user_id='.$userId.'. Payslip '.$keeperId.' cannot be linked.'
                .' Run: php artisan payroll:repair-duplicate-rows'
            );
        }

        $this->forceReleasePayrollPeriodSlot($userId, $payrollPeriodId, $keeperId);
    }

    private function forceReleasePayrollPeriodSlot(int $userId, int $payrollPeriodId, int $keeperId): void
    {
        Payslip::query()
            ->where('user_id', $userId)
            ->where('payroll_period_id', $payrollPeriodId)
            ->where('id', '!=', $keeperId)
            ->update(['payroll_period_id' => null]);
    }

    private function isDuplicateUserPayrollPeriodException(QueryException $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'pg_payslips_user_period_unique')
            || (str_contains($message, 'Duplicate entry') && str_contains($message, 'payroll_period'));
    }

    private function shouldArchivePayrollPeriodConflict(Payslip $keeper, Payslip $conflict): bool
    {
        if (in_array((string) $conflict->status, Payslip::lockingStatuses(), true)) {
            return false;
        }

        // Any superseded draft/generated row holding the same payroll_period_id must be archived.
        return true;
    }

    private function archiveSupersededPayslip(Payslip $duplicate): void
    {
        Log::info('payslip: archiving superseded duplicate before payroll period link', [
            'payslip_id' => (int) $duplicate->id,
            'user_id' => (int) $duplicate->user_id,
            'payroll_period_id' => $duplicate->payroll_period_id,
            'pay_period_start' => $duplicate->pay_period_start?->toDateString(),
            'pay_period_end' => $duplicate->pay_period_end?->toDateString(),
            'status' => (string) $duplicate->status,
        ]);

        $duplicate->forceFill([
            'status' => Payslip::STATUS_VOIDED,
            'voided_at' => now(),
            'period_slot' => (int) $duplicate->id,
            'payroll_period_id' => null,
            'is_sent' => false,
            'delivered_at' => null,
            'sent_at' => null,
        ])->save();
    }

    /**
     * Release a payslip to employee self-service (My Payslips). Accepts any {@see Payslip::lockingStatuses()}
     * value (published payslip), including legacy {@see Payslip::STATUS_VIEWED} after an employee opened a PDF.
     *
     * @return array{ok: true}|array{ok: false, reason: string}
     */
    public function sendPayslip(
        int $payslipId,
        User $actor,
        ?int $companyId,
        ?int $branchId,
        ?int $departmentId
    ): array {
        $payslip = Payslip::query()->with('employee')->find($payslipId);
        if (! $payslip) {
            return ['ok' => false, 'reason' => 'not_found'];
        }

        $employee = $payslip->employee;
        if (! $employee instanceof User) {
            return ['ok' => false, 'reason' => 'no_employee'];
        }

        $allowedUserQuery = User::query()->payrollEmployees()->active();
        $this->dataScopeService->restrictEmployeeQuery($actor, $allowedUserQuery);
        if ($companyId) {
            $allowedUserQuery->where('company_id', $companyId);
        }
        if ($branchId) {
            $allowedUserQuery->where('branch_id', $branchId);
        }
        if ($departmentId) {
            $allowedUserQuery->where('department_id', $departmentId);
        }
        $allowedUserIds = array_flip($allowedUserQuery->pluck('id')->map(fn ($id) => (int) $id)->all());
        $uid = (int) $payslip->user_id;
        if (! isset($allowedUserIds[$uid])) {
            return ['ok' => false, 'reason' => 'out_of_scope'];
        }

        $st = strtolower(trim((string) ($payslip->status ?? '')));
        $published = array_map(static fn (string $x): string => strtolower($x), Payslip::lockingStatuses());
        if (! in_array($st, $published, true)) {
            return ['ok' => false, 'reason' => 'not_finalized'];
        }

        if (! $payslip->pdf_path) {
            try {
                $this->ensurePayslipPdfOnDisk($payslip, $employee);
                $payslip->refresh();
            } catch (Throwable $e) {
                Log::error('Payslip send: PDF generation failed', [
                    'payslip_id' => (int) $payslip->id,
                    'user_id' => (int) $employee->id,
                    'message' => $e->getMessage(),
                ]);

                return ['ok' => false, 'reason' => 'pdf_generation_failed'];
            }
        }

        $full = storage_path('app/private/'.$payslip->pdf_path);
        if (! is_file($full)) {
            try {
                $this->ensurePayslipPdfOnDisk($payslip, $employee, true);
                $payslip->refresh();
                $full = storage_path('app/private/'.$payslip->pdf_path);
            } catch (Throwable $e) {
                Log::error('Payslip send: missing PDF regeneration failed', [
                    'payslip_id' => (int) $payslip->id,
                    'user_id' => (int) $employee->id,
                    'message' => $e->getMessage(),
                ]);

                return ['ok' => false, 'reason' => 'pdf_missing'];
            }

            if (! is_file($full)) {
                return ['ok' => false, 'reason' => 'pdf_missing'];
            }
        }

        $now = now();
        $payslip->update([
            'delivered_at' => $now,
            'sent_at' => $now,
            'is_sent' => true,
            'status' => Payslip::STATUS_SENT_FINALIZED,
        ]);

        return ['ok' => true];
    }

    /**
     * Finalize payslips for one persisted payroll period id (company-scoped).
     *
     * @param  int[]|null  $employeeIds  Optional scoped employees for branch/department runs.
     */
    public function finalizePayrollPeriod(int $companyId, int $payPeriodId, ?array $employeeIds = null, ?int $finalizedByUserId = null): int
    {
        $scopedEmployeeIds = is_array($employeeIds) ? array_values(array_unique(array_map('intval', $employeeIds))) : null;
        $payslips = Payslip::query()
            ->where('payroll_period_id', $payPeriodId);
        if (is_array($scopedEmployeeIds) && count($scopedEmployeeIds) > 0) {
            $payslips->whereIn('user_id', $scopedEmployeeIds);
        } else {
            $payslips->where('company_id', $companyId);
        }
        $updated = $payslips->update([
            'status' => Payslip::STATUS_FINALIZED,
            'finalized_at' => now(),
            'finalized_by_user_id' => $finalizedByUserId,
        ]);

        $periodQuery = PayrollPeriod::query()->where('id', $payPeriodId);
        if (is_array($scopedEmployeeIds) && count($scopedEmployeeIds) > 0) {
            $periodQuery->whereIn('user_id', $scopedEmployeeIds);
        }
        $periodQuery->update(['status' => PayrollPeriod::STATUS_LOCKED]);

        return $updated;
    }

    /**
     * Promote explicit draft payslip rows to finalized (batch-safe; does not rely on company scope).
     *
     * @param  list<int>  $payslipIds
     */
    public function finalizePayslipsByIds(array $payslipIds, ?int $finalizedByUserId = null, ?int $payrollBatchRunId = null): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $payslipIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $update = [
            'status' => Payslip::STATUS_FINALIZED,
            'finalized_at' => now(),
            'finalized_by_user_id' => $finalizedByUserId,
        ];
        if ($payrollBatchRunId !== null && $payrollBatchRunId > 0) {
            $update['payroll_batch_run_id'] = $payrollBatchRunId;
        }

        return (int) Payslip::query()
            ->whereIn('id', $ids)
            ->whereNull('voided_at')
            ->whereNotIn('status', Payslip::lockingStatuses())
            ->update($update);
    }

    /**
     * Finalize all payslips in a company period window and lock related payroll periods.
     *
     * @param  int[]|null  $employeeIds  Optional employee scope (company/branch/department filtered list).
     * @return int Updated payslip rows
     */
    public function finalizePayrollWindow(
        ?int $companyId,
        Carbon|string $periodStart,
        Carbon|string $periodEnd,
        ?int $periodId = null,
        ?array $employeeIds = null,
        ?int $finalizedByUserId = null,
        ?string $payrollModule = null
    ): int {
        $start = $periodStart instanceof Carbon ? $periodStart->toDateString() : Carbon::parse((string) $periodStart)->toDateString();
        $end = $periodEnd instanceof Carbon ? $periodEnd->toDateString() : Carbon::parse((string) $periodEnd)->toDateString();
        $scopedEmployeeIds = is_array($employeeIds) ? array_values(array_unique(array_map('intval', $employeeIds))) : null;
        $hasEmployeeScope = is_array($scopedEmployeeIds) && count($scopedEmployeeIds) > 0;
        $hasCompanyScope = $companyId !== null && $companyId > 0;

        if (! $hasEmployeeScope && ! $hasCompanyScope) {
            return 0;
        }

        $payslips = Payslip::query()
            ->whereDate('pay_period_start', $start)
            ->whereDate('pay_period_end', $end)
            ->whereNull('voided_at')
            ->whereNotIn('status', Payslip::lockingStatuses());
        if ($periodId !== null) {
            $payslips->where('payroll_period_id', $periodId);
        }
        if ($payrollModule !== null && trim($payrollModule) !== '') {
            $payslips->where('payroll_module', $this->normalizePayrollModule($payrollModule));
        }
        if ($hasEmployeeScope) {
            $payslips->whereIn('user_id', $scopedEmployeeIds);
        } else {
            $payslips->where('company_id', (int) $companyId);
        }

        $updated = $payslips->update([
            'status' => Payslip::STATUS_FINALIZED,
            'finalized_at' => now(),
            'finalized_by_user_id' => $finalizedByUserId,
        ]);

        $periods = PayrollPeriod::query()
            ->whereDate('from_date', $start)
            ->whereDate('to_date', $end);
        if ($periodId !== null) {
            $periods->where('id', $periodId);
        }
        if ($hasEmployeeScope) {
            $periods->whereIn('user_id', $scopedEmployeeIds);
        } elseif ($hasCompanyScope) {
            $periods->whereHas('user', fn ($q) => $q->where('company_id', (int) $companyId));
        }
        $periods->update(['status' => PayrollPeriod::STATUS_LOCKED]);

        return $updated;
    }

    /**
     * Block payroll mutations when this employee's overlapping pay window is locked or already finalized on payslip.
     *
     * @throws \RuntimeException
     */
    public function assertPayrollPeriodMutableForUserWindow(int $userId, Carbon $from, Carbon $to): void
    {
        PayrollPeriodLock::assertMutableForUserWindow($userId, $from, $to);
    }

    /**
     * Build a sample PDF for the first active employee in scope — same computation as bulk generate, no DB write.
     * Used by admin “preview” to validate pay cycle + period before running bulk.
     *
     * @param  array<string, mixed>  $periodInput  Same keys as {@see generateBulkPayslips} / generate POST body.
     * @return array{relative_path: string, pdf_password: ?string}
     */
    public function previewSamplePdfForScope(
        ?int $companyId,
        ?int $branchId,
        ?int $departmentId,
        array $periodInput,
        ?User $actor = null
    ): array {
        $q = User::query()->payrollEmployees()->active();

        if ($actor !== null) {
            $this->dataScopeService->restrictEmployeeQuery($actor, $q);
        }

        if ($companyId) {
            $q->where('company_id', $companyId);
        }
        if ($branchId) {
            $q->where('branch_id', $branchId);
        }
        if ($departmentId) {
            $q->where('department_id', $departmentId);
        }

        $employee = $q->orderBy('id')->first();
        if ($employee === null) {
            throw new \RuntimeException('No active employee in the selected scope.');
        }

        $gen = $this->computePayslipGenerationData($employee, $periodInput);

        $payslip = new Payslip;
        $payslip->forceFill(array_merge($gen['unique'], $gen['attributes']));
        $payslip->exists = false;

        $token = 'preview-'.Str::uuid()->toString();
        $relative = 'payslips/previews/'.$token.'/payslip.pdf';
        $this->generatePdf($payslip, $employee->fresh(), $gen['plain_password'], $relative);

        return [
            'relative_path' => $relative,
            'pdf_password' => $gen['plain_password'],
        ];
    }

    /**
     * Preview a payslip PDF for a specific employee — same pipeline as generate, **no DB write**.
     *
     * @param  array<string, mixed>  $periodInput
     * @return array{relative_path: string, pdf_password: ?string}
     */
    public function previewPdfForEmployee(User $employee, array $periodInput): array
    {
        $gen = $this->computePayslipGenerationData($employee, $periodInput);

        $payslip = new Payslip;
        $payslip->forceFill(array_merge($gen['unique'], $gen['attributes']));
        $payslip->exists = false;

        $token = 'preview-'.Str::uuid()->toString();
        $relative = 'payslips/previews/'.$token.'/payslip.pdf';
        $this->generatePdf($payslip, $employee->fresh(), $gen['plain_password'], $relative);

        return [
            'relative_path' => $relative,
            'pdf_password' => $gen['plain_password'],
        ];
    }

    /**
     * Structured preview payload for UI modal (same computation as PDF; no DB write).
     *
     * @param  array<string, mixed>  $periodInput
     * @return array<string, mixed>
     */
    /**
     * Human-readable employment status for payslips (aligned with {@see EmploymentStatus} labels).
     */
    public function employmentStatusLabelForPayslip(User $employee): ?string
    {
        $label = EmploymentStatus::normalizeToCanonicalLabel($employee->employment_status);
        if (is_string($label) && trim($label) !== '') {
            return trim($label);
        }

        $raw = $employee->employment_status;

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    /**
     * Government ID numbers for payslip display: registry row ({@see \App\Models\EmployeeGovernmentId})
     * plus fallback from latest approved {@see EmployeeGovernmentIdDocument} per ID type (profile upload flow).
     *
     * @return array{tin_number: ?string, sss_number: ?string, philhealth_number: ?string, pagibig_number: ?string}
     */
    public function governmentIdFieldsForPayslip(User $employee): array
    {
        $employee->loadMissing('governmentIds');
        $row = $employee->governmentIds;

        $tin = $row?->tin_number;
        $sss = $row?->sss_number;
        $phil = $row?->philhealth_number;
        $pagibig = $row?->pagibig_number;

        $approved = EmployeeGovernmentIdDocument::query()
            ->where('user_id', $employee->id)
            ->where('status', 'approved')
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->get(['id_type', 'id_number']);

        foreach ($approved as $doc) {
            $key = $this->mapGovernmentDocumentTypeToPayslipKey((string) $doc->id_type);
            $num = trim((string) $doc->id_number);
            if ($key === null || $num === '') {
                continue;
            }
            match ($key) {
                'tin' => $tin = $tin ?: $num,
                'sss' => $sss = $sss ?: $num,
                'philhealth' => $phil = $phil ?: $num,
                'pagibig' => $pagibig = $pagibig ?: $num,
                default => null,
            };
        }

        return [
            'tin_number' => $tin !== null && trim((string) $tin) !== '' ? trim((string) $tin) : null,
            'sss_number' => $sss !== null && trim((string) $sss) !== '' ? trim((string) $sss) : null,
            'philhealth_number' => $phil !== null && trim((string) $phil) !== '' ? trim((string) $phil) : null,
            'pagibig_number' => $pagibig !== null && trim((string) $pagibig) !== '' ? trim((string) $pagibig) : null,
        ];
    }

    /**
     * Map document `id_type` (e.g. "TIN ID", "SSS ID / UMID") to payslip column keys.
     */
    private function mapGovernmentDocumentTypeToPayslipKey(string $idType): ?string
    {
        $t = mb_strtolower(trim($idType));
        if ($t === '') {
            return null;
        }
        if (str_contains($t, 'tin')) {
            return 'tin';
        }
        if (str_contains($t, 'philhealth')) {
            return 'philhealth';
        }
        if (str_contains($t, 'pag-ibig') || str_contains($t, 'pagibig') || str_contains($t, 'hdmf')) {
            return 'pagibig';
        }
        if (str_contains($t, 'sss') || str_contains($t, 'umid')) {
            return 'sss';
        }

        return null;
    }

    public function employmentTypeLabelForPayslip(User $employee): ?string
    {
        $value = strtolower(trim(str_replace(['-', ' '], '_', (string) ($employee->employment_type ?? ''))));

        return match ($value) {
            'consultant' => 'Consultant',
            'full_time' => 'Full-time',
            'part_time' => 'Part-time',
            'contract' => 'Contract',
            'probationary' => 'Probationary',
            default => $value !== '' ? Str::headline(str_replace('_', ' ', $value)) : null,
        };
    }

    public function previewDataForEmployee(User $employee, array $periodInput): array
    {
        $gen = $this->computePayslipGenerationData($employee, $periodInput);
        $attrs = $gen['attributes'];
        $snapshotRaw = is_array($attrs['snapshot'] ?? null) ? $attrs['snapshot'] : [];
        // Keep preview data on the same normalization path used by PDF generation.
        // This guarantees identical Units/Amount rendering between modal preview and PDF output.
        $snapshot = $this->normalizeSnapshotForPayslipPdf($snapshotRaw);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $dailyEarningLines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        $isExecomPreview = $this->isExecomSnapshot($snapshot, $summary);
        $isConsultantPreview = $this->usesConsultantFixedPayslipLayout($snapshot, $summary);
        if ($isExecomPreview) {
            $dailyEarningLines = [];
        } elseif ($isConsultantPreview) {
            $dailyEarningLines = [];
        } elseif (count($dailyEarningLines) === 0) {
            $afterReductions = (float) ($summary['attendance_pay_breakdown']['regular_pay_after_reductions'] ?? 0);
            $regularPay = $afterReductions > 0
                ? $afterReductions
                : (float) ($summary['basic_pay_this_period'] ?? ($summary['total_pay'] ?? 0));
            $attendancePremium = (float) ($summary['attendance_premium_pay_this_period'] ?? 0);
            if ($regularPay > 0) {
                $dailyEarningLines[] = [
                    'key' => 'fallback:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => round($regularPay, 2),
                ];
            }
            if ($attendancePremium > 0) {
                $dailyEarningLines[] = [
                    'key' => 'fallback:attendance_premium',
                    'label' => 'Attendance premiums (OT/ND/Holiday)',
                    'amount' => round($attendancePremium, 2),
                ];
            }
        }

        $employee->loadMissing(['company', 'branch', 'departmentRelation', 'governmentIds']);
        $company = $employee->company ?? ($attrs['company_id'] ? Company::query()->find((int) $attrs['company_id']) : null);

        $gov = $this->governmentIdFieldsForPayslip($employee);
        $employmentLabel = $this->employmentStatusLabelForPayslip($employee);
        $employmentTypeLabel = $this->employmentTypeLabelForPayslip($employee);

        return [
            'company' => [
                'id' => $company?->id !== null ? (int) $company->id : null,
                'name' => $company?->name,
                'tin' => $company?->tin,
                'address' => $company?->address,
                'email' => $company?->email,
                'phone' => $company?->phone,
                'logo' => $company?->logo,
                'logo_url' => $company?->logo ? '/api/media/public/'.ltrim((string) $company->logo, '/') : null,
            ],
            'batch_scope' => [
                'company_id' => $employee->company_id !== null ? (int) $employee->company_id : null,
                'branch_id' => $employee->branch_id !== null ? (int) $employee->branch_id : null,
                'department_id' => $employee->department_id !== null ? (int) $employee->department_id : null,
            ],
            'employee' => [
                'id' => (int) $employee->id,
                'name' => $employee->display_name,
                'formatted_name' => $employee->formatted_name,
                'employee_code' => $employee->employee_code,
                'department' => $employee->departmentRelation?->name ?? $employee->department,
                'position' => $employee->position,
                'employment_type' => $employee->employment_type,
                'employment_type_label' => $employmentTypeLabel,
                'employment_status' => $employee->employment_status,
                'employment_status_label' => $employmentLabel,
                'tin_number' => $gov['tin_number'],
                'sss_number' => $gov['sss_number'],
                'philhealth_number' => $gov['philhealth_number'],
                'pagibig_number' => $gov['pagibig_number'],
            ],
            'payroll' => [
                'pay_period_start' => $attrs['pay_period_start'] ?? $gen['unique']['pay_period_start'] ?? null,
                'pay_period_end' => $attrs['pay_period_end'] ?? $gen['unique']['pay_period_end'] ?? null,
                'pay_date' => $attrs['pay_date'] ?? null,
                'pay_cycle_id' => isset($attrs['pay_cycle_id']) ? (int) $attrs['pay_cycle_id'] : (isset($periodInput['pay_cycle_id']) ? (int) $periodInput['pay_cycle_id'] : null),
                'payroll_period_id' => isset($attrs['payroll_period_id']) ? (int) $attrs['payroll_period_id'] : (isset($periodInput['payroll_period_id']) ? (int) $periodInput['payroll_period_id'] : null),
                'payroll_module' => (string) ($attrs['payroll_module'] ?? ($summary['payroll_module'] ?? PayrollBatchRun::MODULE_STANDARD)),
                'cycle_label' => $attrs['cycle_label'] ?? null,
                'is_final_pay' => (bool) ($attrs['is_final_pay'] ?? false),
                /** Live preview only — immutable payslips use {@see PayslipStoredSnapshotViewPayload}. */
                'status' => Payslip::STATUS_DRAFT,
                'daily_rate' => (float) ($summary['daily_rate'] ?? ($snapshot['daily_rate'] ?? 0)),
                'daily_rate_divisor_days' => (int) ($summary['daily_rate_divisor_days'] ?? ($snapshot['daily_rate_divisor_days'] ?? 0)),
            ],
            'amounts' => [
                'gross_pay' => (float) ($summary['display_gross_pay'] ?? $attrs['gross_pay'] ?? 0),
                'total_deductions' => (float) ($attrs['total_deductions'] ?? 0),
                'net_pay' => (float) ($summary['display_net_pay'] ?? $attrs['net_pay'] ?? 0),
                'taxable_total_this_period' => (float) ($attrs['taxable_total_this_period'] ?? 0),
                'non_taxable_total_this_period' => (float) ($attrs['non_taxable_total_this_period'] ?? 0),
                'ytd_gross' => (float) ($attrs['ytd_gross'] ?? 0),
                'ytd_deductions' => (float) ($attrs['ytd_deductions'] ?? 0),
                'ytd_tax' => (float) ($attrs['ytd_tax'] ?? 0),
            ],
            'summary' => $this->payslipDisplaySummary($summary, $snapshot, $employee, $dailyEarningLines),
            'snapshot' => $snapshot,
        ];
    }

    /**
     * Display summary consumed by the payslip view/preview (and the PDF render).
     *
     * Must expose the consultant payroll flags: the frontend decides between the flat
     * consultant Basic Pay layout and the regular attendance-driven earnings breakdown.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $dailyEarningLines
     * @return array<string, mixed>
     */
    private function payslipDisplaySummary(
        array $summary,
        array $snapshot,
        User $employee,
        array $dailyEarningLines
    ): array {
        return [
                'consultant_fixed_payroll' => (bool) ($summary['consultant_fixed_payroll'] ?? false),
                'consultant_no_work_no_pay' => (bool) ($summary['consultant_no_work_no_pay'] ?? false),
                'employment_status' => (string) ($summary['employment_status'] ?? ($employee->employment_status ?? '')),
                'employment_type' => (string) ($summary['employment_type'] ?? ($employee->employment_type ?? '')),
                'attendance_premium_pay_this_period' => (float) ($summary['attendance_premium_pay_this_period'] ?? 0),
                'non_basic_earnings_this_period' => (float) ($summary['non_basic_earnings_this_period'] ?? 0),
                'withholding_tax_this_period_estimate' => (float) ($summary['withholding_tax_this_period_estimate'] ?? 0),
                'employee_statutory_this_period' => (float) ($summary['employee_statutory_this_period'] ?? 0),
                'custom_deductions_this_period' => (float) ($summary['custom_deductions_this_period'] ?? 0),
                'actual_days_worked' => (float) ($summary['actual_days_worked'] ?? 0),
                'daily_rate' => (float) ($summary['daily_rate'] ?? ($snapshot['daily_rate'] ?? 0)),
                'basic_salary_schedule_type' => (string) ($summary['basic_salary_schedule_type'] ?? ''),
                'basic_salary_schedule_factor' => (float) ($summary['basic_salary_schedule_factor'] ?? 0),
                'monthly_basic_salary' => (float) ($summary['monthly_basic_salary'] ?? ($snapshot['monthly_basic_salary'] ?? 0)),
                'semi_monthly_basic_salary' => (float) ($summary['semi_monthly_basic_salary'] ?? 0),
                'display_gross_pay' => isset($summary['display_gross_pay']) ? (float) $summary['display_gross_pay'] : null,
                'display_net_pay' => isset($summary['display_net_pay']) ? (float) $summary['display_net_pay'] : null,
                'payslip_earning_lines' => is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
                'daily_computation_earning_lines' => $dailyEarningLines,
                'attendance_display_summary' => is_array($summary['attendance_display_summary'] ?? null)
                    ? $summary['attendance_display_summary']
                    : [
                        'working_days_count' => 0,
                        'presence_days_count' => 0,
                        'lines' => [],
                        'total_regular_hours' => 0.0,
                        'total_presence_regular_hours' => 0.0,
                    ],
                'attendance_pay_breakdown' => is_array($summary['attendance_pay_breakdown'] ?? null)
                    ? $summary['attendance_pay_breakdown']
                    : [
                        'available' => false,
                        'is_fixed_pay' => false,
                        'scheduled_days_count' => 0,
                        'rows' => [],
                        'total_deduction' => 0.0,
                        'note' => null,
                    ],
                'holiday_premium_breakdown' => is_array($summary['holiday_premium_breakdown'] ?? null)
                    ? array_values($summary['holiday_premium_breakdown'])
                    : [],
                'payslip_deduction_lines' => is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
                'payslip_custom_deduction_lines' => is_array($summary['payslip_custom_deduction_lines'] ?? null) ? $summary['payslip_custom_deduction_lines'] : [],
                'statutory_breakdown' => is_array($summary['statutory_breakdown'] ?? null) ? $summary['statutory_breakdown'] : [],
            ];
    }

    /**
     * Shared live payroll computation entrypoint for draft/preview payslip reads.
     * Draft/preview modes do not persist or freeze rows; finalization uses the same
     * computation data through generatePayslipFromComputedPayroll()/generatePayslip().
     *
     * @param  array<string, mixed>  $periodInput
     * @return array<string, mixed>
     */
    public function computePayrollForEmployee(User|int $employee, ?int $payrollPeriodId = null, string $mode = 'draft', array $periodInput = []): array
    {
        $started = microtime(true);
        $user = $employee instanceof User ? $employee : User::query()->findOrFail((int) $employee);
        $user = app(EmployeeStatusService::class)->syncAutomaticEmploymentStatus($user);
        $period = null;

        if ($payrollPeriodId !== null) {
            $period = PayrollPeriod::query()
                ->whereKey($payrollPeriodId)
                ->where('user_id', $user->id)
                ->firstOrFail();

            $periodInput = array_merge([
                'from_date' => $period->from_date?->toDateString(),
                'to_date' => $period->to_date?->toDateString(),
                'pay_cycle_id' => $period->pay_cycle_id !== null ? (int) $period->pay_cycle_id : null,
                'reference_date' => $period->pay_date?->toDateString() ?: $period->reference_date?->toDateString(),
                'payroll_period_id' => (int) $period->id,
                'use_company_default' => $period->pay_cycle_id === null,
                'is_final_pay' => false,
                'password_protect' => false,
            ], $periodInput);
        }

        $payload = $this->previewDataForEmployee($user, $periodInput);
        $computedAt = now()->toIso8601String();
        $summary = is_array($payload['snapshot']['summary'] ?? null) ? $payload['snapshot']['summary'] : [];

        $payload['employee_id'] = (int) $user->id;
        $payload['payroll_period_id'] = $payrollPeriodId ?? ($payload['payroll']['payroll_period_id'] ?? null);
        $payload['mode'] = $mode === 'preview' ? 'preview' : 'draft';
        $payload['computed_at'] = $computedAt;
        $payload['source'] = 'live_computation';
        $payload['gross_pay'] = (float) ($payload['amounts']['gross_pay'] ?? 0);
        $payload['net_pay'] = (float) ($payload['amounts']['net_pay'] ?? 0);
        $payload['earnings'] = is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [];
        $payload['deductions'] = is_array($summary['payslip_custom_deduction_lines'] ?? null) ? $summary['payslip_custom_deduction_lines'] : [];
        $payload['contributions'] = is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [];

        $payload['payroll'] = array_merge($payload['payroll'] ?? [], [
            'mode' => $payload['mode'],
            'status' => Payslip::STATUS_DRAFT,
            'computed_at' => $computedAt,
            'source' => 'live_computation',
        ]);

        $debugLines = collect(array_merge(
            (array) data_get($summary, 'deduction_schedule.earning_lines', []),
            (array) data_get($summary, 'deduction_schedule.custom_lines', [])
        ));

        Log::info('payslip.live_compute', [
            'employee_id' => (int) $user->id,
            'payroll_period_id' => $payrollPeriodId,
            'mode' => $payload['mode'],
            'payroll_finalized' => false,
            'source' => 'live_computation',
            'pay_components_loaded' => $debugLines->count(),
            'resolved_calculation_standards' => $debugLines->pluck('resolved_calculation_standard')->filter()->unique()->values()->all(),
            'resolved_schedules' => $debugLines->pluck('resolved_schedule')->merge($debugLines->pluck('earning_schedule_type'))->merge($debugLines->pluck('deduction_schedule_type'))->filter()->unique()->values()->all(),
            'gross_pay' => $payload['gross_pay'],
            'net_pay' => $payload['net_pay'],
            'computation_ms' => round((microtime(true) - $started) * 1000, 2),
            'cache' => 'skipped',
        ]);

        return $payload;
    }

    /**
     * Persist the same live draft computation used by the payslip page back onto the draft row.
     * Finalization uses this to freeze the visible draft values, not an older capped snapshot.
     */
    public function refreshDraftPayslipFromLiveComputation(
        Payslip $payslip,
        User $employee,
        ?array $liveComputation = null,
    ): Payslip
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $payslip;
        }

        $requiredEmployeeColumns = [
            'company_id',
            'branch_id',
            'department_id',
            'pay_cycle_id',
            'monthly_salary',
            'monthly_rate',
            'daily_rate',
            'working_schedule_id',
            'schedule',
            'employment_status',
            'employment_type',
        ];
        $employeeAttributes = $employee->getAttributes();
        foreach ($requiredEmployeeColumns as $column) {
            if (! array_key_exists($column, $employeeAttributes)) {
                $employee = User::query()->find((int) $employee->id) ?? $employee;
                break;
            }
        }
        $employee->loadMissing([
            'company',
            'branch',
            'payCycle',
            'governmentIds',
            'workingSchedule',
        ]);

        $periodInput = $this->periodInputFromPayslip($payslip);
        $live = $liveComputation ?? $this->computePayrollForEmployee(
            $employee,
            $payslip->payroll_period_id !== null ? (int) $payslip->payroll_period_id : null,
            'draft',
            $periodInput
        );
        $snapshot = is_array($live['snapshot'] ?? null) ? $live['snapshot'] : [];
        $snapshot = $this->applyGovernmentExemptionToPayslipSnapshot(
            $snapshot,
            $employee,
            ! empty($periodInput['from_date']) ? Carbon::parse((string) $periodInput['from_date']) : ($payslip->pay_period_start ?? now()),
            ! empty($periodInput['to_date']) ? Carbon::parse((string) $periodInput['to_date']) : ($payslip->pay_period_end ?? now()),
            (string) ($periodInput['payroll_module'] ?? PayrollBatchRun::MODULE_STANDARD)
        );
        // A recompute must retain the newly calculated 13th-month line. Re-applying the
        // stored line here restored stale basis totals (for example, the old ₱524.97)
        // immediately after applyToPayslipSnapshot() had calculated a fresh amount.
        $lineTotals = $this->payslipLineTotalsFromSnapshot($snapshot);
        $snapshot = $this->snapshotWithPayslipLineTotals($snapshot, $lineTotals);

        $payslip->forceFill([
            'gross_pay' => $lineTotals['gross_pay'],
            'total_deductions' => $lineTotals['total_deductions'],
            'net_pay' => $lineTotals['net_pay'],
            'taxable_total_this_period' => (float) data_get($live, 'amounts.taxable_total_this_period', $payslip->taxable_total_this_period ?? 0),
            'non_taxable_total_this_period' => (float) data_get($live, 'amounts.non_taxable_total_this_period', $payslip->non_taxable_total_this_period ?? 0),
            'snapshot' => $snapshot,
        ]);
        $payslip->save();

        // Live recomputes replace the snapshot and drop queued refund lines unless we re-apply them.
        return $this->applyPendingRefundsToPayslip($payslip->fresh() ?? $payslip, $employee);
    }

    /**
     * Recompute draft/generated payslips that cover the given calendar dates for one employee,
     * then re-aggregate batch-run totals. Finalize "Total net pay" SUMs stored payslip.net_pay;
     * without this, attendance changes leave the draft total stale until a payslip is opened.
     *
     * @param  list<string>  $dateKeys  YYYY-MM-DD
     */
    public function refreshDraftPayslipsCoveringDates(User $employee, array $dateKeys): int
    {
        $normalized = [];
        foreach ($dateKeys as $raw) {
            $key = substr(trim((string) $raw), 0, 10);
            if ($key !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $key)) {
                $normalized[$key] = $key;
            }
        }
        $dateKeys = array_values($normalized);
        if ($dateKeys === [] || (int) $employee->id <= 0) {
            return 0;
        }

        sort($dateKeys);
        $minDate = $dateKeys[0];
        $maxDate = $dateKeys[array_key_last($dateKeys)];

        $drafts = Payslip::query()
            ->where('user_id', (int) $employee->id)
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->whereNull('voided_at')
            ->whereDate('pay_period_start', '<=', $maxDate)
            ->whereDate('pay_period_end', '>=', $minDate)
            ->get();

        $drafts = $drafts->filter(function (Payslip $payslip) use ($dateKeys) {
            $start = $payslip->pay_period_start?->toDateString();
            $end = $payslip->pay_period_end?->toDateString();
            if ($start === null || $end === null) {
                return false;
            }
            foreach ($dateKeys as $dateKey) {
                if ($dateKey >= $start && $dateKey <= $end) {
                    return true;
                }
            }

            return false;
        });

        if ($drafts->isEmpty()) {
            return 0;
        }

        $runIds = [];
        foreach ($drafts as $draft) {
            $this->refreshDraftPayslipFromLiveComputation($draft, $employee);
            $runId = (int) ($draft->payroll_batch_run_id ?? 0);
            if ($runId > 0) {
                $runIds[$runId] = true;
            }
        }

        foreach (array_keys($runIds) as $runId) {
            $run = PayrollBatchRun::query()->find((int) $runId);
            if ($run) {
                $this->syncBatchRunTotals($run);
            }
        }

        return $drafts->count();
    }

    /**
     * Append approved refund lines to a draft (or repair a finalized) payslip snapshot.
     */
    public function applyPendingRefundsToPayslip(Payslip $payslip, User $employee, bool $force = false): Payslip
    {
        if (! $force && in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $payslip;
        }

        $from = $payslip->pay_period_start;
        $to = $payslip->pay_period_end;
        if ($from === null || $to === null) {
            return $payslip;
        }

        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        // Rebuild refund lines so holiday-labeled refunds stripped by older policy gates are restored.
        $snapshot = $this->stripRefundAdjustmentLinesFromSnapshot($snapshot);
        $snapshot = $this->applyRefundAdjustmentsToSnapshot($snapshot, $employee, $from->copy(), $to->copy());

        $lineTotals = $this->payslipLineTotalsFromSnapshot($snapshot);
        $snapshot = $this->snapshotWithPayslipLineTotals($snapshot, $lineTotals);

        $payslip->forceFill([
            'gross_pay' => $lineTotals['gross_pay'],
            'total_deductions' => $lineTotals['total_deductions'],
            'net_pay' => $lineTotals['net_pay'],
            'snapshot' => $snapshot,
        ]);
        $payslip->save();

        if ($force || in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $payslip->fresh() ?? $payslip;
        }

        return $this->ensureDraftPayrollLinesSynced($payslip->fresh() ?? $payslip);
    }

    /**
     * Re-apply pending refunds to draft payslips eligible for this refund request.
     */
    public function refreshDraftPayslipsForRefund(RefundRequest $refund): int
    {
        $employee = User::query()->find((int) $refund->employee_id);
        if (! $employee instanceof User) {
            return 0;
        }

        $applicationService = app(RefundPayrollApplicationService::class);
        $drafts = Payslip::query()
            ->where('user_id', (int) $employee->id)
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->whereNull('voided_at')
            ->get();

        if ($drafts->isEmpty()) {
            return 0;
        }

        $runIds = [];
        $count = 0;
        foreach ($drafts as $draft) {
            $from = $draft->pay_period_start?->toDateString();
            $to = $draft->pay_period_end?->toDateString();
            if ($from === null || $to === null || ! $applicationService->isEligibleForPayWindow($refund, $from, $to)) {
                continue;
            }

            $this->applyPendingRefundsToPayslip($draft, $employee);
            $count++;
            $runId = (int) ($draft->payroll_batch_run_id ?? 0);
            if ($runId > 0) {
                $runIds[$runId] = true;
            }
        }

        foreach (array_keys($runIds) as $runId) {
            $run = PayrollBatchRun::query()->find((int) $runId);
            if ($run) {
                $this->syncBatchRunTotals($run);
            }
        }

        return $count;
    }

    /**
     * Repair consultant draft snapshots (fixed Basic Pay, no units) without rerunning attendance payroll.
     */
    public function refreshConsultantDraftPayslipSnapshot(Payslip $payslip, User $employee): Payslip
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $payslip;
        }

        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        if (! $this->isConsultantNoWorkNoPaySnapshot($snapshot, $summary)) {
            $summary['consultant_fixed_payroll'] = true;
        }
        if (trim((string) ($summary['employment_status'] ?? '')) === '') {
            $summary['employment_status'] = (string) ($employee->employment_status ?? 'consultant');
        }
        $snapshot['summary'] = $summary;

        $snapshot = $this->normalizeSnapshotForPayslipPdf($snapshot);
        $lineTotals = $this->payslipLineTotalsFromNormalizedSnapshot($snapshot);
        $snapshot = $this->snapshotWithPayslipLineTotals($snapshot, $lineTotals);

        $payslip->forceFill([
            'gross_pay' => $lineTotals['gross_pay'],
            'total_deductions' => $lineTotals['total_deductions'],
            'net_pay' => $lineTotals['net_pay'],
            'snapshot' => $snapshot,
        ]);
        $payslip->save();

        return $this->ensureDraftPayrollLinesSynced($payslip->fresh() ?? $payslip);
    }

    /**
     * Align payslip summary columns and payroll_lines draft rows with the stored snapshot.
     */
    public function ensureDraftPayrollLinesSynced(Payslip $payslip, bool $save = true): Payslip
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return $payslip;
        }

        $persist = app(PayrollLinePersistService::class);
        if ($persist->tablesReady()) {
            $persistedLineCount = $this->draftPayrollLineRowCount($payslip);
            if ($persistedLineCount > 0) {
                $snapshotLineCount = (int) ($this->frozenPayslipLineMetrics($payslip)['line_count'] ?? 0);
                // ponytail: draft generation already synced lines; skip delete+reinsert per employee at finalize.
                if ($snapshotLineCount === 0 || $persistedLineCount >= $snapshotLineCount) {
                    return $payslip->fresh() ?? $payslip;
                }
            }
        }

        $this->syncPayslipSummaryFromLines($payslip, $save);
        $fresh = $payslip->fresh() ?? $payslip;

        $persist = app(PayrollLinePersistService::class);
        if (! $persist->tablesReady()) {
            return $fresh;
        }

        try {
            $persist->syncDraftLinesFromPayslip($fresh);
        } catch (Throwable $e) {
            Log::warning('Payroll draft line sync failed', [
                'payslip_id' => (int) $fresh->id,
                'employee_id' => (int) $fresh->user_id,
                'error' => $e->getMessage(),
            ]);
        }

        return $fresh->fresh() ?? $fresh;
    }

    public function draftPayrollLineRowCount(Payslip $payslip): int
    {
        $persist = app(PayrollLinePersistService::class);
        if (! $persist->tablesReady()) {
            return 0;
        }

        $payrollEmployee = PayrollEmployee::query()
            ->where('payslip_id', (int) $payslip->id)
            ->where('status', PayrollEmployee::STATUS_DRAFT)
            ->first();

        if (! $payrollEmployee instanceof PayrollEmployee) {
            return 0;
        }

        return (int) PayrollLine::query()
            ->where('payroll_employee_id', (int) $payrollEmployee->id)
            ->where('status', PayrollLine::STATUS_DRAFT)
            ->count();
    }

    /**
     * Payslips have real foreign keys for org columns. Older/stale employee assignments can
     * reference deleted departments/branches; keep the payroll company scope, but null any
     * invalid optional org FK before insert/upsert so one bad assignment does not fail a batch.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function sanitizePayslipOrganizationContext(array $context, User $employee): array
    {
        $checks = [
            'company_id' => 'companies',
            'branch_id' => 'branches',
            'division_id' => 'divisions',
            'department_id' => 'departments',
            'section_unit_id' => 'sections_or_units',
        ];

        foreach ($checks as $key => $table) {
            $value = $context[$key] ?? null;
            if ($value === null || $value === '' || (int) $value <= 0) {
                $context[$key] = null;

                continue;
            }

            if ($this->orgForeignKeyExists($table, (int) $value)) {
                $context[$key] = (int) $value;

                continue;
            }

            // Company is the selected payroll scope and should be valid. If it is not, fail
            // with a clear error instead of silently moving the payslip to no company.
            if ($key === 'company_id') {
                throw new \RuntimeException('Selected payroll company no longer exists.');
            }

            Log::warning('Payslip generation ignored stale organization foreign key', [
                'user_id' => (int) $employee->id,
                'employee_code' => $employee->employee_code,
                'field' => $key,
                'stale_id' => (int) $value,
                'table' => $table,
                'assignment_id' => isset($context['assignment_id']) ? (int) $context['assignment_id'] : null,
                'assignment_type' => $context['assignment_type'] ?? null,
            ]);
            $context[$key] = null;
        }

        return $context;
    }

    private function orgForeignKeyExists(string $table, int $id): bool
    {
        $cacheKey = $table.':'.$id;
        if (! array_key_exists($cacheKey, self::$orgForeignKeyExistsCache)) {
            self::$orgForeignKeyExistsCache[$cacheKey] = Schema::hasTable($table)
                && Schema::hasColumn($table, 'id')
                && DB::table($table)->where('id', $id)->exists();
        }

        return self::$orgForeignKeyExistsCache[$cacheKey];
    }

    /**
     * Derive payroll table totals from the exact line arrays rendered by the payslip.
     *
     * @return array{gross_pay: float, total_deductions: float, net_pay: float, earning_lines: list<array<string, mixed>>, deduction_lines: list<array<string, mixed>>}
     */
    public function payslipLineTotalsFromSnapshot(array $snapshot): array
    {
        return $this->payslipLineTotalsFromNormalizedSnapshot($this->normalizeSnapshotForPayslipPdf($snapshot));
    }

    /**
     * UI totals for Finalize Payroll / payslip preview. Snaps daily-rate ₱0.03 gaps
     * to semi-monthly Regular pay display; does not rewrite stored payroll amounts.
     *
     * @return array{gross_pay: float, total_deductions: float, net_pay: float}
     */
    public function payslipDisplayTotalsFromSnapshot(array $snapshot, bool $alreadyNormalized = false): array
    {
        $normalized = $alreadyNormalized
            ? $snapshot
            : $this->normalizeSnapshotForPayslipPdf($snapshot);
        $computed = $this->payslipLineTotalsFromNormalizedSnapshot($normalized);
        $summary = is_array($normalized['summary'] ?? null) ? $normalized['summary'] : [];

        return [
            'gross_pay' => round((float) $computed['gross_pay'], 2),
            'total_deductions' => round((float) $computed['total_deductions'], 2),
            'net_pay' => round((float) $computed['net_pay'], 2),
        ];
    }

    /**
     * Align finalized payslip stored totals with payslip UI display totals.
     *
     * @return array{
     *   changed: bool,
     *   gross_pay: float,
     *   total_deductions: float,
     *   net_pay: float,
     *   before: array{display_gross_pay: mixed, display_net_pay: mixed, gross_pay: mixed, net_pay: mixed},
     *   after: array{display_gross_pay: float, display_net_pay: float}
     * }
     */
    public function repairFinalizedPayslipDisplayTotals(Payslip $payslip, bool $save = true): array
    {
        if (! in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            throw new \InvalidArgumentException('Only finalized payslip rows can be repaired.');
        }

        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $before = [
            'display_gross_pay' => $summary['display_gross_pay'] ?? null,
            'display_net_pay' => $summary['display_net_pay'] ?? null,
            'gross_pay' => $payslip->gross_pay,
            'net_pay' => $payslip->net_pay,
        ];

        $normalized = $this->normalizeSnapshotForPayslipPdf($snapshot);
        $displayTotals = $this->payslipLineTotalsFromNormalizedSnapshot($normalized);
        $normalizedSummary = is_array($normalized['summary'] ?? null) ? $normalized['summary'] : [];

        $newGross = round((float) $displayTotals['gross_pay'], 2);
        $newDeductions = round((float) $displayTotals['total_deductions'], 2);
        $newNet = round((float) $displayTotals['net_pay'], 2);

        $normalizedSummary['display_gross_pay'] = $newGross;
        $normalizedSummary['display_net_pay'] = $newNet;
        $normalized['summary'] = $normalizedSummary;

        $changed = abs((float) ($before['display_net_pay'] ?? 0) - $newNet) > 0.015
            || abs((float) ($before['display_gross_pay'] ?? 0) - $newGross) > 0.015
            || abs((float) ($payslip->gross_pay ?? 0) - $newGross) > 0.015
            || abs((float) ($payslip->net_pay ?? 0) - $newNet) > 0.015
            || abs((float) ($payslip->total_deductions ?? 0) - $newDeductions) > 0.015;

        $payslip->forceFill([
            'gross_pay' => $newGross,
            'total_deductions' => $newDeductions,
            'net_pay' => $newNet,
            'snapshot' => $normalized,
        ]);

        if ($changed && $save) {
            $payslip->save();
        }

        return [
            'changed' => $changed,
            'gross_pay' => $newGross,
            'total_deductions' => $newDeductions,
            'net_pay' => $newNet,
            'before' => $before,
            'after' => [
                'display_gross_pay' => $newGross,
                'display_net_pay' => $newNet,
            ],
        ];
    }

    /**
     * Reconcile a saved payslip row with the rendered payslip line totals.
     *
     * @return array{gross_pay: float, total_deductions: float, net_pay: float, changed: bool}
     */
    public function syncPayslipSummaryFromLines(Payslip $payslip, bool $save = true): array
    {
        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            $metrics = $this->frozenPayslipLineMetrics($payslip);

            return [
                'gross_pay' => $metrics['gross_pay'],
                'total_deductions' => $metrics['total_deductions'],
                'net_pay' => $metrics['net_pay'],
                'changed' => false,
            ];
        }

        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        $normalizedSnapshot = $this->normalizeSnapshotForPayslipPdf($snapshot);
        $lineTotals = $this->payslipLineTotalsFromNormalizedSnapshot($normalizedSnapshot);
        $normalizedSnapshot = $this->snapshotWithPayslipLineTotals($normalizedSnapshot, $lineTotals);

        $summaryGross = round((float) ($payslip->gross_pay ?? 0), 2);
        $summaryDeductions = round((float) ($payslip->total_deductions ?? 0), 2);
        $summaryNet = round((float) ($payslip->net_pay ?? 0), 2);
        $changed = $summaryGross !== $lineTotals['gross_pay']
            || $summaryDeductions !== $lineTotals['total_deductions']
            || $summaryNet !== $lineTotals['net_pay']
            || $normalizedSnapshot !== $snapshot;

        $employee = $payslip->relationLoaded('employee') && $payslip->employee instanceof User
            ? $payslip->employee
            : User::query()->select(['id', 'employee_code'])->find((int) $payslip->user_id);
        $this->logPayslipLineSummaryMismatchIfNeeded(
            $employee,
            $payslip,
            $summaryGross,
            $summaryDeductions,
            $summaryNet,
            $lineTotals
        );

        $payslip->forceFill([
            'gross_pay' => $lineTotals['gross_pay'],
            'total_deductions' => $lineTotals['total_deductions'],
            'net_pay' => $lineTotals['net_pay'],
            'snapshot' => $normalizedSnapshot,
        ]);

        if ($changed && $save) {
            $payslip->save();
        }

        return [
            'gross_pay' => $lineTotals['gross_pay'],
            'total_deductions' => $lineTotals['total_deductions'],
            'net_pay' => $lineTotals['net_pay'],
            'changed' => $changed,
        ];
    }

    /**
     * Drafts recompute display totals (refunds included). Finalized rows use the frozen columns
     * so payroll report Gross/Net and AUB salary stay on the same net as finalize.
     *
     * @return array{gross_pay: float, total_deductions: float, net_pay: float}
     */
    public function payslipTotalsForDisplay(Payslip $payslip): array
    {
        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);

        if (in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            return [
                'gross_pay' => round((float) ($payslip->gross_pay ?? 0), 2),
                'total_deductions' => round((float) ($payslip->total_deductions ?? 0), 2),
                'net_pay' => round((float) ($payslip->net_pay ?? 0), 2),
            ];
        }

        if (! is_array($snapshot) || $snapshot === []) {
            $metrics = $this->frozenPayslipLineMetrics($payslip);

            return [
                'gross_pay' => $metrics['gross_pay'],
                'total_deductions' => $metrics['total_deductions'],
                'net_pay' => $metrics['net_pay'],
            ];
        }

        if (round((float) ($payslip->gross_pay ?? 0), 2) > 0.0001) {
            $display = $this->payslipDisplayTotalsFromSnapshot(
                $this->frozenSnapshotForPayslipView($snapshot, $payslip),
                true
            );
            $stored = [
                'gross_pay' => round((float) ($payslip->gross_pay ?? 0), 2),
                'total_deductions' => round((float) ($payslip->total_deductions ?? 0), 2),
                'net_pay' => round((float) ($payslip->net_pay ?? 0), 2),
            ];

            if (abs($stored['gross_pay'] - $display['gross_pay']) <= 0.015) {
                return $stored;
            }

            if ($display['gross_pay'] > $stored['gross_pay'] + 0.015) {
                return [
                    'gross_pay' => $display['gross_pay'],
                    'total_deductions' => $display['total_deductions'] > 0.0001
                        ? $display['total_deductions']
                        : $stored['total_deductions'],
                    'net_pay' => round($display['gross_pay'] - (
                        $display['total_deductions'] > 0.0001
                            ? $display['total_deductions']
                            : $stored['total_deductions']
                    ), 2),
                ];
            }

            return $display;
        }

        return $this->payslipDisplayTotalsFromSnapshot(
            $this->frozenSnapshotForPayslipView($snapshot, $payslip)
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<array{
     *   line_key:string,
     *   component_code:string,
     *   component_name:string,
     *   schedule:string,
     *   calculation_standard:string,
     *   configured_amount:float,
     *   amount:float
     * }>
     */
    public function payrollDeductionLineCatalog(array $snapshot): array
    {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $lines = array_values(array_merge(
            $this->rawPayslipLineList($summary['payslip_deduction_lines'] ?? []),
            $this->normalizePayslipCustomDeductionLines($summary['payslip_custom_deduction_lines'] ?? [], $summary)
        ));

        $catalog = [];
        foreach ($lines as $index => $line) {
            $lineKey = $this->deductionCatalogLineKey($line, $index);
            $componentCode = trim((string) ($line['component_code'] ?? $line['code'] ?? ''));
            if ($componentCode === '' && preg_match('/^pay_component:(\d+)$/i', $lineKey, $matches)) {
                $componentCode = 'pay_component:'.$matches[1];
            }
            if ($componentCode === '') {
                $componentCode = $lineKey;
            }
            $catalog[] = [
                'line_key' => $lineKey,
                'component_code' => $componentCode,
                'component_name' => trim((string) ($line['label'] ?? $line['name'] ?? '')),
                'schedule' => trim((string) ($line['resolved_schedule'] ?? $line['component_schedule'] ?? $line['deduction_schedule_type'] ?? $line['earning_schedule_type'] ?? $line['schedule'] ?? '')),
                'calculation_standard' => trim((string) ($line['resolved_calculation_standard'] ?? $line['calculation_standard'] ?? '')),
                'configured_amount' => round((float) ($line['component_amount'] ?? $line['configured_amount'] ?? $line['amount'] ?? 0), 2),
                'amount' => round((float) ($line['amount'] ?? $line['resolved_amount'] ?? 0), 2),
            ];
        }

        return $catalog;
    }

    /**
     * Copy the draft payslip snapshot exactly and lock summary totals before status promotion.
     *
     * @param  bool  $trustDraftSnapshot  When true (queued batch finalize), reuse the admin-reviewed
     *                                   draft snapshot instead of rerunning live payroll computation.
     */
    public function freezePayslipSnapshotForFinalization(Payslip $payslip, bool $trustDraftSnapshot = false): Payslip
    {
        if (! in_array((string) $payslip->status, Payslip::lockingStatuses(), true)) {
            if ($trustDraftSnapshot) {
                // ponytail: assertDraftPayslipLinesArePersisted already synced lines when needed.
            } else {
                $employee = $payslip->relationLoaded('employee') && $payslip->employee instanceof User
                    ? $payslip->employee
                    : User::query()->find((int) $payslip->user_id);

                if ($employee instanceof User) {
                    $snapshotRaw = $payslip->snapshot ?? [];
                    $summary = is_array($snapshotRaw['summary'] ?? null) ? $snapshotRaw['summary'] : [];
                    if ($this->usesConsultantFixedPayslipLayout(
                        is_array($snapshotRaw) ? $snapshotRaw : [],
                        $summary
                    )) {
                        $payslip = $this->refreshConsultantDraftPayslipSnapshot($payslip, $employee);
                    } else {
                        $payslip = $this->refreshDraftPayslipFromLiveComputation($payslip, $employee);
                    }
                }
            }
        }

        $employee = $payslip->relationLoaded('employee') && $payslip->employee instanceof User
            ? $payslip->employee
            : User::query()->find((int) $payslip->user_id);
        if ($employee instanceof User) {
            $periodInput = $this->periodInputFromPayslip($payslip);
            $snapshotRaw = $payslip->snapshot;
            $snapshotForExemption = is_array($snapshotRaw)
                ? $snapshotRaw
                : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
            if (is_array($snapshotForExemption)) {
                $summaryForExemption = is_array($snapshotForExemption['summary'] ?? null)
                    ? $snapshotForExemption['summary']
                    : [];
                $existingExemption = is_array($summaryForExemption['government_deduction_exemption'] ?? null)
                    ? $summaryForExemption['government_deduction_exemption']
                    : null;
                $skipExemptionRefresh = $trustDraftSnapshot
                    && is_array($existingExemption)
                    && array_key_exists('active_for_period', $existingExemption);

                if (! $skipExemptionRefresh) {
                    $snapshotForExemption = $this->applyGovernmentExemptionToPayslipSnapshot(
                        $snapshotForExemption,
                        $employee,
                        ! empty($periodInput['from_date']) ? Carbon::parse((string) $periodInput['from_date']) : ($payslip->pay_period_start ?? now()),
                        ! empty($periodInput['to_date']) ? Carbon::parse((string) $periodInput['to_date']) : ($payslip->pay_period_end ?? now()),
                        (string) ($periodInput['payroll_module'] ?? PayrollBatchRun::MODULE_STANDARD)
                    );
                    $payslip->forceFill(['snapshot' => $snapshotForExemption]);
                }
            }
        }

        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }

        $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $snapshot = is_string($encoded)
            ? (json_decode($encoded, true) ?: [])
            : $snapshot;
        // Headline Gross/Net must match draft payslip UI (display_amount + refund lines), not raw line amounts.
        $displayTotals = $this->payslipDisplayTotalsFromSnapshot($snapshot);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $summary['gross_pay_this_period'] = $displayTotals['gross_pay'];
        $summary['total_deductions_this_period'] = $displayTotals['total_deductions'];
        $summary['net_pay_after_withholding_estimate'] = $displayTotals['net_pay'];
        $summary['display_gross_pay'] = $displayTotals['gross_pay'];
        $summary['display_net_pay'] = $displayTotals['net_pay'];
        // Leave adjustments are already inside the display net. Leaving the earlier
        // summary net in place pays that leave a second time.
        $summary['net_pay'] = $displayTotals['net_pay'];
        $summary['payroll_report_v2'] = true;
        $snapshot['summary'] = $summary;
        $snapshot['finalization_frozen_at'] = now()->toIso8601String();
        $snapshot['finalization_source'] = 'draft_snapshot_copy';

        $payslip->forceFill([
            'gross_pay' => $displayTotals['gross_pay'],
            'total_deductions' => $displayTotals['total_deductions'],
            'net_pay' => $displayTotals['net_pay'],
            'snapshot' => $snapshot,
        ]);
        $payslip->save();

        return $trustDraftSnapshot ? $payslip : ($payslip->fresh() ?? $payslip);
    }

    /**
     * @param  list<array<string, mixed>>  $draftLines
     * @param  list<array<string, mixed>>  $finalizedLines
     * @return list<array<string, mixed>>
     */
    public function deductionLineMismatches(array $draftLines, array $finalizedLines): array
    {
        $draftByKey = [];
        foreach ($draftLines as $line) {
            $draftByKey[(string) ($line['line_key'] ?? '')] = $line;
        }
        $finalByKey = [];
        foreach ($finalizedLines as $line) {
            $finalByKey[(string) ($line['line_key'] ?? '')] = $line;
        }

        $mismatches = [];
        $keys = array_values(array_unique(array_merge(array_keys($draftByKey), array_keys($finalByKey))));
        foreach ($keys as $key) {
            if ($key === '') {
                continue;
            }
            $draft = $draftByKey[$key] ?? null;
            $final = $finalByKey[$key] ?? null;
            if ($draft === null || $final === null) {
                $mismatches[] = [
                    'line_key' => $key,
                    'reason' => 'missing_line',
                    'draft' => $draft,
                    'finalized' => $final,
                ];

                continue;
            }

            $fields = ['component_code', 'amount', 'calculation_standard', 'schedule'];
            $fieldMismatch = [];
            foreach ($fields as $field) {
                $draftValue = $field === 'amount'
                    ? round((float) ($draft[$field] ?? 0), 2)
                    : trim((string) ($draft[$field] ?? ''));
                $finalValue = $field === 'amount'
                    ? round((float) ($final[$field] ?? 0), 2)
                    : trim((string) ($final[$field] ?? ''));
                if ($field === 'amount' ? abs($draftValue - $finalValue) >= 0.01 : $draftValue !== $finalValue) {
                    $fieldMismatch[$field] = ['draft' => $draftValue, 'finalized' => $finalValue];
                }
            }

            if ($fieldMismatch !== []) {
                $mismatches[] = [
                    'line_key' => $key,
                    'component_code' => (string) ($draft['component_code'] ?? $key),
                    'component_name' => (string) ($draft['component_name'] ?? ''),
                    'reason' => 'field_mismatch',
                    'fields' => $fieldMismatch,
                    'draft_amount' => round((float) ($draft['amount'] ?? 0), 2),
                    'finalized_amount' => round((float) ($final['amount'] ?? 0), 2),
                ];
            }
        }

        return $mismatches;
    }

    /**
     * @throws \RuntimeException
     */
    public function assertFrozenDeductionLinesMatch(
        Payslip $draftPayslip,
        Payslip $finalizedPayslip,
        int $payrollRunId,
        ?int $companyId,
        int $employeeId
    ): void {
        $draftSnapshot = is_array($draftPayslip->snapshot)
            ? $draftPayslip->snapshot
            : (is_string($draftPayslip->snapshot) ? json_decode($draftPayslip->snapshot, true) : []);
        $finalSnapshot = is_array($finalizedPayslip->snapshot)
            ? $finalizedPayslip->snapshot
            : (is_string($finalizedPayslip->snapshot) ? json_decode($finalizedPayslip->snapshot, true) : []);
        if (! is_array($draftSnapshot)) {
            $draftSnapshot = [];
        }
        if (! is_array($finalSnapshot)) {
            $finalSnapshot = [];
        }

        $draftLines = $this->payrollDeductionLineCatalog($draftSnapshot);
        $finalLines = $this->payrollDeductionLineCatalog($finalSnapshot);
        $mismatches = $this->deductionLineMismatches($draftLines, $finalLines);

        foreach ($mismatches as $mismatch) {
            Log::error('Payroll finalize deduction mismatch', [
                'payroll_run_id' => $payrollRunId,
                'employee_id' => $employeeId,
                'company_id' => $companyId,
                'component_code' => $mismatch['component_code'] ?? ($mismatch['line_key'] ?? null),
                'component_name' => $mismatch['component_name'] ?? null,
                'schedule' => data_get($mismatch, 'fields.schedule.draft') ?? data_get($mismatch, 'draft.schedule'),
                'calculation_standard' => data_get($mismatch, 'fields.calculation_standard.draft') ?? data_get($mismatch, 'draft.calculation_standard'),
                'configured_amount' => data_get($mismatch, 'draft.configured_amount'),
                'draft_amount' => $mismatch['draft_amount'] ?? data_get($mismatch, 'fields.amount.draft'),
                'finalized_amount' => $mismatch['finalized_amount'] ?? data_get($mismatch, 'fields.amount.finalized'),
                'mismatch' => $mismatch,
                'recompute_attempted' => false,
            ]);
        }

        if ($mismatches !== []) {
            throw new \RuntimeException('Finalization failed: finalized payroll does not match draft payroll.');
        }
    }

    /**
     * Shared computation for generate + preview — keeps one source of truth for payroll snapshot fields.
     *
     * Withholding tax (`withholding_tax_this_period_estimate`, `withholding_tax_monthly_estimate`) comes only from
     * {@see PayrollComputationService::computeEmployeePayroll} — same BIR RR 11-2018 Table A path as Government
     * Deductions / Compliance Audit (mandatory EE first, then tax; loans after tax in deduction order).
     *
     * @param  array<string, mixed>  $input
     * @return array{unique: array<string, mixed>, attributes: array<string, mixed>, plain_password: ?string}
     */
    private function computePayslipGenerationData(
        User $employee,
        array $input,
        bool $enforcePayrollWindowMutable = false,
        ?array $precomputed = null,
        ?array $precomputedPreview = null,
        ?PayCycle $precomputedCycle = null,
        ?array $ytdPriorOverride = null,
        ?object $timingSink = null,
        ?array $precomputedContext = null,
        bool $skipMutableCheck = false,
    ): array {
        if (is_array($precomputedContext) && count($precomputedContext) === 4) {
            [$from, $to, $preview, $cycle] = $precomputedContext;
        } else {
            [$from, $to, $preview, $cycle] = $this->resolveComputationContext($employee, $input);
        }
        $periodStart = $from->copy();
        $periodEnd = $to->copy();
        $from = $this->payrollEligibility->clampComputationStart($employee, $from, $to);
        if (is_array($precomputedPreview)) {
            $preview = $precomputedPreview;
        }
        if ($precomputedCycle instanceof PayCycle) {
            $cycle = $precomputedCycle;
        }
        if ($enforcePayrollWindowMutable && ! $skipMutableCheck) {
            $this->assertPayrollPeriodMutableForUserWindow((int) $employee->id, $from, $to);
        }

        $selectedCompanyId = ! empty($input['company_id'])
            ? (int) $input['company_id']
            : $employee->getEffectiveCompanyId();
        $selectedBranchId = ! empty($input['branch_id']) ? (int) $input['branch_id'] : null;
        $selectedDepartmentId = ! empty($input['department_id']) ? (int) $input['department_id'] : null;
        $payrollAssignment = $this->payrollEligibility->contextForEmployee(
            $employee,
            $selectedCompanyId !== null && $selectedCompanyId > 0 ? $selectedCompanyId : null,
            $selectedBranchId,
            $selectedDepartmentId,
            $from,
            $to
        );
        $payrollAssignment = $this->sanitizePayslipOrganizationContext($payrollAssignment, $employee);

        $periodCtx = [
            'pay_period_start' => $from->toDateString(),
            'pay_period_end' => $to->toDateString(),
            'selected_pay_date' => $preview['pay_date'] ?? null,
            'pay_cycle_preview' => $preview,
            'pay_cycle_code' => $cycle?->code ?? data_get($preview, 'pay_cycle_code', data_get($preview, 'code')),
            'semi_month_segment' => data_get($preview, 'semi_month_segment'),
            'company_id' => $payrollAssignment['company_id'] ?? $selectedCompanyId,
        ];
        if (! empty($input['payroll_batch_run_id'])) {
            $periodCtx['payroll_batch_run_id'] = (int) $input['payroll_batch_run_id'];
        }
        if ($timingSink !== null) {
            $periodCtx['_timing_sink'] = $timingSink;
        }

        $payrollModule = $this->resolvePayrollModule($input);
        $computed = is_array($precomputed)
            ? $precomputed
            : $this->computePayrollForModule(
                $employee,
                $from,
                $to,
                $payrollModule,
                $periodCtx,
                $preview
            );
        $summary = $computed['summary'] ?? [];

        $computedGrossPay = round(
            (float) ($summary['gross_pay_this_period']
                ?? ((float) ($summary['total_pay'] ?? 0) + (float) ($summary['non_basic_earnings_this_period'] ?? 0))),
            2
        );
        $empStat = (float) ($summary['employee_statutory_this_period'] ?? 0);
        $custDed = (float) ($summary['custom_deductions_this_period'] ?? 0);
        $wh = (float) ($summary['withholding_tax_this_period_estimate'] ?? 0);
        $computedTotalDed = round($empStat + $custDed + $wh, 2);
        $computedNetPay = (float) ($summary['net_pay_after_withholding_estimate'] ?? 0);

        $compBreakdown = $summary['compensation_breakdown'] ?? [];
        $taxClass = is_array($compBreakdown['tax_classification'] ?? null) ? $compBreakdown['tax_classification'] : [];
        $taxable = (float) ($taxClass['taxable_total'] ?? 0);
        $nonTax = (float) ($taxClass['non_taxable_total'] ?? 0);

        $ytdPrior = is_array($ytdPriorOverride)
            ? $ytdPriorOverride
            : $this->calculateYtd($employee, $from);

        $snapshot = [
            'computed_at' => now()->toIso8601String(),
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'pay_cycle_preview' => $preview,
            'daily_rate' => round((float) ($computed['daily_rate'] ?? 0), 2),
            'daily_rate_divisor_days' => (int) ($computed['daily_rate_divisor_days'] ?? 0),
            'monthly_basic_salary' => round((float) ($computed['basic_salary_used'] ?? 0), 2),
            'summary' => $summary,
            'daily_computation_days' => is_array($computed['days'] ?? null) ? $computed['days'] : [],
            'days_meta' => [
                'total_worked_minutes' => $summary['total_worked_minutes'] ?? 0,
                'total_regular_day_minutes' => $summary['total_regular_day_minutes'] ?? 0,
                'total_regular_night_minutes' => $summary['total_regular_night_minutes'] ?? 0,
                'total_ot_day_minutes' => $summary['total_ot_day_minutes'] ?? 0,
                'total_ot_night_minutes' => $summary['total_ot_night_minutes'] ?? 0,
            ],
        ];

        // Persist PDF table arrays as 0-based lists with no junk rows so DB + mPDF stay aligned.
        $snapshot = $this->normalizeSnapshotForPayslipPdf($snapshot);
        $snapshot = $this->applyGovernmentExemptionToPayslipSnapshot(
            $snapshot,
            $employee,
            $from,
            $to,
            $payrollModule
        );
        if ((! empty($input['include_13th_month_pay']) || ! empty($input['include_thirteenth_month']))
            && ! empty($input['payroll_batch_run_id'])) {
            $recoveredBasisLines = $this->recoverMissingThirteenthMonthCutoffs(
                $employee,  
                (int) ($payrollAssignment['company_id'] ?? $selectedCompanyId),
                $from,
                $to,
                Carbon::parse((string) ($preview['pay_date'] ?? $to->toDateString())),
                $payrollModule,
                $snapshot
            );
            $snapshot = $this->thirteenthMonthPay->applyToPayslipSnapshot(
                $snapshot,
                $employee,
                (int) ($payrollAssignment['company_id'] ?? $selectedCompanyId),
                Carbon::parse((string) ($preview['pay_date'] ?? $to->toDateString())),
                (int) $input['payroll_batch_run_id'],
                $payrollModule,
                $recoveredBasisLines
            );
        }
        $snapshot = $this->applyRefundAdjustmentsToSnapshot($snapshot, $employee, $from, $to);
        $lineTotals = $this->payslipLineTotalsFromNormalizedSnapshot($snapshot);
        $snapshot = $this->snapshotWithPayslipLineTotals($snapshot, $lineTotals);
        $grossPay = $lineTotals['gross_pay'];
        $totalDed = $lineTotals['total_deductions'];
        $netPay = $lineTotals['net_pay'];
        $this->logPayslipLineSummaryMismatchIfNeeded(
            $employee,
            null,
            $computedGrossPay,
            $computedTotalDed,
            round($computedNetPay, 2),
            $lineTotals
        );

        $payDate = isset($preview['pay_date']) ? Carbon::parse((string) $preview['pay_date']) : $to->copy();

        $companyId = $payrollAssignment['company_id'] ?? $selectedCompanyId;
        $finalPay = (bool) ($input['is_final_pay'] ?? false)
            || EmploymentStatus::tryFromStored($employee->employment_status) === EmploymentStatus::Separated;

        $plainPassword = ! empty($input['password_protect']) ? $this->randomPdfPassword() : null;

        return [
            'unique' => [
                'user_id' => $employee->id,
                'company_id' => $companyId,
                'payroll_module' => $payrollModule,
                'pay_period_start' => $periodStart->toDateString(),
                'pay_period_end' => $periodEnd->toDateString(),
                'period_slot' => 0,
            ],
            'attributes' => [
                'payroll_module' => $payrollModule,
                'payroll_period_id' => $input['payroll_period_id'] ?? null,
                'payroll_batch_run_id' => ! empty($input['payroll_batch_run_id']) ? (int) $input['payroll_batch_run_id'] : null,
                'pay_cycle_id' => $cycle?->id,
                'company_id' => $companyId,
                'branch_id' => $payrollAssignment['branch_id'] ?? $employee->branch_id,
                'division_id' => $payrollAssignment['division_id'] ?? null,
                'department_id' => $payrollAssignment['department_id'] ?? $employee->department_id,
                'section_unit_id' => $payrollAssignment['section_unit_id'] ?? null,
                'assignment_id' => $payrollAssignment['assignment_id'] ?? null,
                'assignment_type' => $payrollAssignment['assignment_type'] ?? null,
                'pay_date' => $payDate->toDateString(),
                'cycle_label' => $preview['cycle_label'] ?? $cycle?->name,
                'gross_pay' => $grossPay,
                'total_deductions' => $totalDed,
                'net_pay' => $netPay,
                'ytd_gross' => round($ytdPrior['ytd_gross'] + $grossPay, 2),
                'ytd_deductions' => round($ytdPrior['ytd_deductions'] + $totalDed, 2),
                'ytd_tax' => round($ytdPrior['ytd_tax'] + $wh, 2),
                'taxable_total_this_period' => $taxable,
                'non_taxable_total_this_period' => $nonTax,
                'is_final_pay' => $finalPay,
                'snapshot' => $snapshot,
                'status' => Payslip::STATUS_DRAFT,
            ],
            'plain_password' => $plainPassword,
        ];
    }

    /**
     * Bulk payslip generation (company / branch / department). Uses chunking for memory efficiency.
     *
     * @param  array<string, mixed>  $periodInput  from_date, to_date, pay_cycle_id?, reference_date?
     * @param  bool  $withPdf  When false, persist rows only (no PDFs).
     * @return array{payslip_ids: list<int>, timings: array<string, float>}
     */
    public function generateBulkPayslips(
        ?int $companyId,
        ?int $branchId,
        ?int $departmentId,
        ?array $employeeIds,
        array $periodInput,
        ?User $actor = null,
        bool $withPdf = true,
        ?PayrollBatchRun $progressRun = null
    ): array {
        $startedAt = microtime(true);
        $this->payrollComputation->flushRuntimeCaches();
        if ($progressRun instanceof PayrollBatchRun) {
            $periodInput['payroll_batch_run_id'] = (int) $progressRun->id;
        }
        if ($companyId !== null) {
            $periodInput['company_id'] = $companyId;
        }
        if ($branchId !== null) {
            $periodInput['branch_id'] = $branchId;
        }
        if ($departmentId !== null) {
            $periodInput['department_id'] = $departmentId;
        }

        $timingSink = null;
        if (! $withPdf) {
            $timingSink = (object) [
                'load_schedules_ms' => 0.0,
                'daily_iteration_ms' => 0.0,
                'load_pay_components_ms' => 0.0,
                'load_deductions_ms' => 0.0,
                'compute_loop_ms' => 0.0,
            ];
        }

        $timings = [
            'load_employees_ms' => 0.0,
            'generation_loop_ms' => 0.0,
            'bulk_upsert_ms' => 0.0,
        ];
        $periodStartForEligibility = ! empty($periodInput['from_date'])
            ? Carbon::parse((string) $periodInput['from_date'])->startOfDay()
            : null;
        $periodEndForEligibility = ! empty($periodInput['to_date'])
            ? Carbon::parse((string) $periodInput['to_date'])->startOfDay()
            : null;
        $payrollModule = $progressRun instanceof PayrollBatchRun
            ? $this->normalizePayrollModule((string) ($progressRun->payroll_module ?? PayrollBatchRun::MODULE_STANDARD))
            : $this->resolvePayrollModule($periodInput);
        $periodInput['payroll_module'] = $payrollModule;

        $q = $this->payrollEligibility->query(
            $companyId,
            $branchId,
            $departmentId,
            $periodStartForEligibility,
            $periodEndForEligibility,
            $actor,
            $this->dataScopeService,
            $payrollModule
        );

        if (is_array($employeeIds) && count($employeeIds) > 0) {
            $q->whereIn('id', $employeeIds);
        }
        if ($progressRun instanceof PayrollBatchRun) {
            $this->payrollEligibility->applyConsultantStatusFilter($q, $progressRun->employee_status_filter);
        }

        $orderedIds = (clone $q)->orderByLastName()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $employeeCount = count($orderedIds);
        $periodStartForYtd = Carbon::parse((string) ($periodInput['from_date'] ?? now()->toDateString()))->startOfDay();

        $ids = [];
        $processedEmployees = 0;
        $failedEmployees = 0;
        $employeeFailureMessages = [];
        $generationCancelled = false;
        if ($progressRun instanceof PayrollBatchRun) {
            $this->updateBatchRunProgress($progressRun, [
                'total_employees' => $employeeCount,
                'processed_employees' => 0,
                'failed_employees' => 0,
            ]);
        }

        $fromStr = (string) ($periodInput['from_date'] ?? '');
        $toStr = (string) ($periodInput['to_date'] ?? '');
        $prefetchTimings = [];
        $prefetchAttendance = $payrollModule !== PayrollBatchRun::MODULE_EXECOM
            && ! $withPdf
            && $fromStr !== ''
            && $toStr !== ''
            && $employeeCount > 0;
        $sharedComputationContext = null;
        $attendanceRowsCount = 0;
        $payComponentRowsCount = 0;

        if ($prefetchAttendance) {
            $prefetchTimings = $this->payrollComputation->beginBulkPayrollAttendancePrefetch(
                $orderedIds,
                Carbon::parse($fromStr)->startOfDay(),
                Carbon::parse($toStr)->startOfDay(),
                $companyId,
                $progressRun instanceof PayrollBatchRun ? (int) $progressRun->id : null
            );
            $attendanceRowsCount = (int) (($prefetchTimings['corrections_count'] ?? 0)
                + ($prefetchTimings['logs_count'] ?? 0)
                + ($prefetchTimings['leave_rows_count'] ?? 0)
                + ($prefetchTimings['overtime_rows_count'] ?? 0));

            PayrollPeriodLock::assertMutableForUserIds(
                $orderedIds,
                Carbon::parse($fromStr)->startOfDay(),
                Carbon::parse($toStr)->startOfDay()
            );

            $anchorUser = User::query()->whereKey($orderedIds[0])->first();
            if ($anchorUser instanceof User) {
                $sharedComputationContext = $this->resolveComputationContext($anchorUser, $periodInput);
            }
        }

        $allUsersById = collect();
        if (! $withPdf && $orderedIds !== []) {
            $employeeQueryStartedAt = microtime(true);
            $allUsersById = User::query()
                ->whereIn('id', $orderedIds)
                ->get()
                ->loadMissing([
                    'company',
                    'branch',
                    'departmentRelation',
                    'governmentIds',
                    'payCycle',
                    'workingSchedule',
                ])
                ->keyBy('id');
            $timings['load_employees_ms'] += (microtime(true) - $employeeQueryStartedAt) * 1000;
        }

        try {
            if ($prefetchAttendance) {
                BulkPayrollDraftContext::$active = true;
            }

            if ($prefetchAttendance && $allUsersById->isNotEmpty()) {
                $warmStartedAt = microtime(true);
                $calculator = app(PayrollCalculatorService::class);
                foreach ($allUsersById as $user) {
                    if (! $user instanceof User) {
                        continue;
                    }
                    $calculator->buildEmployeeCompensationSummary($user, [
                        'as_of_date' => $toStr,
                        'include_deduction_schedule_catalog' => false,
                        'cache' => true,
                    ]);
                }
                $prefetchTimings['warm_compensation_ms'] = (microtime(true) - $warmStartedAt) * 1000;
            }

            foreach (array_chunk($orderedIds, self::DRAFT_GENERATION_CHUNK_SIZE) as $chunkIds) {
                if ($this->draftGenerationWasCancelled($progressRun)) {
                    $generationCancelled = true;
                    break;
                }
                if ($chunkIds === []) {
                    continue;
                }

                if ($withPdf) {
                    $users = User::query()
                        ->whereIn('id', $chunkIds)
                        ->get()
                        ->sortBy(fn (User $u) => array_search($u->id, $chunkIds, true))
                        ->values();
                    $employeeQueryStartedAt = microtime(true);
                    $users->loadMissing([
                        'company',
                        'branch',
                        'departmentRelation',
                        'governmentIds',
                        'payCycle',
                        'workingSchedule',
                    ]);
                    $timings['load_employees_ms'] += (microtime(true) - $employeeQueryStartedAt) * 1000;
                    $loopStartedAt = microtime(true);
                    foreach ($users as $user) {
                        $ids[] = $this->generatePayslip($user, $periodInput, $withPdf)['payslip']->id;
                    }
                    $timings['generation_loop_ms'] += (microtime(true) - $loopStartedAt) * 1000;

                    continue;
                }

                $users = collect($chunkIds)
                    ->map(fn (int $id) => $allUsersById->get($id))
                    ->filter(fn ($user) => $user instanceof User)
                    ->values();

                $ytdChunk = $this->bulkYtdPriorBalances($chunkIds, $periodStartForYtd);

                $now = now();
                $rows = [];
                $periodStartStr = null;
                $periodEndStr = null;
                $loopStartedAt = microtime(true);
                foreach ($users as $user) {
                    $uid = (int) $user->id;
                    try {
                        $gen = $this->computePayslipGenerationData(
                            $user,
                            $periodInput,
                            true,
                            null,
                            null,
                            null,
                            $ytdChunk[$uid] ?? ['ytd_gross' => 0.0, 'ytd_deductions' => 0.0, 'ytd_tax' => 0.0],
                            $timingSink,
                            $sharedComputationContext,
                            skipMutableCheck: true,
                        );
                    } catch (\Throwable $e) {
                        $failedEmployees++;
                        $employeeName = trim((string) ($user->display_name ?? $user->name ?? ''));
                        $message = sprintf(
                            'Employee %s (user_id=%d): %s',
                            $employeeName !== '' ? $employeeName : 'unknown',
                            $uid,
                            $e->getMessage()
                        );
                        $employeeFailureMessages[] = $message;
                        Log::error('payroll.batch.employee_failed', [
                            'payroll_batch_run_id' => $progressRun instanceof PayrollBatchRun ? (int) $progressRun->id : null,
                            'payroll_module' => $payrollModule,
                            'employee_id' => $uid,
                            'employee_name' => $employeeName,
                            'message' => $e->getMessage(),
                        ]);
                        report($e);

                        continue;
                    }

                    $row = array_merge($gen['unique'], $gen['attributes']);
                    $row['period_slot'] = 0;
                    $periodStartStr ??= (string) $gen['unique']['pay_period_start'];
                    $periodEndStr ??= (string) $gen['unique']['pay_period_end'];
                    if (isset($row['snapshot']) && is_array($row['snapshot'])) {
                        $row['snapshot'] = json_encode($row['snapshot'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    }
                    $row['pdf_password_protected'] = $gen['plain_password'] !== null;
                    $row['updated_at'] = $now;
                    $row['created_at'] = $now;
                    $rows[] = $row;
                }
                $timings['generation_loop_ms'] += (microtime(true) - $loopStartedAt) * 1000;

                if ($rows === [] || $periodStartStr === null || $periodEndStr === null) {
                    continue;
                }

                if ($this->draftGenerationWasCancelled($progressRun)) {
                    $generationCancelled = true;
                    break;
                }

                $upsertStartedAt = microtime(true);
                DB::transaction(function () use ($rows, $periodStartStr, $periodEndStr) {
                    $periodLinks = [];
                    $upsertRows = [];
                    foreach ($rows as $row) {
                        $periodId = isset($row['payroll_period_id']) ? (int) $row['payroll_period_id'] : 0;
                        $uid = (int) ($row['user_id'] ?? 0);
                        if ($periodId > 0 && $uid > 0) {
                            $periodLinks[$uid] = $periodId;
                        }
                        $clean = $row;
                        unset($clean['payroll_period_id']);
                        $upsertRows[] = $clean;
                    }

                    Payslip::query()->upsert(
                        $upsertRows,
                        ['user_id', 'company_id', 'pay_period_start', 'pay_period_end', 'period_slot'],
                        [
                            'pay_cycle_id',
                            'payroll_batch_run_id',
                            'company_id',
                            'branch_id',
                            'division_id',
                            'department_id',
                            'section_unit_id',
                            'assignment_id',
                            'assignment_type',
                            'pay_date',
                            'cycle_label',
                            'gross_pay',
                            'total_deductions',
                            'net_pay',
                            'ytd_gross',
                            'ytd_deductions',
                            'ytd_tax',
                            'taxable_total_this_period',
                            'non_taxable_total_this_period',
                            'is_final_pay',
                            'snapshot',
                            'status',
                            'pdf_password_protected',
                            'updated_at',
                        ]
                    );

                    // Every generated draft must be mirrored into payroll_employees/payroll_lines.
                    // Previously this ran only when payroll_period_id was present, so custom-date
                    // batches kept the 13th-month line in JSON but never inserted the table row.
                    foreach ($upsertRows as $upsertRow) {
                        $uid = (int) ($upsertRow['user_id'] ?? 0);
                        $companyIdForRow = isset($upsertRow['company_id']) ? (int) $upsertRow['company_id'] : null;
                        if ($uid <= 0) {
                            continue;
                        }
                        $payslip = Payslip::query()
                            ->where('user_id', $uid)
                            ->where('company_id', $companyIdForRow)
                            ->whereDate('pay_period_start', $periodStartStr)
                            ->whereDate('pay_period_end', $periodEndStr)
                            ->where('period_slot', 0)
                            ->where('status', '!=', Payslip::STATUS_VOIDED)
                            ->orderByDesc('id')
                            ->first();
                        if ($payslip instanceof Payslip) {
                            $periodId = (int) ($periodLinks[$uid] ?? 0);
                            if ($periodId > 0) {
                                $this->assignPayrollPeriodId($payslip, $periodId);
                            }
                            $this->ensureDraftPayrollLinesSynced($payslip);
                        }
                    }
                });
                $timings['bulk_upsert_ms'] += (microtime(true) - $upsertStartedAt) * 1000;
                $processedEmployees += count($rows);
                if ($progressRun instanceof PayrollBatchRun) {
                    $progressPayload = [
                        'processed_employees' => $processedEmployees,
                        'employee_count' => $processedEmployees,
                        'total_employees' => $employeeCount,
                        'failed_employees' => $failedEmployees,
                    ];
                    if ($employeeFailureMessages !== []) {
                        $progressPayload['error_message'] = Str::limit(implode(' | ', $employeeFailureMessages), 2000, '...');
                    }
                    $this->updateBatchRunProgress($progressRun, $progressPayload);
                }
            }
        } finally {
            BulkPayrollDraftContext::$active = false;
            if ($prefetchAttendance) {
                $this->payrollComputation->endBulkPayrollAttendancePrefetch();
            }
        }

        if (! $generationCancelled && ! $withPdf && $orderedIds !== [] && $fromStr !== '' && $toStr !== '') {
            $upsertStartedAt = microtime(true);
            $ids = Payslip::query()
                ->whereIn('user_id', $orderedIds)
                ->when($progressRun instanceof PayrollBatchRun, fn ($q) => $q->where('payroll_batch_run_id', (int) $progressRun->id))
                ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
                ->whereDate('pay_period_start', $fromStr)
                ->whereDate('pay_period_end', $toStr)
                ->where('period_slot', 0)
                ->where('status', Payslip::STATUS_DRAFT)
                ->whereNull('voided_at')
                ->orderBy('user_id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $timings['bulk_upsert_ms'] += (microtime(true) - $upsertStartedAt) * 1000;
        }

        $sink = $timingSink ?? (object) [];
        $payloadTimings = [
            'load_employees_ms' => round($timings['load_employees_ms'], 2),
            'load_attendance_ms' => round((float) (($prefetchTimings['corrections_ms'] ?? 0) + ($prefetchTimings['ot_stub_ms'] ?? 0)), 2),
            'load_attendance_logs_ms' => round((float) ($prefetchTimings['logs_ms'] ?? 0), 2),
            'load_schedules_ms' => round((float) ($sink->load_schedules_ms ?? 0), 2),
            'load_pay_components_ms' => round((float) ($sink->load_pay_components_ms ?? 0), 2),
            'load_deductions_ms' => round((float) ($sink->load_deductions_ms ?? 0), 2),
            'load_contributions_ms' => round((float) ($sink->load_contributions_ms ?? 0), 2),
            'load_allowances_ms' => 0.0,
            'load_leaves_ms' => round((float) ($prefetchTimings['load_leaves_ms'] ?? 0), 2),
            'load_overtime_ms' => round((float) ($prefetchTimings['load_overtime_ms'] ?? 0), 2),
            'seed_attendance_log_cache_ms' => round((float) ($prefetchTimings['seed_attendance_log_cache_ms'] ?? 0), 2),
            'load_compute_context_ms' => round((float) ($prefetchTimings['load_compute_context_ms'] ?? 0), 2),
            'compute_loop_ms' => round(
                (float) ($sink->daily_iteration_ms ?? 0) + (float) ($sink->compute_loop_ms ?? 0),
                2
            ),
            'bulk_insert_payrolls_ms' => round($timings['bulk_upsert_ms'], 2),
            'bulk_insert_payroll_details_ms' => 0.0,
            'insert_payroll_rows_ms' => round($timings['bulk_upsert_ms'], 2),
            'insert_payroll_details_ms' => 0.0,
            'bulk_insert_ms' => round($timings['bulk_upsert_ms'], 2),
            'pdf_generation_ms' => $withPdf ? round($timings['generation_loop_ms'], 2) : 0.0,
            'total_job_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            'total_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            'employee_count' => $employeeCount,
            'attendance_rows_count' => $attendanceRowsCount,
            'pay_component_rows_count' => $payComponentRowsCount,
        ];

        Log::info('Payslip bulk generation completed', [
            'generated_count' => count($ids),
            'timings_ms' => $payloadTimings,
            'with_pdf' => $withPdf,
        ]);

        return [
            'payslip_ids' => $ids,
            'timings' => $payloadTimings,
            'failed_employees' => $failedEmployees,
            'employee_errors' => $employeeFailureMessages,
        ];
    }

    private function draftGenerationWasCancelled(?PayrollBatchRun $progressRun): bool
    {
        if (! $progressRun instanceof PayrollBatchRun) {
            return false;
        }

        $status = PayrollBatchRun::query()
            ->whereKey((int) $progressRun->id)
            ->value('status');

        return $status === null || (string) $status === PayrollBatchRun::STATUS_VOIDED;
    }

    public function generatePdf(Payslip $payslip, User $employee, ?string $plainPassword = null, ?string $relativeOverride = null): string
    {
        $employee->loadMissing(['company', 'branch', 'departmentRelation', 'governmentIds']);
        $company = $employee->company ?? ($payslip->company_id ? Company::query()->find($payslip->company_id) : null);

        $snapshotForView = $this->snapshotForPayslipRender($payslip, $employee);
        $this->logPayslipPdfContext($payslip, $employee, $snapshotForView, 'generatePdf');

        $html = view('payslips.pdf', [
            'payslip' => $payslip,
            'employee' => $employee,
            'company' => $company,
            'snapshot' => $snapshotForView,
            // Download should use the standard payslip layout.
            'printMode' => false,
            'govIds' => (object) $this->governmentIdFieldsForPayslip($employee),
            'employmentStatusLabel' => $this->employmentStatusLabelForPayslip($employee),
            'employmentTypeLabel' => $this->employmentTypeLabelForPayslip($employee),
        ])->render();
        $sanitized = $this->sanitizeHtmlForPdfRenderer($html);
        $this->logPayslipTableArraysBeforeWriteHtml($payslip, $employee, $snapshotForView, 'generatePdf', strlen($sanitized));
        $pdfBytes = $this->renderHtmlToPdfWithBrowsershot($sanitized, 'generatePdf');

        $relative = $relativeOverride ?? ('payslips/'.$payslip->id.'/payslip.pdf');
        Storage::disk('local')->makeDirectory(dirname($relative));
        Storage::disk('local')->put($relative, $pdfBytes);
        $full = storage_path('app/private/'.$relative);

        if ($plainPassword !== null && $plainPassword !== '') {
            try {
                $this->applyPdfPassword($full, $plainPassword);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $relative;
    }

    /**
     * Return an on-disk payslip PDF path (relative to storage/app/private), reusing {@see Payslip::$pdf_path}
     * when the file already exists — avoids a slow Browsershot pass for bulk ZIP exports after finalize.
     *
     * @param  bool  $forceRegenerate  When true, always run {@see generatePdf()} (e.g. HR explicitly wants a refresh).
     */
    public function ensurePayslipPdfOnDisk(Payslip $payslip, User $employee, bool $forceRegenerate = false): string
    {
        $relative = $payslip->pdf_path;
        if (! $forceRegenerate && is_string($relative) && trim($relative) !== '') {
            $full = storage_path('app/private/'.$relative);
            if (is_file($full)) {
                return $relative;
            }
        }

        $relative = $this->generatePdf($payslip, $employee);
        $payslip->forceFill(['pdf_path' => $relative])->saveQuietly();

        return $relative;
    }

    /**
     * Optional print-optimized PDF (same data, print CSS).
     */
    public function generatePrintPdf(Payslip $payslip, User $employee): string
    {
        $employee->loadMissing(['company', 'branch', 'departmentRelation', 'governmentIds']);
        $company = $employee->company ?? ($payslip->company_id ? Company::query()->find($payslip->company_id) : null);

        $snapshotForView = $this->snapshotForPayslipRender($payslip, $employee);
        $this->logPayslipPdfContext($payslip, $employee, $snapshotForView, 'generatePrintPdf');

        $html = view('payslips.pdf', [
            'payslip' => $payslip,
            'employee' => $employee,
            'company' => $company,
            'snapshot' => $snapshotForView,
            'printMode' => true,
            'govIds' => (object) $this->governmentIdFieldsForPayslip($employee),
            'employmentStatusLabel' => $this->employmentStatusLabelForPayslip($employee),
            'employmentTypeLabel' => $this->employmentTypeLabelForPayslip($employee),
        ])->render();
        $sanitized = $this->sanitizeHtmlForPdfRenderer($html);
        $this->logPayslipTableArraysBeforeWriteHtml($payslip, $employee, $snapshotForView, 'generatePrintPdf', strlen($sanitized));
        $pdfBytes = $this->renderHtmlToPdfWithBrowsershot($sanitized, 'generatePrintPdf');
        $relative = 'payslips/'.$payslip->id.'/payslip-print.pdf';
        Storage::disk('local')->makeDirectory(dirname($relative));
        Storage::disk('local')->put($relative, $pdfBytes);

        return $relative;
    }

    /**
     * Render payslip HTML to PDF using real Chromium via Browsershot.
     * This mirrors browser print output and avoids mPDF table pagination anomalies.
     */
    private function renderHtmlToPdfWithBrowsershot(string $html, string $stage): string
    {
        $tmp = storage_path('app/private/browsershot-temp');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }

        try {
            $shot = Browsershot::html($html)
                ->format('A4')
                ->margins(10, 10, 10, 10)
                ->showBackground()
                ->setOption('printBackground', true)
                ->setOption('preferCSSPageSize', true)
                ->timeout(120)
                ->noSandbox()
                ->setTemporaryDirectory($tmp);

            $this->browsershotEnvironment->configure($shot);

            return $shot->pdf();
        } catch (Throwable $e) {
            $chromePath = $this->browsershotEnvironment->resolveChromePath();
            Log::error('Payslip PDF: Browsershot render failed', [
                'stage' => $stage,
                'exception' => $e->getMessage(),
                'exception_class' => $e::class,
                'chrome_path' => $chromePath,
                'node_module_path' => $this->browsershotEnvironment->resolveNodeModulePath(),
            ]);
            throw $e;
        }
    }

    /**
     * Normalize rendered HTML to valid UTF-8 before PDF rendering.
     * Some legacy DB text may include malformed byte sequences.
     */
    private function sanitizeHtmlForPdfRenderer(string $html): string
    {
        if ($html === '') {
            return '';
        }

        // mPDF reserves `{colsum…}` and `{iteration …}` inside table rendering; employee/HR text that
        // contains those substrings can trigger PHP 8+ notices/errors in mPDF (e.g. undefined offsets).
        // Encode the opening brace so the PDF still shows `{…}` but mPDF does not treat them as controls.
        $html = preg_replace_callback('/\{colsum[0-9_]*\}/i', static function (array $m): string {
            return '&#123;'.substr($m[0], 1);
        }, $html) ?? $html;
        $html = preg_replace_callback('/\{iteration\s+([a-zA-Z0-9_]+)\}/', static function (array $m): string {
            return '&#123;iteration '.$m[1].'}';
        }, $html) ?? $html;

        // Strip BOM; remove C0 controls except TAB/LF/CR (can break HTML/XML parsers).
        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html) ?? $html;
        $html = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $html) ?? $html;

        // Same coercion mPDF uses when ignore_invalid_utf8 is on: UTF-8 → UTF-32 → UTF-8.
        if (function_exists('mb_convert_encoding')) {
            try {
                $html = mb_convert_encoding(mb_convert_encoding($html, 'UTF-32', 'UTF-8'), 'UTF-8', 'UTF-32');
            } catch (\Throwable) {
                // keep $html; iconv pass below may still help
            }
        }

        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $html);
        if (is_string($clean) && $clean !== '') {
            return $clean;
        }

        return is_string($html) ? $html : '';
    }

    /**
     * Normalize a stored/generated payslip snapshot before returning it to UI or PDF rendering.
     *
     * Stored snapshots can outlive payroll logic fixes, so this view-layer normalization also repairs
     * Regular Pay from daily computation days when the saved line still says full scheduled days.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function normalizeSnapshotForPayslipView(array $snapshot): array
    {
        return $this->normalizeSnapshotForPayslipPdf($snapshot);
    }

    /**
     * Frozen finalized snapshots render stored line values, while hiding zero off-cycle
     * deduction placeholders that are not scheduled for this payroll date.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function frozenSnapshotForPayslipView(array $snapshot, ?Payslip $payslip = null): array
    {
        $out = $snapshot;
        $summary = is_array($out['summary'] ?? null) ? $out['summary'] : [];
        $immutable = $payslip instanceof Payslip
            && in_array((string) $payslip->status, Payslip::lockingStatuses(), true);
        $summary = $this->coerceSummaryTableArraysToZeroIndexedLists($summary);
        if (! $immutable && $payslip instanceof Payslip && $payslip->pay_period_start !== null && $payslip->pay_period_end !== null) {
            $summary = $this->stripIneligibleRefundLinesFromSummary(
                $summary,
                $payslip->pay_period_start->toDateString(),
                $payslip->pay_period_end->toDateString(),
                (int) $payslip->user_id
            );
        }
        $summary = $this->stripRefundsExcludedFromDisplayGross($summary);
        if ($this->isExecomSnapshot($out, $summary)) {
            $summary = $this->sanitizeExecomPayslipSummary($summary);
        } elseif ($this->usesConsultantFixedPayslipLayout($out, $summary)) {
            $summary = $this->sanitizeConsultantPayslipSummary($summary, $out);
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $out);
        } elseif ($this->isConsultantNoWorkNoPaySnapshot($out, $summary)) {
            // Attendance-driven consultant: keep the regular layout, but still honour the
            // consultant employment policy (overtime / holiday pay / paid leave toggles).
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $out);
        }
        if (! $immutable && $this->usesConsultantFixedPayslipLayout($out, $summary) && $payslip instanceof Payslip) {
            $employee = $payslip->relationLoaded('user') ? $payslip->user : User::query()->find($payslip->user_id);
            if ($employee instanceof User) {
                $summary = $this->alignConsultantPayslipDailyRate(
                    $summary,
                    $employee,
                    $payslip->pay_period_end
                );
                if (isset($summary['daily_rate'])) {
                    $out['daily_rate'] = $summary['daily_rate'];
                }
                if (isset($summary['daily_rate_divisor_days'])) {
                    $out['daily_rate_divisor_days'] = $summary['daily_rate_divisor_days'];
                }
            }
        }
        if ($immutable && $payslip instanceof Payslip) {
            return $this->immutableFrozenSnapshotForPayslipView($out, $summary, $payslip);
        }
        $summary = $this->withPayslipSalaryDisplay($summary, $out);
        $dailyComputationDays = $this->cleanDailyComputationDays($out['daily_computation_days'] ?? null);
        $dailyRate = (float) ($summary['daily_rate'] ?? ($out['daily_rate'] ?? 0));
        $regularHourlyRate = $dailyRate > 0 ? ($dailyRate / 8.0) : null;
        if (! $this->isExecomSnapshot($out, $summary) && ! $this->usesConsultantFixedPayslipLayout($out, $summary)) {
            $summary = $this->repairMissingUnworkedHolidayEarningLines($summary, $dailyComputationDays);
        }
        if (! $this->isExecomSnapshot($out, $summary) && ! $this->usesConsultantFixedPayslipLayout($out, $summary)) {
            $summary = $this->repairFixedSemiMonthlyPayslipDisplay($summary, $dailyComputationDays, $dailyRate);
        }
        $summary = $this->precomputeWorkedHolidayDisplayMetadata($summary, $dailyRate);
        $regularPayPresentDays = $this->resolveRegularPayPresentDaysCount($summary, $dailyComputationDays);
        if (! $this->isExecomSnapshot($out, $summary) && ! $this->usesConsultantFixedPayslipLayout($out, $summary)) {
            $summary = $this->normalizeFrozenRegularPayLines(
                $summary,
                $dailyComputationDays,
                $regularHourlyRate,
                $regularPayPresentDays
            );
            if ($dailyComputationDays !== []) {
                if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
                    $summary['attendance_pay_breakdown'] = app(PayrollComputationService::class)
                        ->buildFixedRegularAttendancePayBreakdown($dailyComputationDays, $dailyRate);
                } else {
                    $summary['attendance_pay_breakdown'] = $this->buildAttendancePayBreakdown(
                        $summary,
                        $dailyComputationDays,
                        false
                    );
                }
            }
            $summary['unworked_holiday_present_day_units'] = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
            $summary = $this->applyRegularPayDisplayAmounts(
                $summary,
                $regularPayPresentDays,
                $dailyRate
            );
        }
        $summary = $this->normalizeAttendancePayBreakdownDetails($summary);
        if (! isset($summary['unworked_holiday_present_day_units'])) {
            $summary['unworked_holiday_present_day_units'] = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
        }
        $summary = $this->applyWorkedHolidayDisplaySplit($summary, $dailyRate);
        $isConsultantSnapshot = $this->usesConsultantFixedPayslipLayout($out, $summary);
        $isExecomSnapshot = $this->isExecomSnapshot($out, $summary);
        if (! $isConsultantSnapshot && ! $isExecomSnapshot) {
            $summary = $this->attachRegularPayAfterReductionsDisplay($summary, $dailyComputationDays);
        }
        $summary['daily_computation_earning_lines'] = $this->reorderDailyComputationEarningLinesForDisplay(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : []
        );
        $summary['daily_computation_earning_lines'] = $this->hideUnworkedHolidayLinesFromPayslipDisplay(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : []
        );
        $summary = $this->ensureRegularPayDisplayLineWhenMissing($summary, $regularPayPresentDays, $dailyRate);
        $summary = ($isConsultantSnapshot || $isExecomSnapshot)
            ? $this->refreshFixedPayrollDisplayTotals($summary)
            : $this->refreshRegularPayDisplayTotals($summary);
        if (! $isConsultantSnapshot && ! $isExecomSnapshot) {
            $summary['attendance_refund'] = $this->attendanceRefundIncludedInBasicPayAmount($summary);
            $summary['leave_with_pay'] = $this->leaveWithPayReportBreakdownAmount($summary);
            $summary['leave_with_pay_day_units'] = $this->leaveWithPayDayUnitsForDisplay($summary);
        }
        $summary['payslip_custom_deduction_lines'] = $this->normalizePayslipCustomDeductionLines(
            $summary['payslip_custom_deduction_lines'] ?? [],
            $summary
        );
        $out['summary'] = $summary;

        return $out;
    }

    /**
     * Finalized payslip view: cosmetic line ordering only — no policy/attendance repair on read.
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function immutableFrozenSnapshotForPayslipView(array $out, array $summary, Payslip $payslip): array
    {
        $summary = $this->withPayslipSalaryDisplay($summary, $out);
        $summary['daily_computation_earning_lines'] = $this->hideUnworkedHolidayLinesFromPayslipDisplay(
            $this->reorderDailyComputationEarningLinesForDisplay(
                is_array($summary['daily_computation_earning_lines'] ?? null)
                    ? array_values($summary['daily_computation_earning_lines'])
                    : []
            )
        );
        $summary['payslip_custom_deduction_lines'] = $this->normalizePayslipCustomDeductionLines(
            $summary['payslip_custom_deduction_lines'] ?? [],
            $summary
        );
        $summary['display_gross_pay'] = round((float) ($summary['display_gross_pay'] ?? $payslip->gross_pay ?? 0), 2);
        $summary['display_net_pay'] = round((float) ($summary['display_net_pay'] ?? $payslip->net_pay ?? 0), 2);
        $summary = $this->hydrateRefundDisplayLabelsInSummary($summary);
        if (! $this->usesConsultantFixedPayslipLayout($out, $summary) && ! $this->isExecomSnapshot($out, $summary)) {
            $summary['attendance_refund'] = $this->attendanceRefundIncludedInBasicPayAmount($summary);
            $summary['leave_with_pay'] = $this->leaveWithPayReportBreakdownAmount($summary);
            $summary['leave_with_pay_day_units'] = $this->leaveWithPayDayUnitsForDisplay($summary);
        }
        $out['summary'] = $summary;

        return $out;
    }

    /**
     * Recompute a stored payslip's snapshot for rendering when possible.
     *
     * This is intentionally used for preview/download rendering so stale generated snapshots
     * (for example a saved "2 days" Regular Pay line) are corrected from the current attendance
     * and daily-computation logic for the same pay period.
     *
     * @return array<string, mixed>
     */
    public function snapshotForPayslipRender(
        Payslip $payslip,
        User $employee,
        bool $allowLiveRecomputation = true,
    ): array
    {
        $snapshotRaw = $payslip->snapshot ?? [];
        $payrollModule = $this->normalizePayrollModule((string) ($payslip->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        $isLocked = in_array((string) $payslip->status, Payslip::lockingStatuses(), true);
        $isExecom = $payrollModule === PayrollBatchRun::MODULE_EXECOM;

        // EXECOM drafts are fixed-basic + gated extras from generation/recompute. Live-rerunning
        // every list/preview request can drop OT/holiday when the daily engine is unavailable and
        // makes batch MetricCards flip (e.g. net 217,681.41 → 217,050.40). Use the stored snapshot.
        if ($allowLiveRecomputation && ! $isLocked && ! $isExecom) {
            try {
                $live = $this->previewDataForEmployee($employee, $this->periodInputFromPayslip($payslip));
                $snapshot = is_array($live['snapshot'] ?? null) ? $live['snapshot'] : [];
                if ($snapshot !== []) {
                    return $this->normalizeSnapshotForPayslipView(
                        $this->snapshotWithPayrollModule($snapshot, $payrollModule)
                    );
                }
            } catch (Throwable $e) {
                Log::warning('Payslip render: live recomputation failed, falling back to stored snapshot', [
                    'payslip_id' => (int) $payslip->id,
                    'user_id' => (int) $employee->id,
                    'payroll_module' => $payrollModule,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (is_array($snapshotRaw) && $snapshotRaw !== []) {
            $snapshotRaw = $this->snapshotWithPayrollModule($snapshotRaw, $payrollModule);
            $periodInput = $this->periodInputFromPayslip($payslip);
            $snapshotRaw = $this->applyGovernmentExemptionToPayslipSnapshot(
                $snapshotRaw,
                $employee,
                ! empty($periodInput['from_date']) ? Carbon::parse((string) $periodInput['from_date']) : ($payslip->pay_period_start ?? now()),
                ! empty($periodInput['to_date']) ? Carbon::parse((string) $periodInput['to_date']) : ($payslip->pay_period_end ?? now()),
                (string) ($periodInput['payroll_module'] ?? PayrollBatchRun::MODULE_STANDARD)
            );
            if ($isLocked || $isExecom) {
                return $this->withFrozenPayslipDisplayTotals(
                    $this->frozenSnapshotForPayslipView($snapshotRaw, $payslip),
                    $payslip
                );
            }

            if (round((float) ($payslip->gross_pay ?? 0), 2) > 0.0001) {
                return $this->withFrozenPayslipDisplayTotals(
                    $this->frozenSnapshotForPayslipView($snapshotRaw, $payslip),
                    $payslip
                );
            }

            return $this->normalizeSnapshotForPayslipView(
                $this->frozenSnapshotForPayslipView($snapshotRaw, $payslip)
            );
        }

        // No stored snapshot: only non-EXECOM attempts a live build here.
        if ($allowLiveRecomputation && ! $isExecom) {
            try {
                $live = $this->previewDataForEmployee($employee, $this->periodInputFromPayslip($payslip));
                $snapshot = is_array($live['snapshot'] ?? null) ? $live['snapshot'] : [];
                if ($snapshot !== []) {
                    return $this->normalizeSnapshotForPayslipView($snapshot);
                }
            } catch (Throwable $e) {
                Log::warning('Payslip render: live recomputation failed, falling back to stored snapshot', [
                    'payslip_id' => (int) $payslip->id,
                    'user_id' => (int) $employee->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $this->normalizeSnapshotForPayslipView(
            $this->snapshotWithPayrollModule(is_array($snapshotRaw) ? $snapshotRaw : [], $payrollModule)
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function snapshotWithPayrollModule(array $snapshot, string $payrollModule): array
    {
        $module = $this->normalizePayrollModule($payrollModule);
        if ($module === '') {
            return $snapshot;
        }

        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $summary['payroll_module'] = $module;
        $snapshot['summary'] = $summary;
        $snapshot['payroll_module'] = $module;

        return $snapshot;
    }

    /**
     * Locked payslip UI/PDF headline Gross/Net must stay on frozen columns, not line recompute.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function withFrozenPayslipDisplayTotals(array $snapshot, Payslip $payslip): array
    {
        $totals = $this->payslipTotalsForDisplay($payslip);
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $summary['display_gross_pay'] = $totals['gross_pay'];
        $summary['display_net_pay'] = $totals['net_pay'];
        $snapshot['summary'] = $summary;

        return $snapshot;
    }

    /**
     * Rebuild cutoff earnings that exist in attendance/payroll computation history but have
     * no surviving finalized payslip row. This prevents an incomplete legacy migration from
     * reducing the employee's 13th-month basis to only the latest surviving run.
     *
     * @return list<array<string, mixed>>
     */
    private function recoverMissingThirteenthMonthCutoffs(User $employee, int $companyId, Carbon $currentFrom, Carbon $currentTo, Carbon $currentPayDate, string $payrollModule, array $currentSnapshot): array
    {
        $setting = $this->thirteenthMonthPay->activeSettingForCompany($companyId);
        if (! $setting) {
            return [];
        }

        $coverageStart = $setting->coverageStart();
        $coverageEnd = $setting->coverageEnd()->min($currentTo);
        $effectiveFrom = $employee->payroll_effective_date ?: $employee->hire_date;
        if ($effectiveFrom) {
            $coverageStart = $coverageStart->max(Carbon::parse((string) $effectiveFrom));
        }
        $finalizedKeys = $this->thirteenthMonthPay->finalizedPeriodKeys(
            (int) $employee->id,
            $companyId,
            $setting->coverageStart(),
            $setting->coverageEnd(),
            $payrollModule
        );
        $windows = $this->payCycleService->getPayDatesForPeriod($coverageStart, $coverageEnd, null, $employee);
        $currentKey = $currentFrom->toDateString().'|'.$currentTo->toDateString();
        $lines = [];

        foreach ($windows['periods'] ?? [] as $period) {
            $from = Carbon::parse((string) ($period['cut_off_start_date'] ?? ''));
            $to = Carbon::parse((string) ($period['cut_off_end_date'] ?? ''));
            $payDate = Carbon::parse((string) ($period['pay_date'] ?? $to->toDateString()));
            $key = $from->toDateString().'|'.$to->toDateString();
            if ($payDate->gt($currentPayDate) || in_array($key, $finalizedKeys, true)) {
                continue;
            }

            if ($key === $currentKey) {
                $historicalSnapshot = $currentSnapshot;
                $gross = (float) data_get($currentSnapshot, 'summary.total_pay', 0);
            } else {
                $preview = $this->previewDataForEmployee($employee, [
                    'from_date' => $from->toDateString(),
                    'to_date' => $to->toDateString(),
                    'reference_date' => $payDate->toDateString(),
                    'payroll_module' => $payrollModule,
                    'company_id' => $companyId,
                    'include_13th_month_pay' => false,
                    'include_thirteenth_month' => false,
                ]);
                $historicalSnapshot = is_array($preview['snapshot'] ?? null) ? $preview['snapshot'] : [];
                $gross = (float) data_get($preview, 'amounts.gross_pay', data_get($historicalSnapshot, 'summary.total_pay', 0));
            }

            $amount = $setting->basis_type === ThirteenthMonthSetting::BASIS_GROSS
                ? $gross
                : (float) data_get($historicalSnapshot, 'summary.basic_pay_this_period', 0);
            if ($amount <= 0) {
                continue;
            }
            $lines[] = [
                'period_start' => $from->toDateString(),
                'period_end' => $to->toDateString(),
                'pay_date' => $payDate->toDateString(),
                'component_code' => $setting->basis_type === ThirteenthMonthSetting::BASIS_GROSS ? 'GROSS_PAY' : 'BASIC_PAY',
                'amount' => round($amount, 2),
            ];
        }

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    public function periodInputFromPayslip(Payslip $payslip): array
    {
        $includeThirteenthMonth = false;
        if ($payslip->payroll_batch_run_id !== null) {
            $run = PayrollBatchRun::query()->find((int) $payslip->payroll_batch_run_id);
            $includeThirteenthMonth = $run instanceof PayrollBatchRun
                && ((bool) $run->include_13th_month_pay || (bool) $run->include_thirteenth_month);
        }

        return [
            'from_date' => $payslip->pay_period_start?->toDateString(),
            'to_date' => $payslip->pay_period_end?->toDateString(),
            'pay_cycle_id' => $payslip->pay_cycle_id !== null ? (int) $payslip->pay_cycle_id : null,
            'reference_date' => $payslip->pay_date?->toDateString(),
            'payroll_module' => $this->normalizePayrollModule((string) ($payslip->payroll_module ?? PayrollBatchRun::MODULE_STANDARD)),
            'payroll_batch_run_id' => $payslip->payroll_batch_run_id !== null ? (int) $payslip->payroll_batch_run_id : null,
            'company_id' => $payslip->company_id !== null ? (int) $payslip->company_id : null,
            'branch_id' => $payslip->branch_id !== null ? (int) $payslip->branch_id : null,
            'department_id' => $payslip->department_id !== null ? (int) $payslip->department_id : null,
            'use_company_default' => $payslip->pay_cycle_id === null,
            'payroll_period_id' => $payslip->payroll_period_id !== null ? (int) $payslip->payroll_period_id : null,
            'is_final_pay' => (bool) $payslip->is_final_pay,
            'password_protect' => false,
            'include_13th_month_pay' => $includeThirteenthMonth,
            'include_thirteenth_month' => $includeThirteenthMonth,
        ];
    }

    /**
     * Immutable metrics from the exact stored payslip snapshot lines. Used by finalized
     * payroll tables, reports, validation, and cards so they all read the same frozen source.
     *
     * @return array{
     *   line_count:int,
     *   gross_pay:float,
     *   total_deductions:float,
     *   net_pay:float,
     *   regular_pay:float,
     *   holiday_pay:float,
     *   overtime_pay:float,
     *   night_differential:float,
     *   paid_leave:float,
     *   allowances:float,
     *   other_deductions:float,
     *   line_ids:list<string>,
     *   categories:list<string>,
     *   category_totals:array<string,float>
     * }
     */
    public function frozenPayslipLineMetrics(Payslip $payslip): array
    {
        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];

        $isExecom = (string) ($payslip->payroll_module ?? '') === PayrollBatchRun::MODULE_EXECOM
            || $this->isExecomSnapshot($snapshot, $summary);
        $isConsultant = $this->usesConsultantFixedPayslipLayout($snapshot, $summary);
        if ($isExecom) {
            $summary = $this->sanitizeExecomPayslipSummary($summary, $snapshot);
        } elseif ($isConsultant) {
            $summary = $this->sanitizeConsultantPayslipSummary($summary, $snapshot);
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $snapshot);
        }

        $earningLines = ($isExecom || $isConsultant)
            ? $this->rawPayslipLineList($summary['payslip_earning_lines'] ?? [])
            : array_values(array_merge(
                $this->rawPayslipLineList($summary['daily_computation_earning_lines'] ?? []),
                $this->rawPayslipLineList($summary['payslip_earning_lines'] ?? [])
            ));
        $deductionLines = array_values(array_merge(
            $this->rawPayslipLineList($summary['payslip_deduction_lines'] ?? []),
            $this->normalizePayslipCustomDeductionLines($summary['payslip_custom_deduction_lines'] ?? [], $summary)
        ));

        $categoryTotals = [];
        $lineIds = [];
        foreach ($earningLines as $idx => $line) {
            $category = $this->payrollLineCategory($line, true);
            $categoryTotals[$category] = round(($categoryTotals[$category] ?? 0.0) + max(0.0, (float) ($line['amount'] ?? 0)), 2);
            $lineIds[] = $this->payrollLineIdentifier($line, 'earning', $idx);
        }
        foreach ($deductionLines as $idx => $line) {
            $category = $this->payrollLineCategory($line, false);
            $categoryTotals[$category] = round(($categoryTotals[$category] ?? 0.0) + max(0.0, (float) ($line['amount'] ?? 0)), 2);
            $lineIds[] = $this->payrollLineIdentifier($line, 'deduction', $idx);
        }

        $grossFromLines = $this->sumPayslipLineAmounts($earningLines);
        $deductionsFromLines = $this->sumPayslipLineAmounts($deductionLines);
        $hasLines = count($earningLines) + count($deductionLines) > 0;
        $gross = $hasLines ? $grossFromLines : round((float) ($payslip->gross_pay ?? 0), 2);
        $deductions = $hasLines ? $deductionsFromLines : round((float) ($payslip->total_deductions ?? 0), 2);
        $net = $hasLines ? round($gross - $deductions, 2) : round((float) ($payslip->net_pay ?? 0), 2);

        $otherDeductions = 0.0;
        foreach (['deduction', 'loan', 'cash_advance', 'late_deduction', 'undertime_deduction', 'absence_deduction'] as $category) {
            $otherDeductions += (float) ($categoryTotals[$category] ?? 0.0);
        }

        return [
            'line_count' => count($earningLines) + count($deductionLines),
            'gross_pay' => round($gross, 2),
            'total_deductions' => round($deductions, 2),
            'net_pay' => round($net, 2),
            'regular_pay' => round((float) ($categoryTotals['regular_pay'] ?? 0.0), 2),
            'holiday_pay' => round((float) ($categoryTotals['holiday_pay'] ?? 0.0), 2),
            'overtime_pay' => round((float) ($categoryTotals['overtime_pay'] ?? 0.0), 2),
            'night_differential' => round((float) ($categoryTotals['night_differential'] ?? 0.0), 2),
            'paid_leave' => round((float) ($categoryTotals['paid_leave'] ?? 0.0), 2),
            'allowances' => round((float) ($categoryTotals['allowance'] ?? 0.0), 2),
            'other_deductions' => round($otherDeductions, 2),
            'line_ids' => array_values(array_unique($lineIds)),
            'categories' => array_values(array_unique(array_keys($categoryTotals))),
            'category_totals' => $categoryTotals,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rawPayslipLineList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return array_values($out);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function payrollLineIdentifier(array $line, string $section, int $index): string
    {
        $payComponentId = $this->resolvePayComponentIdFromLine($line);
        if ($payComponentId !== null) {
            return $section.':key:pay_component:'.$payComponentId;
        }

        foreach (['source_id', 'id', 'loan_id', 'deduction_id', 'key'] as $field) {
            $value = $line[$field] ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                return $section.':'.$field.':'.trim((string) $value);
            }
        }

        $label = trim((string) ($line['label'] ?? $line['name'] ?? 'line'));

        return $section.':'.$index.':'.$label;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolvePayComponentIdFromLine(array $line): ?int
    {
        if (isset($line['pay_component_id']) && is_numeric($line['pay_component_id'])) {
            $id = (int) $line['pay_component_id'];

            return $id > 0 ? $id : null;
        }

        $key = trim((string) ($line['key'] ?? ''));
        if (preg_match('/^pay_component:(\d+)$/i', $key, $matches)) {
            $id = (int) $matches[1];

            return $id > 0 ? $id : null;
        }

        return null;
    }

    /**
     * Stable deduction catalog key — aligned with payroll line identity (pay_component:id first).
     *
     * @param  array<string, mixed>  $line
     */
    private function deductionCatalogLineKey(array $line, int $index): string
    {
        $key = trim((string) ($line['key'] ?? ''));
        if ($key !== '') {
            return $key;
        }

        $payComponentId = $this->resolvePayComponentIdFromLine($line);
        if ($payComponentId !== null) {
            return 'pay_component:'.$payComponentId;
        }

        $componentCode = trim((string) ($line['component_code'] ?? $line['code'] ?? ''));
        if ($componentCode !== '') {
            return $componentCode;
        }

        return 'line:'.$index.':'.trim((string) ($line['label'] ?? $line['name'] ?? 'deduction'));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function payrollLineCategory(array $line, bool $earning): string
    {
        $explicit = $this->normalizePayrollLineCategory($line['category'] ?? null);
        if ($explicit !== null) {
            return $explicit;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));
        $haystack = $key.' '.$label;

        if ($earning) {
            if (str_contains($haystack, 'regular_pay') || str_contains($label, 'regular pay')) {
                return 'regular_pay';
            }
            if (str_contains($haystack, 'holiday_premium') || str_contains($haystack, 'holiday pay') || str_contains($haystack, 'holiday premium')) {
                return 'holiday_pay';
            }
            if (str_contains($haystack, 'ot_pay') || str_contains($haystack, 'overtime')) {
                return 'overtime_pay';
            }
            if (str_contains($haystack, 'nd_pay') || str_contains($haystack, 'night_diff') || str_contains($haystack, 'night differential')) {
                return 'night_differential';
            }
            if (str_contains($haystack, 'paid_leave') || str_contains($haystack, 'leave adjustment') || str_contains($haystack, 'paid leave')) {
                return 'paid_leave';
            }
            if (str_contains($haystack, 'allowance')) {
                return 'allowance';
            }
            if (str_contains($haystack, 'late') || str_contains($haystack, 'tardy')) {
                return 'late_deduction';
            }
            if (str_contains($haystack, 'undertime')) {
                return 'undertime_deduction';
            }
            if (str_contains($haystack, 'absence') || str_contains($haystack, 'absent')) {
                return 'absence_deduction';
            }

            return 'other_earning';
        }

        if (PayslipGovernmentDeductionBuckets::isNonStatutoryEmployeeDeductionLine($line)) {
            if (str_contains($haystack, 'loan')) {
                return 'loan';
            }
            if (str_contains($haystack, 'cash advance') || str_contains($haystack, 'cash_advance')) {
                return 'cash_advance';
            }
        } elseif (PayslipGovernmentDeductionBuckets::isStatutoryGovernmentDeductionLine($line)) {
            return 'government_deduction';
        }
        if (str_contains($haystack, 'loan')) {
            return 'loan';
        }
        if (str_contains($haystack, 'cash advance') || str_contains($haystack, 'cash_advance')) {
            return 'cash_advance';
        }
        if (str_contains($haystack, 'late') || str_contains($haystack, 'tardy')) {
            return 'late_deduction';
        }
        if (str_contains($haystack, 'undertime')) {
            return 'undertime_deduction';
        }
        if (str_contains($haystack, 'absence') || str_contains($haystack, 'absent')) {
            return 'absence_deduction';
        }

        return 'deduction';
    }

    private function normalizePayrollLineCategory(mixed $category): ?string
    {
        if (! is_string($category) || trim($category) === '') {
            return null;
        }

        $value = strtolower(trim($category));
        $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? $value;
        $value = trim($value, '_');

        return match ($value) {
            'regular', 'regular_pay', 'basic_salary', 'basic_pay' => 'regular_pay',
            'holiday', 'holiday_pay', 'holiday_premium' => 'holiday_pay',
            'overtime', 'ot', 'ot_pay', 'overtime_premium' => 'overtime_pay',
            'night_diff', 'night_differential', 'night_differential_pay', 'nd_pay' => 'night_differential',
            'leave', 'paid_leave', 'paid_leave_daily_flat' => 'paid_leave',
            'allowance', 'fixed_allowance' => 'allowance',
            'other_earning', 'earning' => 'other_earning',
            'government', 'government_deduction', 'statutory', 'statutory_deduction' => 'government_deduction',
            'loan' => 'loan',
            'cash_advance' => 'cash_advance',
            'late', 'late_deduction' => 'late_deduction',
            'undertime', 'undertime_deduction' => 'undertime_deduction',
            'absence', 'absence_deduction' => 'absence_deduction',
            'deduction', 'other_deduction' => 'deduction',
            default => null,
        };
    }

    /**
     * Coerce payslip snapshot.summary line arrays for mPDF: 0-based lists, scalar fields only, no junk rows.
     * Stored DB snapshot is unchanged; this is used only when rendering the Blade PDF template.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function payslipLineTotalsFromNormalizedSnapshot(array $snapshot): array
    {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $isExecom = $this->isExecomSnapshot($snapshot, $summary);
        $isConsultant = $this->usesConsultantFixedPayslipLayout($snapshot, $summary);
        if ($isExecom) {
            $summary = $this->sanitizeExecomPayslipSummary($summary, $snapshot);
        } elseif ($isConsultant) {
            $summary = $this->sanitizeConsultantPayslipSummary($summary, $snapshot);
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $snapshot);
        }

        $earningLines = ($isExecom || $isConsultant)
            ? (is_array($summary['payslip_earning_lines'] ?? null) ? array_values($summary['payslip_earning_lines']) : [])
            : array_values(array_merge(
                is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [],
                is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : []
            ));
        $deductionLines = array_values(array_merge(
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
            $this->normalizePayslipCustomDeductionLines($summary['payslip_custom_deduction_lines'] ?? [], $summary)
        ));

        $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        $gross = $this->sumPayslipLineDisplayAmounts($earningLines, $attendanceBreakdown, $summary);
        if ($gross <= 0.0001) {
            $gross = $this->sumPayslipLineAmounts($earningLines);
        }
        if ($gross <= 0.0001 && isset($summary['display_gross_pay']) && is_numeric($summary['display_gross_pay'])) {
            $gross = round(max(0.0, (float) $summary['display_gross_pay']), 2);
        }
        $lineDeductions = round($this->sumPayslipLineAmounts($deductionLines), 2);
        $attendanceDeduction = $this->resolveAttendanceDeductionForDisplayNet($earningLines, $attendanceBreakdown);
        // Headline net follows display gross from earning lines (refunds + display_amount), not stale summary display_net.
        $displayNetPay = round($gross - $lineDeductions - $attendanceDeduction, 2);

        return [
            'gross_pay' => $gross,
            'total_deductions' => $lineDeductions,
            'net_pay' => $displayNetPay,
            'earning_lines' => $earningLines,
            'deduction_lines' => $deductionLines,
        ];
    }

    /**
     * View totals: when Regular pay headline uses pre-reduction display_amount, late/undertime
     * shown in attendance rows must also reduce net pay (they are not baked into display gross).
     *
     * @param  list<array<string, mixed>>  $earningLines
     * @param  array<string, mixed>|null  $attendanceBreakdown
     */
    private function resolveAttendanceDeductionForDisplayNet(array $earningLines, ?array $attendanceBreakdown): float
    {
        if (! is_array($attendanceBreakdown) || empty($attendanceBreakdown['available'])) {
            return 0.0;
        }

        $attendanceDeduction = round(max(0.0, (float) ($attendanceBreakdown['total_deduction'] ?? 0)), 2);
        if ($attendanceDeduction <= 0.0001) {
            return 0.0;
        }

        foreach ($earningLines as $line) {
            if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                continue;
            }

            $lineMetadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            if (! empty($lineMetadata['regular_fixed_present_day_cap_applied'])) {
                return 0.0;
            }

            $display = is_numeric($line['display_amount'] ?? null)
                ? round((float) $line['display_amount'], 2)
                : null;
            $amount = round(max(0.0, (float) ($line['amount'] ?? 0)), 2);
            if ($display === null) {
                return 0.0;
            }

            if ($display <= $amount + 0.005) {
                return 0.0;
            }

            $afterReductions = is_numeric($attendanceBreakdown['regular_pay_after_reductions'] ?? null)
                ? round((float) $attendanceBreakdown['regular_pay_after_reductions'], 2)
                : null;
            if ($afterReductions !== null && $display > $afterReductions + 0.005) {
                return 0.0;
            }

            if ($this->hasFixedSemiMonthlyPaidLeaveSplit($earningLines)) {
                if ($this->earningLinesIncludePayrollAdjustmentRefund($earningLines)) {
                    return 0.0;
                }

                return $attendanceDeduction;
            }

            return $attendanceDeduction;
        }

        return 0.0;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function hasFixedSemiMonthlyPaidLeaveSplit(array $lines): bool
    {
        foreach ($lines as $line) {
            if (is_array($line) && $this->isFixedSemiMonthlyIncludedPaidLeaveLine($line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function earningLinesIncludePayrollAdjustmentRefund(array $lines): bool
    {
        foreach ($lines as $line) {
            if (is_array($line) && $this->isPayrollAdjustmentRefundLine($line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $deductionLines
     * @param  list<array<string, mixed>>  $earningLines
     * @param  array<string, mixed>|null  $attendanceBreakdown
     */
    private function resolveDisplayNetPay(
        float $displayGross,
        array $deductionLines,
        array $earningLines,
        ?array $attendanceBreakdown
    ): float {
        $lineDeductions = $this->sumPayslipLineAmounts($deductionLines);
        $attendanceDeduction = $this->resolveAttendanceDeductionForDisplayNet($earningLines, $attendanceBreakdown);

        return round($displayGross - $lineDeductions - $attendanceDeduction, 2);
    }

    private function sumPayslipLineAmounts(array $lines): float
    {
        $total = 0.0;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (! empty($line['exempted'])) {
                continue;
            }
            $amount = $line['amount'] ?? $line['resolved_amount'] ?? null;
            if (! is_numeric($amount)) {
                continue;
            }
            $total += max(0.0, (float) $amount);
        }

        return round($total, 2);
    }

    /**
     * Payslip totals: Regular pay contributes present-day gross after attendance reductions
     * (late/undertime only). Absences and approved paid half-day leave are not deducted here.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>|null  $attendanceBreakdown
     * @param  array<string, mixed>|null  $summary
     */
    private function sumPayslipLineDisplayAmounts(array $lines, ?array $attendanceBreakdown = null, ?array $summary = null): float
    {
        $total = 0.0;
        $regularHandled = false;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (! empty($line['exempted'])) {
                continue;
            }
            if ($this->isPayrollAdjustmentRefundLine($line)) {
                if (is_array($summary) && ! $this->refundLineCountsTowardDisplayGross($line, $summary)) {
                    continue;
                }
                $refundAmount = $line['display_amount'] ?? $line['amount'] ?? $line['resolved_amount'] ?? null;
                if (is_numeric($refundAmount)) {
                    $total += max(0.0, (float) $refundAmount);
                }

                continue;
            }
            if ($this->isUnworkedHolidayPayLine($line)) {
                continue;
            }
            if ($this->isFixedSemiMonthlyIncludedPaidLeaveLine($line)) {
                $display = is_numeric($line['display_amount'] ?? null)
                    ? (float) $line['display_amount']
                    : (is_numeric($line['amount'] ?? null) ? (float) $line['amount'] : null);
                if ($display !== null) {
                    $total += max(0.0, $display);
                }

                continue;
            }
            $amount = $line['amount'] ?? $line['resolved_amount'] ?? null;
            if (! is_numeric($amount)) {
                continue;
            }
            $computed = max(0.0, (float) $amount);
            $display = is_numeric($line['display_amount'] ?? null) ? (float) $line['display_amount'] : null;

            if (! $regularHandled && $this->isRegularPayLine($line)) {
                $regularHandled = true;
                $afterReductions = is_array($attendanceBreakdown)
                    && is_numeric($attendanceBreakdown['regular_pay_after_reductions'] ?? null)
                    ? round((float) $attendanceBreakdown['regular_pay_after_reductions'], 2)
                    : null;
                if (
                    $afterReductions !== null
                    && $display !== null
                    && $display > $afterReductions + 0.005
                ) {
                    $total += max(0.0, $afterReductions);
                    continue;
                }
                if ($display !== null) {
                    $total += max(0.0, $display);
                    continue;
                }
                if ($afterReductions !== null) {
                    $total += max(0.0, $afterReductions);
                    continue;
                }
            }

            if ($display !== null && abs($display - $computed) <= 0.10) {
                $total += max(0.0, $display);
            } else {
                $total += $computed;
            }
        }

        if (
            ! $regularHandled
            && is_array($attendanceBreakdown)
            && is_numeric($attendanceBreakdown['regular_pay_after_reductions'] ?? null)
        ) {
            $total += max(0.0, (float) $attendanceBreakdown['regular_pay_after_reductions']);
        }

        return round($total, 2);
    }

    /**
     * Ensure payslip government deduction lines and summary totals honor employee exemption settings.
     * Draft preview uses live computation; finalize freezes a snapshot — this keeps both aligned.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function applyGovernmentExemptionToPayslipSnapshot(
        array $snapshot,
        User $employee,
        Carbon $from,
        Carbon $to,
        string $payrollModule = PayrollBatchRun::MODULE_STANDARD,
    ): array {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $exemption = is_array($summary['government_deduction_exemption'] ?? null)
            ? $summary['government_deduction_exemption']
            : null;

        $payrollType = $this->normalizePayrollModule($payrollModule) === PayrollBatchRun::MODULE_EXECOM
            ? GovernmentDeductionExemptionResolver::PAYROLL_EXECOM
            : GovernmentDeductionExemptionResolver::PAYROLL_REGULAR;
        if (
            $exemption === null
            || ! array_key_exists('active_for_period', $exemption)
            || $payrollType === GovernmentDeductionExemptionResolver::PAYROLL_EXECOM
        ) {
            $exemption = app(GovernmentDeductionExemptionResolver::class)->resolve(
                (int) $employee->id,
                $payrollType,
                $from,
                $to
            );
        }

        $summary['government_deduction_exemption'] = $exemption;
        if (! (bool) ($exemption['active_for_period'] ?? false)) {
            $snapshot['summary'] = $summary;

            return $snapshot;
        }

        $govLines = is_array($summary['payslip_deduction_lines'] ?? null)
            ? $summary['payslip_deduction_lines']
            : [];
        $statutoryThisPeriod = 0.0;
        $withholdingThisPeriod = 0.0;

        foreach ($govLines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->isPayslipGovernmentLineExempted($line, $exemption)) {
                $govLines[$index] = $this->markPayslipGovernmentLineExempted($line, $exemption);

                continue;
            }
            $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
            if ($this->isWithholdingTaxPayslipLine($line)) {
                $withholdingThisPeriod += $amount;
            } else {
                $statutoryThisPeriod += $amount;
            }
        }

        $summary['payslip_deduction_lines'] = array_values($govLines);
        $summary['employee_statutory_this_period'] = round($statutoryThisPeriod, 2);
        $summary['withholding_tax_this_period_estimate'] = round($withholdingThisPeriod, 2);

        $customDeductions = round((float) ($summary['custom_deductions_this_period'] ?? 0), 2);
        $gross = round(
            (float) ($summary['gross_pay_this_period']
                ?? ((float) ($summary['total_pay'] ?? 0) + (float) ($summary['non_basic_earnings_this_period'] ?? 0))),
            2
        );
        $summary['total_deductions_this_period'] = round($statutoryThisPeriod + $withholdingThisPeriod + $customDeductions, 2);
        $summary['net_pay_after_withholding_estimate'] = round(
            $gross - $statutoryThisPeriod - $customDeductions - $withholdingThisPeriod,
            2
        );

        if (is_array($summary['statutory_breakdown'] ?? null)) {
            $summary['statutory_breakdown'] = app(GovernmentDeductionExemptionResolver::class)->applyToStatutory(
                $summary['statutory_breakdown'],
                $exemption,
                [
                    'employee_id' => (int) $employee->id,
                    'employee_name' => $employee->display_name,
                    'payroll_period_start' => $from->toDateString(),
                    'payroll_period_end' => $to->toDateString(),
                ]
            );
        }

        $snapshot['summary'] = $summary;

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $exemption
     */
    private function isPayslipGovernmentLineExempted(array $line, array $exemption): bool
    {
        if (! (bool) ($exemption['active_for_period'] ?? false)) {
            return false;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));

        if ($this->lineMatchesGovernmentType($key, $label, 'sss')) {
            return ! (bool) ($exemption['deduct_sss'] ?? true);
        }
        if ($this->lineMatchesGovernmentType($key, $label, 'philhealth')) {
            return ! (bool) ($exemption['deduct_philhealth'] ?? true);
        }
        if ($this->lineMatchesGovernmentType($key, $label, 'pagibig') || $this->lineMatchesGovernmentType($key, $label, 'pag-ibig')) {
            return ! (bool) ($exemption['deduct_pagibig'] ?? true);
        }
        if ($this->isWithholdingTaxPayslipLine($line)) {
            return ! (bool) ($exemption['deduct_withholding_tax'] ?? true);
        }

        return false;
    }

    private function lineMatchesGovernmentType(string $key, string $label, string $type): bool
    {
        $type = strtolower($type);
        $key = strtolower($key);
        $label = strtolower($label);
        $haystack = $key.' '.$label;

        if (PayslipGovernmentDeductionBuckets::textLooksLikeLoan($haystack)) {
            return false;
        }

        $govKey = match ($type) {
            'sss' => DeductionScheduleSetting::GOV_SSS,
            'philhealth' => DeductionScheduleSetting::GOV_PHILHEALTH,
            'pagibig', 'pag-ibig' => DeductionScheduleSetting::GOV_PAGIBIG,
            default => null,
        };
        if ($govKey !== null && $key === strtolower($govKey)) {
            return true;
        }

        if (str_starts_with($key, 'pay_component:') || str_starts_with($key, 'deduction:')) {
            return false;
        }

        return str_contains($key, $type) || str_contains($label, $type);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $exemption
     * @return array<string, mixed>
     */
    private function markPayslipGovernmentLineExempted(array $line, array $exemption): array
    {
        $line['amount'] = 0.0;
        $line['resolved_amount'] = 0.0;
        $line['exempted'] = true;
        $line['note'] = (string) ($line['note'] ?? 'Government deduction exempted');
        $line['exemption_reason'] = $exemption['exemption_reason'] ?? null;

        return $line;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isWithholdingTaxPayslipLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));

        return str_contains($key, 'withholding')
            || str_contains($key, 'wht')
            || str_contains($label, 'withholding')
            || str_contains($label, 'wht');
    }

    /**
     * Append queued refund / payroll-recovery lines from the adjustment ledger.
     *
     * @return array<string, mixed>
     */
    private function applyRefundAdjustmentsToSnapshot(
        array $snapshot,
        User $employee,
        Carbon $from,
        Carbon $to,
        bool $skipExisting = false,
    ): array {
        $adjustments = app(RefundPayrollApplicationService::class)
            ->pendingAdjustmentsForWindow($employee, $from->toDateString(), $to->toDateString());
        if ($adjustments === []) {
            return $snapshot;
        }

        $existingRefundIds = $skipExisting ? $this->existingRefundIdsInSnapshot($snapshot) : [];

        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $earnings = is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [];
        $deductions = is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [];

        foreach ($adjustments as $adj) {
            $refundRequestId = (int) ($adj['refund_request_id'] ?? 0);
            if ($skipExisting && $refundRequestId > 0 && in_array($refundRequestId, $existingRefundIds, true)) {
                continue;
            }
            $amount = round((float) ($adj['amount'] ?? 0), 2);
            if ($amount <= 0.004) {
                continue;
            }
            $line = [
                'key' => (string) ($adj['component_code'] ?? 'refund_adjustment'),
                'label' => (string) ($adj['label'] ?? 'Payroll Adjustment'),
                'name' => (string) ($adj['label'] ?? 'Payroll Adjustment'),
                'category' => (string) ($adj['source'] ?? 'basic_pay'),
                'component_code' => (string) ($adj['component_code'] ?? 'refund_adjustment'),
                'amount' => $amount,
                'resolved_amount' => $amount,
                'metadata' => [
                    'refund_request_id' => $adj['refund_request_id'] ?? null,
                    'refund_number' => $adj['refund_number'] ?? null,
                    'reason' => $adj['reason'] ?? null,
                ],
            ];
            if (($adj['line_type'] ?? 'earning') === 'deduction') {
                $deductions[] = $line;
            } else {
                $earnings[] = $line;
            }
        }

        $summary['payslip_earning_lines'] = array_values($earnings);
        $summary['payslip_deduction_lines'] = array_values($deductions);
        $summary['payroll_adjustment_lines'] = array_values(array_filter(
            $adjustments,
            fn ($row) => is_array($row)
        ));
        $snapshot['summary'] = $summary;

        return $snapshot;
    }

    /** @return list<int> */
    private function existingRefundIdsInSnapshot(array $snapshot): array
    {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $ids = [];
        foreach ($summary['payroll_adjustment_lines'] ?? [] as $line) {
            if (! is_array($line)) {
                continue;
            }
            $refundId = (int) ($line['refund_request_id'] ?? 0);
            if ($refundId > 0) {
                $ids[] = $refundId;
            }
        }
        foreach (array_merge(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
        ) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            $refundId = (int) ($metadata['refund_request_id'] ?? 0);
            if ($refundId > 0) {
                $ids[] = $refundId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    /**
     * Remove refund lines that do not belong on this pay window (e.g. selected-cycle carry-over).
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function stripIneligibleRefundLinesFromSummary(
        array $summary,
        string $from,
        string $to,
        int $employeeId,
    ): array {
        $refundService = app(RefundPayrollApplicationService::class);
        $keepRefundLine = function ($line) use ($refundService, $from, $to, $employeeId): bool {
            if (! is_array($line) || ! $this->isPayrollAdjustmentRefundLine($line)) {
                return true;
            }

            $refundId = (int) data_get($line, 'metadata.refund_request_id', 0);
            if ($refundId <= 0) {
                return true;
            }

            $refund = RefundRequest::query()->find($refundId);
            if (! $refund instanceof RefundRequest) {
                return true;
            }
            if ((int) $refund->employee_id !== $employeeId) {
                return false;
            }

            return $refundService->isEligibleForPayWindow($refund, $from, $to);
        };

        $summary['payslip_earning_lines'] = array_values(array_filter(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            $keepRefundLine
        ));
        $summary['payslip_deduction_lines'] = array_values(array_filter(
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
            $keepRefundLine
        ));
        $summary['payroll_adjustment_lines'] = array_values(array_filter(
            is_array($summary['payroll_adjustment_lines'] ?? null) ? $summary['payroll_adjustment_lines'] : [],
            fn ($row) => is_array($row)
                && (
                    (int) ($row['refund_request_id'] ?? 0) <= 0
                    || $keepRefundLine([
                        'metadata' => ['refund_request_id' => (int) ($row['refund_request_id'] ?? 0)],
                        'component_code' => 'refund_adjustment',
                    ])
                )
        ));

        return $summary;
    }

    private function stripRefundAdjustmentLinesFromSnapshot(array $snapshot): array
    {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];

        $isRefundLine = function ($line): bool {
            if (! is_array($line)) {
                return false;
            }

            return $this->isPayrollAdjustmentRefundLine($line)
                || (int) ($line['refund_request_id'] ?? 0) > 0;
        };

        $summary['payslip_earning_lines'] = array_values(array_filter(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            fn ($line) => ! $isRefundLine($line)
        ));
        $summary['payslip_deduction_lines'] = array_values(array_filter(
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
            fn ($line) => ! $isRefundLine($line)
        ));
        $summary['payroll_adjustment_lines'] = [];
        $snapshot['summary'] = $summary;

        return $snapshot;
    }

    /**
     * @param  array{gross_pay: float, total_deductions: float, net_pay: float, earning_lines: list<array<string, mixed>>, deduction_lines: list<array<string, mixed>>}  $lineTotals
     */
    private function snapshotWithPayslipLineTotals(array $snapshot, array $lineTotals): array
    {
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $summary['gross_pay_this_period'] = $lineTotals['gross_pay'];
        $summary['total_deductions_this_period'] = $lineTotals['total_deductions'];
        $summary['net_pay_after_withholding_estimate'] = $lineTotals['net_pay'];
        $snapshot['summary'] = $summary;

        return $snapshot;
    }

    /**
     * @param  array{gross_pay: float, total_deductions: float, net_pay: float, earning_lines: list<array<string, mixed>>, deduction_lines: list<array<string, mixed>>}  $lineTotals
     */
    private function logPayslipLineSummaryMismatchIfNeeded(
        ?User $employee,
        ?Payslip $payslip,
        float $summaryGross,
        float $summaryDeductions,
        float $summaryNet,
        array $lineTotals
    ): void {
        $grossDiff = round($summaryGross - $lineTotals['gross_pay'], 2);
        $deductionDiff = round($summaryDeductions - $lineTotals['total_deductions'], 2);
        $netDiff = round($summaryNet - $lineTotals['net_pay'], 2);
        $isTargetEmployee = $employee instanceof User && trim((string) $employee->employee_code) === 'EMP-1703';
        $hasMismatch = abs($grossDiff) >= 0.01 || abs($deductionDiff) >= 0.01 || abs($netDiff) >= 0.01;

        if (! $hasMismatch && ! $isTargetEmployee) {
            return;
        }

        $logLevel = $hasMismatch ? 'error' : 'debug';
        Log::log($logLevel, 'Payslip line totals reconciled against summary totals', [
            'payslip_id' => $payslip?->id !== null ? (int) $payslip->id : null,
            'payroll_employee_id' => $payslip?->id !== null ? (int) $payslip->id : null,
            'user_id' => $employee?->id !== null ? (int) $employee->id : ($payslip?->user_id !== null ? (int) $payslip->user_id : null),
            'employee_code' => $employee?->employee_code,
            'gross_from_lines' => $lineTotals['gross_pay'],
            'gross_from_summary' => $summaryGross,
            'deductions_from_lines' => $lineTotals['total_deductions'],
            'deductions_from_summary' => $summaryDeductions,
            'net_from_lines' => $lineTotals['net_pay'],
            'net_from_summary' => $summaryNet,
            'difference' => [
                'gross' => $grossDiff,
                'deductions' => $deductionDiff,
                'net' => $netDiff,
            ],
            'all_earning_lines' => $lineTotals['earning_lines'],
            'all_deduction_lines' => $lineTotals['deduction_lines'],
        ]);
    }

    private function normalizeSnapshotForPayslipPdf(array $snapshot): array
    {
        $out = $snapshot;
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $isExecomSnapshot = $this->isExecomSnapshot($snapshot, $summary);
        $isConsultantSnapshot = $this->usesConsultantFixedPayslipLayout($snapshot, $summary);

        $dailyRate = (float) ($summary['daily_rate'] ?? ($snapshot['daily_rate'] ?? 0));
        $regularHourlyRate = $dailyRate > 0 ? ($dailyRate / 8.0) : null;
        $dailyComputationDays = $this->cleanDailyComputationDays($snapshot['daily_computation_days'] ?? null);
        if (
            $dailyComputationDays !== []
            && ! $isExecomSnapshot
            && ! $isConsultantSnapshot
            && empty($summary['regular_fixed_semi_monthly_payroll'])
        ) {
            $out['daily_computation_days'] = $dailyComputationDays;
            $summary = $this->repairRegularPayLineFromDailyComputationDays($summary, $dailyComputationDays, $regularHourlyRate);
        } elseif ($isExecomSnapshot || $isConsultantSnapshot) {
            $out['daily_computation_days'] = [];
        }

        if (! $isExecomSnapshot && ! $isConsultantSnapshot) {
            $summary = $this->repairMissingUnworkedHolidayEarningLines($summary, $dailyComputationDays);
        }

        if (! $isExecomSnapshot && ! $isConsultantSnapshot) {
            $summary = $this->repairFixedSemiMonthlyPayslipDisplay($summary, $dailyComputationDays, $dailyRate);
        }

        $summary = $this->precomputeWorkedHolidayDisplayMetadata($summary, $dailyRate);
        $regularPayPresentDays = $this->resolveRegularPayPresentDaysCount($summary, $dailyComputationDays);
        $summary['payslip_earning_lines'] = $this->normalizePayslipLineList(
            $summary['payslip_earning_lines'] ?? [],
            'Earning',
            false,
            false,
            $regularHourlyRate,
            $regularPayPresentDays
        );
        $summary = $this->hydrateRefundDisplayLabelsInSummary($summary);
        $summary['daily_computation_earning_lines'] = $this->normalizePayslipLineList(
            $summary['daily_computation_earning_lines'] ?? [],
            'Daily computation earning',
            false,
            false,
            $regularHourlyRate,
            $regularPayPresentDays
        );
        $summary['daily_computation_earning_lines'] = $this->reorderDailyComputationEarningLinesForDisplay(
            $summary['daily_computation_earning_lines']
        );
        if ($isExecomSnapshot) {
            $summary = $this->sanitizeExecomPayslipSummary($summary);
        } elseif ($isConsultantSnapshot) {
            $summary = $this->sanitizeConsultantPayslipSummary($summary, $out);
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $out);
        } else {
            $summary = $this->applyEmploymentPayrollPolicyToSummary($summary, $out);
        }
        $summary = $this->withPayslipSalaryDisplay($summary, $out);
        $summary['payslip_deduction_lines'] = $this->normalizePayslipLineList(
            $summary['payslip_deduction_lines'] ?? [],
            'Deduction',
            false,
            true
        );
        $summary['payslip_custom_deduction_lines'] = $this->normalizePayslipCustomDeductionLines($summary['payslip_custom_deduction_lines'] ?? [], $summary);
        $grossFromShownEarnings = $this->sumPayslipLineAmounts(array_merge(
            $summary['daily_computation_earning_lines'],
            $summary['payslip_earning_lines']
        ));
        $summary['deduction_lines_exceed_gross'] = $this->sumPayslipLineAmounts(array_merge(
            $summary['payslip_deduction_lines'],
            $summary['payslip_custom_deduction_lines']
        )) > $grossFromShownEarnings;

        $holiday = [];
        foreach (is_array($summary['holiday_premium_breakdown'] ?? null) ? $summary['holiday_premium_breakdown'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $holiday[] = [
                'holiday_name' => $this->sanitizePayslipText((string) ($item['holiday_name'] ?? 'Holiday')) ?: 'Holiday',
                'holiday_type' => $this->sanitizePayslipText((string) ($item['holiday_type'] ?? '')) ?: null,
                'amount' => (float) ($item['amount'] ?? 0),
                'date' => $item['date'] ?? null,
                'worked' => (bool) ($item['worked'] ?? false),
                'eligible' => (bool) ($item['eligible'] ?? false),
                'is_rest_day' => (bool) ($item['is_rest_day'] ?? false),
                'component_code' => $item['component_code'] ?? null,
                'description' => $this->sanitizePayslipText((string) ($item['description'] ?? '')) ?: null,
            ];
        }
        $summary['holiday_premium_breakdown'] = array_values($holiday);

        $ads = is_array($summary['attendance_display_summary'] ?? null)
            ? $summary['attendance_display_summary']
            : [
                'working_days_count' => 0,
                'presence_days_count' => 0,
                'lines' => [],
                'total_regular_hours' => 0.0,
                'total_presence_regular_hours' => 0.0,
            ];
        $lines = is_array($ads['lines'] ?? null) ? $ads['lines'] : [];
        $cleanLines = [];
        foreach ($lines as $line) {
            if (is_array($line)) {
                $cleanLines[] = $line;
            }
        }
        $ads['lines'] = array_values($cleanLines);
        $ads['working_days_count'] = round((float) ($ads['working_days_count'] ?? 0), 4);
        $ads['presence_days_count'] = round((float) ($ads['presence_days_count'] ?? $ads['working_days_count'] ?? 0), 4);
        $ads['total_regular_hours'] = (float) ($ads['total_regular_hours'] ?? 0);
        $ads['total_presence_regular_hours'] = (float) ($ads['total_presence_regular_hours'] ?? $ads['total_regular_hours'] ?? 0);
        $summary['attendance_display_summary'] = $ads;
        if (! $isExecomSnapshot && ! $isConsultantSnapshot && $dailyComputationDays !== []) {
            if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
                $summary['attendance_pay_breakdown'] = app(PayrollComputationService::class)
                    ->buildFixedRegularAttendancePayBreakdown($dailyComputationDays, $dailyRate);
            } else {
                $summary['attendance_pay_breakdown'] = $this->buildAttendancePayBreakdown(
                    $summary,
                    $dailyComputationDays,
                    false
                );
            }
        }
        $summary['unworked_holiday_present_day_units'] = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
        $summary = $this->applyRegularPayDisplayAmounts(
            $summary,
            $regularPayPresentDays,
            $dailyRate
        );
        $summary = $this->applyWorkedHolidayDisplaySplit($summary, $dailyRate);
        $summary = $this->normalizeAttendancePayBreakdownDetails($summary);
        $summary = $this->attachRegularPayAfterReductionsDisplay($summary, $dailyComputationDays);
        $summary['daily_computation_earning_lines'] = $this->reorderDailyComputationEarningLinesForDisplay(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : []
        );
        $summary['daily_computation_earning_lines'] = $this->hideUnworkedHolidayLinesFromPayslipDisplay(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : []
        );
        $summary = $this->ensureRegularPayDisplayLineWhenMissing($summary, $regularPayPresentDays, $dailyRate);
        $summary = $this->stripRefundsExcludedFromDisplayGross($summary);
        $earningLines = ($isExecomSnapshot || $isConsultantSnapshot)
            ? (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [])
            : array_merge(
                is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [],
                is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : []
            );
        $deductionLines = array_merge(
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
            is_array($summary['payslip_custom_deduction_lines'] ?? null) ? $summary['payslip_custom_deduction_lines'] : []
        );
        $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        $earningLines = $this->deduplicatePayslipLines(array_values(array_filter($earningLines, 'is_array')));
        $summary['display_gross_pay'] = $this->sumPayslipLineDisplayAmounts(
            $earningLines,
            $attendanceBreakdown,
            $summary
        );
        $summary['display_net_pay'] = $this->resolveDisplayNetPay(
            (float) $summary['display_gross_pay'],
            $deductionLines,
            $earningLines,
            $attendanceBreakdown
        );

        $summary = $this->coerceSummaryTableArraysToZeroIndexedLists($summary);

        $out['summary'] = $summary;

        return $out;
    }

    /**
     * Add salary values used only by the payslip header.
     * This does not affect payroll line amounts or any computation totals.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function withPayslipSalaryDisplay(array $summary, array $snapshot): array
    {
        $compensation = is_array($summary['compensation_breakdown'] ?? null)
            ? $summary['compensation_breakdown']
            : [];
        $monthlyCandidates = [
            $summary['monthly_basic_salary'] ?? null,
            $snapshot['monthly_basic_salary'] ?? null,
            $summary['monthly_salary'] ?? null,
            $summary['employee_monthly_salary'] ?? null,
            $summary['resolved_monthly_salary'] ?? null,
            $summary['resolved_monthly'] ?? null,
            $summary['fixed_salary'] ?? null,
            $summary['execom_fixed_salary'] ?? null,
            $summary['consultant_fixed_salary'] ?? null,
            $compensation['monthly_salary'] ?? null,
            $compensation['fixed_salary'] ?? null,
            $compensation['basic_salary'] ?? null,
        ];

        $monthlySalary = 0.0;
        foreach ($monthlyCandidates as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0.0) {
                $monthlySalary = round((float) $candidate, 2);
                break;
            }
        }

        if ($monthlySalary <= 0.0) {
            $dailyRate = (float) ($summary['daily_rate'] ?? ($snapshot['daily_rate'] ?? 0));
            $divisorDays = (float) ($summary['daily_rate_divisor_days'] ?? ($snapshot['daily_rate_divisor_days'] ?? 0));
            if ($dailyRate > 0.0 && $divisorDays > 0.0) {
                $monthlySalary = round($dailyRate * $divisorDays, 2);
            }
        }

        $summary['monthly_basic_salary'] = $monthlySalary;
        $summary['semi_monthly_basic_salary'] = round($monthlySalary / 2.0, 2);

        return $summary;
    }

    /**
     * Keep attendance detail units consistent for locked snapshots created before the
     * current payslip display format was introduced.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function normalizeAttendancePayBreakdownDetails(array $summary): array
    {
        $breakdown = $summary['attendance_pay_breakdown'] ?? null;
        if (! is_array($breakdown) || ! is_array($breakdown['rows'] ?? null)) {
            return $summary;
        }

        foreach ($breakdown['rows'] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = strtolower(trim((string) ($row['key'] ?? '')));
            if ($key === 'scheduled_regular_days' && is_numeric($row['count'] ?? null)) {
                $row['details'] = $this->formatAttendanceDayCount((float) $row['count']);
            } elseif ($key === 'absence' && is_numeric($row['count'] ?? null)) {
                $row['details'] = $this->formatAttendanceDayCount((float) $row['count']);
            } elseif (
                in_array($key, ['late', 'half_day', 'undertime'], true)
                && is_numeric($row['minutes'] ?? null)
            ) {
                $row['details'] = $this->formatAttendanceDuration((int) round((float) $row['minutes']));
            }

            $breakdown['rows'][$index] = $row;
        }

        $breakdown['rows'] = array_values($breakdown['rows']);
        $summary['attendance_pay_breakdown'] = $breakdown;

        return $summary;
    }

    private function formatAttendanceDayCount(float $days): string
    {
        $rounded = round(max(0.0, $days), 2);
        $display = rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');

        return $display.' '.($rounded > 0.0 && $rounded <= 1.0 ? 'day' : 'days');
    }

    private function formatAttendanceDuration(int $minutes): string
    {
        return $this->formatDurationUnitsFromMinutes(max(0, $minutes)) ?? '0 mins';
    }

    private function tardinessLabelMinutes(string $label): ?int
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }

        if (preg_match('/(\d+)\s*hour(?:s)?(?:\s+(\d+)\s*minute(?:s)?)?/i', $label, $hoursMatch) === 1) {
            return ((int) $hoursMatch[1] * 60) + (int) ($hoursMatch[2] ?? 0);
        }

        if (preg_match('/(\d+)\s*minute(?:s)?/i', $label, $minutesMatch) === 1) {
            return (int) $minutesMatch[1];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $day
     */
    private function probationaryUnpaidSpecialHolidayAbsenceDay(array $day): bool
    {
        if (! $this->isUnworkedCoveredHolidayDay($day)) {
            return false;
        }
        if (max(0.0, (float) ($day['holiday_premium_pay'] ?? 0)) > 0.0001) {
            return false;
        }
        $holiday = is_array($day['holiday'] ?? null) ? $day['holiday'] : [];
        $type = strtolower(trim((string) ($holiday['type'] ?? '')));

        return in_array($type, ['special', 'special_non_working', 'special_non_working_holiday'], true);
    }

    /**
     * Probationary / consultant-probationary: unworked special non-working holidays are absences.
     * Qualified unworked regular holidays still pay and count toward Regular pay days.
     *
     * @param  array<string, mixed>  $summary
     */
    private function summaryUsesProbationaryUnworkedHolidayAbsenceRules(array $summary): bool
    {
        $status = strtolower(trim((string) ($summary['employment_status'] ?? '')));
        if (in_array($status, ['probationary', 'consultant_probationary'], true)) {
            return true;
        }

        $stored = EmploymentStatus::tryFromStored((string) ($summary['employment_status'] ?? ''));

        return $stored?->payrollBasis() === EmploymentStatus::Probationary;
    }

    /**
     * Covered holiday with no attendance-backed regular work (unworked).
     *
     * @param  array<string, mixed>  $day
     */
    private function isUnworkedCoveredHolidayDay(array $day): bool
    {
        $holiday = $day['holiday'] ?? null;
        if (! is_array($holiday) || trim((string) ($holiday['name'] ?? '')) === '') {
            return false;
        }
        if ($this->attendanceBackedRegularPayAmount($day) > 0.0001) {
            return false;
        }

        $workedMinutes = max(0, (int) ($day['worked_minutes'] ?? 0));
        $regularMinutes = max(
            0,
            (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0)
        );
        if ($workedMinutes > 0 || $regularMinutes > 0) {
            return false;
        }

        $status = strtolower(trim((string) ($day['status'] ?? '')));
        if (in_array($status, ['worked', 'leave', 'halfday', 'auto_present'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Covered company holiday with no unworked/worked holiday pay and no attendance-backed
     * regular pay (e.g. probationary on a special non-working holiday).
     *
     * @param  array<string, mixed>  $day
     * @param  array<string, mixed>|null  $summary
     */
    private function isPayslipUnpaidHolidayAbsenceDay(array $day, ?array $summary = null): bool
    {
        if (! $this->isUnworkedCoveredHolidayDay($day)) {
            return false;
        }

        if ($summary !== null && $this->summaryUsesProbationaryUnworkedHolidayAbsenceRules($summary)) {
            return $this->probationaryUnpaidSpecialHolidayAbsenceDay($day);
        }

        return max(0.0, (float) ($day['holiday_premium_pay'] ?? 0)) <= 0.0001;
    }

    /**
     * Build payslip-only attendance detail from the frozen daily payroll rows.
     * This is presentation data; it does not alter any payroll totals or line amounts.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private function buildAttendancePayBreakdown(array $summary, array $days, bool $attendanceDeductionsDisabled): array
    {
        $fixedPayResult = [
            'available' => false,
            'is_fixed_pay' => true,
            'scheduled_days_count' => 0,
            'rows' => [],
            'total_deduction' => 0.0,
            'note' => 'No attendance-based deductions under the fixed-pay payroll policy.',
        ];

        if ($attendanceDeductionsDisabled) {
            return $fixedPayResult;
        }

        $dailyRate = (float) ($summary['daily_rate'] ?? 0);
        $hourlyRate = $dailyRate > 0 ? $dailyRate / 8.0 : 0.0;
        $scheduledDays = 0;
        $lateCount = 0;
        $lateMinutes = 0;
        $halfDayCount = 0;
        $halfDayReferenceMinutes = 0;
        $halfDayDeductionMinutes = 0;
        $absenceDays = 0.0;
        $absenceMinutes = 0;
        $undertimeCount = 0;
        $undertimeMinutes = 0;

        foreach ($days as $day) {
            if (! is_array($day)) {
                continue;
            }

            $requiredMinutes = max(0, (int) ($day['required_minutes'] ?? 0));
            $isRestDay = (bool) ($day['is_rest_day'] ?? false);
            $unpaidHolidayAbsence = $this->isPayslipUnpaidHolidayAbsenceDay($day, $summary);
            if ($requiredMinutes <= 0 || $isRestDay) {
                if ($unpaidHolidayAbsence) {
                    $absenceDays += 1.0;
                }
                continue;
            }

            $scheduledDays++;

            // A special-holiday-only line has no Regular pay to reduce. A worked
            // regular holiday does have a regular-pay component, so its tardiness
            // must remain in this display breakdown.
            $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
            if ($holidayPremiumPay > 0.0001 && $this->attendanceBackedRegularPayAmount($day) <= 0.0001) {
                if ($unpaidHolidayAbsence) {
                    $absenceMinutes += $requiredMinutes;
                    $absenceDays += 1.0;
                }

                continue;
            }
            $status = strtolower(trim((string) ($day['status'] ?? '')));
            if ($status === 'absent' || $unpaidHolidayAbsence) {
                $absenceMinutes += $requiredMinutes;
                $absenceDays += 1.0;
            }

            // Approved paid half-day leave: informational only (pay is on Leave adjustments).
            // Do not also deduct the leave half from Regular pay.
            if ($status === 'halfday') {
                $leaveHalfMinutes = 0;
                foreach ((array) ($day['breakdown'] ?? []) as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $component = strtolower(trim((string) ($entry['component'] ?? '')));
                    if (in_array($component, ['paid_leave', 'paid_leave_daily_flat'], true)) {
                        $leaveHalfMinutes += max(0, (int) ($entry['minutes'] ?? 0));
                    }
                }
                if ($leaveHalfMinutes <= 0) {
                    $leaveHalfMinutes = (int) round($requiredMinutes / 2);
                }
                $halfDayCount++;
                $halfDayReferenceMinutes += $leaveHalfMinutes;
            }

            $dayLateMinutes = max(0, (int) ($day['late_deduction_minutes'] ?? 0));
            $dayUndertimeMinutes = max(0, (int) ($day['undertime_deduction_minutes'] ?? 0));
            $tardinessStatus = strtolower(trim((string) ($day['tardiness_status'] ?? '')));
            $tardinessLabel = (string) ($day['tardiness_label'] ?? '');
            $completedHalfDay = ! empty($day['completed_half_day']);
            $policyLateMinutes = $this->tardinessLabelMinutes($tardinessLabel);
            $hasAttendanceRegularPay = $this->attendanceBackedRegularPayAmount($day) > 0.0001;
            if ($completedHalfDay && $status !== 'halfday') {
                // Completed pair at the schedule's exact half-day unit (e.g., 08:00–12:00):
                // the day still counts as a scheduled regular day; its missing half is
                // carried by this Half Day row instead of an Undertime row.
                $halfDayBaselineMinutes = (int) round($requiredMinutes / 2.0);
                $halfDayCount++;
                $halfDayDeductionMinutes += $halfDayBaselineMinutes;
            } elseif ($status !== 'halfday' && $tardinessStatus === 'half_day') {
                $paidRegularMinutes = max(0, (int) ($day['paid_regular_minutes'] ?? 0));
                if ($paidRegularMinutes <= 0) {
                    $paidRegularMinutes = $this->attendanceBackedRegularPayMinutes($day);
                }
                if ($paidRegularMinutes <= 0) {
                    $paidRegularMinutes = max(
                        0,
                        (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0)
                    );
                }

                // The Regular pay headline already includes 0.5 day for an explicit half-day.
                // Only time below that included half-day belongs in the attendance reduction.
                $halfDayBaselineMinutes = (int) round($requiredMinutes / 2.0);
                $halfDayShortfallMinutes = max(0, $halfDayBaselineMinutes - $paidRegularMinutes);
                $halfDayCount++;
                $halfDayDeductionMinutes += $halfDayShortfallMinutes;
                if ($halfDayShortfallMinutes <= 0) {
                    $halfDayReferenceMinutes += $halfDayBaselineMinutes;
                }
            } elseif (
                $status !== 'halfday'
                && $tardinessStatus === 'late'
                && $dayUndertimeMinutes === 0
                && $policyLateMinutes !== null
                && $hasAttendanceRegularPay
                && $dayLateMinutes <= 0
            ) {
                // The daily ledger can have no incremental cap adjustment after raw
                // worked time catches up, while the attendance portal still records a
                // late policy bucket. The payslip must show that same bucket whenever
                // the day has paid regular work; otherwise its Late units disagree
                // with the portal even though the Regular-pay reduction is correct.
                $dayLateMinutes = $policyLateMinutes;
            } elseif (
                ! array_key_exists('late_deduction_minutes', $day)
                && $tardinessStatus === 'late'
                && $policyLateMinutes !== null
            ) {
                // Current daily payroll rows carry the actual applied late deduction.
                // Fall back to a legacy label only when that metric was never stored, so
                // the label cannot double count minutes already captured by undertime.
                $dayLateMinutes = max($dayLateMinutes, $policyLateMinutes);
            } elseif (
                $status !== 'halfday'
                && $tardinessStatus === 'late'
                && $dayUndertimeMinutes === 0
                && $policyLateMinutes !== null
                && $dayLateMinutes > 0
                && $policyLateMinutes > $dayLateMinutes
            ) {
                // Segmentation under-reports lateness vs the attendance tardiness bucket (19 ledger
                // minutes on a "3 Hours Late" day). The Late row must match what the bucket cut from
                // Regular pay: required minutes minus paid regular minutes. Fall back to the bucket
                // only when it is plausible (a "9 hours 30 minutes late" label is not).
                $paidRegularMinutes = $this->attendanceBackedRegularPayMinutes($day);
                if ($paidRegularMinutes <= 0) {
                    $paidRegularMinutes = max(0, (int) ($day['paid_regular_minutes'] ?? 0));
                }
                if ($paidRegularMinutes <= 0) {
                    $paidRegularMinutes = max(0, (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0));
                }
                $paidShortfallMinutes = $paidRegularMinutes > 0
                    ? max(0, min($requiredMinutes, 480) - $paidRegularMinutes)
                    : 0;
                if ($paidShortfallMinutes > $dayLateMinutes) {
                    $dayLateMinutes = $paidShortfallMinutes;
                } elseif ($policyLateMinutes <= 120) {
                    $dayLateMinutes = $policyLateMinutes;
                }
            }
            if ($status !== 'halfday' && ! $completedHalfDay && $tardinessStatus !== 'half_day' && $dayLateMinutes > 0) {
                $lateCount++;
                $lateMinutes += $dayLateMinutes;
            }

            if ($status !== 'halfday' && ! $completedHalfDay && $dayUndertimeMinutes > 0) {
                $undertimeCount++;
                $undertimeMinutes += $dayUndertimeMinutes;
            }
        }

        $lateAmount = round(($lateMinutes / 60.0) * $hourlyRate, 2);
        $halfDayDeductionAmount = round(($halfDayDeductionMinutes / 60.0) * $hourlyRate, 2);
        // When a half-day has a payable shortage, show that shortage only. Paid
        // half-day leave remains informational through Leave adjustments.
        $halfDayDisplayMinutes = $halfDayDeductionMinutes > 0
            ? $halfDayDeductionMinutes
            : $halfDayReferenceMinutes;
        $halfDayDisplayAmount = round(($halfDayDisplayMinutes / 60.0) * $hourlyRate, 2);
        $absenceAmount = round(($absenceMinutes / 60.0) * $hourlyRate, 2);
        $undertimeAmount = round(($undertimeMinutes / 60.0) * $hourlyRate, 2);

        $formatAttendanceUnits = fn (int $minutes): string => $this->formatAttendanceDuration($minutes);

        return [
            'available' => $days !== [],
            'is_fixed_pay' => false,
            'scheduled_days_count' => $scheduledDays,
            'rows' => [
                [
                    'key' => 'scheduled_regular_days',
                    'label' => 'Scheduled regular days',
                    'details' => $this->formatAttendanceDayCount((float) $scheduledDays),
                    'count' => $scheduledDays,
                    'minutes' => null,
                    'amount' => null,
                ],
                [
                    'key' => 'late',
                    'label' => 'Late',
                    'details' => $formatAttendanceUnits($lateMinutes),
                    'count' => $lateCount,
                    'minutes' => $lateMinutes,
                    'amount' => $lateAmount,
                    'deduction_amount' => $lateAmount,
                ],
                [
                    'key' => 'half_day',
                    'label' => 'Half day',
                    'details' => $formatAttendanceUnits($halfDayDisplayMinutes),
                    'count' => $halfDayCount,
                    'minutes' => $halfDayDisplayMinutes,
                    'amount' => $halfDayDisplayAmount,
                    'deduction_minutes' => $halfDayDeductionMinutes,
                    'deduction_details' => $formatAttendanceUnits($halfDayDeductionMinutes),
                    'deduction_amount' => $halfDayDeductionAmount,
                ],
                [
                    'key' => 'absence',
                    'label' => 'Absences',
                    'details' => $this->formatAttendanceDayCount($absenceDays),
                    'count' => $absenceDays,
                    'minutes' => $absenceMinutes,
                    'amount' => $absenceAmount,
                    'deduction_amount' => 0.0,
                ],
                [
                    'key' => 'undertime',
                    'label' => 'Undertime',
                    'details' => $formatAttendanceUnits($undertimeMinutes),
                    'count' => $undertimeCount,
                    'minutes' => $undertimeMinutes,
                    'amount' => $undertimeAmount,
                    'deduction_amount' => $undertimeAmount,
                ],
            ],
            'total_deduction' => round($lateAmount + $halfDayDeductionAmount + $undertimeAmount, 2),
            'total_deduction_units_label' => '—',
            'note' => 'Half-day and absence amounts are attendance references. Only the shortfall below the included half-day unit, plus late and undertime, is included in Total attendance reductions; paid half-day leave is included in Leave adjustments.',
        ];
    }

    /**
     * Keep the Regular-pay headline at attendance-day gross, including fractional days. The
     * actual payable amount is shown in the attendance breakdown after detail is applied.
     *
     * @param  array<string, mixed>  $summary
     */
    private function applyRegularPayDisplayAmounts(array $summary, ?float $presentDays, float $dailyRate): array
    {
        $lineKeys = ['daily_computation_earning_lines', 'payslip_earning_lines'];
        $hasLines = false;
        foreach ($lineKeys as $lineKey) {
            if (is_array($summary[$lineKey] ?? null) && $summary[$lineKey] !== []) {
                $hasLines = true;
                break;
            }
        }
        if (! $hasLines) {
            return $summary;
        }

        $updated = false;
        $displayApplied = false;
        foreach ($lineKeys as $lineKey) {
            $lines = is_array($summary[$lineKey] ?? null)
                ? array_values($summary[$lineKey])
                : [];
            if ($lines === []) {
                continue;
            }

            foreach ($lines as $idx => $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }

                $netAmount = round((float) ($line['amount'] ?? 0), 2);
                $canShowPresentDayGross = $presentDays !== null
                    && $presentDays > 0.0001
                    && $dailyRate > 0.0001;

                if (! $canShowPresentDayGross) {
                    $existingDisplay = is_numeric($line['display_amount'] ?? null)
                        ? round((float) $line['display_amount'], 2)
                        : null;
                    if ($existingDisplay !== null && abs($existingDisplay - $netAmount) > 0.10) {
                        continue;
                    }

                    // Remove display-only values from older snapshots. The regular line's
                    // minute-based amount is already the correct partial-day pay.
                    if (array_key_exists('display_amount', $lines[$idx])) {
                        unset($lines[$idx]['display_amount']);
                        $updated = true;
                    }
                    if (array_key_exists('computed_amount', $lines[$idx])) {
                        unset($lines[$idx]['computed_amount']);
                        $updated = true;
                    }

                    continue;
                }
                if ($netAmount <= 0 || $displayApplied) {
                    continue;
                }

                if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
                    $fixedGross = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
                    $paidLeavePremiumAmount = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
                    if ($paidLeavePremiumAmount > 0.0001) {
                        $splitRegularDisplay = is_numeric($line['display_amount'] ?? null)
                            ? round((float) $line['display_amount'], 2)
                            : round(max(0.0, $fixedGross - $paidLeavePremiumAmount), 2);
                        $lines[$idx]['display_amount'] = $splitRegularDisplay;
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    $lineMetadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
                    $presentDayCapApplied = ! empty($summary['regular_fixed_present_day_cap_applied'])
                        || ! empty($lineMetadata['regular_fixed_present_day_cap_applied']);
                    $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
                        ? $summary['attendance_pay_breakdown']
                        : [];
                    $nonAbsenceDeduction = $this->sumFixedRegularNonAbsenceAttendanceDeduction($attendanceBreakdown);
                    $presentDayBasePay = $this->resolveFixedRegularPresentDayBasePay($summary);
                    $nearFullCutoff = $this->isNearFullFixedRegularCutoff($summary);
                    $paidLeaveSplitCapDisplay = $paidLeavePremiumAmount > 0.0001
                        && ($presentDayCapApplied || ! empty($summary['regular_fixed_present_day_cap_applied']));
                    $accountsAllScheduledDays = $this->fixedRegularAccountsForAllScheduledDays($summary, $attendanceBreakdown)
                        && ! $paidLeaveSplitCapDisplay;
                    if ($accountsAllScheduledDays && $fixedGross > 0.0001) {
                        $lines[$idx]['display_amount'] = $fixedGross;
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if (
                        $nearFullCutoff
                        && $presentDayBasePay !== null
                        && $presentDayBasePay + 0.005 < $fixedGross
                    ) {
                        $holidayHeadlineAdd = $this->resolveFixedSemiMonthlyWorkedHolidayBaseForRegularPayHeadline(
                            $summary,
                            $attendanceBreakdown,
                            $fixedGross,
                            $presentDayBasePay,
                            $presentDayCapApplied,
                            $paidLeavePremiumAmount,
                            (float) $presentDayBasePay
                        );
                        $lines[$idx]['display_amount'] = round($presentDayBasePay + $holidayHeadlineAdd, 2);
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $headlineDayUnits = $this->resolveFixedSemiMonthlyRegularPayHeadlineDayUnits($summary);
                        if ($headlineDayUnits !== null && $headlineDayUnits > 0.0001) {
                            $lines[$idx]['units'] = $this->formatRegularPayPresentDaysUnits($headlineDayUnits);
                        }
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if ($nearFullCutoff && ($nonAbsenceDeduction > 0.0001 || round((float) ($summary['attendance_deduction'] ?? 0), 2) > 0.0001)) {
                        $lines[$idx]['display_amount'] = $netAmount;
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if ($presentDayCapApplied) {
                        $splitRegularHeadline = $this->resolveFixedSemiMonthlyRegularPaySplitHeadlineDisplay($summary);
                        $displayAmount = (float) ($splitRegularHeadline ?? $presentDayBasePay ?? $netAmount);
                        $holidayHeadlineAdd = $this->resolveFixedSemiMonthlyWorkedHolidayBaseForRegularPayHeadline(
                            $summary,
                            $attendanceBreakdown,
                            $fixedGross,
                            $presentDayBasePay,
                            $presentDayCapApplied,
                            $paidLeavePremiumAmount,
                            $displayAmount
                        );
                        $lines[$idx]['display_amount'] = round($displayAmount + $holidayHeadlineAdd, 2);
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $headlineDayUnits = $this->resolveFixedSemiMonthlyRegularPayHeadlineDayUnits($summary);
                        if ($headlineDayUnits !== null && $headlineDayUnits > 0.0001) {
                            $lines[$idx]['units'] = $this->formatRegularPayPresentDaysUnits($headlineDayUnits);
                        }
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if ($nonAbsenceDeduction > 0.0001 && $presentDayBasePay !== null) {
                        $holidayHeadlineAdd = $this->resolveFixedSemiMonthlyWorkedHolidayBaseForRegularPayHeadline(
                            $summary,
                            $attendanceBreakdown,
                            $fixedGross,
                            $presentDayBasePay,
                            $presentDayCapApplied,
                            $paidLeavePremiumAmount,
                            (float) $presentDayBasePay
                        );
                        $lines[$idx]['display_amount'] = round($presentDayBasePay + $holidayHeadlineAdd, 2);
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if ($presentDayBasePay !== null && $presentDayBasePay + 0.005 < $fixedGross) {
                        $lines[$idx]['display_amount'] = $presentDayBasePay;
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                    if ($fixedGross > 0.0001) {
                        $lines[$idx]['display_amount'] = $fixedGross;
                        $lines[$idx]['computed_amount'] = $netAmount;
                        $updated = true;
                        $displayApplied = true;

                        continue;
                    }
                }

                if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
                    $semiMonthlyGross = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
                    if ($semiMonthlyGross > 0.0001) {
                        $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
                            ? $summary['attendance_pay_breakdown']
                            : [];
                        $totalDeduction = round((float) ($attendanceBreakdown['total_deduction'] ?? 0), 2);
                        if ($totalDeduction <= 0.0001) {
                            $lines[$idx]['display_amount'] = $semiMonthlyGross;
                            $lines[$idx]['computed_amount'] = $netAmount;
                            $updated = true;
                            $displayApplied = true;

                            continue;
                        }
                    }
                }

                $displayAmount = $this->regularPayGrossDisplayAmount($summary, $presentDays, $dailyRate);
                $attendanceBreakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
                    ? $summary['attendance_pay_breakdown']
                    : [];
                $scheduledDays = max(0.0, (float) ($attendanceBreakdown['scheduled_days_count'] ?? 0));
                $hasUnworkedHolidayInHeadline = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary) > 0.0001
                    || $this->resolveUnworkedHolidayPayTotalFromSummary($summary) > 0.0001;
                if (
                    empty($summary['regular_fixed_semi_monthly_payroll'])
                    && ! $hasUnworkedHolidayInHeadline
                    && max(0.0, (float) ($attendanceBreakdown['total_deduction'] ?? 0)) <= 0.0001
                    && $scheduledDays > 0.0001
                    && $presentDays + 0.0001 < $scheduledDays
                ) {
                    // A partial attendance period with no late/half-day/undertime reduction
                    // already has its payable Regular pay amount. Avoid inventing a display-only
                    // deduction just to reconcile monthly/divisor rounding.
                    $displayAmount = $netAmount;
                }

                $lines[$idx]['display_amount'] = $displayAmount;
                $lines[$idx]['computed_amount'] = $netAmount;
                $updated = true;
                $displayApplied = true;
            }

            $summary[$lineKey] = $lines;
        }

        if (! $updated) {
            return $summary;
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        if (is_array($breakdown)) {
            $breakdown['note'] = 'Half-day and absence amounts are attendance references. Only the shortfall below the included half-day unit, plus late and undertime, is included in Total attendance reductions; paid half-day leave is included in Leave adjustments.';
            $breakdown['total_deduction_units_label'] = '—';
            $summary['attendance_pay_breakdown'] = $breakdown;
        }

        return $summary;
    }

    /**
     * Display-only: Regular pay (when full-day gross is available) minus attendance reductions.
     * Does not change computed payroll amounts or totals.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     * @return array<string, mixed>
     */
    private function attachRegularPayAfterReductionsDisplay(array $summary, array $dailyDays = []): array
    {
        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        if (! is_array($breakdown) || empty($breakdown['available'])) {
            return $summary;
        }

        $regularLine = null;
        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $key) {
            foreach (is_array($summary[$key] ?? null) ? $summary[$key] : [] as $line) {
                if (is_array($line) && $this->isRegularPayLine($line)) {
                    $regularLine = $line;
                    break 2;
                }
            }
        }
        if (! is_array($regularLine)) {
            $existingAfterReductions = is_numeric($breakdown['regular_pay_after_reductions'] ?? null)
                ? round((float) $breakdown['regular_pay_after_reductions'], 2)
                : null;
            $unworkedHolidayPay = $this->resolveUnworkedHolidayPayTotalFromSummary($summary, $dailyDays);
            if ($unworkedHolidayPay > 0.0001) {
                $breakdown['regular_pay_after_reductions'] = round($unworkedHolidayPay, 2);
            } elseif ($existingAfterReductions !== null && $existingAfterReductions > 0.0001) {
                $breakdown['regular_pay_after_reductions'] = $existingAfterReductions;
            }
            $summary['attendance_pay_breakdown'] = $breakdown;

            return $summary;
        }

        if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return $this->attachFixedSemiMonthlyRegularPayAfterReductionsDisplay($summary, $breakdown, $regularLine);
        }

        $hasGrossDisplay = is_numeric($regularLine['display_amount'] ?? null);
        $grossDisplay = round((float) ($hasGrossDisplay ? $regularLine['display_amount'] : ($regularLine['amount'] ?? 0)), 2);
        $computedAmount = round((float) ($regularLine['amount'] ?? 0), 2);
        $existingAfterReductions = is_numeric($breakdown['regular_pay_after_reductions'] ?? null)
            ? round((float) $breakdown['regular_pay_after_reductions'], 2)
            : null;
        $unworkedHolidayPay = $this->resolveUnworkedHolidayPayForRegularPayRollIn(
            $summary,
            $dailyDays,
            $computedAmount,
            $existingAfterReductions
        );
        $workedHolidayBase = round((float) ($summary['worked_holiday_base_pay_total'] ?? 0), 2);
        $payableRegularTotal = round($computedAmount + $unworkedHolidayPay + $workedHolidayBase, 2);
        if ($workedHolidayBase > 0.0001 && $hasGrossDisplay && $grossDisplay + 0.005 < $payableRegularTotal) {
            $grossDisplay = $payableRegularTotal;
            $summary = $this->updateRegularPayLineDisplayAmount($summary, $grossDisplay);
        }
        if (
            $unworkedHolidayPay <= 0.0001
            && $existingAfterReductions !== null
            && $existingAfterReductions > $payableRegularTotal + 0.005
        ) {
            $payableRegularTotal = $existingAfterReductions;
        }
        // Keep the headline at present-day gross, but make the breakdown's payable total use
        // the minute-based computed amount plus any unworked holiday pay rolled into Regular pay.
        // This also avoids cent drift from separately-rounded daily attendance deductions.
        $actualAttendanceDeduction = round((float) ($breakdown['total_deduction'] ?? 0), 2);
        $hasPayableReduction = $hasGrossDisplay
            && $actualAttendanceDeduction > 0.0001
            && $payableRegularTotal + 0.005 < $grossDisplay;
        if ($hasGrossDisplay && $actualAttendanceDeduction <= 0.0001) {
            // Absences shown as informational rows, unworked holiday rolled into present-day
            // units, and other non-deducting gaps must not reduce Regular pay after reductions
            // below the headline when Total attendance reductions is zero.
            $breakdown['regular_pay_after_reductions'] = $grossDisplay;
        } else {
            $breakdown['regular_pay_after_reductions'] = $hasPayableReduction || ! $hasGrossDisplay
                ? $payableRegularTotal
                : $grossDisplay;
        }
        if ($hasGrossDisplay) {
            $reconciledDisplay = $actualAttendanceDeduction > 0.0001
                ? round($payableRegularTotal + $actualAttendanceDeduction, 2)
                : $grossDisplay;
            $breakdown = $this->reconcileAttendancePayBreakdown(
                $breakdown,
                $actualAttendanceDeduction
            );
            $summary = $this->updateRegularPayLineDisplayAmount($summary, $reconciledDisplay);
        }
        $summary['attendance_pay_breakdown'] = $breakdown;

        return $summary;
    }

    /**
     * Sum of fixed semi-monthly paid-leave premium shown on earning lines (display_amount when set).
     *
     * @param  array<string, mixed>  $summary
     * @return float
     */
    private function resolveFixedSemiMonthlyPaidLeaveDisplayAmount(array $summary): float
    {
        $stored = round((float) ($summary['regular_fixed_paid_leave_amount'] ?? 0), 2);
        if ($stored > 0.0001) {
            return $stored;
        }

        $total = 0.0;
        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $lineKey) {
            foreach (is_array($summary[$lineKey] ?? null) ? $summary[$lineKey] : [] as $line) {
                if (! is_array($line) || ! $this->isFixedSemiMonthlyIncludedPaidLeaveLine($line)) {
                    continue;
                }
                $total += max(0.0, (float) ($line['display_amount'] ?? $line['amount'] ?? 0));
            }
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return float
     */
    private function fixedSemiMonthlyPaidLeavePremiumAmount(array $summary): float
    {
        return round($this->resolveFixedSemiMonthlyPaidLeaveDisplayAmount($summary), 2);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveFixedSemiMonthlyRegularPaySplitHeadlineDisplay(array $summary): ?float
    {
        $paidLeavePremiumAmount = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
        if ($paidLeavePremiumAmount <= 0.0001) {
            return null;
        }

        $fixedGross = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
        if ($fixedGross <= 0.0001) {
            return null;
        }

        return round(max(0.0, $fixedGross - $paidLeavePremiumAmount), 2);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveFixedSemiMonthlyWorkedHolidayBaseInRegularPay(array $summary): float
    {
        if (empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return 0.0;
        }

        return round(max(0.0, (float) ($summary['worked_holiday_base_pay_total'] ?? 0)), 2);
    }

    /**
     * Worked special-holiday 1× base rolls into Regular pay headline only when present-day
     * pay is below the semi-monthly cap (partial attendance). Full basic already includes that day.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $breakdown
     */
    private function resolveFixedSemiMonthlyWorkedHolidayBaseForRegularPayHeadline(
        array $summary,
        array $breakdown,
        float $fixedGross,
        ?float $presentDayBasePay,
        bool $presentDayCapApplied,
        float $paidLeavePremiumAmount,
        float $headlineBeforeAdd
    ): float {
        $workedHolidayBase = $this->resolveFixedSemiMonthlyWorkedHolidayBaseInRegularPay($summary);
        if ($workedHolidayBase <= 0.0001 || $paidLeavePremiumAmount > 0.0001) {
            return 0.0;
        }

        $scheduledDays = max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));
        $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
        if (
            $fixedGross > 0.0001
            && $presentDayBasePay !== null
            && $presentDayBasePay + 0.005 >= $fixedGross
            && $scheduledDays > 0
            && $presentUnits + 0.0001 >= $scheduledDays
        ) {
            return 0.0;
        }

        if ($fixedGross > 0.0001 && abs($headlineBeforeAdd - $fixedGross) <= 0.02) {
            return 0.0;
        }

        if ($fixedGross > 0.0001 && $headlineBeforeAdd + 0.005 >= $fixedGross) {
            return 0.0;
        }

        if (
            ($presentDayCapApplied
                || ($presentDayBasePay !== null && $fixedGross > 0.0001 && $presentDayBasePay + 0.005 < $fixedGross))
            && $headlineBeforeAdd + 0.005 < $fixedGross
        ) {
            return $workedHolidayBase;
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveFixedSemiMonthlyRegularPayHeadlineDayUnits(array $summary): ?float
    {
        if (empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return null;
        }

        if ($this->fixedSemiMonthlyPaidLeavePremiumAmount($summary) > 0.0001) {
            return null;
        }

        $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
        $presentDayCapApplied = ! empty($summary['regular_fixed_present_day_cap_applied']);
        $workedHolidayUnits = $this->resolveWorkedHolidayPresentDayUnitsFromSummary($summary);
        $workedHolidayBase = $this->resolveFixedSemiMonthlyWorkedHolidayBaseInRegularPay($summary);
        if (
            $presentDayCapApplied
            && $presentUnits > 0.0001
            && ($workedHolidayBase <= 0.0001 || $workedHolidayUnits <= 0.0001)
        ) {
            return round($presentUnits, 4);
        }

        if ($workedHolidayBase <= 0.0001 || $workedHolidayUnits <= 0.0001) {
            return $presentUnits > 0.0001 ? round($presentUnits, 4) : null;
        }

        if ($presentUnits <= 0.0001) {
            return round($workedHolidayUnits, 4);
        }

        // Partial special-holiday minutes (e.g. 420/480) roll 1× base into Regular pay, but
        // present-day units already count that workday as a full day — do not show 7.88 days.
        if ($workedHolidayUnits + 0.0001 < 1.0 && abs($presentUnits - round($presentUnits)) < 0.0001) {
            return round($presentUnits, 4);
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : [];
        $scheduledDays = max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));
        $withHolidayWork = round($presentUnits + $workedHolidayUnits, 4);
        if ($scheduledDays <= 0 || $withHolidayWork <= $scheduledDays + 0.0001) {
            return $withHolidayWork;
        }

        return round($presentUnits, 4);
    }

    /**
     * Fixed semi-monthly Regular pay: headline uses schedule gross when there are no attendance
     * adjustments; otherwise it shows the payable net. Attendance rows come from payroll computation.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $breakdown
     * @param  array<string, mixed>  $regularLine
     * @return array<string, mixed>
     */
    private function attachFixedSemiMonthlyRegularPayAfterReductionsDisplay(
        array $summary,
        array $breakdown,
        array $regularLine
    ): array {
        $fixedGross = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
        $regularLineNet = round((float) ($regularLine['amount'] ?? 0), 2);
        $totalNetBasic = round((float) ($summary['basic_pay_this_period'] ?? $regularLineNet), 2);
        $paidLeavePremiumAmount = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
        $netAmount = $totalNetBasic;
        $lineMetadata = is_array($regularLine['metadata'] ?? null) ? $regularLine['metadata'] : [];
        $presentDayCapApplied = ! empty($summary['regular_fixed_present_day_cap_applied'])
            || ! empty($lineMetadata['regular_fixed_present_day_cap_applied']);
        $rows = is_array($breakdown['rows'] ?? null) ? array_values($breakdown['rows']) : [];
        $rows = array_values(array_filter(
            $rows,
            static fn ($row): bool => ! is_array($row)
                || strtolower(trim((string) ($row['key'] ?? ''))) !== 'attendance_adjustment'
        ));

        $nonAbsenceDeduction = $this->sumFixedRegularNonAbsenceAttendanceDeduction($breakdown);
        $absenceDeduction = $this->sumFixedRegularAbsenceAttendanceDeduction($breakdown);
        $rowBasedDeduction = round($nonAbsenceDeduction + $absenceDeduction, 2);
        $explicitDeduction = $this->sumFixedRegularExplicitAttendanceDeduction($breakdown);
        $presentDayBasePay = $this->resolveFixedRegularPresentDayBasePay($summary);
        $regularPayHeadlineBase = $presentDayBasePay;
        if ($presentDayCapApplied && $paidLeavePremiumAmount > 0.0001 && $regularPayHeadlineBase !== null) {
            $workedUnits = (float) ($summary['regular_pay_worked_day_units'] ?? 0);
            $dailyRate = round((float) ($summary['daily_rate'] ?? 0), 2);
            if ($workedUnits > 0.0001 && $dailyRate > 0.0001) {
                $regularPayHeadlineBase = round($workedUnits * $dailyRate, 2);
            } else {
                $regularPayHeadlineBase = round(max(0.0, $regularPayHeadlineBase - $paidLeavePremiumAmount), 2);
            }
        }
        $nearFullCutoff = $this->isNearFullFixedRegularCutoff($summary);
        $paidLeaveSplitCapDisplay = $paidLeavePremiumAmount > 0.0001
            && ($presentDayCapApplied || ! empty($summary['regular_fixed_present_day_cap_applied']));
        $accountsAllScheduledDays = $this->fixedRegularAccountsForAllScheduledDays($summary, $breakdown)
            && ! $paidLeaveSplitCapDisplay;
        $usesFullFixedBasicDisplay = $nearFullCutoff || $accountsAllScheduledDays;
        $displayedAttendanceDeduction = $accountsAllScheduledDays
            ? round($explicitDeduction, 2)
            : $rowBasedDeduction;
        if ($accountsAllScheduledDays && ! $nearFullCutoff && $fixedGross > 0.0001 && $displayedAttendanceDeduction > 0.0001) {
            $netAmount = round(max(0.0, $fixedGross - $displayedAttendanceDeduction), 2);
        }

        if (
            ! $usesFullFixedBasicDisplay
            && ($regularPayHeadlineBase !== null || $presentDayBasePay !== null)
            && ($presentDayCapApplied || ($presentDayBasePay !== null && $presentDayBasePay + 0.005 < $fixedGross))
        ) {
            $baseForNet = ($presentDayCapApplied && $paidLeavePremiumAmount > 0.0001 && $regularPayHeadlineBase !== null)
                ? $regularPayHeadlineBase
                : $presentDayBasePay;
            $netAmount = round(max(0.0, ($baseForNet ?? 0.0) - $nonAbsenceDeduction), 2);
        }

        if ($usesFullFixedBasicDisplay) {
            // Present-day base only replaces the fixed gross for daily-rate rounding (a few centavos).
            // Cutoffs with fewer scheduled days than divisor / 2, or worked days with no paid minutes,
            // still pay the fixed semi-monthly basic minus attendance rows (basic_pay_this_period).
            $presentDayIsRoundingOfFixed = $presentDayBasePay !== null
                && $presentDayBasePay + 0.005 < $fixedGross
                && $fixedGross - $presentDayBasePay <= 0.50;
            if ($presentDayIsRoundingOfFixed) {
                $totalDeduction = $displayedAttendanceDeduction > 0.0001
                    ? $displayedAttendanceDeduction
                    : round((float) ($breakdown['total_deduction'] ?? max(0.0, $fixedGross - $netAmount)), 2);
                $headlineDisplayAmount = $presentDayBasePay;
            } else {
                $totalDeduction = $displayedAttendanceDeduction > 0.0001
                    ? $displayedAttendanceDeduction
                    : round(max(0.0, $fixedGross - $netAmount), 2);
                if ($totalDeduction <= 0.0001) {
                    $storedDeduction = round((float) ($breakdown['total_deduction'] ?? 0), 2);
                    if ($storedDeduction > 0.0001) {
                        $totalDeduction = $storedDeduction;
                    }
                }
                $headlineDisplayAmount = $paidLeavePremiumAmount > 0.0001
                    ? round(max(0.0, $fixedGross - (float) $paidLeavePremiumAmount), 2)
                    : ($fixedGross > 0.0001 ? $fixedGross : (float) $netAmount);
            }
        } elseif ($presentDayCapApplied && ! $accountsAllScheduledDays) {
            $totalDeduction = $nonAbsenceDeduction;
            $headlineDisplayAmount = ($paidLeavePremiumAmount > 0.0001 && $regularPayHeadlineBase !== null)
                ? (float) $regularPayHeadlineBase
                : (float) ($presentDayBasePay ?? $netAmount);
        } elseif ($nonAbsenceDeduction > 0.0001 && $presentDayBasePay !== null && ! $accountsAllScheduledDays) {
            $totalDeduction = $nonAbsenceDeduction;
            $headlineDisplayAmount = $presentDayBasePay;
        } elseif ($presentDayBasePay !== null && $presentDayBasePay + 0.005 < $fixedGross) {
            $totalDeduction = 0.0;
            $headlineDisplayAmount = $presentDayBasePay;
        } elseif ($nonAbsenceDeduction > 0.0001) {
            $totalDeduction = $nonAbsenceDeduction;
            $headlineDisplayAmount = $netAmount;
        } else {
            $totalDeduction = 0.0;
            $headlineDisplayAmount = $fixedGross > 0.0001 ? $fixedGross : $netAmount;
        }

        if (
            ! $presentDayCapApplied
            && $paidLeavePremiumAmount > 0.0001
            && ($absenceDeduction > 0.0001 || $nonAbsenceDeduction > 0.0001)
        ) {
            $totalDeduction = round($displayedAttendanceDeduction, 2);
        }

        $splitRegularHeadline = $this->resolveFixedSemiMonthlyRegularPaySplitHeadlineDisplay($summary);
        if ($splitRegularHeadline !== null && $absenceDeduction <= 0.0001) {
            $headlineDisplayAmount = $splitRegularHeadline;
        }

        $paidLeaveForHolidayHeadline = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
        $headlineAmountBeforeHolidayAdd = round((float) $headlineDisplayAmount, 2);
        $workedHolidayHeadlineAdd = $this->resolveFixedSemiMonthlyWorkedHolidayBaseForRegularPayHeadline(
            $summary,
            $breakdown,
            $fixedGross,
            $presentDayBasePay,
            $presentDayCapApplied,
            $paidLeaveForHolidayHeadline,
            $headlineAmountBeforeHolidayAdd
        );
        if ($workedHolidayHeadlineAdd > 0.0001) {
            $headlineDisplayAmount = round($headlineDisplayAmount + $workedHolidayHeadlineAdd, 2);
        }
        $workedHolidayBaseInRegular = $workedHolidayHeadlineAdd;
        if (
            $fixedGross > 0.0001
            && $rowBasedDeduction <= 0.0001
            && $headlineDisplayAmount > $fixedGross + 0.02
        ) {
            $headlineDisplayAmount = $fixedGross;
        }

        $breakdown['rows'] = $rows;
        $breakdown['total_deduction'] = round($totalDeduction, 2);
        $breakdown['total_deduction_units_label'] = '—';
        $storedNetGapDeduction = round(max(0.0, $fixedGross - $netAmount), 2);
        if ($presentDayCapApplied && ! $accountsAllScheduledDays) {
            if ($paidLeavePremiumAmount > 0.0001 && $absenceDeduction <= 0.0001) {
                $regularPayAfterReductions = round(
                    max(0.0, $headlineDisplayAmount - $nonAbsenceDeduction),
                    2
                );
            } else {
                $regularPayAfterReductions = round(max(0.0, $netAmount), 2);
            }
        } elseif ($paidLeavePremiumAmount > 0.0001) {
            $regularPayAfterReductions = round(
                max(0.0, $headlineDisplayAmount - $displayedAttendanceDeduction),
                2
            );
        } elseif (
            $displayedAttendanceDeduction > 0.0001
            && $absenceDeduction <= 0.0001
            && abs($displayedAttendanceDeduction - $storedNetGapDeduction) > 0.015
        ) {
            $regularPayAfterReductions = round(max(0.0, $headlineDisplayAmount - $displayedAttendanceDeduction), 2);
        } elseif ($workedHolidayBaseInRegular > 0.0001 && $displayedAttendanceDeduction > 0.0001) {
            $regularPayAfterReductions = round(
                max(0.0, $headlineDisplayAmount - $displayedAttendanceDeduction),
                2
            );
        } else {
            $regularPayAfterReductions = round(max(0.0, $netAmount), 2);
        }
        $breakdown['regular_pay_after_reductions'] = $regularPayAfterReductions;
        $breakdown['fixed_basic_pay_after_reductions'] = round(max(0.0, $totalNetBasic), 2);
        $usesFixedBasicNote = $accountsAllScheduledDays || ($usesFullFixedBasicDisplay && ! $presentDayCapApplied);
        $breakdown['note'] = $usesFixedBasicNote
            ? 'Fixed semi-monthly basic pay minus applicable late, undertime, absence, and unpaid leave adjustments. Approved paid leave is shown on Leave adjustments and is included in the fixed semi-monthly basic cap.'
            : 'Present-day Regular pay uses the attendance day count shown above. Absences and unpaid leave are reflected in the day count; late, undertime, and half-day rows show applicable attendance adjustments only.';
        $summary['attendance_pay_breakdown'] = $breakdown;
        $summary = $this->updateRegularPayLineDisplayAmount($summary, $headlineDisplayAmount);

        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $lineKey) {
            $lines = is_array($summary[$lineKey] ?? null) ? array_values($summary[$lineKey]) : [];
            foreach ($lines as $index => $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }
                $lines[$index]['computed_amount'] = $regularPayAfterReductions;
                $headlineDayUnits = $this->resolveFixedSemiMonthlyRegularPayHeadlineDayUnits($summary);
                if ($headlineDayUnits !== null && $headlineDayUnits > 0.0001) {
                    $lines[$index]['units'] = $this->formatRegularPayPresentDaysUnits($headlineDayUnits);
                }
                $summary[$lineKey] = $lines;
                break 2;
            }
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isFixedSemiMonthlyIncludedPaidLeaveLine(array $line): bool
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        if (! empty($metadata['included_in_fixed_semi_monthly_basic'])) {
            return true;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));

        return in_array($key, ['daily:paid_leave', 'daily:paid_leave_daily_flat'], true)
            && (
                ! empty($metadata['included_in_fixed_semi_monthly_basic'])
                || ! empty($metadata['leave_day_units'])
            );
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function isNearFullFixedRegularCutoff(array $summary): bool
    {
        $presentUnits = $this->resolveFixedRegularPresentDayUnits($summary);
        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : [];
        $scheduledDays = max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));
        if ($scheduledDays <= 0 || $presentUnits <= 0.0001) {
            return false;
        }

        return ($presentUnits / $scheduledDays) >= 0.90;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $breakdown
     */
    private function fixedRegularAccountsForAllScheduledDays(array $summary, array $breakdown): bool
    {
        $presentUnits = $this->resolveFixedRegularPresentDayUnits($summary);
        $scheduledDays = max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));
        // New computations pay fixed gross minus absences; cap-applied snapshots keep their
        // present-day paid basis so finalized payslips display what was actually paid.
        $usePresentDayFloor = ! empty($summary['regular_fixed_present_day_cap_applied']);

        return app(PayrollComputationService::class)->fixedRegularAccountsForAllScheduledDays(
            $presentUnits,
            $scheduledDays,
            $breakdown,
            $usePresentDayFloor ? round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2) : 0.0,
            $usePresentDayFloor ? round((float) ($summary['daily_rate'] ?? 0), 2) : 0.0
        );
    }

    private function resolveFixedRegularPresentDayUnits(array $summary): float
    {
        $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
        if ($presentUnits > 0.0001) {
            return $presentUnits;
        }

        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $lineKey) {
            $lines = is_array($summary[$lineKey] ?? null) ? $summary[$lineKey] : [];
            foreach ($lines as $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }

                $units = trim((string) ($line['units'] ?? ''));
                if (preg_match('/^([\d.]+)\s*days?\b/i', $units, $matches) === 1) {
                    return (float) $matches[1];
                }
            }
        }

        return 0.0;
    }

    private function resolveFixedRegularPresentDayBasePay(array $summary): ?float
    {
        $presentUnits = $this->resolveFixedRegularPresentDayUnits($summary);
        $dailyRate = (float) ($summary['daily_rate'] ?? 0);
        $fixedGross = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
        if ($presentUnits > 0.0001 && $dailyRate > 0.0001) {
            return round(
                min($fixedGross > 0.0001 ? $fixedGross : ($presentUnits * $dailyRate), $presentUnits * $dailyRate),
                2
            );
        }

        $stored = round((float) ($summary['regular_fixed_present_day_base_pay'] ?? 0), 2);
        if ($stored > 0.0001) {
            return $stored;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    private function sumFixedRegularNonAbsenceAttendanceDeduction(array $breakdown): float
    {
        $total = 0.0;
        $keys = ['late', 'undertime', 'half_day'];

        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = strtolower(trim((string) ($row['key'] ?? '')));
            if (! in_array($key, $keys, true)) {
                continue;
            }
            $total += max(0.0, (float) ($row['deduction_amount'] ?? 0));
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    private function sumFixedRegularAbsenceAttendanceDeduction(array $breakdown): float
    {
        $total = 0.0;

        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (strtolower(trim((string) ($row['key'] ?? ''))) !== 'absence') {
                continue;
            }
            $total += max(0.0, (float) ($row['deduction_amount'] ?? 0));
        }

        return round($total, 2);
    }

    private function sumFixedRegularExplicitAttendanceDeduction(array $breakdown): float
    {
        $total = 0.0;
        $keys = ['late', 'undertime', 'half_day', 'absence', 'unpaid_leave'];
        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = strtolower(trim((string) ($row['key'] ?? '')));
            if (! in_array($key, $keys, true)) {
                continue;
            }
            $total += max(0.0, (float) ($row['deduction_amount'] ?? 0));
        }

        return round($total, 2);
    }

    /**
     * Keep display-only attendance reduction rows equal to the Regular pay headline less the
     * payable Regular pay amount. Payroll values are never changed here.
     *
     * @param  array<string, mixed>  $breakdown
     * @return array<string, mixed>
     */
    private function reconcileAttendancePayBreakdown(array $breakdown, float $targetDeduction): array
    {
        $rows = is_array($breakdown['rows'] ?? null)
            ? array_values($breakdown['rows'])
            : [];
        $rows = array_values(array_filter($rows, static function ($row): bool {
            if (! is_array($row)) {
                return true;
            }

            return strtolower(trim((string) ($row['key'] ?? ''))) !== 'attendance_adjustment';
        }));
        // Preserve a specific half-day shortage before allocating a display-only
        // rounding cent to a general late/undertime deduction.
        $adjustableKeys = ['late', 'undertime', 'half_day'];
        $indicesByKey = [];
        $currentDeduction = 0.0;

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $key = strtolower(trim((string) ($row['key'] ?? '')));
            if (! in_array($key, $adjustableKeys, true)) {
                continue;
            }

            $amount = max(0.0, (float) ($row['deduction_amount'] ?? 0));
            $rows[$index]['deduction_amount'] = $amount;
            $currentDeduction += $amount;
            if ($amount > 0.0001) {
                $indicesByKey[$key][] = $index;
            }
        }

        $targetDeduction = round(max(0.0, $targetDeduction), 2);
        $difference = round($targetDeduction - $currentDeduction, 2);

        if (abs($difference) >= 0.005) {
            foreach ($adjustableKeys as $key) {
                $indexes = $indicesByKey[$key] ?? [];
                while ($indexes !== [] && abs($difference) >= 0.005) {
                    $index = array_pop($indexes);
                    $amount = max(0.0, (float) ($rows[$index]['deduction_amount'] ?? 0));

                    if ($difference > 0) {
                        $reconciledAmount = round($amount + $difference, 2);
                        $rows[$index]['deduction_amount'] = $reconciledAmount;
                        $rows[$index]['amount'] = $reconciledAmount;
                        $difference = 0.0;

                        break 2;
                    }

                    $reduction = min($amount, abs($difference));
                    $reconciledAmount = round($amount - $reduction, 2);
                    $rows[$index]['deduction_amount'] = $reconciledAmount;
                    $rows[$index]['amount'] = $reconciledAmount;
                    $difference = round($difference + $reduction, 2);
                }
            }
        }

        if ($difference > 0.005) {
            // Legacy rows can occasionally lack a usable late/half-day/undertime category.
            // Preserve the exact display reconciliation instead of leaving a conflicting total.
            $rows[] = [
                'key' => 'attendance_adjustment',
                'label' => 'Attendance adjustment',
                'details' => '—',
                'count' => null,
                'minutes' => null,
                'amount' => $difference,
                'deduction_amount' => $difference,
            ];
        }

        $totalDeduction = 0.0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = strtolower(trim((string) ($row['key'] ?? '')));
            if (in_array($key, $adjustableKeys, true) || $key === 'attendance_adjustment') {
                $totalDeduction += max(0.0, (float) ($row['deduction_amount'] ?? 0));
            }
        }

        $breakdown['rows'] = array_values($rows);
        $breakdown['total_deduction'] = round($totalDeduction, 2);
        $breakdown['total_deduction_units_label'] = '—';

        return $breakdown;
    }

    /**
     * Present-day Regular pay gross for display only.
     * Uses monthly / divisor so 13 × daily does not lose ₱0.03 vs semi-monthly
     * (582.69 × 13 = 7,574.97, while 15,150 × 13 / 26 = 7,575.00).
     *
     * @param  array<string, mixed>  $summary
     */
    private function regularPayGrossDisplayAmount(array $summary, float $presentDays, float $dailyRate): float
    {
        if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
            if (! empty($summary['regular_fixed_present_day_cap_applied'])) {
                $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
                if ($presentUnits > 0.0001 && $dailyRate > 0.0001) {
                    return round($presentUnits * $dailyRate, 2);
                }
            }

            $attendanceDeduction = round((float) ($summary['attendance_deduction'] ?? 0), 2);
            if ($attendanceDeduction > 0.0001 && empty($summary['regular_fixed_present_day_cap_applied'])) {
                $netBasic = round((float) ($summary['basic_pay_this_period'] ?? 0), 2);
                if ($netBasic > 0.0001) {
                    return $netBasic;
                }
            }

            $presentDayBasePay = $this->resolveFixedRegularPresentDayBasePay($summary);
            if (
                ! empty($summary['regular_fixed_present_day_cap_applied'])
                && $presentDayBasePay !== null
                && $presentDayBasePay > 0.0001
            ) {
                return $presentDayBasePay;
            }

            $splitRegularHeadline = $this->resolveFixedSemiMonthlyRegularPaySplitHeadlineDisplay($summary);
            if ($splitRegularHeadline !== null) {
                return $splitRegularHeadline;
            }

            $fixedGross = (float) ($summary['fixed_semi_monthly_basic_gross'] ?? 0);
            if ($fixedGross > 0.0001) {
                return round($fixedGross, 2);
            }

            $semi = (float) ($summary['semi_monthly_basic_salary'] ?? 0);
            if ($semi > 0.0001) {
                return round($semi, 2);
            }
        }

        $monthly = (float) ($summary['monthly_basic_salary'] ?? 0);
        $semi = (float) ($summary['semi_monthly_basic_salary'] ?? 0);
        $divisor = (float) ($summary['daily_rate_divisor_days'] ?? 0);
        if ($divisor <= 0) {
            $divisor = 26.0;
        }

        // Fractional attendance units must reconcile to the minute-based Regular pay line.
        // Keep the monthly/divisor formula for whole-day display to preserve its cent rounding.
        if (abs($presentDays - round($presentDays)) > 0.0001) {
            return round($presentDays * $dailyRate, 2);
        }

        if ($monthly > 0.0001) {
            return round($monthly * $presentDays / $divisor, 2);
        }
        if ($semi > 0.0001) {
            return round($semi * 2.0 * $presentDays / $divisor, 2);
        }

        return round($presentDays * $dailyRate, 2);
    }

    /**
     * Repair only Regular-pay display fields for an already frozen snapshot. Payroll totals are
     * still read from the stored line amount; this keeps old payslips from showing full-day pay
     * after a short attendance day.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     * @return array<string, mixed>
     */
    private function normalizeFrozenRegularPayLines(
        array $summary,
        array $dailyDays,
        ?float $regularHourlyRate,
        ?float $presentDays
    ): array {
        if ($dailyDays !== []) {
            $summary = $this->repairRegularPayLineFromDailyComputationDays($summary, $dailyDays, $regularHourlyRate);
        }

        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $lineKey) {
            $lines = is_array($summary[$lineKey] ?? null)
                ? array_values($summary[$lineKey])
                : [];
            if ($lines === []) {
                continue;
            }

            foreach ($lines as $index => $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }

                $minutesWorked = is_numeric($line['minutes_worked'] ?? null)
                    ? (int) round((float) $line['minutes_worked'])
                    : null;
                if ($minutesWorked === null || $minutesWorked <= 0) {
                    continue;
                }

                $hourlyRate = $regularHourlyRate;
                if ($hourlyRate === null || ! is_finite($hourlyRate) || $hourlyRate <= 0) {
                    $hourlyRate = is_numeric($line['hourly_rate'] ?? null)
                        ? (float) $line['hourly_rate']
                        : null;
                }
                $hasPresentDayDisplay = $presentDays !== null && $presentDays > 0.0001;
                $lines[$index]['minutes_worked'] = $minutesWorked;
                if ($hourlyRate !== null && is_finite($hourlyRate) && $hourlyRate > 0) {
                    $lines[$index]['hourly_rate'] = $hourlyRate;
                    $lines[$index]['amount'] = round(($minutesWorked / 60.0) * $hourlyRate, 2);
                }
                $lines[$index]['units'] = $hasPresentDayDisplay
                    ? ($this->formatRegularPayPresentDaysUnits($presentDays) ?? $line['units'] ?? null)
                    : $this->formatPayslipUnitsFromMinutes($minutesWorked);
            }

            $summary[$lineKey] = $lines;
        }

        return $summary;
    }

    /**
     * Recalculate view-only gross/net totals after a Regular-pay display correction.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    /**
     * Consultant and EXECOM payslips use fixed payslip earning lines only. Daily computation
     * lines must not be merged into display gross/net or basic pay is double-counted.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function refreshFixedPayrollDisplayTotals(array $summary): array
    {
        $earningLines = is_array($summary['payslip_earning_lines'] ?? null)
            ? array_values($summary['payslip_earning_lines'])
            : [];
        $deductionLines = array_merge(
            is_array($summary['payslip_deduction_lines'] ?? null)
                ? $summary['payslip_deduction_lines']
                : [],
            is_array($summary['payslip_custom_deduction_lines'] ?? null)
                ? $summary['payslip_custom_deduction_lines']
                : []
        );
        $summary['display_gross_pay'] = $this->sumPayslipLineDisplayAmounts($earningLines, null, $summary);
        if ((float) ($summary['display_gross_pay'] ?? 0) <= 0.0001) {
            $summary['display_gross_pay'] = $this->sumPayslipLineAmounts($earningLines);
        }
        $summary['display_net_pay'] = $this->resolveDisplayNetPay(
            (float) $summary['display_gross_pay'],
            $deductionLines,
            $earningLines,
            is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : null
        );

        return $summary;
    }

    private function refreshRegularPayDisplayTotals(array $summary): array
    {
        $earningLines = array_merge(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : [],
            is_array($summary['payslip_earning_lines'] ?? null)
                ? $summary['payslip_earning_lines']
                : []
        );
        $hasRegularPay = false;
        foreach ($earningLines as $line) {
            if (is_array($line) && $this->isRegularPayLine($line)) {
                $hasRegularPay = true;
                break;
            }
        }
        if (! $hasRegularPay) {
            return $summary;
        }

        $deductionLines = array_merge(
            is_array($summary['payslip_deduction_lines'] ?? null)
                ? $summary['payslip_deduction_lines']
                : [],
            is_array($summary['payslip_custom_deduction_lines'] ?? null)
                ? $summary['payslip_custom_deduction_lines']
                : []
        );
        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : null;
        $summary['display_gross_pay'] = $this->sumPayslipLineDisplayAmounts($earningLines, $breakdown, $summary);
        $summary['display_net_pay'] = $this->resolveDisplayNetPay(
            (float) $summary['display_gross_pay'],
            $deductionLines,
            $earningLines,
            $breakdown
        );

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function isHolidayPayLine(array $line): bool
    {
        $lineKey = strtolower(trim((string) ($line['key'] ?? '')));
        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));

        return str_starts_with($lineKey, 'holiday:')
            || str_contains($componentCode, 'HOLIDAY')
            || str_contains($label, 'holiday');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function isWorkedHolidayPayLine(array $line): bool
    {
        if (! $this->isHolidayPayLine($line)) {
            return false;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        if (str_contains($componentCode, 'UNWORKED')) {
            return false;
        }

        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        if (array_key_exists('worked', $metadata)) {
            return (bool) $metadata['worked'];
        }

        return str_contains($componentCode, 'WORKED');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function isUnworkedHolidayPayLine(array $line): bool
    {
        if ($this->isPayrollAdjustmentRefundLine($line)) {
            return false;
        }

        if (! $this->isHolidayPayLine($line)) {
            return false;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        if (str_contains($componentCode, 'UNWORKED')) {
            return true;
        }

        return ! $this->isWorkedHolidayPayLine($line);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isUnworkedSpecialHolidayPayLine(array $line): bool
    {
        if (! $this->isUnworkedHolidayPayLine($line)) {
            return false;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));

        return str_contains($componentCode, 'SPECIAL');
    }

    /**
     * Payslip display order: Regular pay, unworked holiday lines, other attendance earnings,
     * then worked holiday lines at the bottom of daily computation earnings.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function reorderDailyComputationEarningLinesForDisplay(array $lines): array
    {
        $regular = [];
        $unworkedHolidays = [];
        $middle = [];
        $workedHolidays = [];

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->isRegularPayLine($line)) {
                $regular[] = $line;
            } elseif ($this->isUnworkedHolidayPayLine($line)) {
                $unworkedHolidays[] = $line;
            } elseif ($this->isWorkedHolidayPayLine($line)) {
                $workedHolidays[] = $line;
            } else {
                $middle[] = $line;
            }
        }

        return array_values(array_merge($regular, $unworkedHolidays, $middle, $workedHolidays));
    }

    /**
     * Unworked holiday pay is rolled into Regular pay on the payslip; hide duplicate lines.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function hideUnworkedHolidayLinesFromPayslipDisplay(array $lines): array
    {
        return array_values(array_filter(
            $lines,
            fn ($line): bool => is_array($line) && ! $this->isUnworkedHolidayPayLine($line),
        ));
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    /**
     * @param  list<array<string, mixed>>  $dailyDays
     */
    private function resolveUnworkedHolidayPayTotalFromSummary(array $summary, array $dailyDays = []): float
    {
        $total = 0.0;
        $seenDates = [];
        foreach (is_array($summary['daily_computation_earning_lines'] ?? null)
            ? $summary['daily_computation_earning_lines']
            : [] as $line) {
            if (! is_array($line) || ! $this->isUnworkedHolidayPayLine($line)) {
                continue;
            }
            $dateKey = $this->unworkedHolidayDateKeyFromLine($line);
            if ($dateKey !== '' && isset($seenDates[$dateKey])) {
                continue;
            }
            if ($dateKey !== '') {
                $seenDates[$dateKey] = true;
            }
            $total += max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0));
        }

        if ($total > 0.0001) {
            return round($total, 2);
        }

        return $this->resolveUnworkedHolidayPayTotalFromDailySources($summary, $dailyDays);
    }

    /**
     * Add unworked holiday pay into Regular pay once. When earning lines were already hidden
     * by a prior normalization pass, recover from daily/holiday sources without double counting.
     *
     * @param  list<array<string, mixed>>  $dailyDays
     */
    private function resolveUnworkedHolidayPayForRegularPayRollIn(
        array $summary,
        array $dailyDays,
        float $computedRegularAmount,
        ?float $existingAfterReductions = null,
    ): float {
        $probationaryHolidayAbsenceMode = $this->summaryUsesProbationaryUnworkedHolidayAbsenceRules($summary);

        $fromLines = 0.0;
        $seenDates = [];
        foreach (is_array($summary['daily_computation_earning_lines'] ?? null)
            ? $summary['daily_computation_earning_lines']
            : [] as $line) {
            if (! is_array($line) || ! $this->isUnworkedHolidayPayLine($line)) {
                continue;
            }
            if ($probationaryHolidayAbsenceMode && $this->isUnworkedSpecialHolidayPayLine($line)) {
                continue;
            }
            $dateKey = $this->unworkedHolidayDateKeyFromLine($line);
            if ($dateKey !== '' && isset($seenDates[$dateKey])) {
                continue;
            }
            if ($dateKey !== '') {
                $seenDates[$dateKey] = true;
            }
            $fromLines += max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0));
        }
        if ($fromLines > 0.0001) {
            return round($fromLines, 2);
        }

        $fromSources = $this->resolveUnworkedHolidayPayTotalFromDailySources($summary, $dailyDays);
        if ($fromSources <= 0.0001) {
            return 0.0;
        }

        if (abs($computedRegularAmount - $fromSources) <= 0.02) {
            return 0.0;
        }

        $rolledTotal = round($computedRegularAmount + $fromSources, 2);
        if ($existingAfterReductions !== null && abs($existingAfterReductions - $rolledTotal) <= 0.02) {
            return 0.0;
        }

        return round($fromSources, 2);
    }

    /**
     * Recover unworked holiday pay when legacy snapshots kept premium on daily days but omitted lines.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     */
    private function resolveUnworkedHolidayPayTotalFromDailySources(array $summary, array $dailyDays = []): float
    {
        $total = 0.0;
        if ($dailyDays === []) {
            $dailyDays = $this->cleanDailyComputationDays($summary['daily_computation_days'] ?? null);
        }
        $seenDates = [];
        foreach ($dailyDays as $day) {
            if (! is_array($day) || ! $this->isUnworkedHolidayDay($day, $summary)) {
                continue;
            }
            $dateKey = (string) ($day['date'] ?? '');
            if ($dateKey !== '' && isset($seenDates[$dateKey])) {
                continue;
            }
            if ($dateKey !== '') {
                $seenDates[$dateKey] = true;
            }
            $total += max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
        }

        if ($total <= 0.0001) {
            foreach (is_array($summary['holiday_premium_breakdown'] ?? null)
                ? $summary['holiday_premium_breakdown']
                : [] as $item) {
                if (! is_array($item) || ! $this->isUnworkedHolidayBreakdownItem($item)) {
                    continue;
                }
                $dateKey = (string) ($item['date'] ?? '');
                if ($dateKey !== '' && isset($seenDates[$dateKey])) {
                    continue;
                }
                if ($dateKey !== '') {
                    $seenDates[$dateKey] = true;
                }
                $total += max(0.0, (float) ($item['amount'] ?? 0));
            }
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isUnworkedHolidayBreakdownItem(array $item): bool
    {
        if ((bool) ($item['worked'] ?? false)) {
            return false;
        }

        $amount = max(0.0, (float) ($item['amount'] ?? 0));
        if ($amount <= 0.0001) {
            return false;
        }

        if (array_key_exists('eligible', $item) && ! ($item['eligible'] ?? false)) {
            return false;
        }

        return true;
    }

    /**
     * When unworked holiday pay is rolled into Regular pay, keep a Regular pay headline
     * after the dedicated holiday line is hidden from the earnings table.
     *
     * @param  array<string, mixed>  $summary
     */
    private function ensureRegularPayDisplayLineWhenMissing(array $summary, ?float $presentDays, float $dailyRate): array
    {
        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        foreach ($lines as $line) {
            if (is_array($line) && $this->isRegularPayLine($line)) {
                return $summary;
            }
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : [];
        $afterReductions = is_numeric($breakdown['regular_pay_after_reductions'] ?? null)
            ? round((float) $breakdown['regular_pay_after_reductions'], 2)
            : 0.0;
        if ($afterReductions <= 0.0001) {
            return $summary;
        }

        $displayAmount = $afterReductions;
        if ($presentDays !== null && $presentDays > 0.0001 && $dailyRate > 0.0001) {
            $grossDisplay = $this->regularPayGrossDisplayAmount($summary, $presentDays, $dailyRate);
            $totalDeduction = max(0.0, (float) ($breakdown['total_deduction'] ?? 0));
            if (
                empty($summary['regular_fixed_semi_monthly_payroll'])
                && $totalDeduction > 0.0001
                && $grossDisplay > $afterReductions + 0.005
            ) {
                $displayAmount = $grossDisplay;
            }
        }

        array_unshift($lines, [
            'key' => 'daily:regular_pay',
            'label' => 'Regular pay',
            'amount' => $afterReductions,
            'display_amount' => $displayAmount,
            'units' => $presentDays !== null && $presentDays > 0.0001
                ? ($this->formatRegularPayPresentDaysUnits($presentDays) ?? '1 day')
                : '1 day',
        ]);
        $summary['daily_computation_earning_lines'] = $lines;

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function unworkedHolidayDateKeyFromLine(array $line): string
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $dateKey = trim((string) ($metadata['holiday_date'] ?? ''));
        if ($dateKey !== '') {
            return $dateKey;
        }

        $key = (string) ($line['key'] ?? '');
        if (preg_match('/^holiday:([^:]+):/i', $key, $matches) === 1) {
            return trim((string) ($matches[1] ?? ''));
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $day
     */
    /**
     * @param  array<string, mixed>  $day
     * @param  array<string, mixed>|null  $summary
     */
    private function isUnworkedHolidayDay(array $day, ?array $summary = null): bool
    {
        if ($summary !== null
            && $this->summaryUsesProbationaryUnworkedHolidayAbsenceRules($summary)
            && $this->probationaryUnpaidSpecialHolidayAbsenceDay($day)) {
            return false;
        }

        $holidayPremium = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
        if ($holidayPremium <= 0.0001) {
            return false;
        }

        return $this->isUnworkedCoveredHolidayDay($day);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     */
    private function repairMissingUnworkedHolidayEarningLines(array $summary, array $dailyDays = []): array
    {
        if ($dailyDays === []) {
            $dailyDays = $this->cleanDailyComputationDays($summary['daily_computation_days'] ?? null);
        }

        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        $existingKeys = [];
        $existingUnworkedDates = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->isUnworkedHolidayPayLine($line)) {
                $existingKeys[(string) ($line['key'] ?? '')] = true;
                $dateKey = $this->unworkedHolidayDateKeyFromLine($line);
                if ($dateKey !== '') {
                    $existingUnworkedDates[$dateKey] = true;
                }
            }
        }

        if ($existingUnworkedDates === []) {
            $rolledUnworkedPay = $this->resolveUnworkedHolidayPayTotalFromDailySources($summary, $dailyDays);
            if ($rolledUnworkedPay > 0.0001) {
                $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
                    ? $summary['attendance_pay_breakdown']
                    : [];
                $afterReductions = is_numeric($breakdown['regular_pay_after_reductions'] ?? null)
                    ? round((float) $breakdown['regular_pay_after_reductions'], 2)
                    : null;
                $regularAmount = 0.0;
                foreach ($lines as $line) {
                    if (is_array($line) && $this->isRegularPayLine($line)) {
                        $regularAmount = max($regularAmount, round((float) ($line['amount'] ?? 0), 2));
                    }
                }

                if (
                    ($afterReductions !== null && abs($afterReductions - $rolledUnworkedPay) <= 0.02 && $regularAmount <= 0.0001)
                    || ($afterReductions !== null && abs($afterReductions - ($regularAmount + $rolledUnworkedPay)) <= 0.02)
                    || ($regularAmount > 0.0001 && abs($regularAmount - $rolledUnworkedPay) <= 0.02)
                ) {
                    return $summary;
                }
            }
        }

        $appendLine = function (array $line) use (&$lines, &$existingKeys, &$existingUnworkedDates): void {
            $key = (string) ($line['key'] ?? '');
            $dateKey = $this->unworkedHolidayDateKeyFromLine($line);
            if ($dateKey !== '' && isset($existingUnworkedDates[$dateKey])) {
                return;
            }
            if ($key === '' || isset($existingKeys[$key])) {
                return;
            }
            $lines[] = $line;
            $existingKeys[$key] = true;
            if ($dateKey !== '') {
                $existingUnworkedDates[$dateKey] = true;
            }
        };

        foreach (is_array($summary['holiday_premium_breakdown'] ?? null)
            ? $summary['holiday_premium_breakdown']
            : [] as $item) {
            if (! is_array($item) || ! $this->isUnworkedHolidayBreakdownItem($item)) {
                continue;
            }
            $amount = round(max(0.0, (float) ($item['amount'] ?? 0)), 2);
            $dateKey = (string) ($item['date'] ?? '');
            $componentCode = trim((string) ($item['component_code'] ?? 'SPECIAL_HOLIDAY_UNWORKED_PAY'));
            $holidayName = trim((string) ($item['holiday_name'] ?? 'Holiday'));
            $appendLine([
                'key' => 'holiday:'.$dateKey.':'.($item['holiday_id'] ?? '0').':'.$componentCode,
                'component_code' => $componentCode,
                'label' => trim((string) ($item['description'] ?? '')) !== ''
                    ? (string) $item['description']
                    : ('Special Holiday — Unworked Pay: '.$holidayName),
                'amount' => $amount,
                'units' => '1 day',
                'metadata' => [
                    'holiday_id' => $item['holiday_id'] ?? null,
                    'holiday_name' => $holidayName,
                    'holiday_type' => $item['holiday_type'] ?? null,
                    'holiday_date' => $dateKey,
                    'worked' => false,
                    'unworked' => true,
                    'multiplier' => $item['multiplier'] ?? null,
                ],
            ]);
        }

        foreach ($dailyDays as $day) {
            if (! is_array($day) || ! $this->isUnworkedHolidayDay($day, $summary)) {
                continue;
            }
            $amount = round(max(0.0, (float) ($day['holiday_premium_pay'] ?? 0)), 2);
            if ($amount <= 0.0001) {
                continue;
            }
            $dateKey = (string) ($day['date'] ?? '');
            $holiday = is_array($day['holiday'] ?? null) ? $day['holiday'] : [];
            $holidayName = trim((string) ($holiday['name'] ?? 'Holiday'));
            $componentCode = 'SPECIAL_HOLIDAY_UNWORKED_PAY';
            foreach (is_array($day['breakdown'] ?? null) ? $day['breakdown'] : [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($entry['component_code'] ?? '')));
                if ($code !== '') {
                    $componentCode = $code;
                    break;
                }
            }
            $appendLine([
                'key' => 'holiday:'.$dateKey.':'.($holiday['id'] ?? '0').':'.$componentCode,
                'component_code' => $componentCode,
                'label' => 'Special Holiday — Unworked Pay: '.$holidayName,
                'amount' => $amount,
                'units' => '1 day',
                'metadata' => [
                    'holiday_id' => $holiday['id'] ?? null,
                    'holiday_name' => $holidayName,
                    'holiday_type' => $holiday['type'] ?? null,
                    'holiday_date' => $dateKey,
                    'worked' => false,
                    'unworked' => true,
                ],
            ]);
        }

        $summary['daily_computation_earning_lines'] = array_values($lines);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function updateRegularPayLineDisplayAmount(array $summary, float $displayAmount): array
    {
        foreach (['daily_computation_earning_lines', 'payslip_earning_lines'] as $lineKey) {
            $lines = is_array($summary[$lineKey] ?? null) ? array_values($summary[$lineKey]) : [];
            foreach ($lines as $index => $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }
                $lines[$index]['display_amount'] = round(max(0.0, $displayAmount), 2);
                $summary[$lineKey] = $lines;

                return $summary;
            }
        }

        return $summary;
    }

    /**
     * Rest-day worked premium lines (130%) whose 1× base is rolled into Regular pay on display.
     *
     * @param  array<string, mixed>  $line
     */
    public function isRestDayWorkedPremiumLine(array $line): bool
    {
        if ($this->isWorkedHolidayPayLine($line)) {
            return false;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $componentCode = strtolower(trim((string) ($line['component_code'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];

        if (! empty($metadata['rest_day_worked_base'])) {
            return false;
        }

        return str_contains($key, 'rest_day_worked_pay')
            || (str_contains($key, 'rest_day_worked') && ! str_contains($key, 'rest_day_worked_base'))
            || (str_contains($componentCode, 'rest_day_worked') && $componentCode !== 'rest_day_worked_base')
            || str_contains($label, '30% additional');
    }

    /**
     * Display-only split for statutory premium lines: roll 1× base into Regular pay and keep
     * the increment (30% for SH, 50% for SHRD, etc.) on the premium line below.
     *
     * @param  array<string, mixed>  $line
     * @return array{base: float, premium: float, rolls_base_into_regular: bool}
     */
    public function resolveWorkedHolidayDisplaySplit(array $line, ?float $dailyRate = null): array
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
        $grossStatutory = is_numeric($metadata['gross_statutory_amount'] ?? null)
            ? round((float) $metadata['gross_statutory_amount'], 2)
            : 0.0;
        if ($grossStatutory > $amount + 0.02) {
            $amount = $grossStatutory;
        }
        if ($amount <= 0.0001) {
            return ['base' => 0.0, 'premium' => 0.0, 'rolls_base_into_regular' => false];
        }

        $rollsBaseIntoRegular = $this->workedHolidayLineRollsBaseIntoRegular($line);
        if (! $rollsBaseIntoRegular) {
            return ['base' => 0.0, 'premium' => $amount, 'rolls_base_into_regular' => false];
        }

        $multiplier = $this->resolvePremiumLineMultiplier($line, $dailyRate);
        if (($metadata['display_split_applied'] ?? false) === true
            && ! $this->workedHolidayAmountLooksLikeFullStatutoryGross($line, $amount, $dailyRate, $multiplier)) {
            $expectedPremium = $this->expectedWorkedHolidayPremiumFromLine($line, $dailyRate, $multiplier);
            if ($expectedPremium !== null && abs($amount - $expectedPremium) <= 0.02) {
                return [
                    'base' => 0.0,
                    'premium' => $amount,
                    'rolls_base_into_regular' => $rollsBaseIntoRegular,
                ];
            }
            if ($expectedPremium !== null && $amount < ($expectedPremium - 0.02) && $amount < ($expectedPremium * 0.75)) {
                return [
                    'base' => 0.0,
                    'premium' => round($expectedPremium, 2),
                    'rolls_base_into_regular' => $rollsBaseIntoRegular,
                ];
            }
            if ($expectedPremium !== null && $amount <= ($expectedPremium + 0.02)) {
                return [
                    'base' => 0.0,
                    'premium' => $amount,
                    'rolls_base_into_regular' => $rollsBaseIntoRegular,
                ];
            }
        }

        if ($multiplier <= 1.00001) {
            return ['base' => 0.0, 'premium' => $amount, 'rolls_base_into_regular' => false];
        }

        $expectedPremium = $this->expectedWorkedHolidayPremiumFromLine($line, $dailyRate, $multiplier);
        if ($expectedPremium !== null) {
            if (abs($amount - $expectedPremium) <= 0.02) {
                return [
                    'base' => 0.0,
                    'premium' => $amount,
                    'rolls_base_into_regular' => $rollsBaseIntoRegular,
                ];
            }
            if ($amount < ($expectedPremium - 0.02) && $amount < ($expectedPremium * 0.75)) {
                return [
                    'base' => 0.0,
                    'premium' => round($expectedPremium, 2),
                    'rolls_base_into_regular' => $rollsBaseIntoRegular,
                ];
            }
        }

        $base = round($amount / $multiplier, 2);
        $premium = round($amount - $base, 2);

        return [
            'base' => $base,
            'premium' => $premium,
            'rolls_base_into_regular' => $rollsBaseIntoRegular,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function precomputeWorkedHolidayDisplayMetadata(array $summary, float $dailyRate): array
    {
        $baseTotal = 0.0;
        $presentUnits = 0.0;

        foreach ($this->premiumSplitEarningLinesFromSummary($summary) as $line) {
            // Rest-day worked pay already has dedicated earning lines on fixed semi-monthly payslips.
            if ($this->isRestDayWorkedPremiumLine($line)) {
                continue;
            }
            $split = $this->resolveWorkedHolidayDisplaySplit($line, $dailyRate);
            if (! $split['rolls_base_into_regular']) {
                continue;
            }
            $lineDayUnits = $this->resolvePremiumLinePresentDayUnits($line);
            $base = $split['base'];
            if ($base <= 0.005 && $dailyRate > 0.0001 && $lineDayUnits > 0.0001) {
                $base = round($dailyRate * $lineDayUnits, 2);
            }
            $baseTotal += $base;
            $presentUnits += $lineDayUnits;
        }

        $summary['worked_holiday_base_pay_total'] = round($baseTotal, 2);
        $summary['worked_holiday_present_day_units'] = round($presentUnits, 4);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function applyWorkedHolidayDisplaySplit(array $summary, float $dailyRate): array
    {
        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        if ($lines === []) {
            return $summary;
        }

        $newLines = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            if (! $this->isWorkedHolidayPayLine($line) && ! $this->isRestDayWorkedPremiumLine($line)) {
                $newLines[] = $line;

                continue;
            }

            if (
                $this->isRestDayWorkedPremiumLine($line)
                && (
                    ! empty($summary['regular_fixed_semi_monthly_payroll'])
                    || $this->employmentStatusUsesSeparateRestDayWorkedPayDisplay($summary)
                )
            ) {
                $newLines[] = $line;

                continue;
            }

            $split = $this->resolveWorkedHolidayDisplaySplit($line, $dailyRate);
            if ($split['premium'] <= 0.005) {
                continue;
            }

            if ($split['rolls_base_into_regular'] && $dailyRate > 0.0001) {
                $multiplier = $this->resolvePremiumLineMultiplier($line, $dailyRate);
                $dayUnits = $this->resolvePremiumLinePresentDayUnits($line);
                $maxPremium = round($dailyRate * $dayUnits * max(0.0, $multiplier - 1.0) * 1.05, 2);
                $gross = round((float) ($line['amount'] ?? 0), 2);
                if ($maxPremium > 0.0001 && $split['premium'] > $maxPremium + 0.05
                    && $this->workedHolidayAmountLooksLikeFullStatutoryGross($line, $gross, $dailyRate, $multiplier)) {
                    $split['base'] = round($gross / $multiplier, 2);
                    $split['premium'] = round($gross - $split['base'], 2);
                }
            }

            $premiumLine = $line;
            $premiumLine['amount'] = $split['premium'];
            $premiumLine['display_amount'] = $split['premium'];
            $minutesWorked = is_numeric($premiumLine['minutes_worked'] ?? null)
                ? (int) round((float) $premiumLine['minutes_worked'])
                : null;
            if ($minutesWorked !== null && $minutesWorked > 0) {
                $premiumLine['hourly_rate'] = round(($split['premium'] / ($minutesWorked / 60.0)), 4);
            } elseif (is_numeric($premiumLine['hourly_rate'] ?? null) && (float) $premiumLine['hourly_rate'] > 0) {
                $multiplier = $this->resolvePremiumLineMultiplier($line, $dailyRate);
                if ($multiplier > 1.00001) {
                    $premiumLine['hourly_rate'] = round(((float) $premiumLine['hourly_rate']) * ($multiplier - 1.0) / $multiplier, 4);
                }
            }

            $metadata = is_array($premiumLine['metadata'] ?? null) ? $premiumLine['metadata'] : [];
            if (! ($metadata['display_split_applied'] ?? false)) {
                $metadata['gross_statutory_amount'] = round((float) ($line['amount'] ?? 0), 2);
            }
            $metadata['display_split_applied'] = true;
            $premiumLine['metadata'] = $metadata;
            $premiumLine = $this->applyWorkedHolidayPremiumLabel($premiumLine);

            $newLines[] = $premiumLine;
        }

        $summary['daily_computation_earning_lines'] = array_values($newLines);

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<array<string, mixed>>
     */
    private function premiumSplitEarningLinesFromSummary(array $summary): array
    {
        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];

        return array_values(array_filter(
            $lines,
            fn ($line): bool => is_array($line)
                && ($this->isWorkedHolidayPayLine($line) || $this->isRestDayWorkedPremiumLine($line)),
        ));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function workedHolidayLineRollsBaseIntoRegular(array $line): bool
    {
        if ($this->isRestDayWorkedPremiumLine($line)) {
            return true;
        }

        if (! $this->isWorkedHolidayPayLine($line)) {
            return false;
        }

        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $isRestDay = str_contains($componentCode, 'RESTDAY') || (bool) ($metadata['is_rest_day'] ?? false);
        if ($isRestDay) {
            return true;
        }

        $holidayType = strtolower(trim((string) ($metadata['holiday_type'] ?? '')));
        $isSpecial = str_contains($componentCode, 'SPECIAL')
            || in_array($holidayType, ['special', 'special_non_working', 'special_working', 'special working'], true);

        return $isSpecial;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    /**
     * @param  array<string, mixed>  $line
     */
    private function expectedWorkedHolidayPremiumFromLine(array $line, ?float $dailyRate, float $multiplier): ?float
    {
        if ($dailyRate === null || $dailyRate <= 0.0001 || $multiplier <= 1.00001) {
            return null;
        }

        $minutes = is_numeric($line['minutes_worked'] ?? null)
            ? max(0, (int) round((float) $line['minutes_worked']))
            : 0;
        if ($minutes <= 0) {
            $unitsRaw = trim((string) ($line['units'] ?? ''));
            if (preg_match('/^(\d+(?:\.\d+)?)\s*hrs?\b/i', $unitsRaw, $matches) === 1) {
                $minutes = max(0, (int) round((float) $matches[1] * 60.0));
            }
        }
        if ($minutes <= 0) {
            return null;
        }

        $basePay = round(($minutes / 60.0) * ($dailyRate / 8.0), 2);
        $increment = max(0.0, $multiplier - 1.0);

        return round($basePay * $increment, 2);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function workedHolidayAmountLooksLikeFullStatutoryGross(
        array $line,
        float $amount,
        ?float $dailyRate,
        float $multiplier
    ): bool {
        if ($amount <= 0.0001 || $multiplier <= 1.00001) {
            return false;
        }

        $expectedPremium = $this->expectedWorkedHolidayPremiumFromLine($line, $dailyRate, $multiplier);
        if ($expectedPremium !== null && $amount > $expectedPremium + 0.05) {
            return true;
        }

        if ($dailyRate === null || $dailyRate <= 0.0001) {
            return false;
        }

        $dayUnits = $this->resolvePremiumLinePresentDayUnits($line);
        $incrementCap = round($dailyRate * $dayUnits * max(0.0, $multiplier - 1.0) * 1.1, 2);
        if ($incrementCap > 0.0001 && $amount > $incrementCap + 0.05) {
            return true;
        }

        $fullStatutory = round($dailyRate * $dayUnits * $multiplier, 2);

        return $fullStatutory > 0.0001 && $amount + 0.05 >= $fullStatutory * 0.9;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function applyWorkedHolidayPremiumLabel(array $line): array
    {
        if (! $this->workedHolidayLineRollsBaseIntoRegular($line)) {
            return $line;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $suffix = match (true) {
            str_contains($componentCode, 'RESTDAY_SPECIAL') => '50% Additional',
            str_contains($componentCode, 'SPECIAL') => '30% Additional',
            $this->isRestDayWorkedPremiumLine($line) => '30% Additional',
            default => null,
        };
        if ($suffix === null) {
            return $line;
        }

        foreach (['label', 'description'] as $field) {
            $text = trim((string) ($line[$field] ?? ''));
            if ($text === '' || str_contains($text, $suffix) || str_contains($text, '(30%') || str_contains($text, '(50%')) {
                continue;
            }
            if (preg_match('/^(.+?)\s*:\s*(.+)$/', $text, $matches) === 1) {
                $line[$field] = trim($matches[1]).' ('.$suffix.'): '.trim($matches[2]);
            } else {
                $line[$field] = $text.' ('.$suffix.')';
            }
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolvePremiumLineMultiplier(array $line, ?float $dailyRate = null): float
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        if (is_numeric($metadata['multiplier'] ?? null)) {
            return max(1.0, (float) $metadata['multiplier']);
        }

        if ($this->isRestDayWorkedPremiumLine($line)) {
            return 1.30;
        }

        $componentCode = strtoupper(trim((string) ($line['component_code'] ?? '')));
        $map = [
            'SPECIAL_HOLIDAY_WORKED_PAY' => 1.30,
            'SPECIAL_HOLIDAY_PAY' => 1.30,
            'SPECIAL_WORKING_DAY_PAY' => 1.30,
            'RESTDAY_SPECIAL_HOLIDAY_PAY' => 1.50,
            'RESTDAY_REGULAR_HOLIDAY_PAY' => 2.60,
            'REGULAR_HOLIDAY_WORKED_PAY' => 2.00,
            'REGULAR_HOLIDAY_PAY' => 2.00,
        ];

        return max(1.0, (float) ($map[$componentCode] ?? 1.30));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolvePremiumLinePresentDayUnits(array $line): float
    {
        $unitsRaw = trim((string) ($line['units'] ?? ''));
        if ($unitsRaw !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*days?$/i', $unitsRaw, $matches) === 1) {
            return round(max(0.0, (float) $matches[1]), 4);
        }

        $minutes = is_numeric($line['minutes_worked'] ?? null)
            ? max(0, (int) round((float) $line['minutes_worked']))
            : 0;
        if ($minutes > 0) {
            return round($minutes / 480.0, 4);
        }

        return 1.0;
    }

    /**
     * Display-only day units from worked premium lines whose 1× base rolls into Regular pay.
     *
     * @param  array<string, mixed>  $summary
     */
    private function resolveWorkedHolidayPresentDayUnitsFromSummary(array $summary): float
    {
        if (is_numeric($summary['worked_holiday_present_day_units'] ?? null)) {
            return round(max(0.0, (float) $summary['worked_holiday_present_day_units']), 4);
        }

        $units = 0.0;
        $dailyRate = (float) ($summary['daily_rate'] ?? 0);
        foreach ($this->premiumSplitEarningLinesFromSummary($summary) as $line) {
            $split = $this->resolveWorkedHolidayDisplaySplit($line, $dailyRate);
            if ($split['rolls_base_into_regular']) {
                $units += $this->resolvePremiumLinePresentDayUnits($line);
            }
        }

        return round($units, 4);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isRegularPayLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? '')));

        return str_contains($key, 'regular_pay')
            || str_contains($key, 'regular:basic_pay')
            || $label === 'regular pay'
            || $label === 'basic pay';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isFixedSemiMonthlyRegularPayLine(array $line): bool
    {
        if (! $this->isRegularPayLine($line)) {
            return false;
        }

        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];

        return ! empty($metadata['regular_fixed_semi_monthly_payroll']);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function applyEmploymentPayrollPolicyToSummary(array $summary, array $snapshot = []): array
    {
        $defaults = EmploymentPayrollSetting::defaults();
        $fromSummary = is_array($summary['employment_payroll_settings'] ?? null)
            ? $summary['employment_payroll_settings']
            : [];
        $merged = array_merge($defaults, array_intersect_key($fromSummary, $defaults));

        try {
            $applicator = $this->employmentPayrollPolicyApplicator
                ?? app(EmploymentPayrollPolicyApplicator::class);
            $resolver = app(EmploymentPayrollPolicyResolver::class);
            $companyId = isset($summary['company_id']) && is_numeric($summary['company_id'])
                ? (int) $summary['company_id']
                : (isset($snapshot['company_id']) && is_numeric($snapshot['company_id'])
                    ? (int) $snapshot['company_id']
                    : null);
            $employmentType = $this->resolveEmploymentPayrollTypeForSummary($summary, $fromSummary, $snapshot);
            $live = $resolver->resolve($companyId, $employmentType);
            unset($live['company_id']);

            return $applicator->applyToSummary(
                $summary,
                array_merge($merged, array_intersect_key($live, $defaults), [
                    'employment_type' => $employmentType,
                ])
            );
        } catch (\Throwable) {
            return $summary;
        }
    }

    /**
     * Map payslip summary fields onto labor employment-class keys used by Policy Settings.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $fromSummary
     * @param  array<string, mixed>  $snapshot
     */
    private function resolveEmploymentPayrollTypeForSummary(array $summary, array $fromSummary, array $snapshot = []): string
    {
        if ($this->isConsultantSnapshot($snapshot, $summary) || ! empty($summary['consultant_fixed_payroll'])) {
            return 'consultant';
        }

        $fromPolicy = EmploymentPayrollSetting::normalizeEmploymentType(
            (string) ($fromSummary['employment_type'] ?? '')
        );
        if (in_array($fromPolicy, EmploymentPayrollSetting::EMPLOYMENT_TYPES, true)) {
            return $fromPolicy;
        }

        $employee = new User([
            'employment_type' => (string) ($summary['employment_type']
                ?? $snapshot['employment_type']
                ?? ''),
            'employment_status' => (string) ($summary['employment_status']
                ?? $snapshot['employment_status']
                ?? ''),
            'is_execom' => false,
        ]);

        $resolved = app(EmploymentTypeResolver::class)->resolveLaborEmploymentType($employee);
        $normalized = EmploymentPayrollSetting::normalizeEmploymentType($resolved);

        return in_array($normalized, EmploymentPayrollSetting::EMPLOYMENT_TYPES, true)
            ? $normalized
            : 'regular';
    }

    /**
     * EXECOM payslips use a fixed Basic Pay. They must never render attendance-derived
     * daily computation earnings such as "Regular pay".
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function sanitizeExecomPayslipSummary(array $summary, array $snapshot = []): array
    {
        $policy = $this->resolveExecomSettingsForSanitize($summary, $snapshot);
        $paidLeaveAmount = round(max(0.0, (float) ($summary['paid_leave_amount'] ?? 0)), 2);
        $leaveDeduction = round(max(0.0, (float) ($summary['leave_deduction'] ?? 0)), 2);

        // Prefer computation-authored paid-leave lines when present.
        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (is_array($line) && $this->isExecomPaidLeaveEarningLine($line)) {
                $paidLeaveAmount = round(max($paidLeaveAmount, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
            }
        }
        if (! (bool) $policy['allow_paid_leave']) {
            $paidLeaveAmount = 0.0;
        }

        $fullBasic = $this->resolveExecomBasicPayDisplayAmount($summary);
        // If summary already split basic, prefer that period basic + paid leave as the full amount.
        $periodBasic = round(max(0.0, (float) ($summary['period_basic_before_leave_split'] ?? 0)), 2);
        if ($periodBasic > 0.0) {
            $fullBasic = $periodBasic;
        }
        $basicAmount = round(max(0.0, $fullBasic - $paidLeaveAmount), 2);

        $lines = [];
        if ($basicAmount > 0.0) {
            $lines[] = [
                'key' => 'execom_basic_pay',
                'label' => 'Basic Pay',
                'name' => 'Basic Pay',
                'category' => 'basic_pay',
                'component_code' => 'BASIC_SALARY',
                'amount' => $basicAmount,
                'resolved_amount' => $basicAmount,
            ];
        }
        if ($paidLeaveAmount > 0.0) {
            $paidLeaveDays = $this->resolveExecomLeaveDayUnits(
                $summary,
                'paid_leave_day_units',
                $paidLeaveAmount
            );
            $lines[] = [
                'key' => 'execom_approved_paid_leave',
                'label' => 'Approved Paid Leave',
                'name' => 'Approved Paid Leave',
                'category' => 'paid_leave',
                'component_code' => 'EXECOM_PAID_LEAVE',
                'amount' => $paidLeaveAmount,
                'resolved_amount' => $paidLeaveAmount,
                'units' => $this->formatExecomDayBasedUnits($paidLeaveDays),
            ];
        }

        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (
                ! is_array($line)
                || $this->isExecomBasicPayLine($line)
                || $this->isExecomPaidLeaveEarningLine($line)
            ) {
                continue;
            }

            $isOt = $this->isExecomOvertimeEarningLine($line);
            $isHoliday = $this->isExecomHolidayEarningLine($line);

            // Keep gated OT/holiday; still drop Regular pay and other attendance base lines.
            if ($isOt && ! (bool) $policy['allow_overtime']) {
                continue;
            }
            if ($isHoliday && ! (bool) $policy['allow_holiday_pay']) {
                continue;
            }
            if (! $isOt && ! $isHoliday && $this->isExecomAttendanceBasedEarningLine($line)) {
                continue;
            }
            if (! $this->execomPayslipLineScheduleApplies($line, $summary, $snapshot, true)) {
                continue;
            }

            $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
            if ($amount <= 0.0) {
                continue;
            }

            $line['amount'] = $amount;
            $lines[] = $line;
        }

        $lines = $this->deduplicatePayslipLines($lines);
        $summary['daily_computation_earning_lines'] = [];
        $summary['daily_computation_days'] = [];
        $summary['payslip_earning_lines'] = array_values($lines);

        if (! (bool) $policy['apply_custom_deductions']) {
            $summary['payslip_custom_deduction_lines'] = [];
            $summary['custom_deductions_this_period'] = 0.0;
            $summary['custom_deductions_full_monthly'] = 0.0;
        } else {
            $summary['payslip_custom_deduction_lines'] = $this->filterExecomScheduledDeductionLines(
                $summary['payslip_custom_deduction_lines'] ?? [],
                $summary,
                $snapshot
            );
        }

        // Preserve unpaid-leave policy deduction lines even when custom deductions are off.
        $govLines = is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [];
        $leavePolicyLines = [];
        $otherGovLines = [];
        foreach ($govLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->isExecomUnpaidLeavePolicyLine($line)) {
                if ($leaveDeduction > 0.0) {
                    $unpaidLeaveDays = $this->resolveExecomLeaveDayUnits(
                        $summary,
                        'unpaid_leave_day_units',
                        $leaveDeduction,
                        is_array($line['metadata'] ?? null) ? $line['metadata'] : []
                    );
                    $line['amount'] = $leaveDeduction;
                    $line['resolved_amount'] = $leaveDeduction;
                    $line['units'] = $this->formatExecomDayBasedUnits($unpaidLeaveDays)
                        ?: (trim((string) ($line['units'] ?? '')) ?: null);
                    $leavePolicyLines[] = $line;
                }
                continue;
            }
            $otherGovLines[] = $line;
        }
        if ($leaveDeduction > 0.0 && $leavePolicyLines === []) {
            $unpaidLeaveDays = $this->resolveExecomLeaveDayUnits(
                $summary,
                'unpaid_leave_day_units',
                $leaveDeduction
            );
            $leavePolicyLines[] = [
                'key' => 'execom_leave_unpaid_policy',
                'label' => 'Approved Leave — Unpaid under EXECOM payroll policy',
                'name' => 'Approved Leave — Unpaid under EXECOM payroll policy',
                'category' => 'leave_deduction',
                'component_code' => 'EXECOM_UNPAID_LEAVE',
                'amount' => $leaveDeduction,
                'resolved_amount' => $leaveDeduction,
                'units' => $this->formatExecomDayBasedUnits($unpaidLeaveDays),
            ];
        }
        $summary['payslip_deduction_lines'] = array_values(array_merge($otherGovLines, $leavePolicyLines));

        if (! (bool) $policy['apply_allowances']) {
            $summary['payslip_earning_lines'] = array_values(array_filter(
                $summary['payslip_earning_lines'],
                fn ($line): bool => is_array($line) && (
                    $this->isExecomBasicPayLine($line)
                    || $this->isExecomPaidLeaveEarningLine($line)
                    || ((bool) $policy['allow_overtime'] && $this->isExecomOvertimeEarningLine($line))
                    || ((bool) $policy['allow_holiday_pay'] && $this->isExecomHolidayEarningLine($line))
                )
            ));
        }
        if (! (bool) $policy['allow_overtime']) {
            $summary['overtime_breakdown'] = [];
            $summary['overtime_total_amount'] = 0.0;
            $summary['overtime_total_hours'] = 0.0;
            $summary['payslip_earning_lines'] = array_values(array_filter(
                $summary['payslip_earning_lines'],
                fn ($line): bool => ! is_array($line) || ! $this->isExecomOvertimeEarningLine($line)
            ));
        }
        if (! (bool) $policy['allow_holiday_pay']) {
            $summary['holiday_premium_breakdown'] = [];
            $summary['payslip_earning_lines'] = array_values(array_filter(
                $summary['payslip_earning_lines'],
                fn ($line): bool => ! is_array($line) || ! $this->isExecomHolidayEarningLine($line)
            ));
        } else {
            // Allow holiday pay still requires Holiday Module coverage/scope.
            $summary['holiday_premium_breakdown'] = array_values(array_filter(
                is_array($summary['holiday_premium_breakdown'] ?? null) ? $summary['holiday_premium_breakdown'] : [],
                fn ($item): bool => is_array($item)
                    && (bool) ($item['eligible'] ?? false)
                    && (bool) ($item['scope_match'] ?? $item['calendar_scope_match'] ?? false)
                    && round((float) ($item['amount'] ?? 0), 2) > 0.0
            ));
            $summary['payslip_earning_lines'] = array_values(array_filter(
                $summary['payslip_earning_lines'],
                function ($line): bool {
                    if (! is_array($line) || ! $this->isExecomHolidayEarningLine($line)) {
                        return true;
                    }

                    return $this->isExecomHolidayLineInHolidayScope($line);
                }
            ));
        }

        $otAmount = 0.0;
        $holidayAmount = 0.0;
        foreach ($summary['payslip_earning_lines'] as $line) {
            if (! is_array($line)) {
                continue;
            }
            $amt = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
            if ($this->isExecomOvertimeEarningLine($line)) {
                $otAmount += $amt;
            } elseif ($this->isExecomHolidayEarningLine($line)) {
                $holidayAmount += $amt;
            }
        }
        if ($otAmount <= 0.0 && (bool) $policy['allow_overtime']) {
            $otAmount = round(max(0.0, (float) ($summary['overtime_total_amount'] ?? 0)), 2);
            if ($otAmount > 0.0) {
                $summary['payslip_earning_lines'][] = [
                    'key' => 'execom_overtime',
                    'label' => 'Overtime',
                    'name' => 'Overtime',
                    'category' => 'overtime',
                    'component_code' => 'OT_PAY',
                    'amount' => $otAmount,
                    'resolved_amount' => $otAmount,
                ];
            }
        }
        if ($holidayAmount <= 0.0 && (bool) $policy['allow_holiday_pay']) {
            foreach (is_array($summary['holiday_premium_breakdown'] ?? null) ? $summary['holiday_premium_breakdown'] : [] as $item) {
                if (is_array($item)
                    && (bool) ($item['eligible'] ?? true)
                    && (bool) ($item['scope_match'] ?? $item['calendar_scope_match'] ?? false)
                ) {
                    $holidayAmount += round(max(0.0, (float) ($item['amount'] ?? 0)), 2);
                }
            }
            $holidayAmount = round($holidayAmount, 2);
            if ($holidayAmount > 0.0) {
                $summary['payslip_earning_lines'][] = [
                    'key' => 'execom_holiday_pay',
                    'label' => 'Holiday premium',
                    'name' => 'Holiday premium',
                    'category' => 'holiday_pay',
                    'component_code' => 'HOLIDAY_PREMIUM',
                    'amount' => $holidayAmount,
                    'resolved_amount' => $holidayAmount,
                ];
            }
        }

        $summary['payslip_earning_lines'] = array_values($this->deduplicatePayslipLines($summary['payslip_earning_lines']));
        $allowanceAmount = 0.0;
        foreach ($summary['payslip_earning_lines'] as $line) {
            if (! is_array($line)
                || $this->isExecomBasicPayLine($line)
                || $this->isExecomPaidLeaveEarningLine($line)
                || $this->isExecomOvertimeEarningLine($line)
                || $this->isExecomHolidayEarningLine($line)
            ) {
                continue;
            }
            $allowanceAmount += round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
        }

        $summary['execom_settings'] = $policy;
        $summary['paid_leave_amount'] = $paidLeaveAmount;
        $summary['leave_deduction'] = $leaveDeduction;
        $summary['basic_pay'] = $basicAmount;
        $summary['basic_pay_this_period'] = $basicAmount;
        $summary['basic_salary_period'] = $basicAmount;
        $summary['basic_salary'] = $basicAmount;
        $summary['overtime_total_amount'] = round($otAmount, 2);
        $summary['non_basic_earnings_this_period'] = round(
            $paidLeaveAmount + $otAmount + $holidayAmount + $allowanceAmount,
            2
        );
        $summary['total_pay'] = round($basicAmount + $paidLeaveAmount + $otAmount + $holidayAmount, 2);
        $summary['attendance_premium_pay_this_period'] = round($otAmount + $holidayAmount, 2);
        $summary['attendance_deduction'] = 0.0;
        $summary['late_minutes'] = 0;
        $summary['undertime_minutes'] = 0;
        $summary['absent_days'] = 0;

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $metadata
     */
    private function resolveExecomLeaveDayUnits(
        array $summary,
        string $summaryKey,
        float $amount,
        array $metadata = []
    ): float {
        $fromSummary = (float) ($summary[$summaryKey] ?? 0);
        if ($fromSummary > 0.0) {
            return round($fromSummary, 4);
        }

        $fromMeta = (float) ($metadata['leave_day_units'] ?? 0);
        if ($fromMeta > 0.0) {
            return round($fromMeta, 4);
        }

        $dailyRate = (float) ($summary['daily_rate'] ?? 0);
        if ($amount > 0.0 && $dailyRate > 0.0) {
            return round($amount / $dailyRate, 4);
        }

        return 0.0;
    }

    private function formatExecomDayBasedUnits(float $days): ?string
    {
        $days = round(max(0.0, $days), 4);
        if ($days <= 0.0) {
            return null;
        }

        $label = abs($days - round($days)) < 0.00005
            ? (string) (int) round($days)
            : rtrim(rtrim(number_format($days, 4, '.', ''), '0'), '.');
        $n = (float) $label;

        return $label.' '.($n == 1.0 ? 'day' : 'days');
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     * @return array{
     *     apply_custom_deductions: bool,
     *     apply_allowances: bool,
     *     allow_paid_leave: bool,
     *     allow_overtime: bool,
     *     allow_holiday_pay: bool
     * }
     */
    private function resolveExecomSettingsForSanitize(array $summary, array $snapshot): array
    {
        $defaults = ExecomPayrollSetting::defaults();
        unset($defaults['company_id']);

        $fromSummary = is_array($summary['execom_settings'] ?? null) ? $summary['execom_settings'] : [];
        $merged = array_merge($defaults, array_intersect_key($fromSummary, $defaults));

        // Draft/open views should honor the live Quick Setup row (global fallback included).
        try {
            $companyId = isset($summary['company_id']) && is_numeric($summary['company_id'])
                ? (int) $summary['company_id']
                : (isset($snapshot['company_id']) && is_numeric($snapshot['company_id'])
                    ? (int) $snapshot['company_id']
                    : null);
            $live = app(ExecomPayrollPolicyResolver::class)->resolve($companyId);
            unset($live['company_id']);

            return array_merge($merged, array_intersect_key($live, $defaults));
        } catch (\Throwable) {
            return $merged;
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomPaidLeaveEarningLine(array $line): bool
    {
        $haystack = strtolower(implode(' ', [
            (string) ($line['key'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['category'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
        ]));

        return str_contains($haystack, 'execom_approved_paid_leave')
            || str_contains($haystack, 'execom_paid_leave')
            || str_contains($haystack, 'approved paid leave')
            || ($line['category'] ?? '') === 'paid_leave';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomUnpaidLeavePolicyLine(array $line): bool
    {
        $haystack = strtolower(implode(' ', [
            (string) ($line['key'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['category'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
        ]));

        return str_contains($haystack, 'execom_leave_unpaid')
            || str_contains($haystack, 'unpaid under execom')
            || str_contains($haystack, 'execom_unpaid_leave');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomOvertimeEarningLine(array $line): bool
    {
        $haystack = strtolower(implode(' ', [
            (string) ($line['key'] ?? ''),
            (string) ($line['component'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['category'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
        ]));

        return str_contains($haystack, 'overtime')
            || str_contains($haystack, 'ot_pay')
            || str_contains($haystack, 'nd_pay')
            || str_contains($haystack, 'night_diff');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomHolidayEarningLine(array $line): bool
    {
        if ($this->isPayrollAdjustmentRefundLine($line)) {
            return false;
        }

        $haystack = strtolower(implode(' ', [
            (string) ($line['key'] ?? ''),
            (string) ($line['component'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['category'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
        ]));

        return str_contains($haystack, 'holiday')
            || str_contains($haystack, 'rest_day_worked');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    /**
     * @param  array<string, mixed>  $line
     */
    public function refundLineDisplayLabel(array $line): string
    {
        $stored = trim((string) ($line['label'] ?? $line['name'] ?? ''));
        $refundId = (int) data_get($line, 'metadata.refund_request_id', 0);
        if ($refundId <= 0) {
            return $stored !== '' ? $stored : 'Payroll Adjustment';
        }

        $refund = RefundRequest::query()->find($refundId);
        if (! $refund instanceof RefundRequest) {
            return $stored !== '' ? $stored : 'Payroll Adjustment';
        }

        $reasonLabel = trim((string) $refund->payslipReasonDisplayLabel());
        if ($reasonLabel === '' || strcasecmp($reasonLabel, 'Other') === 0) {
            return $stored !== '' ? $stored : 'Payroll Adjustment';
        }

        if (preg_match('/^(Payroll Adjustment|Payroll Refund|Attendance Refund)\s*[—–-]\s*Other$/iu', $stored) === 1) {
            return preg_replace(
                '/\s*Other$/iu',
                ' '.$reasonLabel,
                $stored,
            ) ?? $stored;
        }

        if (preg_match('/^Payroll Recovery\s*[—–-]\s*Other$/iu', $stored) === 1) {
            return 'Payroll Recovery — '.$reasonLabel;
        }

        if ($stored !== '' && ! preg_match('/\s[—–-]\s*Other$/iu', $stored)) {
            return $stored;
        }

        $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));
        $isRecovery = str_contains($component, 'payroll_recovery_');
        if ($isRecovery) {
            return 'Payroll Recovery — '.$reasonLabel;
        }

        $componentLabel = 'Payroll Adjustment';
        if (str_contains($component, 'refund_non_basic') || str_contains($component, 'standalone')) {
            $componentLabel = 'Payroll Refund';
        } elseif ($refund->reason === RefundRequest::REASON_SALARY_REFUND) {
            $componentLabel = 'Salary Refund';
        }

        if (strcasecmp($componentLabel, $reasonLabel) === 0) {
            return $componentLabel;
        }

        return $componentLabel.' — '.$reasonLabel;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function hydrateRefundDisplayLabelsInSummary(array $summary): array
    {
        foreach (['payslip_earning_lines', 'payslip_deduction_lines', 'daily_computation_earning_lines'] as $field) {
            $lines = is_array($summary[$field] ?? null) ? $summary[$field] : [];
            foreach ($lines as $index => $line) {
                if (! is_array($line) || ! $this->isPayrollAdjustmentRefundLine($line)) {
                    continue;
                }
                $label = $this->refundLineDisplayLabel($line);
                $line['label'] = $label;
                $line['name'] = $label;
                $lines[$index] = $line;
            }
            $summary[$field] = array_values($lines);
        }

        return $summary;
    }

    public function isPayrollAdjustmentRefundLine(array $line): bool
    {
        $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        if ((int) ($metadata['refund_request_id'] ?? 0) > 0) {
            return true;
        }

        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $component = strtolower(trim((string) ($line['component_code'] ?? $line['component'] ?? '')));

        return str_starts_with($key, 'refund_')
            || str_starts_with($key, 'payroll_recovery_')
            || str_starts_with($component, 'refund_')
            || str_starts_with($component, 'payroll_recovery_');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function refundReasonFromLine(array $line): ?string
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
     * Approved attendance refunds already rolled into Basic Pay (Missing Time In/Out/Attendance).
     *
     * @param  array<string, mixed>  $summary
     */
    public function attendanceRefundIncludedInBasicPayAmount(array $summary): float
    {
        $lines = array_values(array_merge(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : [],
            is_array($summary['payslip_earning_lines'] ?? null)
                ? $summary['payslip_earning_lines']
                : [],
        ));
        $total = 0.0;
        foreach ($lines as $line) {
            if (! is_array($line) || ! $this->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            $source = strtolower(trim((string) ($line['source'] ?? $line['category'] ?? '')));
            $component = strtolower(trim((string) ($line['component_code'] ?? $line['key'] ?? '')));
            if ($source !== 'basic_pay' && ! str_contains($component, 'refund_basic_pay')) {
                continue;
            }
            $reason = $this->refundReasonFromLine($line);
            if ($reason !== null && ! RefundRequest::attendanceRefundIncludedInBasicPayReason($reason)) {
                continue;
            }
            $amount = max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0));
            if ($amount <= 0.0001) {
                continue;
            }
            $total += $amount;
        }

        return round($total, 2);
    }

    /**
     * Paid leave for the informational "Leave With Pay" column (included in Basic Pay, not Gross).
     *
     * @param  array<string, mixed>  $summary
     */
    public function leaveWithPayReportBreakdownAmount(array $summary): float
    {
        $lines = array_values(array_merge(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : [],
            is_array($summary['payslip_earning_lines'] ?? null)
                ? $summary['payslip_earning_lines']
                : [],
        ));
        $total = 0.0;
        foreach ($lines as $line) {
            if (! is_array($line) || $this->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $category = strtolower(trim((string) ($line['category'] ?? '')));
            if (
                ! in_array($key, ['daily:paid_leave', 'daily:paid_leave_daily_flat'], true)
                && $category !== 'paid_leave'
                && ! str_contains($key, 'paid_leave')
            ) {
                continue;
            }
            $amount = max(0.0, (float) ($line['display_amount'] ?? $line['amount'] ?? $line['resolved_amount'] ?? 0));
            if ($amount <= 0.0001) {
                continue;
            }
            $total += $amount;
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function leaveWithPayDayUnitsForDisplay(array $summary): float
    {
        $lines = array_values(array_merge(
            is_array($summary['daily_computation_earning_lines'] ?? null)
                ? $summary['daily_computation_earning_lines']
                : [],
            is_array($summary['payslip_earning_lines'] ?? null)
                ? $summary['payslip_earning_lines']
                : [],
        ));
        $days = 0.0;
        foreach ($lines as $line) {
            if (! is_array($line) || $this->isPayrollAdjustmentRefundLine($line)) {
                continue;
            }
            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $category = strtolower(trim((string) ($line['category'] ?? '')));
            if (
                ! in_array($key, ['daily:paid_leave', 'daily:paid_leave_daily_flat'], true)
                && $category !== 'paid_leave'
                && ! str_contains($key, 'paid_leave')
            ) {
                continue;
            }
            $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            $fromMeta = (float) ($metadata['leave_day_units'] ?? $metadata['paid_leave_day_units'] ?? 0);
            if ($fromMeta > 0.0001) {
                $days += $fromMeta;

                continue;
            }
            $units = trim((string) ($line['units'] ?? ''));
            if ($units !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*days?$/i', $units, $matches) === 1) {
                $days += (float) $matches[1];
            }
        }
        if ($days <= 0.0001) {
            $days = (float) (
                $summary['regular_fixed_paid_leave_day_units']
                ?? $summary['paid_leave_day_units']
                ?? 0
            );
        }
        if ($days <= 0.0001) {
            $amount = $this->leaveWithPayReportBreakdownAmount($summary);
            $dailyRate = (float) ($summary['daily_rate'] ?? 0);
            if ($amount > 0.0001 && $dailyRate > 0.0001) {
                $days = $amount / $dailyRate;
            }
        }

        return round(max(0.0, $days), 4);
    }

    /**
     * @return array{breakdown: float}
     */
    public function paidLeaveAmountsForPayrollReport(
        array $summary,
        float $paidLeaveBucketTotal,
    ): array {
        $breakdown = $this->leaveWithPayReportBreakdownAmount($summary);
        if ($paidLeaveBucketTotal > $breakdown + 0.02) {
            $breakdown = round($paidLeaveBucketTotal, 2);
        }

        return ['breakdown' => round($breakdown, 2)];
    }

    /**
     * Fixed semi-monthly regular pay after reductions already embeds unworked holiday pay.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $summary
     */
    public function refundLineCountsTowardDisplayGross(array $line, array $summary): bool
    {
        if (! $this->isPayrollAdjustmentRefundLine($line)) {
            return true;
        }
        if (empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return true;
        }

        $reason = $this->refundReasonFromLine($line);

        return ! ($reason !== null && in_array(
            $reason,
            RefundRequest::FIXED_SEMI_MONTHLY_REFUND_REASONS_EXCLUDED_FROM_DISPLAY_GROSS,
            true,
        ));
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function stripRefundsExcludedFromDisplayGross(array $summary): array
    {
        $keepLine = function ($line) use ($summary): bool {
            if (! is_array($line) || ! $this->isPayrollAdjustmentRefundLine($line)) {
                return true;
            }

            return $this->refundLineCountsTowardDisplayGross($line, $summary);
        };

        $summary['payslip_earning_lines'] = array_values(array_filter(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            $keepLine
        ));
        $summary['payslip_deduction_lines'] = array_values(array_filter(
            is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [],
            $keepLine
        ));
        $summary['payroll_adjustment_lines'] = array_values(array_filter(
            is_array($summary['payroll_adjustment_lines'] ?? null) ? $summary['payroll_adjustment_lines'] : [],
            fn ($row) => is_array($row)
                && (
                    (int) ($row['refund_request_id'] ?? 0) <= 0
                    || $keepLine([
                        'metadata' => ['refund_request_id' => (int) ($row['refund_request_id'] ?? 0)],
                        'component_code' => 'refund_adjustment',
                    ])
                )
        ));

        return $summary;
    }

    /**
     * EXECOM holiday lines must be inside Holiday Module coverage/scope.
     *
     * @param  array<string, mixed>  $line
     */
    private function isExecomHolidayLineInHolidayScope(array $line): bool
    {
        $haystack = strtolower(implode(' ', [
            (string) ($line['key'] ?? ''),
            (string) ($line['component'] ?? ''),
            (string) ($line['component_code'] ?? ''),
            (string) ($line['label'] ?? ''),
            (string) ($line['name'] ?? ''),
        ]));

        if (str_contains($haystack, 'rest_day') && ! str_contains($haystack, 'holiday')) {
            return true;
        }

        $meta = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
        if (array_key_exists('scope_match', $meta)) {
            return (bool) $meta['scope_match'];
        }
        if (array_key_exists('calendar_scope_match', $meta)) {
            return (bool) $meta['calendar_scope_match'];
        }
        if (array_key_exists('scope_match', $line)) {
            return (bool) $line['scope_match'];
        }

        return false;
    }

    /**
     * Consultant payslips must show the same schedule-derived daily rate as the employee Salary tab,
     * not legacy monthly ÷ config(22) from older payroll runs.
     *
     * @param  array<string, mixed>  $summary
     */
    private function alignConsultantPayslipDailyRate(array $summary, User $employee, ?Carbon $referenceDate): array
    {
        $monthly = 0.0;
        foreach ([
            $summary['monthly_basic_salary'] ?? null,
            $summary['consultant_fixed_salary'] ?? null,
            $summary['monthly_salary'] ?? null,
            $employee->monthly_salary ?? null,
            $employee->monthly_rate ?? null,
        ] as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0.0) {
                $monthly = round((float) $candidate, 2);
                break;
            }
        }
        if ($monthly <= 0.0) {
            return $summary;
        }

        $ref = $referenceDate instanceof Carbon
            ? $referenceDate->copy()->startOfDay()
            : ($referenceDate !== null ? Carbon::parse($referenceDate)->startOfDay() : now()->startOfDay());

        $rateService = app(ScheduleRateService::class);
        $derivedDaily = $rateService->resolveDailyRate($employee, null, null, $ref, $monthly);
        if ($derivedDaily <= 0.0) {
            $profileDaily = (float) ($employee->daily_rate ?? 0);
            if ($profileDaily > 0.0) {
                $derivedDaily = round($profileDaily, 2);
            }
        }
        if ($derivedDaily <= 0.0) {
            return $summary;
        }

        $metrics = $rateService->describeForUser($employee, $monthly, $ref);
        $divisor = (int) round((float) ($metrics['working_days_per_month'] ?? 0));

        $summary['daily_rate'] = round($derivedDaily, 2);
        if ($divisor > 0) {
            $summary['daily_rate_divisor_days'] = $divisor;
        }

        return $summary;
    }

    /**
     * Consultants stay in Regular Payroll, but their salary line is fixed-pay like EXECOM:
     * no attendance units, no daily Regular pay, and no holiday/OT/ND/leave earning lines.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function sanitizeConsultantPayslipSummary(array $summary, array $snapshot = []): array
    {
        $policy = $this->resolveConsultantEmploymentPolicy($summary, $snapshot);
        $applicator = $this->employmentPayrollPolicyApplicator
            ?? (function_exists('app') ? app(EmploymentPayrollPolicyApplicator::class) : null);
        $attendanceEarningsEnabled = EmploymentPayrollPolicyApplicator::consultantAttendanceEarningsEnabled($policy);

        // "No work, no pay" consultants are paid from real attendance like regular employees:
        // keep the attendance-driven earning lines instead of collapsing them into a fixed Basic Pay.
        if (EmploymentPayrollPolicyApplicator::consultantNoWorkNoPayEnabled($policy)) {
            return $summary;
        }

        $lines = [];
        $basicAmount = $this->resolveConsultantBasicPayDisplayAmount($summary, $snapshot);
        $attendancePremium = 0.0;

        if ($basicAmount > 0.0) {
            $lines[] = [
                'key' => 'consultant_basic_pay',
                'label' => 'Basic Pay',
                'name' => 'Basic Pay',
                'category' => 'basic_pay',
                'component_code' => 'BASIC_SALARY',
                'amount' => $basicAmount,
                'resolved_amount' => $basicAmount,
                'units' => null,
                'minutes_worked' => null,
                'hourly_rate' => null,
                'fixed_payroll' => true,
                'attendance_based' => false,
                'metadata' => [
                    'employment_status' => 'consultant',
                    'consultant_fixed_payroll' => true,
                    'salary_source_used' => (string) ($summary['consultant_salary_basis'] ?? ''),
                ],
            ];
        }

        $sourceLines = array_merge(
            is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [],
            $attendanceEarningsEnabled
                ? (is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [])
                : []
        );
        foreach ($sourceLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (
                $this->isConsultantBasicPayLine($line)
                || $this->isExecomBasicPayLine($line)
                || ($applicator instanceof EmploymentPayrollPolicyApplicator
                    && $applicator->shouldSuppressConsultantEarningLine($line, $policy))
                || (! ($applicator instanceof EmploymentPayrollPolicyApplicator)
                    && $this->isConsultantSuppressedEarningLine($line))
            ) {
                continue;
            }

            $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
            if ($amount <= 0.0) {
                continue;
            }

            $line['amount'] = $amount;
            $lines[] = $line;
            $attendancePremium += $amount;
        }

        $lines = $this->deduplicatePayslipLines($lines);
        $attendancePremium = round($attendancePremium, 2);
        $summary['payslip_earning_lines'] = array_values($lines);
        $summary['daily_computation_earning_lines'] = $attendanceEarningsEnabled
            ? array_values(array_filter(
                is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [],
                fn ($line): bool => is_array($line)
                    && ! ($applicator instanceof EmploymentPayrollPolicyApplicator
                        && $applicator->shouldSuppressConsultantEarningLine($line, $policy))
            ))
            : [];
        if (! $attendanceEarningsEnabled) {
            $summary['daily_computation_days'] = [];
            $summary['holiday_premium_breakdown'] = [];
            $summary['overtime_total_hours'] = 0.0;
            $summary['overtime_total_amount'] = 0.0;
            $summary['total_ot_day_minutes'] = 0;
            $summary['total_ot_night_minutes'] = 0;
        }
        $summary['basic_pay'] = $basicAmount;
        $summary['basic_pay_this_period'] = $basicAmount;
        $summary['basic_salary_period'] = $basicAmount;
        $summary['basic_salary'] = $basicAmount;
        $summary['total_pay'] = round($basicAmount + $attendancePremium, 2);
        $summary['attendance_premium_pay_this_period'] = $attendancePremium;
        $summary['gross_pay_this_period'] = round($basicAmount + $attendancePremium, 2);
        $summary['attendance_status'] = $attendanceEarningsEnabled
            ? (string) ($summary['attendance_status'] ?? 'Present')
            : 'Auto Present';
        $summary['attendance_deduction'] = 0.0;
        $summary['attendance_salary_deduction'] = 0.0;
        $summary['leave_deduction'] = 0.0;
        if (! $attendanceEarningsEnabled) {
            $summary['late_minutes'] = 0;
            $summary['undertime_minutes'] = 0;
            $summary['absent_days'] = 0;
            $summary['total_worked_minutes'] = 0;
            $summary['total_regular_day_minutes'] = 0;
            $summary['total_regular_night_minutes'] = 0;
        }
        $summary['employment_payroll_settings'] = array_merge(
            EmploymentPayrollSetting::defaults('consultant'),
            is_array($summary['employment_payroll_settings'] ?? null) ? $summary['employment_payroll_settings'] : [],
            [
                'employment_type' => 'consultant',
                'apply_custom_deductions' => (bool) ($policy['apply_custom_deductions'] ?? true),
                'apply_allowances' => (bool) ($policy['apply_allowances'] ?? true),
                'allow_paid_leave' => (bool) ($policy['allow_paid_leave'] ?? true),
                'allow_overtime' => (bool) ($policy['allow_overtime'] ?? false),
                'allow_holiday_pay' => (bool) ($policy['allow_holiday_pay'] ?? false),
            ]
        );

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function resolveConsultantEmploymentPolicy(array $summary, array $snapshot = []): array
    {
        $defaults = EmploymentPayrollSetting::defaults('consultant');
        $fromSummary = is_array($summary['employment_payroll_settings'] ?? null)
            ? $summary['employment_payroll_settings']
            : [];

        try {
            $resolver = app(EmploymentPayrollPolicyResolver::class);
            $companyId = isset($summary['company_id']) && is_numeric($summary['company_id'])
                ? (int) $summary['company_id']
                : (isset($snapshot['company_id']) && is_numeric($snapshot['company_id'])
                    ? (int) $snapshot['company_id']
                    : null);
            $live = $resolver->resolve($companyId, 'consultant');
            unset($live['company_id']);

            return array_merge($defaults, array_intersect_key($live, $defaults), [
                'employment_type' => 'consultant',
            ], array_intersect_key($fromSummary, $defaults));
        } catch (\Throwable) {
            return array_merge($defaults, array_intersect_key($fromSummary, $defaults), [
                'employment_type' => 'consultant',
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function deduplicatePayslipLines(array $lines): array
    {
        $seen = [];
        $out = [];
        foreach ($lines as $line) {
            $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            $key = implode('|', [
                strtolower(trim((string) ($line['component_code'] ?? $line['code'] ?? ''))),
                strtolower(trim((string) ($metadata['holiday_id'] ?? ''))),
                strtolower(trim((string) ($metadata['holiday_date'] ?? ''))),
                strtolower(trim((string) ($metadata['refund_request_id'] ?? ''))),
                strtolower(trim((string) ($line['pay_component_id'] ?? ''))),
                strtolower(trim((string) ($line['label'] ?? $line['name'] ?? ''))),
                number_format(round((float) ($line['amount'] ?? $line['resolved_amount'] ?? 0), 2), 2, '.', ''),
            ]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $line;
        }

        return array_values($out);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filterExecomScheduledDeductionLines(mixed $raw, array $summary, array $snapshot): array
    {
        $rows = is_array($raw) ? $raw : [];
        $run = $this->resolveExecomPayslipRunType($summary, $snapshot);
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            if (! $this->execomPayslipLineScheduleApplies($row, $summary, $snapshot, false, $run)) {
                continue;
            }

            $out[] = $row;
        }

        return array_values($out);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function execomPayslipLineScheduleApplies(
        array $line,
        array $summary,
        array $snapshot,
        bool $earning,
        ?string $resolvedRun = null
    ): bool {
        $schedule = $this->normalizePayslipScheduleValue(
            $line['resolved_schedule']
                ?? $line['component_schedule']
                ?? ($earning ? ($line['earning_schedule_type'] ?? null) : ($line['deduction_schedule_type'] ?? null))
                ?? $line['schedule']
                ?? null
        );
        $inferredSchedule = $this->inferPayslipScheduleFromLineText($line);
        if (($schedule === null || $schedule === 'both') && $inferredSchedule !== null) {
            $schedule = $inferredSchedule;
        }
        if ($schedule === null || $schedule === 'both') {
            return true;
        }

        $rowRun = $this->normalizePayslipRunType(
            $line['payroll_run_type']
                ?? data_get($line, 'pay_component_resolution.payroll_run_type')
                ?? null
        ) ?? $resolvedRun ?? $this->resolveExecomPayslipRunType($summary, $snapshot);

        if ($rowRun === null) {
            return true;
        }

        return ($schedule === '15th' && $rowRun === '15th')
            || ($schedule === '30th' && $rowRun === '30th');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function inferPayslipScheduleFromLineText(array $line): ?string
    {
        $text = strtolower(preg_replace(
            '/[^a-z0-9]+/',
            '_',
            implode(' ', [
                (string) ($line['component_code'] ?? ''),
                (string) ($line['code'] ?? ''),
                (string) ($line['label'] ?? ''),
                (string) ($line['name'] ?? ''),
            ])
        ) ?? '');
        $text = trim($text, '_');
        if ($text === '') {
            return null;
        }

        $has15 = (bool) preg_match('/(^|_)every_?15(_|$)|(^|_)15(th)?(_|$)/', $text);
        $has30 = (bool) preg_match('/(^|_)every_?30(_|$)|(^|_)30(th)?(_|$)|end_?of_?month|(^|_)eom(_|$)/', $text);

        if ($has15 && $has30) {
            return 'both';
        }
        if ($has15) {
            return '15th';
        }
        if ($has30) {
            return '30th';
        }

        return null;
    }

    private function resolveExecomPayslipRunType(array $summary, array $snapshot): ?string
    {
        $candidate = data_get($summary, 'deduction_schedule.current_payroll_run_type')
            ?? data_get($summary, 'deduction_schedule.payroll_run_type')
            ?? data_get($summary, 'deduction_schedule.semi_monthly_period')
            ?? data_get($summary, 'semi_monthly_period');
        $run = $this->normalizePayslipRunType($candidate);
        if ($run !== null) {
            return $run;
        }

        $payDate = data_get($snapshot, 'pay_cycle_preview.pay_date')
            ?? data_get($summary, 'pay_date')
            ?? data_get($snapshot, 'pay_date')
            ?? data_get($snapshot, 'selected_pay_date');
        if (is_string($payDate) && trim($payDate) !== '') {
            try {
                return Carbon::parse($payDate)->day <= 15 ? '15th' : '30th';
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $summary
     */
    private function isExecomSnapshot(array $snapshot, array $summary): bool
    {
        $module = strtolower(trim((string) ($summary['payroll_module'] ?? $snapshot['payroll_module'] ?? '')));
        if ($module === PayrollBatchRun::MODULE_EXECOM) {
            return true;
        }

        if (! empty($summary['execom_badge']) || ! empty($summary['execom_profile_id']) || ! empty($summary['execom_salary_source_used'])) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $summary
     */
    private function isConsultantSnapshot(array $snapshot, array $summary): bool
    {
        if (! empty($summary['consultant_fixed_payroll'])) {
            return true;
        }

        foreach (['employment_status', 'employment_type'] as $key) {
            $value = strtolower(trim(str_replace(['-', ' '], '_', (string) ($summary[$key] ?? $snapshot[$key] ?? ''))));
            if ($value === 'consultant') {
                return true;
            }
        }

        return false;
    }

    /**
     * "No work, no pay" consultants are paid from real attendance like a regular employee.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $summary
     */
    public function isConsultantNoWorkNoPaySnapshot(array $snapshot, array $summary): bool
    {
        if (! $this->isConsultantSnapshot($snapshot, $summary)) {
            return false;
        }

        if (! empty($summary['consultant_no_work_no_pay'])) {
            return true;
        }

        // Snapshots taken before the flag existed have no marker — fall back to the live policy.
        try {
            $policy = $this->resolveConsultantEmploymentPolicy($summary, $snapshot);

            return EmploymentPayrollPolicyApplicator::consultantNoWorkNoPayEnabled($policy);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the payslip keeps the flat consultant Basic Pay layout. "No work, no pay"
     * consultants use the regular attendance-driven layout instead.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $summary
     */
    public function usesConsultantFixedPayslipLayout(array $snapshot, array $summary): bool
    {
        return $this->isConsultantSnapshot($snapshot, $summary)
            && ! $this->isConsultantNoWorkNoPaySnapshot($snapshot, $summary);
    }

    /**
     * Draft payslip variant: a "no work, no pay" consultant must be recomputed from live
     * attendance (like a regular employee) instead of only repairing the stored snapshot.
     */
    public function consultantPayslipUsesFixedPayLayout(Payslip $payslip): bool
    {
        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        if (! is_array($snapshot)) {
            $snapshot = [];
        }
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];

        return $this->usesConsultantFixedPayslipLayout($snapshot, $summary);
    }

    /**
     * Consultant Basic Pay for payslip/report display — always the scheduled this-period amount
     * (15th/30th split), never the full monthly salary.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     */
    public function consultantBasicPayAmountForDisplay(array $summary, array $snapshot = []): float
    {
        return $this->resolveConsultantBasicPayDisplayAmount($summary, $snapshot);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $snapshot
     */
    private function resolveConsultantBasicPayDisplayAmount(array $summary, array $snapshot = []): float
    {
        foreach (['basic_pay_this_period', 'basic_salary_period'] as $key) {
            $amount = round(max(0.0, (float) ($summary[$key] ?? 0)), 2);
            if ($amount > 0.0) {
                return $amount;
            }
        }

        foreach (is_array(data_get($summary, 'deduction_schedule.earning_lines')) ? data_get($summary, 'deduction_schedule.earning_lines') : [] as $line) {
            if (! is_array($line) || empty($line['is_basic_salary_line'])) {
                continue;
            }

            $amount = round(max(0.0, (float) (
                $line['scheduled_this_period']
                ?? data_get($line, 'pay_component_resolution.applied_amount')
                ?? 0
            )), 2);
            if ($amount > 0.0) {
                return $amount;
            }
        }

        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (is_array($line) && ($this->isConsultantBasicPayLine($line) || $this->isExecomBasicPayLine($line))) {
                $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
                if ($amount > 0.0) {
                    return $amount;
                }
            }
        }

        foreach (is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [] as $line) {
            if (is_array($line) && $this->isConsultantBasicPayLine($line)) {
                $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
                if ($amount > 0.0) {
                    return $amount;
                }
            }
        }

        $monthlyCandidates = [
            (float) ($summary['consultant_fixed_salary'] ?? 0),
            (float) ($summary['monthly_basic_salary'] ?? 0),
            (float) ($summary['resolved_monthly'] ?? 0),
            (float) ($summary['resolved_monthly_salary'] ?? 0),
            (float) ($summary['employee_monthly_salary'] ?? 0),
            (float) ($summary['basic_pay'] ?? 0),
            (float) ($snapshot['monthly_basic_salary'] ?? 0),
        ];
        foreach ($monthlyCandidates as $monthly) {
            $monthly = round(max(0.0, $monthly), 2);
            if ($monthly > 0.0) {
                return round($monthly / 2.0, 2);
            }
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isConsultantBasicPayLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        if (str_starts_with($key, 'consultant_basic') || str_starts_with($key, 'consultant:basic')) {
            return true;
        }

        return $this->isExecomBasicPayLine($line)
            && ! empty($line['fixed_payroll'])
            && ! empty($line['metadata']['consultant_fixed_payroll']);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveExecomBasicPayDisplayAmount(array $summary): float
    {
        foreach (is_array(data_get($summary, 'deduction_schedule.earning_lines')) ? data_get($summary, 'deduction_schedule.earning_lines') : [] as $line) {
            if (! is_array($line) || empty($line['is_basic_salary_line'])) {
                continue;
            }

            $amount = round(max(0.0, (float) (
                $line['scheduled_this_period']
                ?? data_get($line, 'pay_component_resolution.applied_amount')
                ?? 0
            )), 2);
            if ($amount > 0.0) {
                return $amount;
            }
        }

        foreach (['basic_pay_this_period', 'basic_salary_period'] as $key) {
            $amount = round(max(0.0, (float) ($summary[$key] ?? 0)), 2);
            if ($amount > 0.0) {
                return $amount;
            }
        }

        foreach (is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [] as $line) {
            if (is_array($line) && $this->isExecomBasicPayLine($line)) {
                $amount = round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
                if ($amount > 0.0) {
                    return $amount;
                }
            }
        }

        foreach (['basic_pay', 'total_pay', 'basic_salary'] as $key) {
            $amount = round(max(0.0, (float) ($summary[$key] ?? 0)), 2);
            if ($amount > 0.0) {
                return $amount;
            }
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomBasicPayLine(array $line): bool
    {
        $code = strtoupper(trim((string) ($line['component_code'] ?? $line['code'] ?? $line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));

        return $code === 'BASIC_SALARY'
            || str_contains($code, 'BASIC_SALARY')
            || $label === 'basic pay'
            || $label === 'basic salary';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isExecomAttendanceBasedEarningLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));
        $category = strtolower(trim((string) ($line['category'] ?? '')));

        return str_contains($key, 'regular_pay')
            || $label === 'regular pay'
            || $category === 'regular_pay'
            || str_contains($key, 'attendance_premium')
            || str_contains($key, 'holiday_premium')
            || str_contains($key, 'ot_pay')
            || str_contains($key, 'nd_pay');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isConsultantSuppressedEarningLine(array $line): bool
    {
        $key = strtolower(trim((string) ($line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));
        $category = strtolower(trim((string) ($line['category'] ?? '')));
        $haystack = $key.' '.$label.' '.$category;

        return $this->isExecomAttendanceBasedEarningLine($line)
            || str_contains($haystack, 'holiday')
            || str_contains($haystack, 'overtime')
            || str_contains($haystack, ' ot')
            || str_contains($haystack, 'night_diff')
            || str_contains($haystack, 'night differential')
            || str_contains($haystack, 'leave adjustment')
            || str_contains($haystack, 'paid_leave')
            || str_contains($haystack, 'unpaid_leave');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cleanDailyComputationDays(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $days = [];
        foreach ($raw as $day) {
            if (is_array($day)) {
                $days[] = $day;
            }
        }

        return array_values($days);
    }

    /**
     * Rebuild the Regular Pay row from actual daily computation minutes.
     *
     * This repairs generated/stored snapshots where the row was saved as scheduled day units
     * (for example, "2 days, 0 hrs 0 mins") even though attendance only rendered 102 minutes
     * with 378 minutes undertime. The payable minutes come from regular_pay breakdown
     * on worked days (including RD 1× base) and the amount is recomputed from actual
     * minutes × hourly rate.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private function repairRegularPayLineFromDailyComputationDays(array $summary, array $days, ?float $regularHourlyRate): array
    {
        if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return $summary;
        }

        $actualRegularMinutes = 0;
        $fallbackAmountFromDays = 0.0;
        $fallbackHourlyRate = null;

        foreach ($days as $day) {
            if ((bool) ($day['is_rest_day'] ?? false)
                && $this->employmentStatusUsesSeparateRestDayWorkedPayDisplay($summary)) {
                continue;
            }

            $status = strtolower(trim((string) ($day['status'] ?? '')));
            // halfday keeps the worked regular_pay slice; leave pay stays on the leave line.
            if (! in_array($status, ['worked', 'halfday'], true)) {
                continue;
            }

            $dayRegularMinutes = max(0, (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0));
            $breakdown = is_array($day['breakdown'] ?? null) ? $day['breakdown'] : [];
            $hasRegularPayComponent = false;
            $componentMinutes = 0;
            $componentAmount = 0.0;
            foreach ($breakdown as $entry) {
                if (! is_array($entry) || strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                    continue;
                }

                $hasRegularPayComponent = true;
                $componentMinutes += max(0, (int) ($entry['minutes'] ?? 0));
                $componentAmount += max(0.0, (float) ($entry['amount'] ?? 0));
                $rate = $entry['rate'] ?? null;
                if ($fallbackHourlyRate === null && is_numeric($rate) && (float) $rate > 0) {
                    $fallbackHourlyRate = (float) $rate;
                }
            }

            $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));

            if (! $hasRegularPayComponent) {
                // Leave-only halfday stores leave minutes on regular_* via mergeApprovedHalfDayLeaveCompensation.
                // Those belong on Leave adjustments — never rebuild Regular pay from them.
                if ($status === 'halfday' || $dayRegularMinutes <= 0 || $holidayPremiumPay > 0) {
                    continue;
                }
            } elseif ($componentAmount <= 0.0001) {
                // Worked holiday: base is in regular_pay when amount > 0; premium is a separate line.
                continue;
            } elseif ($componentMinutes <= 0 && $componentAmount <= 0.0001) {
                continue;
            }

            // Prefer breakdown regular_pay minutes. Day regular_* on halfday includes leave minutes.
            $actualMinutesForDay = $componentMinutes > 0
                ? $componentMinutes
                : $dayRegularMinutes;

            $actualRegularMinutes += $actualMinutesForDay;
            $fallbackAmountFromDays += $componentAmount;
        }

        if ($actualRegularMinutes <= 0) {
            return $summary;
        }

        $hourlyRate = ($regularHourlyRate !== null && is_finite($regularHourlyRate) && $regularHourlyRate > 0)
            ? $regularHourlyRate
            : $fallbackHourlyRate;
        $amount = ($hourlyRate !== null && is_finite($hourlyRate) && $hourlyRate > 0)
            ? round(($actualRegularMinutes / 60.0) * $hourlyRate, 2)
            : round($fallbackAmountFromDays, 2);

        if ($amount <= 0) {
            return $summary;
        }

        $regularPayLine = [
            'key' => 'daily:regular_pay',
            'label' => 'Regular pay',
            'amount' => $amount,
            'units' => null,
            'minutes_worked' => $actualRegularMinutes,
            'hourly_rate' => $hourlyRate,
        ];

        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        $replaced = false;
        foreach ($lines as $idx => $line) {
            if (! is_array($line)) {
                continue;
            }

            if ($this->isFixedSemiMonthlyRegularPayLine($line)) {
                continue;
            }

            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $label = strtolower(trim((string) ($line['label'] ?? '')));
            if (str_contains($key, 'regular_pay') || $label === 'regular pay') {
                $lines[$idx] = $regularPayLine;
                $replaced = true;
                break;
            }
        }
        if (! $replaced) {
            array_unshift($lines, $regularPayLine);
        }

        $summary['daily_computation_earning_lines'] = array_values($lines);

        return $summary;
    }

    /**
     * Last-line defense for mPDF: drop non-array rows and force strict 0..n-1 integer keys on every
     * payslip table payload (sparse / string keys from JSON or upstream bugs can confuse table layout).
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function coerceSummaryTableArraysToZeroIndexedLists(array $summary): array
    {
        $tableKeys = [
            'payslip_earning_lines',
            'daily_computation_earning_lines',
            'payslip_deduction_lines',
            'payslip_custom_deduction_lines',
            'holiday_premium_breakdown',
        ];
        foreach ($tableKeys as $tableKey) {
            $raw = $summary[$tableKey] ?? [];
            if (! is_array($raw)) {
                $summary[$tableKey] = [];

                continue;
            }
            $list = [];
            foreach ($raw as $row) {
                if (is_array($row)) {
                    $list[] = $row;
                }
            }
            $summary[$tableKey] = array_values($list);
        }

        $ads = $summary['attendance_display_summary'] ?? [];
        if (is_array($ads)) {
            $lines = $ads['lines'] ?? [];
            if (is_array($lines)) {
                $clean = [];
                foreach ($lines as $line) {
                    if (is_array($line)) {
                        $clean[] = $line;
                    }
                }
                $ads['lines'] = array_values($clean);
            } else {
                $ads['lines'] = [];
            }
            $summary['attendance_display_summary'] = $ads;
        }

        return $summary;
    }

    /**
     * @return list<array{key: string, label: string, amount: float, units: ?string}>
     */
    private function normalizePayslipLineList(
        mixed $raw,
        string $defaultLabel,
        bool $keepWithholdingWhenZero = false,
        bool $keepAllAmounts = false,
        ?float $defaultRegularHourlyRate = null,
        ?float $regularPayPresentDays = null
    ): array {
        $rows = is_array($raw) ? $raw : [];
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $amt = (float) ($row['amount'] ?? $row['resolved_amount'] ?? 0);
            $minutesWorkedRaw = $row['minutes_worked'] ?? null;
            $minutesWorked = is_numeric($minutesWorkedRaw) ? (int) round((float) $minutesWorkedRaw) : null;
            $hourlyRateRaw = $row['hourly_rate'] ?? null;
            $hourlyRate = is_numeric($hourlyRateRaw) ? (float) $hourlyRateRaw : null;
            $lineKey = strtolower(trim((string) ($row['key'] ?? '')));
            $componentCode = strtoupper(trim((string) ($row['component_code'] ?? '')));
            $isHolidayPayLine = str_starts_with($lineKey, 'holiday:')
                || str_contains($componentCode, 'HOLIDAY');
            $isWorkedHolidayLine = $isHolidayPayLine
                && (bool) (is_array($row['metadata'] ?? null) ? ($row['metadata']['worked'] ?? false) : false);
            $unitsRaw = $row['units'] ?? null;
            $unitsStr = $unitsRaw === null || $unitsRaw === '' ? null : trim((string) $unitsRaw);
            $isRegularPayLine = $this->isRegularPayLine($row);
            $isFixedSemiMonthlyRegularPayLine = $this->isFixedSemiMonthlyRegularPayLine($row);

            if ($this->isFixedSemiMonthlyIncludedPaidLeaveLine($row)) {
                $displayAmount = is_numeric($row['display_amount'] ?? null)
                    ? round((float) $row['display_amount'], 2)
                    : round($amt, 2);
                $unitsOut = ($unitsStr !== null && $unitsStr !== '')
                    ? $this->sanitizePayslipText($unitsStr)
                    : null;
                $out[] = array_merge($row, [
                    'key' => isset($row['key']) ? (string) $row['key'] : '',
                    'label' => $label !== '' ? $this->sanitizePayslipText($label) : $defaultLabel,
                    'amount' => $amt,
                    'display_amount' => $displayAmount,
                    'units' => $unitsOut,
                    'minutes_worked' => $minutesWorked,
                    'hourly_rate' => $hourlyRate,
                ]);

                continue;
            }

            if ($isFixedSemiMonthlyRegularPayLine) {
                $displayAmount = is_numeric($row['display_amount'] ?? null)
                    ? round((float) $row['display_amount'], 2)
                    : null;
                $unitsOut = ($unitsStr !== null && $unitsStr !== '')
                    ? $this->sanitizePayslipText($unitsStr)
                    : (($regularPayPresentDays !== null && $regularPayPresentDays > 0.0001)
                        ? ($this->formatRegularPayPresentDaysUnits($regularPayPresentDays) ?? null)
                        : null);
                $out[] = array_merge($row, [
                    'key' => isset($row['key']) ? (string) $row['key'] : '',
                    'label' => $label !== '' ? $this->sanitizePayslipText($label) : $defaultLabel,
                    'amount' => $amt,
                    'display_amount' => $displayAmount,
                    'units' => $unitsOut,
                    'minutes_worked' => null,
                    'hourly_rate' => null,
                ]);

                continue;
            }

            // Legacy snapshots may miss hourly_rate for regular pay lines.
            // Backfill from daily_rate/8 so amount and minutes can be reconciled exactly.
            if (
                ($hourlyRate === null || ! is_finite($hourlyRate) || $hourlyRate <= 0)
                && $defaultRegularHourlyRate !== null
                && $isRegularPayLine
            ) {
                $hourlyRate = $defaultRegularHourlyRate;
            }

            // Prefer deriving missing minutes from amount + hourly rate. This avoids precision loss
            // from parsing rounded display labels (example: "1.6 days" -> 768 mins).
            if (($minutesWorked === null || $minutesWorked <= 0) && $hourlyRate !== null && $hourlyRate > 0 && $amt > 0) {
                $minutesWorked = (int) round(($amt / $hourlyRate) * 60.0);
            }

            if (($minutesWorked === null || $minutesWorked <= 0) && $unitsStr !== null && $unitsStr !== '') {
                $minutesWorked = $this->parseLegacyUnitsToMinutes($unitsStr);
            }

            // The headline uses present-day units; the computed amount remains minute-based and
            // is exposed through the attendance breakdown as Regular pay after reductions.
            $usesPresentDayUnits = $isRegularPayLine
                && $regularPayPresentDays !== null
                && $regularPayPresentDays > 0.0001;
            $hasExplicitDayUnits = $unitsStr !== null
                && preg_match('/^\d+(?:\.\d+)?\s*days?$/i', $unitsStr) === 1
                && ! $isWorkedHolidayLine
                && (! $isRegularPayLine || $usesPresentDayUnits);
            $formatted = $this->formatUnitsAndAmount($minutesWorked, $hourlyRate);
            $unitsFromMinutes = $isRegularPayLine
                ? ($usesPresentDayUnits
                    ? ($this->formatRegularPayPresentDaysUnits($regularPayPresentDays) ?? $formatted['units'])
                    : $this->formatPayslipUnitsFromMinutes($minutesWorked))
                : $formatted['units'];
            $amountFromMinutes = $formatted['amount'];

            // Amounts are minute-based for parity with Daily Computation — except holiday pay
            // lines, which already carry the premium increment (worked) or unworked daily rate.
            $lineLabel = strtolower($label);
            $isWithholdingLine = str_contains($lineKey, 'withholding')
                || str_contains($lineKey, 'wht')
                || str_contains($lineLabel, 'withholding')
                || str_contains($lineLabel, 'wht');
            if (
                ! $keepAllAmounts
                && $amt <= 0.000009
                && ! ($keepWithholdingWhenZero && $isWithholdingLine)
            ) {
                continue;
            }
            if ($label === '' && abs($amt) < 1e-9 && ($unitsStr === null || $unitsStr === '')) {
                continue;
            }
            if ($label === '') {
                $label = $defaultLabel;
            } else {
                $label = $this->sanitizePayslipText($label);
                if ($label === '') {
                    $label = $defaultLabel;
                }
            }
            $unitsOut = $hasExplicitDayUnits
                ? $this->sanitizePayslipText($unitsStr)
                : ($unitsFromMinutes ?: (($unitsStr !== null && $unitsStr !== '') ? $this->sanitizePayslipText($unitsStr) : null));

            $out[] = array_merge($row, [
                'key' => isset($row['key']) ? (string) $row['key'] : '',
                'label' => $label,
                'amount' => ($isHolidayPayLine || $amountFromMinutes === null) ? $amt : $amountFromMinutes,
                'units' => $unitsOut,
                'minutes_worked' => $minutesWorked,
                'hourly_rate' => $hourlyRate,
            ]);
        }

        return array_values($out);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizePayslipCustomDeductionLines(mixed $raw, array $summaryContext = []): array
    {
        $rows = is_array($raw) ? $raw : [];
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $amt = (float) ($row['amount'] ?? $row['resolved_amount'] ?? 0);
            if ($this->shouldHideUnscheduledZeroDeductionLine($row, $amt, $summaryContext)) {
                continue;
            }
            $bucket = isset($row['priority_bucket']) ? trim((string) $row['priority_bucket']) : '';
            $warn = isset($row['legal_warning']) ? trim((string) $row['legal_warning']) : '';
            if ($label === '' && abs($amt) < 1e-9 && $bucket === '' && $warn === '') {
                continue;
            }
            $labelOut = $label !== '' ? $this->sanitizePayslipText($label) : $this->sanitizePayslipText('Custom deduction');
            if ($labelOut === '') {
                $labelOut = 'Custom deduction';
            }
            $out[] = [
                'key' => isset($row['key']) ? (string) $row['key'] : '',
                'label' => $labelOut,
                'amount' => $amt,
                'units' => isset($row['units']) && (string) $row['units'] !== '' ? $this->sanitizePayslipText((string) $row['units']) : null,
                'priority_bucket' => $bucket !== '' ? $this->sanitizePayslipText($bucket) : null,
                'legal_warning' => $warn !== '' ? $this->sanitizePayslipText($warn) : null,
                'component_code' => isset($row['component_code']) ? (string) $row['component_code'] : null,
                'pay_component_id' => isset($row['pay_component_id']) && is_numeric($row['pay_component_id']) ? (int) $row['pay_component_id'] : null,
                'component_amount' => isset($row['component_amount']) && is_numeric($row['component_amount']) ? round((float) $row['component_amount'], 2) : null,
                'configured_amount' => isset($row['configured_amount']) && is_numeric($row['configured_amount']) ? round((float) $row['configured_amount'], 2) : null,
                'resolved_amount' => isset($row['resolved_amount']) && is_numeric($row['resolved_amount']) ? round((float) $row['resolved_amount'], 2) : round($amt, 2),
                'resolved_schedule' => isset($row['resolved_schedule']) ? (string) $row['resolved_schedule'] : null,
                'component_schedule' => isset($row['component_schedule']) ? (string) $row['component_schedule'] : null,
                'deduction_schedule_type' => isset($row['deduction_schedule_type']) ? (string) $row['deduction_schedule_type'] : null,
                'calculation_standard' => isset($row['calculation_standard']) ? (string) $row['calculation_standard'] : null,
                'resolved_calculation_standard' => isset($row['resolved_calculation_standard']) ? (string) $row['resolved_calculation_standard'] : null,
                'payroll_run_type' => isset($row['payroll_run_type']) ? (string) $row['payroll_run_type'] : null,
                'is_scheduled_this_period' => isset($row['is_scheduled_this_period']) ? (bool) $row['is_scheduled_this_period'] : null,
                'divisor_applied' => isset($row['divisor_applied']) && is_numeric($row['divisor_applied']) ? (float) $row['divisor_applied'] : null,
            ];
        }

        return array_values($out);
    }

    /**
     * Hide off-cycle deduction rows that were included only as zero placeholders.
     * This is display normalization only; scheduled zero rows can still be shown.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $summaryContext
     */
    private function shouldHideUnscheduledZeroDeductionLine(array $row, float $amount, array $summaryContext = []): bool
    {
        if (abs($amount) >= 0.005) {
            return false;
        }

        if (array_key_exists('is_scheduled_this_period', $row)) {
            return ! (bool) $row['is_scheduled_this_period'];
        }

        $divisor = $row['divisor_applied'] ?? null;
        if (is_numeric($divisor) && (float) $divisor > 0.0) {
            return false;
        }

        $schedule = $this->normalizePayslipScheduleValue(
            $row['resolved_schedule']
                ?? $row['component_schedule']
                ?? $row['deduction_schedule_type']
                ?? $row['schedule']
                ?? null
        );
        if ($schedule === null || $schedule === 'both') {
            return false;
        }

        $run = $this->normalizePayslipRunType(
            $row['payroll_run_type']
                ?? data_get($row, 'pay_component_resolution.payroll_run_type')
                ?? data_get($summaryContext, 'deduction_schedule.semi_monthly_period')
                ?? data_get($summaryContext, 'semi_monthly_period')
                ?? null
        );
        if ($run === null) {
            return false;
        }

        return ($schedule === '15th' && $run !== '15th')
            || ($schedule === '30th' && $run !== '30th');
    }

    private function normalizePayslipScheduleValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            '15th', '15', '15th_only', '15_only', 'first', 'first_half', 'first-half', 'every_15_only', 'every_15' => '15th',
            '30th', '30', '30th_only', '30_only', 'second', 'second_half', 'second-half', 'end_of_month', 'end-of-month', 'eom', 'every_30_only', 'every_30' => '30th',
            'both', 'every_payroll', 'every-payroll', '15th_and_30th', 'every_15_and_30', '15_and_30', '15/30', '50/50', 'half', 'split', 'semi-monthly', 'semi_monthly' => 'both',
            default => null,
        };
    }

    private function normalizePayslipRunType(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            '15th', 'first' => '15th',
            '30th', 'second', 'end_of_month', 'eom', 'monthly', 'payroll' => '30th',
            default => null,
        };
    }

    private function sanitizePayslipText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $text = \App\Support\TextSanitizer::clean($text, '') ?? '';
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';

        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, 500);
        }

        return substr($text, 0, 500);
    }

    /**
     * Regular-pay attendance units for finalize payroll and payroll reports, matching the payslip
     * headline row. The detailed payable amount is reported separately in the breakdown.
     *
     * @param  array<string, mixed>  $summary
     */
    public function regularPayAttendanceLabel(array $summary): ?string
    {
        // Fixed semi-monthly: the normalized payslip's own Regular pay line is the number HR sees, so
        // Finalize Payroll and reports must show it verbatim (worked holidays included, no double holidays).
        if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
            foreach (is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [] as $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }
                if (preg_match('/^(\d+(?:\.\d+)?)\s*days?$/i', trim((string) ($line['units'] ?? '')), $matches) === 1 && (float) $matches[1] > 0.0001) {
                    return $this->formatRegularPayPresentDaysUnits((float) $matches[1]);
                }
                break;
            }
        }

        $dailyDays = $this->cleanDailyComputationDays($summary['daily_computation_days'] ?? null);
        $presentDays = $this->resolveRegularPayPresentDaysCount($summary, $dailyDays);
        if ($presentDays !== null && $presentDays > 0) {
            return $this->formatRegularPayPresentDaysUnits($presentDays);
        }

        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? array_values($summary['daily_computation_earning_lines'])
            : [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $label = strtolower(trim((string) ($line['label'] ?? '')));
            if (! str_contains($key, 'regular_pay') && $label !== 'regular pay') {
                continue;
            }

            $units = trim((string) ($line['units'] ?? ''));
            if ($units !== '' && preg_match('/^\d+(?:\.\d+)?\s*days?$/i', $units) === 1) {
                return $this->sanitizePayslipText($units) ?: null;
            }

            return null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function resolveFixedRegularPayHeadlineDayUnitsFromSummary(array $summary): ?float
    {
        if (empty($summary['regular_fixed_semi_monthly_payroll'])) {
            return null;
        }

        if (is_numeric($summary['regular_pay_headline_day_units'] ?? null)) {
            $stored = (float) $summary['regular_pay_headline_day_units'];
            if ($stored > 0.0001) {
                return round($stored, 4);
            }
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : [];
        $scheduledDays = is_numeric($summary['regular_pay_scheduled_day_units'] ?? null)
            ? (float) $summary['regular_pay_scheduled_day_units']
            : (float) max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));

        $lines = is_array($summary['daily_computation_earning_lines'] ?? null)
            ? $summary['daily_computation_earning_lines']
            : [];
        $regularPayDisplayAmount = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
        foreach ($lines as $line) {
            if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                continue;
            }
            $regularPayDisplayAmount = round((float) ($line['display_amount'] ?? $line['amount'] ?? $regularPayDisplayAmount), 2);
            break;
        }

        $paidLeavePremiumAmount = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
        $workedUnits = (float) ($summary['regular_pay_worked_day_units'] ?? 0);
        if ($workedUnits <= 0.0001 && $paidLeavePremiumAmount > 0.0001) {
            $leaveUnits = (float) ($summary['regular_fixed_paid_leave_day_units'] ?? 0);
            if ($leaveUnits <= 0.0001) {
                foreach ($lines as $line) {
                    if (! is_array($line) || ! $this->isFixedSemiMonthlyIncludedPaidLeaveLine($line)) {
                        continue;
                    }
                    $leaveUnits = max($leaveUnits, (float) ($line['metadata']['leave_day_units'] ?? 0));
                }
            }
            $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
            if ($presentUnits > 0.0001 && $leaveUnits > 0.0001) {
                $workedUnits = max(0.0, $presentUnits - $leaveUnits);
            }
        }

        $headline = app(PayrollComputationService::class)->resolveFixedRegularRegularPayHeadlineDayUnits(
            $scheduledDays,
            (float) ($summary['regular_pay_present_day_units'] ?? 0),
            ! empty($summary['regular_fixed_present_day_cap_applied']),
            round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2),
            $regularPayDisplayAmount,
            $paidLeavePremiumAmount,
            $workedUnits
        );

        return $headline['units'] > 0.0001 ? round($headline['units'], 4) : null;
    }

    /**
     * Fixed semi-monthly payslips: headline day units + rest-day base line on older snapshots.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     * @return array<string, mixed>
     */
    private function employmentStatusUsesSeparateRestDayWorkedPayDisplay(array $summary): bool
    {
        return app(PayrollComputationService::class)
            ->usesSeparateRestDayWorkedPayDisplayForEmploymentStatus((string) ($summary['employment_status'] ?? ''));
    }

    private function repairFixedSemiMonthlyPayslipDisplay(array $summary, array $dailyDays, float $dailyRate): array
    {
        $usesFixedRegular = ! empty($summary['regular_fixed_semi_monthly_payroll']);
        $usesSeparateRestDay = $this->employmentStatusUsesSeparateRestDayWorkedPayDisplay($summary);
        if (! $usesFixedRegular && ! $usesSeparateRestDay) {
            return $summary;
        }

        $payrollComputation = app(PayrollComputationService::class);

        if ($usesSeparateRestDay && ! $usesFixedRegular) {
            $lineKey = 'daily_computation_earning_lines';
            $lines = is_array($summary[$lineKey] ?? null) ? array_values($summary[$lineKey]) : [];
            if ($lines !== [] && $dailyDays !== []) {
                $summary[$lineKey] = $payrollComputation->applySeparateRestDayWorkedPayDisplayLines(
                    $lines,
                    $dailyDays,
                    $dailyRate
                );
            }

            return $summary;
        }

        if ($dailyDays !== []) {
            $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
                ? $summary['attendance_pay_breakdown']
                : null;
            if (! is_array($breakdown) || ! array_key_exists('scheduled_days_count', $breakdown)) {
                $summary['attendance_pay_breakdown'] = $payrollComputation
                    ->buildFixedRegularAttendancePayBreakdown($dailyDays, $dailyRate);
            }
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null)
            ? $summary['attendance_pay_breakdown']
            : [];
        $scheduledDays = max(0, (int) ($breakdown['scheduled_days_count'] ?? 0));
        if ($scheduledDays <= 0 && is_numeric($summary['regular_pay_scheduled_day_units'] ?? null)) {
            $scheduledDays = (int) round((float) $summary['regular_pay_scheduled_day_units']);
        }
        if ($scheduledDays > 0) {
            $summary['regular_pay_scheduled_day_units'] = round((float) $scheduledDays, 4);
        }

        $lineKey = 'daily_computation_earning_lines';
        $lines = is_array($summary[$lineKey] ?? null) ? array_values($summary[$lineKey]) : [];
        if ($lines !== [] && $dailyDays !== []) {
            $lines = $payrollComputation->injectFixedRegularRestDayWorkedDisplayLines($lines, $dailyDays, $dailyRate);
        }

        if ($lines !== []) {
            $regularPayDisplayAmount = round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2);
            foreach ($lines as $line) {
                if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                    continue;
                }
                $regularPayDisplayAmount = round((float) ($line['display_amount'] ?? $line['amount'] ?? $regularPayDisplayAmount), 2);
                break;
            }
            $paidLeavePremiumAmount = $this->fixedSemiMonthlyPaidLeavePremiumAmount($summary);
            $workedUnits = (float) ($summary['regular_pay_worked_day_units'] ?? 0);
            if ($workedUnits <= 0.0001 && $paidLeavePremiumAmount > 0.0001) {
                $leaveUnits = (float) ($summary['regular_fixed_paid_leave_day_units'] ?? 0);
                $presentUnits = (float) ($summary['regular_pay_present_day_units'] ?? 0);
                if ($presentUnits > 0.0001 && $leaveUnits > 0.0001) {
                    $workedUnits = max(0.0, $presentUnits - $leaveUnits);
                }
            }
            $headline = $payrollComputation->resolveFixedRegularRegularPayHeadlineDayUnits(
                (float) $scheduledDays,
                (float) ($summary['regular_pay_present_day_units'] ?? 0),
                ! empty($summary['regular_fixed_present_day_cap_applied']),
                round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? $summary['semi_monthly_basic_salary'] ?? 0), 2),
                $regularPayDisplayAmount,
                $paidLeavePremiumAmount,
                $workedUnits
            );
            if ($headline['units'] > 0.0001) {
                $summary['regular_pay_headline_day_units'] = round($headline['units'], 4);
                $summary['regular_pay_units_basis'] = $headline['basis'];
                $unitsLabel = $this->formatRegularPayPresentDaysUnits($headline['units']);
                foreach ($lines as $idx => $line) {
                    if (! is_array($line) || ! $this->isRegularPayLine($line)) {
                        continue;
                    }
                    $lines[$idx]['units'] = $unitsLabel;
                    $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
                    $metadata['regular_pay_units_basis'] = $headline['basis'];
                    $metadata['scheduled_regular_day_units'] = $scheduledDays;
                    $lines[$idx]['metadata'] = $metadata;
                }
            }
        }

        if ($lines !== []) {
            $summary[$lineKey] = $lines;
        }

        return $summary;
    }

    /**
     * Present-day count for regular-pay display decisions only — not used for payroll amounts.
     * Clocked half-day classifications count as 0.5 day. Every other clocked regular-pay day,
     * including late and undertime days, counts as one present day. Qualified unworked regular
     * and special holidays also count here so the Regular pay headline matches report attendance.
     * The payable amount remains minute-based in the detailed breakdown.
     * Leave-only halfdays (no attendance regular_pay) are excluded.
     *
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $dailyDays
     */
    private function resolveRegularPayPresentDaysCount(array $summary, array $dailyDays = []): ?float
    {
        if (! empty($summary['regular_fixed_semi_monthly_payroll'])) {
            // Fixed semi-monthly present/scheduled units already count unworked holidays as present
            // days (same number as the payslip Regular pay line); adding them again shows 15 of 14.
            $headlineUnits = $this->resolveFixedRegularPayHeadlineDayUnitsFromSummary($summary);
            if ($headlineUnits !== null && $headlineUnits > 0.0001) {
                return round($headlineUnits, 4);
            }
        }

        if ($dailyDays !== []) {
            $units = 0.0;
            foreach ($dailyDays as $day) {
                if (! is_array($day)) {
                    continue;
                }

                $dayIsRest = (bool) ($day['is_rest_day'] ?? false);
                $attendanceRegularMinutes = $this->attendanceBackedRegularPayMinutes($day);
                if ($dayIsRest) {
                    if ($this->employmentStatusUsesSeparateRestDayWorkedPayDisplay($summary)) {
                        continue;
                    }
                    $status = strtolower(trim((string) ($day['status'] ?? '')));
                    if ($attendanceRegularMinutes <= 0 && $status === 'worked') {
                        $attendanceRegularMinutes = (int) (($day['regular_day_minutes'] ?? 0) + ($day['regular_night_minutes'] ?? 0));
                    }
                    if ($attendanceRegularMinutes > 0) {
                        $units += 1.0;
                    }

                    continue;
                }

                $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
                // Special holiday work is paid entirely on its holiday line. A worked regular
                // holiday, however, has a paid 1.00x regular_pay component plus its premium.
                // Only the former must be excluded from the Regular pay headline.
                if ($attendanceRegularMinutes <= 0 && $holidayPremiumPay > 0.0001) {
                    continue;
                }

                $status = strtolower(trim((string) ($day['status'] ?? '')));
                if ($attendanceRegularMinutes <= 0 && $status === 'worked') {
                    $attendanceRegularMinutes = (int) (($day['regular_day_minutes'] ?? 0) + ($day['regular_night_minutes'] ?? 0));
                }
                if ($attendanceRegularMinutes <= 0) {
                    continue;
                }

                $tardinessStatus = strtolower(trim((string) ($day['tardiness_status'] ?? '')));
                if (! empty($day['completed_half_day'])) {
                    // Completed half-day pair: counted as a full scheduled day here; the
                    // half-day shortfall is carried by the Half Day reduction row.
                    $units += 1.0;
                    continue;
                }
                if ($status === 'halfday' || $tardinessStatus === 'half_day') {
                    $units += 0.5;
                    continue;
                }

                // Late and undertime reduce the minute-based payable amount only. They do not
                // turn a clocked workday into a fractional Regular pay day in the headline.
                $units += 1.0;
            }

            if ($units > 0.0001) {
                $units += $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
                $units += $this->resolveWorkedHolidayPresentDayUnitsFromSummary($summary);

                return round($units, 4);
            }
        }

        $ads = is_array($summary['attendance_display_summary'] ?? null)
            ? $summary['attendance_display_summary']
            : null;
        if ($ads !== null) {
            $unworkedHolidayDays = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
            $workedHolidayDays = $this->resolveWorkedHolidayPresentDayUnitsFromSummary($summary);
            $extraHolidayDays = $unworkedHolidayDays + $workedHolidayDays;
            $workingDays = (float) ($ads['working_days_count'] ?? 0);
            if ($workingDays > 0.0001) {
                return round($workingDays + $extraHolidayDays, 4);
            }

            $presenceDays = (float) ($ads['presence_days_count'] ?? 0);
            if ($presenceDays > 0.0001) {
                return round($presenceDays + $extraHolidayDays, 4);
            }
        }

        $unworkedHolidayDays = $this->resolveUnworkedHolidayPresentDayUnitsFromSummary($summary);
        $workedHolidayDays = $this->resolveWorkedHolidayPresentDayUnitsFromSummary($summary);
        $extraHolidayDays = $unworkedHolidayDays + $workedHolidayDays;
        if ($extraHolidayDays > 0.0001) {
            return round($extraHolidayDays, 4);
        }

        return null;
    }

    /**
     * Display-only day units from unworked holiday earning lines (regular or special).
     *
     * @param  array<string, mixed>  $summary
     */
    private function resolveUnworkedHolidayPresentDayUnitsFromSummary(array $summary): float
    {
        $probationaryHolidayAbsenceMode = $this->summaryUsesProbationaryUnworkedHolidayAbsenceRules($summary);

        if (is_numeric($summary['unworked_holiday_present_day_units'] ?? null)) {
            $stored = round(max(0.0, (float) $summary['unworked_holiday_present_day_units']), 4);
            // Probationary snapshots often store 0 even when policy-qualified regular holidays paid;
            // only trust a positive stored value, otherwise re-derive from lines/days.
            if (! $probationaryHolidayAbsenceMode || $stored > 0.0001) {
                return $stored;
            }
        }

        $units = 0.0;
        foreach (is_array($summary['daily_computation_earning_lines'] ?? null)
            ? $summary['daily_computation_earning_lines']
            : [] as $line) {
            if (! is_array($line) || ! $this->isUnworkedHolidayPayLine($line)) {
                continue;
            }
            if ($probationaryHolidayAbsenceMode && $this->isUnworkedSpecialHolidayPayLine($line)) {
                continue;
            }
            $units += $this->holidayLinePresentDayUnits($line);
        }

        if ($units <= 0.0001) {
            $dailyDays = $this->cleanDailyComputationDays($summary['daily_computation_days'] ?? null);
            foreach ($dailyDays as $day) {
                if (is_array($day) && $this->isUnworkedHolidayDay($day, $summary)) {
                    $units += 1.0;
                }
            }
        }

        return round(max(0.0, $units), 4);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function holidayLinePresentDayUnits(array $line): float
    {
        $unitsStr = trim((string) ($line['units'] ?? ''));
        if ($unitsStr !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*days?$/i', $unitsStr, $matches) === 1) {
            return max(0.0, (float) $matches[1]);
        }

        $minutes = is_numeric($line['minutes_worked'] ?? null) ? (int) round((float) $line['minutes_worked']) : null;
        if ($minutes !== null && $minutes > 0) {
            return max(0.0, round($minutes / (8 * 60), 4));
        }

        return 1.0;
    }

    /**
     * Attendance-backed regular minutes from the day breakdown (excludes paid leave minutes).
     *
     * @param  array<string, mixed>  $day
     */
    private function attendanceBackedRegularPayMinutes(array $day): int
    {
        $minutes = 0;
        foreach ((array) ($day['breakdown'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                continue;
            }
            if ((float) ($entry['amount'] ?? 0) <= 0.0001) {
                continue;
            }
            $minutes += max(0, (int) ($entry['minutes'] ?? 0));
        }

        return $minutes;
    }

    /**
     * @param  array<string, mixed>  $day
     */
    private function attendanceBackedRegularPayAmount(array $day): float
    {
        $amount = max(0.0, (float) ($day['regular_pay'] ?? 0));
        foreach ((array) ($day['breakdown'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                continue;
            }
            $amount = max($amount, max(0.0, (float) ($entry['amount'] ?? 0)));
        }

        return round($amount, 2);
    }

    private function formatRegularPayPresentDaysUnits(?float $days): ?string
    {
        if ($days === null || $days <= 0.0001) {
            return null;
        }

        return $this->formatAttendanceDayCount($days);
    }

    /**
     * Convert minutes to "X days, Y hrs Z mins" using 8 hours/day.
     * Regular pay intentionally keeps zero segments visible (for example, "0 days, 1 hr 42 mins").
     */
    private function formatPayslipUnitsFromMinutes(?int $minutesWorked): ?string
    {
        if ($minutesWorked === null || $minutesWorked <= 0) {
            return null;
        }
        $minutesPerDay = 8 * 60;
        $days = intdiv($minutesWorked, $minutesPerDay);
        $remaining = $minutesWorked % $minutesPerDay;
        $hours = intdiv($remaining, 60);
        $minutes = $remaining % 60;

        $dayPart = $days.' '.($days === 1 ? 'day' : 'days');
        $hourPart = $hours.' '.($hours === 1 ? 'hr' : 'hrs');
        $minutePart = $minutes.' '.($minutes === 1 ? 'min' : 'mins');

        return $dayPart.', '.$hourPart.' '.$minutePart;
    }

    private function formatDurationUnitsFromMinutes(?int $minutesWorked): ?string
    {
        if ($minutesWorked === null || $minutesWorked <= 0) {
            return null;
        }

        $hours = (int) floor($minutesWorked / 60);
        $minutes = $minutesWorked % 60;
        $minLabel = $minutes === 1 ? 'min' : 'mins';
        $timePart = null;
        if ($hours > 0 && $minutes > 0) {
            $timePart = $hours.' '.($hours === 1 ? 'hr' : 'hrs').' '.$minutes.' '.$minLabel;
        } elseif ($hours > 0) {
            $timePart = $hours.' '.($hours === 1 ? 'hr' : 'hrs');
        } elseif ($minutes > 0) {
            $timePart = $minutes.' '.$minLabel;
        }

        return $timePart;
    }

    /**
     * Unified minute-based formatter for both preview payload and PDF snapshot normalization.
     *
     * All unit display and amount computation is based on **total minutes** to avoid
     * floating-point errors from hours-based arithmetic.
     *
     * Rules:
     * - Units: integer arithmetic only → "X hr(s) Y min(s)" (uses {@see formatPayslipUnitsFromMinutes}
     *   for regular-pay lines where day-split display is appropriate).
     * - Amount: `round((totalMinutes / 60) * hourlyRate, 2)` — single rounding at the end.
     *
     * @return array{units: ?string, amount: ?float}
     */
    private function formatUnitsAndAmount(?int $totalMinutes, ?float $hourlyRate): array
    {
        if ($totalMinutes === null || $totalMinutes <= 0) {
            return ['units' => null, 'amount' => null];
        }

        $hours = (int) floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;

        $unitString = '';
        if ($hours > 0) {
            $unitString .= $hours.' '.($hours > 1 ? 'hrs' : 'hr').' ';
        }
        if ($minutes > 0) {
            $unitString .= $minutes.' '.($minutes > 1 ? 'mins' : 'min');
        }
        $units = trim($unitString) ?: '0 mins';

        if ($hourlyRate === null || ! is_finite($hourlyRate) || $hourlyRate <= 0) {
            return ['units' => $units, 'amount' => null];
        }

        $amount = round(($totalMinutes / 60.0) * $hourlyRate, 2);

        return [
            'units' => $this->formatDurationUnitsFromMinutes($totalMinutes) ?? $units,
            'amount' => $amount,
        ];
    }

    /**
     * Parse legacy unit strings into total minutes.
     *
     * Supported formats:
     *  - "1.2 days" → 1.2 × 8 × 60 = 576 minutes
     *  - "1.70 hrs" / "1.70 hr" → 1.70 × 60 = 102 minutes (decimal hours)
     *  - "2 hrs 30 mins" / "2 hr 30 min" → 2×60 + 30 = 150 minutes
     *  - "45 mins" / "45 min" → 45 minutes
     *  - "3 hrs" / "3 hr" → 180 minutes
     */
    private function parseLegacyUnitsToMinutes(string $units): ?int
    {
        $raw = trim($units);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d+(?:\.\d+)?)\s*days?$/i', $raw, $m)) {
            $days = (float) $m[1];

            return $days > 0 ? (int) round($days * 8 * 60) : null;
        }

        $hours = 0;
        $mins = 0;
        $matched = false;
        // Match decimal hours (e.g., "1.70 hrs", "2.5 hr")
        if (preg_match('/(\d+(?:\.\d+)?)\s*hrs?/i', $raw, $hm)) {
            $hours = (float) $hm[1];
            $matched = true;
        }
        if (preg_match('/(\d+)\s*mins?/i', $raw, $mm)) {
            $mins = (int) $mm[1];
            $matched = true;
        }
        if ($matched) {
            // Convert decimal hours to minutes: round(hours * 60) + mins
            $total = (int) round($hours * 60) + $mins;

            return $total > 0 ? $total : null;
        }

        return null;
    }

    /** Max rows logged per table array (full structure); larger lists log head/tail only. */
    private const MPDF_TABLE_LOG_MAX_ROWS = 200;

    /**
     * Log normalized table payloads and PHP index shape immediately before mPDF::WriteHTML.
     *
     * @param  array<string, mixed>  $normalizedSnapshot  Output of {@see normalizeSnapshotForPayslipPdf()}
     */
    private function logPayslipTableArraysBeforeWriteHtml(
        Payslip $payslip,
        User $employee,
        array $normalizedSnapshot,
        string $stage,
        int $sanitizedHtmlBytes
    ): void {
        $summary = is_array($normalizedSnapshot['summary'] ?? null) ? $normalizedSnapshot['summary'] : [];

        $earn = is_array($summary['payslip_earning_lines'] ?? null) ? $summary['payslip_earning_lines'] : [];
        $ded = is_array($summary['payslip_deduction_lines'] ?? null) ? $summary['payslip_deduction_lines'] : [];

        $daily = is_array($summary['daily_computation_earning_lines'] ?? null) ? $summary['daily_computation_earning_lines'] : [];
        $customDed = is_array($summary['payslip_custom_deduction_lines'] ?? null) ? $summary['payslip_custom_deduction_lines'] : [];
        $holiday = is_array($summary['holiday_premium_breakdown'] ?? null) ? $summary['holiday_premium_breakdown'] : [];

        Log::info('Payslip PDF: table data structure immediately before mPDF WriteHTML', [
            'stage' => $stage,
            'payslip_id' => $payslip->id,
            'user_id' => $employee->id,
            'sanitized_html_bytes' => $sanitizedHtmlBytes,
            'summary_keys' => array_keys($summary),
            'payslip_earning_lines' => $this->tableArrayPayloadForLog($earn),
            'payslip_deduction_lines' => $this->tableArrayPayloadForLog($ded),
            'payslip_earning_lines_index' => $this->listIndexDiagnostics($earn),
            'payslip_deduction_lines_index' => $this->listIndexDiagnostics($ded),
            'daily_computation_earning_lines' => $this->tableArrayPayloadForLog($daily),
            'daily_computation_earning_lines_index' => $this->listIndexDiagnostics($daily),
            'payslip_custom_deduction_lines' => $this->tableArrayPayloadForLog($customDed),
            'payslip_custom_deduction_lines_index' => $this->listIndexDiagnostics($customDed),
            'holiday_premium_breakdown' => $this->tableArrayPayloadForLog($holiday),
            'holiday_premium_breakdown_index' => $this->listIndexDiagnostics($holiday),
            'payslip_earning_lines_json' => $this->jsonEncodeForMpdfLog($earn),
            'payslip_deduction_lines_json' => $this->jsonEncodeForMpdfLog($ded),
            'daily_computation_earning_lines_json' => $this->jsonEncodeForMpdfLog($daily),
            'payslip_custom_deduction_lines_json' => $this->jsonEncodeForMpdfLog($customDed),
            'holiday_premium_breakdown_json' => $this->jsonEncodeForMpdfLog($holiday),
        ]);
    }

    /**
     * @param  list<mixed>|array<int|string, mixed>  $list
     * @return array<string, mixed>
     */
    private function tableArrayPayloadForLog(array $list): array
    {
        $n = count($list);
        if ($n === 0) {
            return ['row_count' => 0, 'rows' => []];
        }
        if ($n <= self::MPDF_TABLE_LOG_MAX_ROWS) {
            return ['row_count' => $n, 'rows' => array_values($list)];
        }

        return [
            'row_count' => $n,
            'truncated_for_log' => true,
            'max_rows_logged' => self::MPDF_TABLE_LOG_MAX_ROWS,
            'head' => array_values(array_slice($list, 0, min(100, $n), true)),
            'tail' => array_values(array_slice($list, -20, null, true)),
        ];
    }

    /**
     * Compact JSON for grep-friendly logs (invalid UTF-8 replaced).
     *
     * @param  array<int|string, mixed>  $list
     */
    private function jsonEncodeForMpdfLog(array $list): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $n = count($list);
        try {
            if ($n > self::MPDF_TABLE_LOG_MAX_ROWS) {
                $payload = [
                    '_truncated' => true,
                    'row_count' => $n,
                    'rows_preview' => array_values(array_slice($list, 0, self::MPDF_TABLE_LOG_MAX_ROWS, true)),
                ];
                $json = json_encode($payload, $flags);
            } else {
                $json = json_encode(array_values($list), $flags);
            }
        } catch (\Throwable) {
            return '{"error":"json_encode_failed"}';
        }

        return is_string($json) ? $json : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function listIndexDiagnostics(mixed $list): array
    {
        if (! is_array($list)) {
            return ['valid' => false, 'type' => gettype($list)];
        }
        $keys = array_keys($list);
        $n = count($keys);
        if ($n === 0) {
            return [
                'valid' => true,
                'row_count' => 0,
                'sequential_zero_based' => true,
                'array_is_list' => array_is_list($list),
            ];
        }
        $expected = range(0, $n - 1);

        return [
            'valid' => true,
            'row_count' => $n,
            'min_key' => min($keys),
            'max_key' => max($keys),
            'sequential_zero_based' => $keys === $expected,
            'array_is_list' => array_is_list($list),
            'first_keys' => array_slice($keys, 0, min(8, $n)),
            'last_keys' => array_slice($keys, max(0, $n - 8)),
        ];
    }

    /**
     * @param  array<string, mixed>  $normalizedSnapshot
     */
    private function logPayslipPdfContext(Payslip $payslip, User $employee, array $normalizedSnapshot, string $stage): void
    {
        $summary = is_array($normalizedSnapshot['summary'] ?? null) ? $normalizedSnapshot['summary'] : [];
        $lineCounts = [
            'payslip_earning_lines' => count($summary['payslip_earning_lines'] ?? []),
            'daily_computation_earning_lines' => count($summary['daily_computation_earning_lines'] ?? []),
            'payslip_deduction_lines' => count($summary['payslip_deduction_lines'] ?? []),
            'payslip_custom_deduction_lines' => count($summary['payslip_custom_deduction_lines'] ?? []),
            'holiday_premium_breakdown' => count($summary['holiday_premium_breakdown'] ?? []),
            'attendance_display_lines' => count(is_array(data_get($summary, 'attendance_display_summary.lines')) ? $summary['attendance_display_summary']['lines'] : []),
        ];
        Log::info('Payslip PDF: normalized snapshot for mPDF', [
            'stage' => $stage,
            'payslip_id' => $payslip->id,
            'payslip_exists' => $payslip->exists,
            'user_id' => $employee->id,
            'company_id' => $payslip->company_id ?? $employee->company_id,
            'pay_period_start' => $payslip->pay_period_start,
            'pay_period_end' => $payslip->pay_period_end,
            'line_counts' => $lineCounts,
            'summary_top_level_keys' => array_keys($summary),
        ]);
    }

    /**
     * @param  array<string, mixed>  $normalizedSnapshot
     */
    private function logPayslipMpdfFailure(Payslip $payslip, User $employee, array $normalizedSnapshot, Throwable $e, string $stage): void
    {
        $summary = is_array($normalizedSnapshot['summary'] ?? null) ? $normalizedSnapshot['summary'] : [];
        $sample = static function (string $key) use ($summary): ?array {
            $list = $summary[$key] ?? [];
            if (! is_array($list) || $list === []) {
                return null;
            }
            $first = $list[0] ?? null;

            return is_array($first) ? array_keys($first) : null;
        };
        Log::error('Payslip PDF: mPDF WriteHTML failed', [
            'stage' => $stage,
            'payslip_id' => $payslip->id,
            'user_id' => $employee->id,
            'exception' => $e->getMessage(),
            'exception_class' => $e::class,
            'line_counts' => [
                'payslip_earning_lines' => count($summary['payslip_earning_lines'] ?? []),
                'daily_computation_earning_lines' => count($summary['daily_computation_earning_lines'] ?? []),
                'payslip_deduction_lines' => count($summary['payslip_deduction_lines'] ?? []),
                'payslip_custom_deduction_lines' => count($summary['payslip_custom_deduction_lines'] ?? []),
                'holiday_premium_breakdown' => count($summary['holiday_premium_breakdown'] ?? []),
            ],
            'index_diagnostics' => [
                'payslip_earning_lines' => $this->listIndexDiagnostics($summary['payslip_earning_lines'] ?? []),
                'daily_computation_earning_lines' => $this->listIndexDiagnostics($summary['daily_computation_earning_lines'] ?? []),
                'payslip_deduction_lines' => $this->listIndexDiagnostics($summary['payslip_deduction_lines'] ?? []),
                'payslip_custom_deduction_lines' => $this->listIndexDiagnostics($summary['payslip_custom_deduction_lines'] ?? []),
                'holiday_premium_breakdown' => $this->listIndexDiagnostics($summary['holiday_premium_breakdown'] ?? []),
            ],
            'first_row_keys' => array_filter([
                'payslip_earning_lines' => $sample('payslip_earning_lines'),
                'daily_computation_earning_lines' => $sample('daily_computation_earning_lines'),
                'payslip_deduction_lines' => $sample('payslip_deduction_lines'),
                'payslip_custom_deduction_lines' => $sample('payslip_custom_deduction_lines'),
                'holiday_premium_breakdown' => $sample('holiday_premium_breakdown'),
            ]),
        ]);
    }

    private function randomPdfPassword(): string
    {
        try {
            return bin2hex(random_bytes(4));
        } catch (Throwable) {
            return (string) random_int(10000000, 99999999);
        }
    }

    /**
     * Encrypt an existing PDF on disk using FPDI + TCPDF (user password).
     */
    private function applyPdfPassword(string $absolutePath, string $userPassword): void
    {
        $pdf = new Fpdi;
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pageCount = $pdf->setSourceFile($absolutePath);
        for ($i = 1; $i <= $pageCount; $i++) {
            $pdf->AddPage();
            $tpl = $pdf->importPage($i);
            $pdf->useTemplate($tpl);
        }
        $pdf->SetProtection(['print', 'copy'], $userPassword, null, 0, null);
        $pdf->Output($absolutePath, 'F');
    }

    /**
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon, 2: array<string, mixed>|null, 3: ?PayCycle}
     */
    private function resolveComputationContext(User $user, array $validated): array
    {
        // UI contract:
        // - `use_company_default=true` means "force the configured company default pay cycle" (ignore employee overrides).
        // - `reference_date` is treated as the *actual pay date* when provided.
        //
        // Pay date rule (PH semi-monthly, any year):
        //   - Cut-off 11–25 → pay date = last calendar day of the month (30, 31, or 28/29 for Feb)
        //   - Cut-off 26–10 → pay date = 15th of the month containing the cut-off end
        //   - Weekend adjustment: Saturday/Sunday → previous Friday
        $useCompanyDefault = (bool) ($validated['use_company_default'] ?? false);

        if (! empty($validated['from_date']) && ! empty($validated['to_date'])) {
            $from = Carbon::parse($validated['from_date'])->startOfDay();
            $to = Carbon::parse($validated['to_date'])->endOfDay();
            $toStartOfDay = $to->copy()->startOfDay();

            $cycle = ! empty($validated['pay_cycle_id'])
                ? PayCycle::query()->find((int) $validated['pay_cycle_id'])
                : ($useCompanyDefault ? $this->payCycleService->resolveCompanyDefaultForUser($user) : $this->payCycleService->resolveForUser($user));

            $referenceDate = $validated['reference_date'] ?? null;

            if (! empty($referenceDate)) {
                // Explicit pay date provided — honour it with weekend adjustment only.
                $payDateRaw = Carbon::parse((string) $referenceDate, $this->payCycleService->timezone())->startOfDay();
                $weekendRule = $cycle
                    ? (string) data_get($cycle->metadata, 'weekend_adjustment_rule', PayCycle::WEEKEND_ADJUST_PREVIOUS_FRIDAY)
                    : PayCycle::WEEKEND_ADJUST_PREVIOUS_FRIDAY;
                $payDate = app(\App\Services\PayrollCalculatorService::class)->adjustForWeekend($payDateRaw, $weekendRule);

                $weekendAdjusted = ! $payDate->isSameDay($payDateRaw);
                $validated['reference_date'] = $payDate->toDateString();

                return [$from, $to, $this->buildCustomPeriodPreview($from, $toStartOfDay, $payDate, $weekendAdjusted), $cycle];
            }

            // No explicit pay date — derive it from the cut-off window.
            // Only use template logic when an explicit pay_cycle_id was selected by the user.
            // Otherwise, always use the canonical PH semi-monthly rule (15th / last day of month).
            if ($cycle && ! empty($validated['pay_cycle_id'])) {
                $cyclePreview = $this->payCycleService->buildCyclePreview($cycle, $validated['to_date'] ?? $validated['from_date']);
                $payDateRawStr = $cyclePreview['pay_date'] ?? $toStartOfDay->toDateString();
                $payDateRaw = Carbon::parse((string) $payDateRawStr, $this->payCycleService->timezone())->startOfDay();
                $weekendRule = (string) data_get($cycle->metadata, 'weekend_adjustment_rule', PayCycle::WEEKEND_ADJUST_PREVIOUS_FRIDAY);
                $payDate = app(\App\Services\PayrollCalculatorService::class)->adjustForWeekend($payDateRaw, $weekendRule);
            } else {
                $computed = $this->payCycleService->computePayDateForPeriod($from, $toStartOfDay);
                $payDate = $computed['pay_date'];
            }

            // Determine weekend adjustment by comparing against the unadjusted canonical pay date.
            $segment = $this->payCycleService->inferSemiMonthSegment($from, $toStartOfDay);
            $unadjustedPayDate = $segment === 'first'
                ? $toStartOfDay->copy()->startOfMonth()->day(15)->startOfDay()
                : $toStartOfDay->copy()->endOfMonth()->startOfDay();
            $weekendAdjusted = ! $payDate->isSameDay($unadjustedPayDate);
            $validated['reference_date'] = $payDate->toDateString();

            return [$from, $to, $this->buildCustomPeriodPreview($from, $toStartOfDay, $payDate, $weekendAdjusted), $cycle];
        }

        $referenceDate = (string) ($validated['reference_date'] ?? now()->toDateString());

        $cycle = ! empty($validated['pay_cycle_id'])
            ? PayCycle::query()->find((int) $validated['pay_cycle_id'])
            : ($useCompanyDefault ? $this->payCycleService->resolveCompanyDefaultForUser($user) : $this->payCycleService->resolveForUser($user));

        if ($cycle) {
            $preview = ! empty($validated['reference_date'])
                ? $this->payCycleService->buildCyclePreviewFromPayDate($cycle, $referenceDate)
                : $this->payCycleService->buildCyclePreview($cycle, $referenceDate);
            $from = Carbon::parse($preview['cut_off_start_date'] ?? $referenceDate)->startOfDay();
            $to = Carbon::parse($preview['cut_off_end_date'] ?? $referenceDate)->endOfDay();

            return [$from, $to, $preview, $cycle];
        }

        // Fallback: canonical PH company default rule (15th / last day of month + weekend adjustment).
        $preview = $this->payCycleService->buildCompanyDefaultPreviewFromPayDate($referenceDate);
        $from = Carbon::parse($preview['cut_off_start_date'])->startOfDay();
        $to = Carbon::parse($preview['cut_off_end_date'])->endOfDay();

        return [$from, $to, $preview, null];
    }

    /**
     * Build a preview array for custom from/to dates (shared by explicit and derived pay date paths).
     */
    private function buildCustomPeriodPreview(Carbon $from, Carbon $to, Carbon $payDate, bool $weekendAdjusted): array
    {
        return [
            'cut_off_start_date' => $from->toDateString(),
            'cut_off_end_date' => $to->toDateString(),
            'pay_date' => $payDate->toDateString(),
            'reference_date' => $payDate->toDateString(),
            'cycle_label' => sprintf(
                '%s %s, %s – %s %s, %s',
                $from->format('F'), $from->format('j'), $from->format('Y'),
                $to->format('F'), $to->format('j'), $to->format('Y')
            ),
            'weekend_adjusted' => $weekendAdjusted,
            'weekend_adjustment_note' => $weekendAdjusted
                ? 'Weekend adjustment applied: pay dates landing on Saturday or Sunday move to the previous Friday.'
                : null,
        ];
    }

    /**
     * Exposes the same pay-cycle / cut-off window resolution as payslip PDF generation for finalize payroll and previews.
     *
     * @param  array<string, mixed>  $periodInput  from_date, to_date, pay_cycle_id?, reference_date?
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon, 2: array<string, mixed>|null, 3: ?PayCycle}
     */
    public function resolveComputationWindow(User $user, array $periodInput): array
    {
        return $this->resolveComputationContext($user, $periodInput);
    }

    /**
     * Employee IDs matching the same scope as bulk payslip generation for this batch run.
     *
     * @return list<int>
     */
    public function employeeIdsForBatchScope(PayrollBatchRun $run): array
    {
        $payrollModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        $q = $this->payrollEligibility->query(
            $run->company_id ? (int) $run->company_id : null,
            $run->branch_id ? (int) $run->branch_id : null,
            $run->department_id ? (int) $run->department_id : null,
            $run->pay_period_start,
            $run->pay_period_end,
            null,
            $this->dataScopeService,
            $payrollModule
        );
        if ($run->employee_id) {
            $q->where('users.id', (int) $run->employee_id);
        }
        $this->payrollEligibility->applyConsultantStatusFilter($q, $run->employee_status_filter);

        return $q->orderByLastName()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Restrict queries to the active payslip row per employee (non-voided, current period slot).
     */
    public function applyActivePayslipScope(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->where('period_slot', 0)
            ->where('status', '!=', Payslip::STATUS_VOIDED)
            ->whereNull('voided_at');
    }

    /**
     * Latest payslip id per user for the given scoped query (one row per employee).
     *
     * @return list<int>
     */
    public function latestUniquePayslipIdsForQuery(\Illuminate\Database\Eloquent\Builder $baseQuery): array
    {
        return $this->applyActivePayslipScope(clone $baseQuery)
            ->selectRaw('MAX(id) as id')
            ->groupBy('user_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Payslip rows to display for one payroll batch run (list UI, batch status, bulk actions).
     */
    public function payslipDisplayQueryForBatch(PayrollBatchRun $run): \Illuminate\Database\Eloquent\Builder
    {
        $expectedModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        $batchStatus = (string) $run->status;

        $query = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->where('payroll_module', $expectedModule);

        if ($batchStatus === PayrollBatchRun::STATUS_VOIDED) {
            return $query
                ->where('status', Payslip::STATUS_VOIDED)
                ->whereNotNull('voided_at');
        }

        if ($batchStatus === PayrollBatchRun::STATUS_FINALIZED) {
            return $query
                ->whereIn('status', Payslip::lockingStatuses())
                ->where('period_slot', 0)
                ->whereNull('voided_at');
        }

        return $query
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->where('period_slot', 0)
            ->whereNull('voided_at');
    }

    /**
     * @return list<int>
     */
    public function payslipDisplayIdsForBatch(PayrollBatchRun $run): array
    {
        if ((string) $run->status === PayrollBatchRun::STATUS_VOIDED) {
            return Payslip::query()
                ->where('payroll_batch_run_id', (int) $run->id)
                ->where('status', Payslip::STATUS_VOIDED)
                ->orderByDesc('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        $this->attachMatchingPayslipsToBatchRun($run);

        return $this->latestUniquePayslipIdsForQuery(
            $this->batchLinkedPayslipQuery(
                $run,
                (string) $run->status === PayrollBatchRun::STATUS_FINALIZED
                    ? Payslip::lockingStatuses()
                    : $this->draftSnapshotStatuses()
            )
        );
    }

    /**
     * Payslip rows already linked to a payroll batch run (one source of truth for finalize/send/download).
     *
     * @param  list<string>|string|null  $statuses
     */
    public function batchLinkedPayslipQuery(PayrollBatchRun $run, array|string|null $statuses = null): \Illuminate\Database\Eloquent\Builder
    {
        $expectedModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        if ($statuses === null) {
            $statuses = (string) $run->status === PayrollBatchRun::STATUS_FINALIZED
                ? Payslip::lockingStatuses()
                : $this->draftSnapshotStatuses();
        } elseif (is_string($statuses)) {
            $statuses = [$statuses];
        }

        $query = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->where('payroll_module', $expectedModule)
            ->whereNull('voided_at')
            ->where('period_slot', 0)
            ->whereIn('status', $statuses);

        if ($run->pay_period_start !== null) {
            $query->whereDate('pay_period_start', $run->pay_period_start->toDateString());
        }
        if ($run->pay_period_end !== null) {
            $query->whereDate('pay_period_end', $run->pay_period_end->toDateString());
        }
        if ($run->employee_id !== null) {
            $query->where('user_id', (int) $run->employee_id);
        }

        return $query;
    }

    /**
     * Cheap ID-only lookup for "Bulk Send Payslips".
     *
     * Avoids {@see aggregateForBatchRun()} because delivery does not need gross/net totals,
     * snapshot hydration, or frozen-line recalculation. It only needs the latest published
     * payslip row per employee for the finalized batch.
     *
     * @return list<int>
     */
    public function finalizedBatchPayslipIdsForDelivery(PayrollBatchRun $run): array
    {
        $this->attachMatchingPayslipsToBatchRun($run);

        return $this->latestUniquePayslipIdsForQuery(
            $this->batchLinkedPayslipQuery($run, Payslip::lockingStatuses())
        );
    }

    /**
     * @return array{total_gross: float, total_deductions: float, total_net: float, employee_count: int}
     */
    public function sumUniquePayslipsByIds(array $payslipIds): array
    {
        if ($payslipIds === []) {
            return [
                'total_gross' => 0.0,
                'total_deductions' => 0.0,
                'total_net' => 0.0,
                'employee_count' => 0,
            ];
        }

        $rows = Payslip::query()
            ->whereIn('id', $payslipIds)
            ->with(['employee:id,employee_code'])
            ->get(['id', 'user_id', 'gross_pay', 'total_deductions', 'net_pay', 'snapshot', 'status']);

        $gross = 0.0;
        $deductions = 0.0;
        $net = 0.0;
        $locking = Payslip::lockingStatuses();
        foreach ($rows as $row) {
            if (in_array((string) $row->status, $locking, true)) {
                $gross += round((float) $row->gross_pay, 2);
                $deductions += round((float) $row->total_deductions, 2);
                $net += round((float) $row->net_pay, 2);
                continue;
            }
            $snapshotRaw = $row->snapshot;
            $snapshot = is_array($snapshotRaw)
                ? $snapshotRaw
                : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
            if (! is_array($snapshot)) {
                $snapshot = [];
            }
            $totals = $this->payslipDisplayTotalsFromSnapshot($snapshot);
            $gross += $totals['gross_pay'];
            $deductions += $totals['total_deductions'];
            $net += $totals['net_pay'];
        }

        return [
            'total_gross' => round($gross, 2),
            'total_deductions' => round($deductions, 2),
            'total_net' => round($net, 2),
            'employee_count' => $rows->count(),
        ];
    }

    /**
     * Payslip totals for rows belonging to this batch scope (company/branch/dept + pay window).
     *
     * Queries payslips linked to the batch run. Draft rows are limited to the current
     * eligibility scope; finalized rows include every linked payslip (immutable snapshot).
     * Totals use one row per employee (latest active payslip id) to avoid duplicate SUM inflation.
     *
     * @return array{payslip_count: int, total_net_pay: float, generated_at: ?\Carbon\Carbon, finalized_count: int, payslip_ids: list<int>, company_id: ?int, total_gross_pay: float, total_deductions: float}
     */
    public function aggregateForBatchRun(
        PayrollBatchRun $run,
        bool $recomputeDraftTotals = false,
        bool $syncMissingEligibleEmployees = true,
    ): array {
        if ($recomputeDraftTotals) {
            $live = $this->aggregateLiveDraftForBatchRun($run);
            if (is_array($live)) {
                return $live;
            }
        }

        $this->cleanupStaleBatchModulePayslips($run);
        if ($syncMissingEligibleEmployees && (string) $run->status === PayrollBatchRun::STATUS_DRAFT) {
            $this->syncMissingEligibleEmployeesToDraftBatch($run);
        } else {
            $this->attachMatchingPayslipsToBatchRun($run);
        }

        $eligibleEmployeeIds = $this->employeeIdsForBatchScope($run);
        $isFinalizedBatch = (string) $run->status === PayrollBatchRun::STATUS_FINALIZED;

        $q = $this->batchLinkedPayslipQuery(
            $run,
            $isFinalizedBatch ? Payslip::lockingStatuses() : $this->draftSnapshotStatuses()
        );
        // Finalized batches are immutable: sum every linked payslip, not today's eligibility scope.
        if (! $isFinalizedBatch) {
            if ($eligibleEmployeeIds !== []) {
                $q->whereIn('user_id', $eligibleEmployeeIds);
            } else {
                $q->whereRaw('1 = 0');
            }
        }

        $uniqueIds = $this->latestUniquePayslipIdsForQuery($q);
        if ($uniqueIds === []) {
            return [
                'payslip_count' => 0,
                'total_net_pay' => 0.0,
                'total_gross_pay' => 0.0,
                'total_deductions' => 0.0,
                'generated_at' => null,
                'finalized_count' => 0,
                'payslip_ids' => [],
                'company_id' => $run->company_id !== null ? (int) $run->company_id : null,
            ];
        }

        $rows = Payslip::query()
            ->whereIn('id', $uniqueIds)
            ->with(['employee:id,employee_code'])
            ->get(['id', 'user_id', 'company_id', 'gross_pay', 'total_deductions', 'net_pay', 'status', 'created_at', 'snapshot']);

        $lockedForBatch = Payslip::lockingStatuses();
        $finalized = $rows->filter(fn ($p) => in_array((string) $p->status, $lockedForBatch, true))->count();
        $resolvedCompanyId = $run->company_id !== null
            ? (int) $run->company_id
            : $rows->pluck('company_id')->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->first();
        $sums = $this->sumUniquePayslipsByIds($uniqueIds);
        $totalGrossPay = $sums['total_gross'];
        $totalDeductions = $sums['total_deductions'];
        $totalNetPay = $sums['total_net'];

        return [
            'payslip_count' => $sums['employee_count'],
            'total_net_pay' => $totalNetPay,
            'total_gross_pay' => $totalGrossPay,
            'total_deductions' => $totalDeductions,
            'generated_at' => $rows->max('created_at'),
            'finalized_count' => $finalized,
            'payslip_ids' => $uniqueIds,
            'company_id' => $resolvedCompanyId,
        ];
    }

    /**
     * Recompute draft batch totals from current payroll inputs for real-time Recent Payslips display.
     *
     * Finalized batches remain immutable and queued/processing batches use their persisted progress.
     *
     * @return array{payslip_count: int, total_net_pay: float, generated_at: ?\Carbon\Carbon, finalized_count: int, payslip_ids: list<int>, company_id: ?int, total_gross_pay: float, total_deductions: float}|null
     */
    private function aggregateLiveDraftForBatchRun(PayrollBatchRun $run): ?array
    {
        if ((string) $run->status !== PayrollBatchRun::STATUS_DRAFT) {
            return null;
        }
        if ($run->pay_period_start === null || $run->pay_period_end === null) {
            return null;
        }

        $stored = $this->aggregateForBatchRun($run, false, false);
        if ((int) ($stored['finalized_count'] ?? 0) > 0) {
            return null;
        }

        $userIds = $this->employeeIdsForBatchScope($run);
        if ($userIds === []) {
            return $stored;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->orderByLastName()
            ->get();
        if ($users->isEmpty()) {
            return $stored;
        }

        $users->loadMissing([
            'company',
            'branch',
            'payCycle',
            'governmentIds',
            'workingSchedule',
        ]);

        $periodInput = [
            'from_date' => $run->pay_period_start->toDateString(),
            'to_date' => $run->pay_period_end->toDateString(),
            'pay_cycle_id' => $run->pay_cycle_id,
            'reference_date' => $run->reference_date?->toDateString(),
            'payroll_period_id' => $run->payroll_period_id,
            'is_final_pay' => (bool) $run->is_final_pay,
            'password_protect' => (bool) $run->password_protect,
        ];

        $grossTotal = 0.0;
        $deductionsTotal = 0.0;
        $netTotal = 0.0;

        try {
            foreach ($users as $user) {
                [$from, $to, $cyclePreview] = $this->resolveComputationWindow($user, $periodInput);
                $computed = $this->payrollComputation->computeEmployeePayroll(
                    $user,
                    $from,
                    $to,
                    null,
                    [
                        'pay_period_start' => $from->toDateString(),
                        'pay_period_end' => $to->toDateString(),
                        'selected_pay_date' => is_array($cyclePreview) ? ($cyclePreview['pay_date'] ?? null) : null,
                    ]
                );
                $summary = is_array($computed['summary'] ?? null) ? $computed['summary'] : [];
                $gross = round(
                    (float) ($summary['gross_pay_this_period']
                        ?? ((float) ($summary['total_pay'] ?? 0) + (float) ($summary['non_basic_earnings_this_period'] ?? 0))),
                    2
                );
                $deductions = round(
                    (float) ($summary['employee_statutory_this_period'] ?? 0)
                    + (float) ($summary['custom_deductions_this_period'] ?? 0)
                    + (float) ($summary['withholding_tax_this_period_estimate'] ?? 0),
                    2
                );
                $net = round((float) ($summary['net_pay_after_withholding_estimate'] ?? 0), 2);

                $grossTotal += $gross;
                $deductionsTotal += $deductions;
                $netTotal += $net;
            }
        } catch (Throwable $e) {
            Log::warning('Payslip draft batch live aggregate failed; using persisted totals', [
                'payroll_batch_run_id' => (int) $run->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        return [
            'payslip_count' => $users->count(),
            'total_net_pay' => round($netTotal, 2),
            'total_gross_pay' => round($grossTotal, 2),
            'total_deductions' => round($deductionsTotal, 2),
            'generated_at' => $stored['generated_at'] ?? $run->completed_at ?? $run->created_at,
            'finalized_count' => 0,
            'payslip_ids' => $stored['payslip_ids'] ?? [],
            'company_id' => $run->company_id !== null ? (int) $run->company_id : ($stored['company_id'] ?? null),
        ];
    }

    private function attachMatchingPayslipsToBatchRun(PayrollBatchRun $run): int
    {
        if ($run->pay_period_start === null || $run->pay_period_end === null) {
            return 0;
        }

        $expectedStatuses = (string) $run->status === PayrollBatchRun::STATUS_FINALIZED
            ? Payslip::lockingStatuses()
            : $this->draftSnapshotStatuses();

        $expectedModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));

        $query = Payslip::query()
            ->whereNull('payroll_batch_run_id')
            ->whereNull('voided_at')
            ->whereIn('status', $expectedStatuses)
            ->where('period_slot', 0)
            ->where('payroll_module', $expectedModule)
            ->whereDate('pay_period_start', $run->pay_period_start->toDateString())
            ->whereDate('pay_period_end', $run->pay_period_end->toDateString());

        if ($run->company_id !== null) {
            $query->where('company_id', (int) $run->company_id);
        }

        if ($run->branch_id !== null) {
            $query->where('branch_id', (int) $run->branch_id);
        }
        if ($run->department_id !== null) {
            $query->where('department_id', (int) $run->department_id);
        }
        if ($run->employee_id !== null) {
            $query->where('user_id', (int) $run->employee_id);
        }

        $updated = (int) $query->update(['payroll_batch_run_id' => (int) $run->id]);
        if ($updated > 0) {
            Log::info('Payslip batch aggregate attached matching saved payslips to batch run', [
                'payroll_run_id' => (int) $run->id,
                'selected_company_id' => (int) $run->company_id,
                'statuses' => $expectedStatuses,
                'attached_count' => $updated,
            ]);
        }

        return $updated;
    }

    /**
     * Draft payroll snapshots have historically used both statuses before finalization.
     *
     * @return list<string>
     */
    private function draftSnapshotStatuses(): array
    {
        return [Payslip::STATUS_DRAFT, Payslip::STATUS_GENERATED];
    }

    /**
     * Re-aggregate and persist totals on the batch run record.
     */
    public function syncBatchRunTotals(PayrollBatchRun $run): void
    {
        if ((string) $run->status === PayrollBatchRun::STATUS_DRAFT) {
            $this->syncMissingEligibleEmployeesToDraftBatch($run);
        }
        $agg = $this->aggregateForBatchRun($run, false, false);
        $payload = [
            'employee_count' => $agg['payslip_count'],
            'total_employees' => max((int) ($run->total_employees ?? 0), (int) $agg['payslip_count']),
            'total_gross' => $agg['total_gross_pay'],
            'total_deductions' => $agg['total_deductions'],
            'total_net' => $agg['total_net_pay'],
        ];

        if ($run->company_id === null && (int) $agg['payslip_count'] > 0) {
            $companyQuery = Payslip::query()
                ->where('payroll_batch_run_id', (int) $run->id)
                ->whereNull('voided_at')
                ->whereNotNull('company_id');

            $module = trim((string) ($run->payroll_module ?? ''));
            if ($module !== '') {
                $companyQuery->where('payroll_module', $module);
            }

            $companyIds = $companyQuery->distinct()->pluck('company_id');
            if ($companyIds->count() === 1) {
                $payload['company_id'] = (int) $companyIds->first();
            }
        }

        $this->updateBatchRunProgress($run, $payload);
    }

    /**
     * Keep queue progress updates compatible while migrations roll across environments.
     *
     * @param  array<string, mixed>  $payload
     */
    private function updateBatchRunProgress(PayrollBatchRun $run, array $payload): void
    {
        if (self::$payrollBatchRunColumns === null) {
            self::$payrollBatchRunColumns = Schema::hasTable('payroll_batch_runs')
                ? Schema::getColumnListing('payroll_batch_runs')
                : [];
        }
        if (self::$payrollBatchRunColumns === []) {
            return;
        }

        $allowed = array_flip(self::$payrollBatchRunColumns);
        $filtered = array_intersect_key($payload, $allowed);
        if ($filtered === []) {
            return;
        }

        PayrollBatchRun::query()->whereKey($run->id)->update($filtered);
    }

    /**
     * Remove draft payslips for this batch scope and delete the batch run.
     * Queued or processing jobs no-op once the run is deleted.
     */
    public function deleteDraftBatchRun(PayrollBatchRun $run): void
    {
        $status = (string) $run->status;
        if ($status === PayrollBatchRun::STATUS_FINALIZED) {
            throw new \RuntimeException('Finalized payslips cannot be deleted.');
        }
        if ($status === PayrollBatchRun::STATUS_VOIDED) {
            throw new \RuntimeException('Voided payroll batches cannot be deleted.');
        }
        $attachedPayslips = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->count();
        $keepCancelledRun = $status === PayrollBatchRun::STATUS_PROCESSING;
        if (! in_array($status, [
            PayrollBatchRun::STATUS_DRAFT,
            PayrollBatchRun::STATUS_QUEUED,
            PayrollBatchRun::STATUS_PROCESSING,
            PayrollBatchRun::STATUS_FAILED,
        ], true)) {
            throw new \RuntimeException('Only draft, queued, processing, or failed batches can be deleted.');
        }

        if ($keepCancelledRun) {
            \Illuminate\Support\Facades\Cache::forget('laravel-queue-overlap:generate-payroll-batch-'.(int) $run->id);
            $this->updateBatchRunProgress($run, [
                'batch_key' => $run->voidedBatchKey(),
                'status' => PayrollBatchRun::STATUS_VOIDED,
                'voided_at' => now(),
                'void_reason' => 'Cancelled during draft payroll generation.',
                'completed_at' => now(),
            ]);
        }

        if ($attachedPayslips === 0 && (int) ($run->processed_employees ?? 0) === 0) {
            if (! $keepCancelledRun) {
                $run->delete();
            }

            return;
        }

        $userIds = $this->employeeIdsForBatchScope($run);

        DB::transaction(function () use ($run, $userIds, $keepCancelledRun) {
            if (count($userIds) === 0) {
                if (! $keepCancelledRun) {
                    $run->delete();
                }

                return;
            }

            $base = Payslip::query()
                ->whereIn('user_id', $userIds)
                ->whereDate('pay_period_start', $run->pay_period_start->toDateString())
                ->whereDate('pay_period_end', $run->pay_period_end->toDateString())
                ->where('payroll_module', $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD)))
                ->where('period_slot', 0);
            if ($run->company_id) {
                $base->where('company_id', (int) $run->company_id);
            }

            $draftStatuses = $this->draftSnapshotStatuses();
            $nonDraft = (clone $base)->whereNotIn('status', $draftStatuses)->count();
            if ($nonDraft > 0) {
                throw new \RuntimeException('Cannot delete: some payslips are already finalized.');
            }

            (clone $base)->whereIn('status', $draftStatuses)->delete();
            if (! $keepCancelledRun) {
                $run->delete();
            }
        });
    }

    private function resolvePayrollModule(array $input): string
    {
        if (! empty($input['payroll_module'])) {
            return $this->normalizePayrollModule((string) $input['payroll_module']);
        }
        if (! empty($input['payroll_batch_run_id'])) {
            $module = PayrollBatchRun::query()
                ->whereKey((int) $input['payroll_batch_run_id'])
                ->value('payroll_module');
            if (is_string($module) && trim($module) !== '') {
                return $this->normalizePayrollModule($module);
            }
        }

        return PayrollBatchRun::MODULE_STANDARD;
    }

    private function normalizePayrollModule(string $module): string
    {
        $normalized = strtolower(trim($module));
        if ($normalized === PayrollBatchRun::MODULE_EXECOM) {
            return PayrollBatchRun::MODULE_EXECOM;
        }
        if ($normalized === PayrollBatchRun::MODULE_CONSULTANT) {
            return PayrollBatchRun::MODULE_CONSULTANT;
        }

        return PayrollBatchRun::MODULE_STANDARD;
    }

    /**
     * @param  array<string, mixed>  $periodCtx
     * @param  array<string, mixed>|null  $preview
     * @return array<string, mixed>
     */
    private function computePayrollForModule(
        User $employee,
        Carbon $from,
        Carbon $to,
        string $payrollModule,
        array $periodCtx,
        ?array $preview,
    ): array {
        if ($payrollModule !== PayrollBatchRun::MODULE_EXECOM) {
            return $this->payrollComputation->computeEmployeePayroll(
                $employee,
                $from,
                $to,
                null,
                $periodCtx
            );
        }

        $profile = $employee->activeExecomProfileForPeriod($from, $to);
        if (! $profile instanceof ExecomEmployeeProfile) {
            throw new \RuntimeException('Active EXECOM profile is required for EXECOM payroll (user_id='.(int) $employee->id.').');
        }

        $companyId = $profile->company_id ? (int) $profile->company_id : null;
        $settings = app(ExecomPayrollPolicyResolver::class)->setting($companyId);
        $periodContext = array_merge($periodCtx, [
            'pay_cycle_preview' => $preview ?? $periodCtx['pay_cycle_preview'] ?? null,
            'pay_cycle_code' => $periodCtx['pay_cycle_code'] ?? data_get($preview, 'pay_cycle_code', data_get($preview, 'code')),
            'semi_month_segment' => $periodCtx['semi_month_segment'] ?? data_get($preview, 'semi_month_segment'),
            'selected_pay_date' => $preview['pay_date'] ?? $periodCtx['selected_pay_date'] ?? null,
            'company_working_days' => $this->resolveCompanyWorkingDaysForExecom($employee, $profile),
        ]);

        return $this->execomPayrollComputation->computeExecomPayroll(
            $employee,
            $from,
            $to,
            $profile,
            $settings,
            $periodContext
        );
    }

    private function resolveCompanyWorkingDaysForExecom(User $employee, ExecomEmployeeProfile $profile): int
    {
        $companyId = $profile->company_id ? (int) $profile->company_id : ($employee->getEffectiveCompanyId() ?? 0);
        if ($companyId > 0) {
            $company = Company::query()->find($companyId);
            if ($company && isset($company->working_days_per_month) && (int) $company->working_days_per_month > 0) {
                return max(1, (int) $company->working_days_per_month);
            }
        }

        try {
            return max(1, (int) config('payroll.execom_working_days_per_month', 26));
        } catch (\Throwable) {
            return 26;
        }
    }

    public function cleanupStaleBatchModulePayslips(PayrollBatchRun $run): void
    {
        if ($run->pay_period_start === null || $run->pay_period_end === null) {
            return;
        }

        $expectedModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        $this->normalizeDraftBatchPayslipPeriodDates($run, $expectedModule);
        $wrongModules = array_values(array_filter([
            PayrollBatchRun::MODULE_STANDARD,
            PayrollBatchRun::MODULE_EXECOM,
            PayrollBatchRun::MODULE_CONSULTANT,
        ], fn (string $module): bool => $module !== $expectedModule));
        $eligibleEmployeeIds = $this->employeeIdsForBatchScope($run);

        $staleQuery = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->where(function ($query) use ($wrongModules, $eligibleEmployeeIds) {
                $query->whereIn('payroll_module', $wrongModules);
                if ($eligibleEmployeeIds === []) {
                    $query->orWhereNotNull('user_id');
                } else {
                    $query->orWhereNotIn('user_id', $eligibleEmployeeIds);
                }
            });

        $stalePayslipIds = $staleQuery
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($stalePayslipIds === []) {
            return;
        }

        $removedEmployees = User::query()
            ->whereIn('id', Payslip::query()
                ->whereIn('id', $stalePayslipIds)
                ->select('user_id'))
            ->get();
        foreach ($removedEmployees as $employee) {
            $this->payrollEligibility->evaluateEmployeeEligibility(
                $employee,
                $run->company_id ? (int) $run->company_id : null,
                $run->pay_period_start,
                $run->pay_period_end,
                $run->branch_id ? (int) $run->branch_id : null,
                $run->department_id ? (int) $run->department_id : null,
                $expectedModule,
                (int) $run->id
            );
        }

        $this->deletePayslipsAndPayrollLines($stalePayslipIds);
        $this->refreshBatchRunDraftTotals($run, $expectedModule);

        Log::info('Payroll batch removed stale payslips from wrong payroll module or membership', [
            'payroll_batch_run_id' => (int) $run->id,
            'expected_module' => $expectedModule,
            'removed_count' => count($stalePayslipIds),
        ]);
    }

    /**
     * Add draft payslips for employees who became payroll-eligible after the batch was first generated.
     */
    public function syncMissingEligibleEmployeesToDraftBatch(PayrollBatchRun $run): int
    {
        if ($run->pay_period_start === null || $run->pay_period_end === null) {
            return 0;
        }
        if ((string) $run->status !== PayrollBatchRun::STATUS_DRAFT) {
            return 0;
        }

        $this->cleanupStaleBatchModulePayslips($run);

        $expectedModule = $this->normalizePayrollModule((string) ($run->payroll_module ?? PayrollBatchRun::MODULE_STANDARD));
        $normalizedCount = $this->normalizeDraftBatchPayslipPeriodDates($run, $expectedModule);
        $this->attachMatchingPayslipsToBatchRun($run);
        $eligibleIds = $this->employeeIdsForBatchScope($run);
        if ($eligibleIds === []) {
            return 0;
        }

        $existingUserIds = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->where('payroll_module', $expectedModule)
            ->whereDate('pay_period_start', $run->pay_period_start->toDateString())
            ->whereDate('pay_period_end', $run->pay_period_end->toDateString())
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->whereNull('voided_at')
            ->where('period_slot', 0)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $missingIds = array_values(array_diff($eligibleIds, $existingUserIds));
        if ($missingIds === []) {
            if ($normalizedCount > 0) {
                $this->refreshBatchRunDraftTotals($run, $expectedModule);
                $run->refresh();
            }

            return 0;
        }

        $maxSync = 150;
        if (count($missingIds) > $maxSync) {
            Log::warning('Payroll batch has too many newly eligible employees to sync synchronously', [
                'payroll_batch_run_id' => (int) $run->id,
                'missing_count' => count($missingIds),
                'max_sync' => $maxSync,
            ]);
            $missingIds = array_slice($missingIds, 0, $maxSync);
        }

        $periodInput = [
            'from_date' => $run->pay_period_start->toDateString(),
            'to_date' => $run->pay_period_end->toDateString(),
            'pay_cycle_id' => $run->pay_cycle_id,
            'reference_date' => $run->reference_date?->toDateString(),
            'payroll_period_id' => $run->payroll_period_id,
            'payroll_batch_run_id' => (int) $run->id,
            'payroll_module' => $expectedModule,
            'is_final_pay' => (bool) $run->is_final_pay,
            'password_protect' => (bool) $run->password_protect,
        ];

        Log::info('Payroll batch syncing newly eligible employees into draft', [
            'payroll_batch_run_id' => (int) $run->id,
            'missing_count' => count($missingIds),
        ]);

        try {
            $this->generateBulkPayslips(
                $run->company_id ? (int) $run->company_id : null,
                $run->branch_id ? (int) $run->branch_id : null,
                $run->department_id ? (int) $run->department_id : null,
                $missingIds,
                $periodInput,
                null,
                withPdf: false,
                progressRun: $run
            );
        } catch (\Throwable $e) {
            Log::error('Payroll batch sync for missing eligible employees failed', [
                'payroll_batch_run_id' => (int) $run->id,
                'missing_count' => count($missingIds),
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        $this->refreshBatchRunDraftTotals($run, $expectedModule);
        $run->refresh();

        return count($missingIds);
    }

    private function normalizeDraftBatchPayslipPeriodDates(PayrollBatchRun $run, string $expectedModule): int
    {
        if ((string) $run->status === PayrollBatchRun::STATUS_FINALIZED) {
            return 0;
        }
        if ($run->pay_period_start === null || $run->pay_period_end === null) {
            return 0;
        }

        $expectedStart = $run->pay_period_start->toDateString();
        $expectedEnd = $run->pay_period_end->toDateString();

        $candidateIds = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->where('payroll_module', $expectedModule)
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->whereNull('voided_at')
            ->where('period_slot', 0)
            ->whereDate('pay_period_end', $expectedEnd)
            ->whereDate('pay_period_start', '!=', $expectedStart)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($candidateIds === []) {
            return 0;
        }

        $updated = 0;
        foreach ($candidateIds as $payslipId) {
            $payslip = Payslip::query()->find($payslipId);
            if (! $payslip instanceof Payslip) {
                continue;
            }

            $conflict = Payslip::query()
                ->where('user_id', (int) $payslip->user_id)
                ->where('company_id', (int) $payslip->company_id)
                ->where('payroll_module', $expectedModule)
                ->whereDate('pay_period_start', $expectedStart)
                ->whereDate('pay_period_end', $expectedEnd)
                ->where('period_slot', 0)
                ->where('status', '!=', Payslip::STATUS_VOIDED)
                ->whereKeyNot($payslipId)
                ->exists();
            if ($conflict) {
                continue;
            }

            $payslip->forceFill([
                'pay_period_start' => $expectedStart,
                'pay_period_end' => $expectedEnd,
            ])->save();
            $updated++;
        }

        if ($updated > 0) {
            Log::info('Payroll batch normalized draft payslip period dates', [
                'payroll_batch_run_id' => (int) $run->id,
                'expected_module' => $expectedModule,
                'updated_count' => $updated,
            ]);
        }

        return $updated;
    }

    private function refreshBatchRunDraftTotals(PayrollBatchRun $run, string $expectedModule): void
    {
        if ((string) $run->status === PayrollBatchRun::STATUS_FINALIZED) {
            return;
        }

        $remainingIds = Payslip::query()
            ->where('payroll_batch_run_id', (int) $run->id)
            ->where('payroll_module', $expectedModule)
            ->whereIn('status', $this->draftSnapshotStatuses())
            ->whereDate('pay_period_start', $run->pay_period_start->toDateString())
            ->whereDate('pay_period_end', $run->pay_period_end->toDateString())
            ->selectRaw('MAX(id) as id')
            ->groupBy('user_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $sums = $this->sumUniquePayslipsByIds($remainingIds);
        $run->forceFill([
            'employee_count' => (int) $sums['employee_count'],
            'total_employees' => (int) $sums['employee_count'],
            'total_gross' => round((float) $sums['total_gross'], 2),
            'total_deductions' => round((float) $sums['total_deductions'], 2),
            'total_net' => round((float) $sums['total_net'], 2),
        ])->save();
    }

    /**
     * @param  list<int>  $payslipIds
     */
    private function deletePayslipsAndPayrollLines(array $payslipIds): void
    {
        if ($payslipIds === []) {
            return;
        }

        $payrollEmployeeIds = PayrollEmployee::query()
            ->whereIn('payslip_id', $payslipIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($payrollEmployeeIds !== []) {
            PayrollLine::query()->whereIn('payroll_employee_id', $payrollEmployeeIds)->delete();
            PayrollEmployee::query()->whereIn('id', $payrollEmployeeIds)->delete();
        }

        Payslip::query()->whereIn('id', $payslipIds)->delete();
    }
}
