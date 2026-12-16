<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\LeaveCreditTransaction;
use App\Models\LeaveCreditSetting;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\LeaveScheduleSupport;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Philippine HR paid leave credits (shared VL-style pool).
 *
 * Eligibility for paid leave / credit pool:
 *
 * 1. **Employment status = Regular**.
 * 2. **One full year of service** completed, measured from the employee's Hire Date.
 *    Status Effective Date records status history and never controls leave-credit eligibility.
 *
 * Until both apply: **available_credits = 0**; employees may still file leave, but credit-consuming
 * types are **unpaid** (no deduction from pool; payroll excludes pay for those days).
 *
 * **Probationary** employees: **0** credits (not eligible). **Project-based** employees: **0**
 * credits even after one year of service. **Consultants** receive the pool only when Policy Settings
 * → Employment → Consultant has **Allow paid leave** enabled, plus one full year from Hire Date.
 * **Regular** employees with **less than one full year of
 * service**: **0** credits (not eligible yet). Only **Regular + ≥1 year** (or eligible consultant)
 * receive the annual pool.
 *
 * **Annual pool:** configurable via leave.annual_allocation (default 14). The annual reset date is
 * configurable in Leave Credits settings and defaults to January 1; unused credits do not carry over.
 *
 * **Regularization / employment updates:** once the employee is Regular **and** has completed
 * one full year from Hire Date, the balance is normalized to the
 * annual allocation when below.
 */
class LeaveCreditService
{
    /** Keep aligned with {@see config('cache.profile_ttl_minutes')} (max 5m) to limit cache churn. */
    private const SUMMARY_CACHE_TTL_MINUTES = 5;
    private const SCHEDULE_CACHE_KEY = 'leave:credit:schedule:v1';
    private const DEFAULT_RESET_MONTH = 1;
    private const DEFAULT_RESET_DAY = 1;

    public function __construct(
        private readonly HolidayService $holidayService,
        private readonly ?EmploymentPayrollPolicyResolver $employmentPayrollPolicyResolver = null,
    ) {}

    private static function summaryCacheKey(int $userId, bool $includePendingReservedDays = false): string
    {
        // Include annual allocation so raising 7→14 busts stale 7/7 summary rows automatically.
        return 'leave:balance:'.$userId.':summary:v5:a'.self::annualAllocation().':r'.self::rechargeScheduleKey().':pending:'.($includePendingReservedDays ? '1' : '0');
    }

    public function forgetSummaryCacheForUser(int $userId): void
    {
        Cache::forget("leave:balance:{$userId}:summary:v1");
        foreach ([7, 14, self::annualAllocation()] as $annual) {
            Cache::forget('leave:balance:'.$userId.':summary:v3:a'.$annual.':pending:0');
            Cache::forget('leave:balance:'.$userId.':summary:v3:a'.$annual.':pending:1');
            Cache::forget('leave:balance:'.$userId.':summary:v4:a'.$annual.':pending:0');
            Cache::forget('leave:balance:'.$userId.':summary:v4:a'.$annual.':pending:1');
            Cache::forget('leave:balance:'.$userId.':summary:v5:a'.$annual.':r1-1:pending:0');
            Cache::forget('leave:balance:'.$userId.':summary:v5:a'.$annual.':r1-1:pending:1');
        }
        Cache::forget('leave:balance:'.$userId.':summary:v2:pending:0');
        Cache::forget('leave:balance:'.$userId.':summary:v2:pending:1');
        Cache::forget(self::summaryCacheKey($userId, false));
        Cache::forget(self::summaryCacheKey($userId, true));
    }

    public static function annualAllocation(): int
    {
        return max(0, (int) config('leave.annual_allocation', 14));
    }

    /**
     * Annual reset month/day. The database setting is intentionally read through a short cache because
     * leave summaries are loaded throughout the employee and filing workflows.
     *
     * @return array{reset_month: int, reset_day: int}
     */
    public static function rechargeSchedule(): array
    {
        return Cache::remember(self::SCHEDULE_CACHE_KEY, now()->addMinutes(10), function (): array {
            $month = self::DEFAULT_RESET_MONTH;
            $day = self::DEFAULT_RESET_DAY;

            if (Schema::hasTable('leave_credit_settings')) {
                $setting = LeaveCreditSetting::query()->first();
                if ($setting) {
                    $month = (int) ($setting->reset_month ?: $month);
                    $day = (int) ($setting->reset_day ?: $day);
                }
            }

            $month = min(12, max(1, $month));
            $maxDay = Carbon::create(2001, $month, 1)->daysInMonth;

            return [
                'reset_month' => $month,
                'reset_day' => min($maxDay, max(1, $day)),
            ];
        });
    }

    public static function forgetRechargeScheduleCache(): void
    {
        Cache::forget(self::SCHEDULE_CACHE_KEY);
    }

    public static function rechargeScheduleKey(): string
    {
        $schedule = self::rechargeSchedule();

        return $schedule['reset_month'].'-'.$schedule['reset_day'];
    }

    public static function annualResetDateForYear(int $year, ?string $timezone = null): Carbon
    {
        $tz = $timezone ?: config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $schedule = self::rechargeSchedule();
        $date = Carbon::create($year, $schedule['reset_month'], 1, 0, 0, 0, $tz)->startOfDay();
        $maxDay = $date->daysInMonth;

        return $date->day(min($maxDay, $schedule['reset_day']))->startOfDay();
    }

    public static function nextAnnualResetDate(?\Carbon\CarbonInterface $lastResetDate = null): Carbon
    {
        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $today = Carbon::now($tz)->startOfDay();
        $candidate = self::annualResetDateForYear($today->year, $tz);

        $last = $lastResetDate
            ? Carbon::parse($lastResetDate->toDateTimeString(), $tz)->startOfDay()
            : null;

        if ($candidate->lessThan($today) || ($last && $last->greaterThanOrEqualTo($candidate))) {
            $candidate = self::annualResetDateForYear($today->year + 1, $tz);
        }

        return $candidate;
    }

    /** @return array<string, mixed> */
    public static function rechargeScheduleApiPayload(): array
    {
        $schedule = self::rechargeSchedule();
        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $next = self::nextAnnualResetDate();

        return [
            ...$schedule,
            'label' => self::rechargeScheduleLabel(),
            'policy' => self::annualRechargePolicyCopy(),
            'next_reset_date' => $next->toDateString(),
            'next_reset_display' => 'Next recharge on '.$next->format('M j, Y'),
            'timezone' => $tz,
        ];
    }

    private static function rechargeScheduleLabel(): string
    {
        $schedule = self::rechargeSchedule();
        $date = Carbon::create(2001, $schedule['reset_month'], $schedule['reset_day']);

        return $date->format('F').' '.self::ordinalDay((int) $date->day);
    }

    private static function ordinalDay(int $day): string
    {
        $suffix = 'th';
        if ($day % 100 < 11 || $day % 100 > 13) {
            $suffix = match ($day % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            };
        }

        return $day.$suffix;
    }

    /** Human-readable copy for profile / leave UI. */
    public static function annualRechargePolicyCopy(): string
    {
        return 'Recharges on '.self::rechargeScheduleLabel().' every year (full reset; unused credits do not carry over).';
    }

    public static function lastAnnualRechargeDisplay(?\Carbon\CarbonInterface $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return 'Recharged on '.$date->format('M j, Y');
    }

    /**
     * Leave types that consume the shared paid-leave credit balance (whole-day units).
     */
    public function consumesCredits(string $type): bool
    {
        return in_array(strtolower(trim($type)), [
            'vacation',
            'sick',
            'emergency',
            'other',
            'half_day',
        ], true);
    }

    /**
     * Paid annual pool:
     * - **Regular** + one full year from Hire Date, or
     * - **Consultant** with Employment policy **Allow paid leave** + one full year from Hire Date.
     */
    public function eligibleForPaidLeavePool(User $user): bool
    {
        if (! $this->hasLeaveCreditPoolEmployment($user)) {
            return false;
        }

        return $this->hasCompletedOneYearOfService($user);
    }

    /**
     * Employment classes that may ever receive a paid leave-credit pool (before the 1-year gate).
     */
    public function hasLeaveCreditPoolEmployment(User $user): bool
    {
        if ($this->isRegularEmployment($user)) {
            return true;
        }

        return $this->isConsultantEmployment($user) && $this->consultantPaidLeaveAllowedByPolicy($user);
    }

    /**
     * True when employment_status is Regular (post-regularization in typical workflows).
     */
    public function isRegularEmployment(User $user): bool
    {
        return EmploymentStatus::tryFromStored((string) ($user->employment_status ?? ''))?->payrollBasis() === EmploymentStatus::Regular;
    }

    public function isConsultantEmployment(User $user): bool
    {
        if (EmploymentStatus::tryFromStored((string) ($user->employment_status ?? '')) === EmploymentStatus::Consultant) {
            return true;
        }

        $type = strtolower(trim(str_replace(['-', ' '], '_', (string) ($user->employment_type ?? ''))));

        return in_array($type, ['consultant', 'consultancy'], true);
    }

    public function consultantPaidLeaveAllowedByPolicy(User $user): bool
    {
        if (! $this->isConsultantEmployment($user)) {
            return false;
        }

        try {
            $resolver = $this->employmentPayrollPolicyResolver ?? app(EmploymentPayrollPolicyResolver::class);

            return (bool) ($resolver->resolveForEmployee($user)['allow_paid_leave'] ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Hire Date is the sole service anchor for leave-credit eligibility.
     * Status Effective Date belongs to status history and must not delay or unlock credits.
     */
    public function leaveCreditsServiceAnchorDate(User $user): ?Carbon
    {
        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));

        if (! $this->hasLeaveCreditPoolEmployment($user)) {
            return null;
        }

        if ($user->hire_date) {
            $hireDate = $user->hire_date instanceof \DateTimeInterface
                ? $user->hire_date->format('Y-m-d')
                : (string) $user->hire_date;

            return Carbon::parse($hireDate, $tz)->startOfDay();
        }

        return null;
    }

    /**
     * One full calendar year has passed since Hire Date.
     */
    public function hasCompletedOneYearOfService(User $user, ?Carbon $asOf = null): bool
    {
        $anchor = $this->leaveCreditsServiceAnchorDate($user);
        if ($anchor === null) {
            return false;
        }

        $asOf = $asOf ?? Carbon::now(config('attendance.timezone', config('app.timezone', 'Asia/Manila')))->startOfDay();
        $oneYearAfterAnchor = $anchor->copy()->addYear()->startOfDay();

        return $asOf->greaterThanOrEqualTo($oneYearAfterAnchor);
    }

    public function isProbationaryEmployment(User $user): bool
    {
        return EmploymentStatus::tryFromStored((string) ($user->employment_status ?? ''))?->payrollBasis() === EmploymentStatus::Probationary;
    }

    public function isProjectBasedEmployment(User $user): bool
    {
        return EmploymentStatus::tryFromStored((string) ($user->employment_status ?? '')) === EmploymentStatus::ProjectBased;
    }

    public function billableCreditDays(LeaveRequest $leave): float
    {
        $user = User::query()->find($leave->user_id);
        if (! $user) {
            return $this->billableCreditDaysFromFields((string) $leave->type, $leave->start_date, $leave->end_date);
        }

        return $this->billableCreditDaysForUser($user, (string) $leave->type, $leave->start_date, $leave->end_date);
    }

    /**
     * Credit-consuming days from the employee schedule (excludes scheduled rest days in range).
     */
    public function billableCreditDaysForUser(User $user, string $type, $startDate, $endDate): float
    {
        $t = strtolower(trim($type));
        if ($t === 'undertime') {
            return 0;
        }
        if (! $this->consumesCredits($t)) {
            return 0;
        }
        $startStr = $startDate instanceof Carbon ? $startDate->toDateString() : (string) $startDate;
        $endStr = $endDate instanceof Carbon ? $endDate->toDateString() : (string) $endDate;
        if ($t === 'half_day') {
            // Half-day leave is always one calendar day / 0.5 credit.
            return 0.5;
        }

        return count($this->leaveCreditDatesForUser($user, $startStr, $endStr));
    }

    public function billableCreditDaysFromFields(string $type, $startDate, $endDate): float
    {
        $t = strtolower(trim($type));
        if ($t === 'undertime') {
            return 0;
        }
        if (! $this->consumesCredits($t)) {
            return 0;
        }
        if ($t === 'half_day') {
            // Half-day leave is always one calendar day / 0.5 credit.
            return 0.5;
        }
        $start = $startDate instanceof Carbon ? $startDate->copy()->startOfDay() : Carbon::parse((string) $startDate)->startOfDay();
        $end = $endDate instanceof Carbon ? $endDate->copy()->startOfDay() : Carbon::parse((string) $endDate)->startOfDay();
        if ($end->lessThan($start)) {
            return 0;
        }

        return (int) $start->diffInDays($end) + 1;
    }

    /**
     * If the calendar year has rolled since the last annual recharge, reset balance (eligible → annual
     * allocation; ineligible → 0). Safe to call on login / profile load; uses row lock.
     *
     * @return bool True if a recharge was applied
     */
    public function ensureAnnualRechargeForUser(User $user): bool
    {
        // Filing calls this often; skip the locked pass when the configured reset is not due and normalization is a no-op.
        if ($this->canSkipLockedRechargePass($user)) {
            $this->initializeLeaveCreditsForRegularEmployeeIfEligible($user, null, 'lazy_recharge');

            return false;
        }

        $recharged = DB::transaction(function () use ($user) {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $changed = $this->applyAnnualRechargeIfDueLocked($locked, null);
            if ($this->normalizeLeaveCreditsForEligibilityLocked($locked, null)) {
                $changed = true;
            }
            if ($this->reconcileEligibleAnnualAllocationLocked($locked, null)) {
                $changed = true;
            }
            if ($this->ensureEligibleResetDateForDisplayLocked($locked)) {
                $changed = true;
            }

            return $changed;
        });

        if ($recharged) {
            $this->forgetSummaryCacheForUser((int) $user->id);
        }

        $this->initializeLeaveCreditsForRegularEmployeeIfEligible($user->fresh() ?? $user, null, 'lazy_recharge');

        return $recharged;
    }

    private function canSkipLockedRechargePass(User $user): bool
    {
        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $today = Carbon::now($tz)->startOfDay();
        $scheduledReset = self::annualResetDateForYear($today->year, $tz);

        // Ineligible with a positive pool still needs normalize under lock.
        if (! $this->eligibleForPaidLeavePool($user) && (float) $user->leave_credits > 0) {
            return false;
        }

        if ($today->lessThan($scheduledReset)) {
            return true;
        }

        if ($user->leave_credits_reset_date === null) {
            return false;
        }

        return Carbon::parse($user->leave_credits_reset_date, $tz)->startOfDay()->greaterThanOrEqualTo($scheduledReset);
    }

    public function ensureAnnualRechargeForUserId(int $userId): bool
    {
        $user = User::query()->find($userId);
        if (! $user) {
            return false;
        }

        return $this->ensureAnnualRechargeForUser($user);
    }

    /**
     * Scheduled job: recharge all users whose configured annual reset is due.
     *
     * @return int Number of users recharged
     */
    public function rechargeAllUsersDueForNewYear(?User $actor = null): int
    {
        $count = 0;

        User::query()->orderBy('id')->chunkById(200, function ($users) use ($actor, &$count) {
            foreach ($users as $user) {
                DB::transaction(function () use ($user, $actor, &$count) {
                    /** @var User $locked */
                    $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                    if ($this->applyAnnualRechargeIfDueLocked($locked, $actor)) {
                        $count++;
                    }
                    $this->normalizeLeaveCreditsForEligibilityLocked($locked, $actor);
                    $this->reconcileEligibleAnnualAllocationLocked($locked, $actor);
                });
            }
        });

        return $count;
    }

    /**
     * @internal Must be called with $user already lockForUpdate
     */
    private function applyAnnualRechargeIfDueLocked(User $locked, ?User $actor): bool
    {
        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $today = Carbon::now($tz)->startOfDay();
        $scheduledReset = self::annualResetDateForYear($today->year, $tz);
        $resetDate = $locked->leave_credits_reset_date;

        if ($today->lessThan($scheduledReset)) {
            return false;
        }

        if ($resetDate !== null) {
            $last = Carbon::parse($resetDate, $tz)->startOfDay();
            if ($last->greaterThanOrEqualTo($scheduledReset)) {
                return false;
            }
        }

        $allocation = self::annualAllocation();
        $prev = (float) $locked->leave_credits;
        $eligible = $this->eligibleForPaidLeavePool($locked);
        $newBalance = $eligible ? $allocation : 0;
        $locked->leave_credits = $newBalance;
        $locked->leave_credits_reset_date = $scheduledReset->toDateString();
        $locked->save();

        LeaveCreditTransaction::create([
            'user_id' => $locked->id,
            'change_type' => LeaveCreditTransaction::TYPE_ANNUAL_RESET,
            'delta' => $newBalance - $prev,
            'balance_after' => $newBalance,
            'reason' => $eligible
                ? 'Annual recharge ('.$scheduledReset->format('M j').') - balance set to '.$allocation.' paid-leave credits'
                : 'Annual recharge ('.$scheduledReset->format('M j').') - no paid-leave pool (probationary or under one year since Hire Date)',
            'leave_request_id' => null,
            'actor_id' => $actor?->id,
            'leave_type_context' => null,
        ]);

        return true;
    }

    /**
     * Probationary / under one year since Hire Date: stored balance must not show a paid pool.
     *
     * @internal Called with row lock
     */
    private function normalizeLeaveCreditsForEligibilityLocked(User $locked, ?User $actor): bool
    {
        if ($this->eligibleForPaidLeavePool($locked)) {
            return false;
        }
        $current = (float) $locked->leave_credits;
        if ($current <= 0) {
            return false;
        }
        $locked->leave_credits = 0;
        $locked->save();

        LeaveCreditTransaction::create([
            'user_id' => $locked->id,
            'change_type' => LeaveCreditTransaction::TYPE_ADJUSTMENT,
            'delta' => -$current,
            'balance_after' => 0,
            'reason' => 'Eligibility: paid leave pool not available (probationary, non-regular, or under one year since Hire Date).',
            'leave_request_id' => null,
            'actor_id' => $actor?->id,
            'leave_type_context' => 'eligibility_normalize',
        ]);

        return true;
    }

    /**
     * When annual allocation increases (e.g. 7 → 14), eligible balances still on the legacy
     * scale automatically receive the difference once:
     * - 7/7 → 14/14 (+7)
     * - 5/7 → 12/14 (+7)
     * - 0 after using all 7 → 7/14 (+7)
     * - stale eligible 0 with no usage → 14/14 (full current pool)
     *
     * @internal Called with row lock
     */
    private function reconcileEligibleAnnualAllocationLocked(User $locked, ?User $actor): bool
    {
        if (! $this->eligibleForPaidLeavePool($locked)) {
            return false;
        }

        $allocation = self::annualAllocation();
        $legacyAnnual = max(0, (int) config('leave.previous_annual_allocation', 7));
        $delta = $allocation - $legacyAnnual;
        if ($delta <= 0) {
            return false;
        }

        $current = (float) $locked->leave_credits;
        if ($current >= $allocation) {
            return false;
        }

        // Already beyond the legacy pool size — treat as already on the new scale.
        if ($current > $legacyAnnual) {
            return false;
        }

        // Only skip when this employee already received the 7→14 allocation increase.
        // Do NOT treat legacy eligibility_reconcile (old 0→7 grants) as already synced.
        $alreadySynced = LeaveCreditTransaction::query()
            ->where('user_id', $locked->id)
            ->whereIn('leave_type_context', [
                'annual_allocation_sync',
                'eligibility_allocation_topup',
            ])
            ->exists();
        if ($alreadySynced) {
            return false;
        }

        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $startOfYear = Carbon::now($tz)->startOfYear()->startOfDay();
        $hasDeductionThisYear = LeaveCreditTransaction::query()
            ->where('user_id', $locked->id)
            ->where('change_type', LeaveCreditTransaction::TYPE_DEDUCTION)
            ->where('created_at', '>=', $startOfYear->copy()->setTimezone('UTC'))
            ->exists();

        if ($current <= 0) {
            // Used entire legacy pool → keep the usage, only add the allocation increase.
            // Stale empty eligible balance with no usage → grant full current annual pool.
            $newBalance = $hasDeductionThisYear ? min($allocation, $delta) : $allocation;
        } else {
            $newBalance = min($allocation, $current + $delta);
        }

        if ($newBalance === $current) {
            return false;
        }

        $prev = $current;
        $locked->leave_credits = $newBalance;
        if ($locked->leave_credits_reset_date === null) {
            $locked->leave_credits_reset_date = $startOfYear->toDateString();
        }
        $locked->save();

        LeaveCreditTransaction::create([
            'user_id' => $locked->id,
            'change_type' => LeaveCreditTransaction::TYPE_ADDITION,
            'delta' => $newBalance - $prev,
            'balance_after' => $newBalance,
            'reason' => 'Annual allocation increase ('.$legacyAnnual.' → '.$allocation.'): balance adjusted by +'.($newBalance - $prev).'.',
            'leave_request_id' => null,
            'actor_id' => $actor?->id,
            'leave_type_context' => 'annual_allocation_sync',
        ]);

        return true;
    }

    /**
     * Eligible employees should have a reset stamp for UI once the configured reset date is due.
     *
     * @internal Called with row lock
     */
    private function ensureEligibleResetDateForDisplayLocked(User $locked): bool
    {
        if (! $this->eligibleForPaidLeavePool($locked)) {
            return false;
        }

        $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
        $today = Carbon::now($tz)->startOfDay();
        $scheduledReset = self::annualResetDateForYear($today->year, $tz);
        if ($today->lessThan($scheduledReset)) {
            return false;
        }
        $scheduledResetDate = $scheduledReset->toDateString();
        $current = $locked->leave_credits_reset_date
            ? Carbon::parse($locked->leave_credits_reset_date, $tz)->toDateString()
            : null;

        if ($current === $scheduledResetDate) {
            return false;
        }

        if ($current !== null) {
            return false;
        }

        $locked->leave_credits_reset_date = $scheduledResetDate;
        $locked->save();

        return true;
    }

    /**
     * Contract renewal: optionally reset credits to annual allocation (policy). Default is carry-over (no-op).
     */
    public function applyContractRenewalCreditPolicy(User $employee, ?User $actor = null): void
    {
        if (! config('leave.reset_on_contract_renewal', false)) {
            return;
        }

        DB::transaction(function () use ($employee, $actor) {
            /** @var User $locked */
            $locked = User::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if (! $this->eligibleForPaidLeavePool($locked)) {
                return;
            }
            $allocation = self::annualAllocation();
            $prev = (float) $locked->leave_credits;
            if ($prev === $allocation) {
                return;
            }
            $locked->leave_credits = $allocation;
            $locked->save();

            LeaveCreditTransaction::create([
                'user_id' => $locked->id,
                'change_type' => LeaveCreditTransaction::TYPE_ADJUSTMENT,
                'delta' => $allocation - $prev,
                'balance_after' => $allocation,
                'reason' => 'Contract renewal: policy reset to annual leave credits',
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => 'contract_renewal',
            ]);
        });
    }

    public function getAvailableCredits(int $userId): float
    {
        $this->ensureAnnualRechargeForUserId($userId);
        $user = User::query()->find($userId);
        if (! $user || ! $this->eligibleForPaidLeavePool($user)) {
            return 0;
        }

        return (float) ($user->leave_credits ?? 0);
    }

    /**
     * Sum billable credit days for pending leave (excludes a specific request id when editing flow).
     * Pending requests from employees without a paid pool do not reserve credits.
     */
    public function sumPendingBillableDays(int $userId, ?int $exceptLeaveRequestId = null): float
    {
        $user = User::query()
            ->select(['id', 'employment_status', 'hire_date', 'leave_credits'])
            ->find($userId);
        if (! $user || ! $this->eligibleForPaidLeavePool($user)) {
            return 0;
        }

        $q = LeaveRequest::query()
            ->where('user_id', $userId)
            ->where('status', LeaveRequest::STATUS_PENDING)
            ->select(['id', 'type', 'start_date', 'end_date']);

        if ($exceptLeaveRequestId !== null) {
            $q->where('id', '!=', $exceptLeaveRequestId);
        }

        return (float) $q->get()->sum(
            fn (LeaveRequest $l) => $this->billableCreditDaysForUser($user, (string) $l->type, $l->start_date, $l->end_date)
        );
    }

    public function getEffectiveAvailableForNewRequest(int $userId, int $newRequestDays, ?int $exceptLeaveRequestId = null): float
    {
        return $this->getAvailableCredits($userId) - $this->sumPendingBillableDays($userId, $exceptLeaveRequestId) - $newRequestDays;
    }

    /**
     * Preview paid vs unpaid split for a leave request (same rules as {@see deductForFinalApproval}),
     * using schedule-based billable days. Safe to call from the leave form (no credit deduction).
     *
     * @return array<string, mixed>
     */
    public function previewPaidLeaveForRequest(
        User $user,
        string $type,
        $startDate,
        $endDate,
        ?int $exceptLeaveRequestId = null
    ): array {
        $this->ensureAnnualRechargeForUser($user);
        $user->refresh();

        $billable = $this->billableCreditDaysForUser($user, $type, $startDate, $endDate);
        $consumes = $this->consumesCredits($type);
        $isHalfDay = strtolower(trim($type)) === 'half_day';

        $annual = self::annualAllocation();
        $eligible = $this->eligibleForPaidLeavePool($user);
        $remaining = $eligible ? (float) ($user->leave_credits ?? 0) : 0;
        $pendingReserved = $this->sumPendingBillableDays((int) $user->id, $exceptLeaveRequestId);
        $effectiveAvailable = max(0, $remaining - $pendingReserved);

        $paidDays = 0;
        $unpaidDays = 0;
        if (! $consumes || $billable <= 0) {
            $paidDays = 0;
            $unpaidDays = 0;
        } elseif (! $eligible) {
            $paidDays = 0;
            $unpaidDays = $billable;
        } else {
            $paidDays = min($billable, $effectiveAvailable);
            $unpaidDays = max(0, $billable - $paidDays);
        }

        $message = null;
        $messageDetail = null;
        if (! $consumes || $billable <= 0) {
            $message = 'This request does not use leave credits.';
            $messageDetail = 'Undertime and non-credit types are not paid from the annual leave pool.';
        } elseif (! $eligible) {
            $message = 'This leave will be unpaid (not eligible for paid leave credits).';
            if ($this->isConsultantEmployment($user) && ! $this->consultantPaidLeaveAllowedByPolicy($user)) {
                $messageDetail = 'Paid leave credits for consultants require Allow paid leave to be enabled in Policy Settings → Employment → Consultant.';
            } else {
                $messageDetail = 'Paid leave credits apply to Regular employees with one full year since Hire Date, or eligible consultants when paid leave is enabled in Employment policy.';
            }
        } elseif ($paidDays >= $billable && $billable > 0) {
            $message = $isHalfDay
                ? 'This half-day leave will be paid using your leave credits.'
                : 'This leave will be paid using your leave credits.';
            $messageDetail = $isHalfDay
                ? 'Half a credit (0.5) will be deducted when the request is approved.'
                : ($billable === 1
                    ? '1 credit will be deducted when the request is approved.'
                    : "{$billable} credits will be deducted when the request is approved (one per paid working day).");
        } elseif ($paidDays > 0 && $unpaidDays > 0) {
            $message = 'Part of this leave will be paid; the rest will be unpaid.';
            $messageDetail = $isHalfDay
                ? 'One half-day is paid from your pool; the other half will be unpaid (not enough credits left).'
                : "{$paidDays} day(s) paid from credits; {$unpaidDays} day(s) unpaid (no credits left for those days).";
        } elseif ($unpaidDays > 0) {
            $message = $isHalfDay
                ? 'This half-day leave will be unpaid (no credits left).'
                : 'This leave will be unpaid (no credits left).';
            $messageDetail = $isHalfDay
                ? 'Your balance is not enough after pending requests, so this half day will be unpaid.'
                : 'Your balance is 0 after pending requests, so no salary is paid for these days.';
        }

        return [
            'billable_days' => $billable,
            'paid_days' => $paidDays,
            'unpaid_days' => $unpaidDays,
            'consumes_credits' => $consumes,
            'eligible_for_paid_leave_pool' => $eligible,
            'remaining_credits' => $remaining,
            'pending_reserved_days' => $pendingReserved,
            'effective_available' => $effectiveAvailable,
            'annual_allocation' => $annual,
            'message' => $message,
            'message_detail' => $messageDetail,
        ];
    }

    /**
     * Validates credit pool for a new request. Does not block filing when credits are insufficient —
     * excess days are approved as unpaid (see deductForFinalApproval). Super-admin bypass is unused here.
     */
    public function assertSufficientForNewRequest(User $employee, string $type, $startDate, $endDate, bool $bypass = false): void
    {
        if ($bypass) {
            return;
        }
        // ponytail: insufficient credits no longer hard-fail on file; still recharge, skip dead day scan.
        $this->ensureAnnualRechargeForUser($employee);
    }

    /**
     * After HR approves regularization to Regular: grant full annual pool if employee already has
     * one year since Hire Date (otherwise they receive credits on the next January 1 annual reset
     * once they are eligible).
     */
    public function grantAnnualAllocationOnRegularizationIfEligible(User $employee, ?User $actor = null): void
    {
        DB::transaction(function () use ($employee, $actor) {
            /** @var User $locked */
            $locked = User::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $this->applyAnnualRechargeIfDueLocked($locked, $actor);
            $this->normalizeLeaveCreditsForEligibilityLocked($locked, $actor);
            $locked->refresh();

            if (! $this->eligibleForPaidLeavePool($locked)) {
                return;
            }

            $allocation = self::annualAllocation();
            $current = (float) $locked->leave_credits;
            if ($current >= $allocation) {
                return;
            }

            $prev = $current;
            $locked->leave_credits = $allocation;
            $locked->save();

            LeaveCreditTransaction::create([
                'user_id' => $locked->id,
                'change_type' => LeaveCreditTransaction::TYPE_ADDITION,
                'delta' => $allocation - $prev,
                'balance_after' => $allocation,
                'reason' => 'Regularization: eligible employee receives annual paid-leave pool after completing one year since Hire Date ('.$allocation.' credits).',
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => 'regularization',
            ]);
        });
        $this->forgetSummaryCacheForUser((int) $employee->id);
    }

    public function initializeLeaveCreditsForRegularEmployeeIfEligible(User $employee, ?User $actor = null, string $context = 'import'): void
    {
        DB::transaction(function () use ($employee, $actor, $context): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if (! $this->eligibleForPaidLeavePool($locked)) {
                return;
            }

            if (Schema::hasColumn('users', 'leave_credits_initialized_at') && $locked->leave_credits_initialized_at !== null) {
                return;
            }

            $alreadyInitialized = LeaveCreditTransaction::query()
                ->where('user_id', (int) $locked->id)
                ->where('leave_type_context', 'auto_regularization_'.$context)
                ->exists();
            if ($alreadyInitialized) {
                if (Schema::hasColumn('users', 'leave_credits_initialized_at')) {
                    $locked->leave_credits_initialized_at = now();
                    $locked->save();
                }

                return;
            }

            $allocation = self::annualAllocation();
            $current = (float) $locked->leave_credits;
            if ($current >= $allocation) {
                if (Schema::hasColumn('users', 'leave_credits_initialized_at')) {
                    $locked->leave_credits_initialized_at = now();
                    $locked->save();
                }

                return;
            }

            $locked->leave_credits = $allocation;
            if (Schema::hasColumn('users', 'leave_credits_reset_date') && $locked->leave_credits_reset_date === null) {
                $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
                $today = Carbon::now($tz)->startOfDay();
                $scheduledReset = self::annualResetDateForYear($today->year, $tz);
                if ($today->greaterThanOrEqualTo($scheduledReset)) {
                    $locked->leave_credits_reset_date = $scheduledReset->toDateString();
                }
            }
            if (Schema::hasColumn('users', 'leave_credits_initialized_at')) {
                $locked->leave_credits_initialized_at = now();
            }
            $locked->save();

            LeaveCreditTransaction::create([
                'user_id' => $locked->id,
                'change_type' => LeaveCreditTransaction::TYPE_ADDITION,
                'delta' => $allocation - $current,
                'balance_after' => $allocation,
                'reason' => 'Auto-regularization: eligible imported employee receives default annual paid-leave pool.',
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => 'auto_regularization_'.$context,
            ]);
        });

        $this->forgetSummaryCacheForUser((int) $employee->id);
    }

    /**
     * Final approval: deduct credits for paid portion only; remainder is unpaid (no deduction, payroll excludes pay).
     *
     * `leave_credits_charged` always equals credits actually deducted from the balance (never more than on-hand).
     */
    public function deductForFinalApproval(LeaveRequest $leave, ?User $actor, bool $forceInsufficient = false): void
    {
        if ($leave->leave_credits_charged !== null) {
            return;
        }

        DB::transaction(function () use ($leave, $actor, $forceInsufficient) {
            $leave = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
            if ($leave->leave_credits_charged !== null) {
                return;
            }
            $days = $this->billableCreditDays($leave);
            if ($days <= 0) {
                $leave->leave_credits_charged = 0;
                $leave->leave_unpaid_credit_days = 0;
                $leave->save();

                return;
            }

            /** @var User $user */
            $user = User::query()->whereKey($leave->user_id)->lockForUpdate()->firstOrFail();
            $this->applyAnnualRechargeIfDueLocked($user, null);
            $this->normalizeLeaveCreditsForEligibilityLocked($user, null);
            $user->refresh();

            if (! $this->eligibleForPaidLeavePool($user)) {
                $leave->leave_credits_charged = 0;
                $leave->leave_unpaid_credit_days = $days;
                $leave->save();

                return;
            }

            $pendingOther = $this->sumPendingBillableDays((int) $leave->user_id, (int) $leave->id);
            $current = (float) $user->leave_credits;
            $available = max(0, $current - $pendingOther);

            // Intended paid working-day slots: normal path respects pending reservations; force path caps at on-hand balance.
            $intendedPaidSlots = $forceInsufficient
                ? min($days, $current)
                : min($days, $available);

            $deductFromBalance = min($current, $intendedPaidSlots);
            $unpaidDays = max(0, $days - $deductFromBalance);

            if ($deductFromBalance > 0) {
                $newBalance = $current - $deductFromBalance;
                $user->leave_credits = $newBalance;
                $user->save();

                LeaveCreditTransaction::create([
                    'user_id' => $user->id,
                    'change_type' => LeaveCreditTransaction::TYPE_DEDUCTION,
                    'delta' => -$deductFromBalance,
                    'balance_after' => $newBalance,
                    'reason' => 'Approved leave request #'.$leave->id.' (paid portion)',
                    'leave_request_id' => $leave->id,
                    'actor_id' => $actor?->id,
                    'leave_type_context' => (string) $leave->type,
                ]);
            }

            $leave->leave_credits_charged = $deductFromBalance;
            $leave->leave_unpaid_credit_days = $unpaidDays;
            $leave->save();
        });
        $this->forgetSummaryCacheForUser((int) $leave->user_id);
    }

    /**
     * Payroll: for a given calendar date within an approved leave, whether that day is paid (draws from pool).
     * Legacy rows without split columns are treated as fully paid for credit-consuming types.
     */
    /**
     * Alias for {@see dateIsPaidLeavePortion()} — use this name when checking payroll/attendance by date.
     */
    public function isPaidLeaveDay(User $user, LeaveRequest $leave, string $dateKey): bool
    {
        return $this->dateIsPaidLeavePortion($user, $leave, $dateKey);
    }

    public function leavePayStatusForDate(User $user, LeaveRequest $leave, string $dateKey): ?string
    {
        if ($leave->status !== LeaveRequest::STATUS_APPROVED) {
            return null;
        }

        if (! $this->consumesCredits((string) $leave->type)) {
            return null;
        }

        $creditDates = $this->leaveCreditDatesForUser(
            $user,
            $leave->start_date->toDateString(),
            $leave->end_date->toDateString()
        );
        if ($creditDates === [] || ! in_array($dateKey, $creditDates, true)) {
            return null;
        }

        return $this->dateIsPaidLeavePortion($user, $leave, $dateKey) ? 'paid' : 'unpaid';
    }

    public function leavePayLabelForStatus(?string $payStatus): ?string
    {
        return match ($payStatus) {
            'paid' => 'Leave with pay',
            'unpaid' => 'Leave without pay',
            default => null,
        };
    }

    public function dateIsPaidLeavePortion(User $user, LeaveRequest $leave, string $dateKey): bool
    {
        if ($leave->status !== LeaveRequest::STATUS_APPROVED) {
            return false;
        }
        if (! $this->consumesCredits((string) $leave->type)) {
            return false;
        }
        $billable = $this->billableCreditDays($leave);
        if ($billable <= 0) {
            return false;
        }

        $charged = $leave->leave_credits_charged;
        $unpaid = $leave->leave_unpaid_credit_days;

        if ($unpaid === null && $charged === null) {
            return true;
        }

        $paidSlots = (float) ($charged ?? 0);
        if ($paidSlots <= 0) {
            return false;
        }

        $ordered = $this->leaveCreditDatesForUser(
            $user,
            $leave->start_date->toDateString(),
            $leave->end_date->toDateString()
        );
        $idx = array_search($dateKey, $ordered, true);
        if ($idx === false) {
            return false;
        }

        return $idx < $paidSlots;
    }

    /**
     * Scheduled working dates that may consume leave credits. Regular, double,
     * special non-working, and company holidays are excluded so leave never
     * replaces holiday pay. Special working days remain billable workdays.
     *
     * @return list<string>
     */
    private function billableWorkingDatesForUser(User $user, string $startDate, string $endDate): array
    {
        return array_values(array_filter(
            LeaveScheduleSupport::listWorkingDateStringsInRangeOrdered($user, $startDate, $endDate),
            function (string $dateKey) use ($user): bool {
                $holiday = $this->holidayService->resolveHolidayForPayroll($user, $dateKey);
                if ($holiday === null) {
                    return true;
                }

                $type = strtolower(trim(str_replace(['-', ' '], '_', (string) ($holiday['type'] ?? ''))));

                return in_array($type, ['special_working', 'special_working_day'], true);
            }
        ));
    }

    /**
     * Dates that draw from the leave-credit pool (chronological). Uses {@see billableWorkingDatesForUser()}
     * when that set is non-empty. When a request only covers holiday rest-exempt days (e.g. vacation on
     * Bonifacio Day), those scheduled days still consume credits and show as leave with pay.
     *
     * @return list<string>
     */
    private function leaveCreditDatesForUser(User $user, string $startDate, string $endDate): array
    {
        $withoutHoliday = $this->billableWorkingDatesForUser($user, $startDate, $endDate);
        if ($withoutHoliday !== []) {
            return $withoutHoliday;
        }

        return LeaveScheduleSupport::listWorkingDateStringsInRangeOrdered($user, $startDate, $endDate);
    }

    /**
     * Alias: deduct credits (e.g. manual correction flows).
     */
    public function deductCredits(int $userId, int $daysUsed, string $leaveType, string $reason, ?User $actor = null): float
    {
        if ($daysUsed <= 0) {
            throw ValidationException::withMessages([
                'days' => ['Days used must be a positive integer.'],
            ]);
        }

        return DB::transaction(function () use ($userId, $daysUsed, $leaveType, $reason, $actor) {
            /** @var User $user */
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $this->applyAnnualRechargeIfDueLocked($user, null);
            $this->normalizeLeaveCreditsForEligibilityLocked($user, null);
            $user->refresh();
            if (! $this->eligibleForPaidLeavePool($user)) {
                throw ValidationException::withMessages([
                    'leave_credits' => ['Employee is not eligible for paid leave credits.'],
                ]);
            }
            $current = (float) $user->leave_credits;
            if ($current < $daysUsed) {
                throw ValidationException::withMessages([
                    'leave_credits' => ['Insufficient leave credits. Employee has '.$current.' remaining.'],
                ]);
            }
            $newBalance = $current - $daysUsed;
            $user->leave_credits = $newBalance;
            $user->save();

            LeaveCreditTransaction::create([
                'user_id' => $user->id,
                'change_type' => LeaveCreditTransaction::TYPE_DEDUCTION,
                'delta' => -$daysUsed,
                'balance_after' => $newBalance,
                'reason' => $reason,
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => $leaveType,
            ]);

            $this->forgetSummaryCacheForUser((int) $user->id);

            return $newBalance;
        });
    }

    public function addLeaveCredits(int $userId, int $daysAdded, string $reason, ?User $actor = null): float
    {
        return $this->addCredits($userId, $daysAdded, $reason, $actor);
    }

    public function addCredits(int $userId, int $daysAdded, string $reason, ?User $actor = null): float
    {
        if ($daysAdded <= 0) {
            throw ValidationException::withMessages([
                'days' => ['Days added must be a positive integer.'],
            ]);
        }

        return DB::transaction(function () use ($userId, $daysAdded, $reason, $actor) {
            /** @var User $user */
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $this->applyAnnualRechargeIfDueLocked($user, null);
            $this->normalizeLeaveCreditsForEligibilityLocked($user, null);
            $user->refresh();
            if (! $this->eligibleForPaidLeavePool($user)) {
                throw ValidationException::withMessages([
                    'leave_credits' => ['Employee is not eligible for paid leave credits; HR adjustment blocked.'],
                ]);
            }
            $newBalance = (float) $user->leave_credits + $daysAdded;
            $user->leave_credits = $newBalance;
            $user->save();

            LeaveCreditTransaction::create([
                'user_id' => $user->id,
                'change_type' => LeaveCreditTransaction::TYPE_ADDITION,
                'delta' => $daysAdded,
                'balance_after' => $newBalance,
                'reason' => $reason,
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => null,
            ]);

            $this->forgetSummaryCacheForUser((int) $user->id);

            return $newBalance;
        });
    }

    /**
     * HR manual adjustment (positive or negative delta).
     */
    public function adjustLeaveCredits(int $userId, float $signedDelta, string $reason, ?User $actor = null): float
    {
        if ($signedDelta === 0) {
            throw ValidationException::withMessages([
                'delta' => ['Adjustment cannot be zero.'],
            ]);
        }

        return DB::transaction(function () use ($userId, $signedDelta, $reason, $actor) {
            /** @var User $user */
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();
            $this->applyAnnualRechargeIfDueLocked($user, null);
            $this->normalizeLeaveCreditsForEligibilityLocked($user, null);
            $user->refresh();
            if (! $this->eligibleForPaidLeavePool($user)) {
                throw ValidationException::withMessages([
                    'leave_credits' => ['Employee is not eligible for paid leave credits; HR adjustment blocked.'],
                ]);
            }
            $newBalance = max(0, (float) $user->leave_credits + $signedDelta);
            $user->leave_credits = $newBalance;
            $user->save();

            LeaveCreditTransaction::create([
                'user_id' => $user->id,
                'change_type' => LeaveCreditTransaction::TYPE_ADJUSTMENT,
                'delta' => $signedDelta,
                'balance_after' => $newBalance,
                'reason' => $reason,
                'leave_request_id' => null,
                'actor_id' => $actor?->id,
                'leave_type_context' => null,
            ]);

            $this->forgetSummaryCacheForUser((int) $user->id);

            return $newBalance;
        });
    }

    /**
     * Force annual recharge for all active users (e.g. cron on Jan 1). Same rules as lazy recharge.
     *
     * @return int Number of users updated
     */
    public function resetAnnualCredits(?int $year = null, ?User $actor = null): int
    {
        return $this->rechargeAllUsersDueForNewYear($actor);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function historyForUser(int $userId, int $limit = 50): array
    {
        return LeaveCreditTransaction::query()
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(max(1, min(200, $limit)))
            ->with(['actor:id,name,first_name,middle_name,last_name,suffix'])
            ->get()
            ->map(fn (LeaveCreditTransaction $row) => [
                'id' => $row->id,
                'change_type' => $row->change_type,
                'delta' => $row->delta,
                'balance_after' => $row->balance_after,
                'reason' => $row->reason,
                'leave_type_context' => $row->leave_type_context,
                'leave_request_id' => $row->leave_request_id,
                'actor_name' => $row->actor?->display_name,
                'created_at' => $row->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Shared API payload for auth, employee profile, and leave summary endpoints.
     *
     * @return array<string, mixed>
     */
    public function buildLeaveCreditsApiPayload(User $user): array
    {
        return $this->getSummary($user, ['include_pending_reserved_days' => true]);
    }

    /**
     * Lightweight leave-balance summary for profile cards.
     * Cached to avoid repeating expensive eligibility/pending calculations on every profile load.
     *
     * @return array<string, mixed>
     */
    public function getSummary(User $user, array $options = []): array
    {
        $userId = (int) $user->id;
        $includePendingReservedDays = (bool) ($options['include_pending_reserved_days'] ?? false);

        // Sync allocation before cache so unused 7/7 pools become 14/14 even when a summary is cached.
        $baseUser = User::query()->find($userId);
        if ($baseUser instanceof User) {
            app(EmployeeStatusService::class)->syncAutomaticEmploymentStatus($baseUser);
        }
        $this->ensureAnnualRechargeForUserId($userId);

        return Cache::remember(
            self::summaryCacheKey($userId, $includePendingReservedDays),
            now()->addMinutes(self::SUMMARY_CACHE_TTL_MINUTES),
            function () use ($userId, $includePendingReservedDays): array {
                $user = User::query()
                    ->select([
                        'id',
                        'employment_status',
                        'hire_date',
                        'regularization_date',
                        'leave_credits',
                        'leave_credits_reset_date',
                    ])
                    ->find($userId);
                if (! $user) {
                    return [
                        'remaining' => 0,
                        'annual_allocation' => self::annualAllocation(),
                        'reset_date' => null,
                        'last_recharged_display' => null,
                        'recharge_policy' => self::annualRechargePolicyCopy(),
                        'next_reset_date' => self::nextAnnualResetDate()->toDateString(),
                        'next_recharge_display' => 'Next recharge on '.self::nextAnnualResetDate()->format('M j, Y'),
                        'pending_reserved_days' => 0,
                        'effective_available' => 0,
                        'eligible_for_paid_leave_pool' => false,
                        'is_regular_employment' => false,
                        'probationary' => false,
                        'has_one_year_of_service' => false,
                        'employment_status' => null,
                        'service_anchor_date' => null,
                        'regular_service_start_date' => null,
                        'display' => '0/'.self::annualAllocation().' - Not yet eligible (under 1 year since Hire Date)',
                        'status_summary' => 'Not eligible: paid leave credits require Regular status and one full year since Hire Date',
                        'unpaid_leave_notice' => 'This leave will be unpaid because you are not yet eligible for paid leave credits.',
                        'warning' => 'This leave will be unpaid because you are not yet eligible for paid leave credits.',
                    ];
                }
                $annual = self::annualAllocation();
                $eligible = $this->eligibleForPaidLeavePool($user);
                $probationary = $this->isProbationaryEmployment($user);
                $projectBased = $this->isProjectBasedEmployment($user);
                $regular = $this->isRegularEmployment($user);
                $consultant = $this->isConsultantEmployment($user);
                $consultantPaidLeavePolicy = $consultant && $this->consultantPaidLeaveAllowedByPolicy($user);
                $oneYear = $this->hasCompletedOneYearOfService($user);
                $remaining = $eligible ? (float) ($user->leave_credits ?? 0) : 0;
                // Keep profile card hot-path lightweight by default: pending-reserved
                // calculation scans pending leave requests and is deferred unless explicitly requested.
                $pendingReserved = $includePendingReservedDays ? $this->sumPendingBillableDays((int) $user->id) : 0;
                $effectiveAvailable = max(0, $remaining - $pendingReserved);

                // Shown only when not eligible for the pool (eligible-but-exhausted uses `warning` instead).
                $unpaidLeaveNotice = ! $eligible
                    ? 'This leave will be unpaid because you are not yet eligible for paid leave credits.'
                    : null;

                // Profile / My Leave: primary line (fraction) + status_summary (detail).
                if ($eligible) {
                    $display = "{$remaining}/{$annual} credits (Eligible)";
                    $statusSummary = $consultant
                        ? 'Eligible for paid leave credits (Consultant + paid leave enabled + 1 year since Hire Date)'
                        : 'Eligible for paid leave credits (Regular + 1 year since Hire Date)';
                } else {
                    // Single line for any ineligible employee (probationary, project-based, Regular <1 year, or non-Regular).
                    $display = "0/{$annual} - Not yet eligible (under 1 year since Hire Date)";
                    if ($projectBased) {
                        $display = "0/{$annual} - Not eligible (project-based)";
                        $statusSummary = 'Not eligible: project-based employees do not receive paid leave credits.';
                    } elseif ($consultant && ! $consultantPaidLeavePolicy) {
                        $display = "0/{$annual} - Not eligible (consultant paid leave disabled)";
                        $statusSummary = 'Not eligible: enable Allow paid leave for Consultant in Policy Settings → Employment.';
                    } elseif ($consultant && ! $oneYear) {
                        $display = "0/{$annual} - Not yet eligible (under 1 year since Hire Date)";
                        $statusSummary = 'Complete 1 full year from Hire Date to unlock paid leave credits.';
                    } elseif ($probationary) {
                        $statusSummary = 'Not yet eligible: probationary employees do not receive paid leave credits';
                    } elseif ($regular && ! $oneYear) {
                        $statusSummary = 'Complete 1 full year from Hire Date to unlock paid leave credits.';
                    } else {
                        $statusSummary = 'Not eligible: paid leave credits require Regular status and one full year since Hire Date';
                    }
                }

                $warning = null;
                if ($eligible && $effectiveAvailable <= 0 && $pendingReserved === 0) {
                    $warning = 'No paid leave credits left. New credit-consuming leave will be unpaid.';
                } elseif ($eligible && $effectiveAvailable <= 0) {
                    $warning = 'No paid leave credits left after pending requests. Additional days may be unpaid.';
                } elseif (! $eligible) {
                    $warning = $unpaidLeaveNotice;
                }

                $resetDate = $user->leave_credits_reset_date;
                if ($eligible && $resetDate === null) {
                    $tz = config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
                    $scheduledReset = self::annualResetDateForYear(Carbon::now($tz)->year, $tz);
                    if (Carbon::now($tz)->startOfDay()->greaterThanOrEqualTo($scheduledReset)) {
                        $resetDate = $scheduledReset;
                    }
                }
                $nextReset = self::nextAnnualResetDate($resetDate);

                return [
                    'remaining' => $remaining,
                    'annual_allocation' => $annual,
                    'reset_date' => $resetDate?->toDateString(),
                    'last_recharged_display' => self::lastAnnualRechargeDisplay($resetDate),
                    'recharge_policy' => self::annualRechargePolicyCopy(),
                    'next_reset_date' => $nextReset->toDateString(),
                    'next_recharge_display' => 'Next recharge on '.$nextReset->format('M j, Y'),
                    'pending_reserved_days' => $pendingReserved,
                    'effective_available' => $effectiveAvailable,
                    'eligible_for_paid_leave_pool' => $eligible,
                    'is_regular_employment' => $regular,
                    'probationary' => $probationary,
                    'has_one_year_of_service' => $this->hasCompletedOneYearOfService($user),
                    'employment_status' => $user->employment_status,
                    'service_anchor_date' => $this->leaveCreditsServiceAnchorDate($user)?->toDateString(),
                    'regular_service_start_date' => $this->leaveCreditsServiceAnchorDate($user)?->toDateString(),
                    'display' => $display,
                    'status_summary' => $statusSummary,
                    'unpaid_leave_notice' => $unpaidLeaveNotice,
                    'warning' => $warning,
                ];
            }
        );
    }
}
