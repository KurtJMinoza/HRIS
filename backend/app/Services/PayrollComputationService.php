<?php

namespace App\Services;

use App\Enums\EmploymentStatus;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceLog;
use App\Models\DeductionScheduleSetting;
use App\Models\EmployeeCompensationComponent;
use App\Models\EmployeeDeduction;
use App\Models\EmployeeOrganizationAssignment;
use App\Models\EmploymentPayrollSetting;
use App\Models\LeaveRequest;
use App\Models\Overtime;
use App\Models\PayrollBatchRun;
use App\Models\Policy;
use App\Models\User;
use App\Models\WorkingSchedule;
use App\Support\EmployeeScheduleResolver;
use App\Support\PayslipGovernmentDeductionBuckets;
use App\Contracts\PayrollBulkComputation;
use App\Contracts\PayrollDayComputation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Payroll computation — Philippines Labor Code (Arts. 87, 93, 94) aligned with `config('payroll.rules')`.
 *
 * Uses {@see PayrollRulesEngineService}, {@see TimeSegmentationService}, {@see AttendanceSessionService}.
 * Docs: `docs/PAYROLL_RULES_ENGINE.md`; Admin snapshot: `GET /admin/payroll/policy-reference`.
 */
class PayrollComputationService implements PayrollBulkComputation
{
    private const DAY_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    /** @var array<string, ?LeaveRequest> */
    private array $approvedLeaveForDateCache = [];

    /** @var array<string, string> */
    private array $dayStatusCache = [];

    /** @var array<string, float> */
    private array $overtimeHoursCache = [];

    /** @var array<string, bool> */
    private array $overtimeExistsCache = [];

    /** @var array<string, bool> */
    private array $attendanceLogExistsCache = [];

    /** @var array<string, list<Overtime>> */
    private array $approvedOvertimeByUserDate = [];

    private ?int $activePayrollBatchRunId = null;

    private ?int $activePayrollCompanyId = null;

    /** @var array<int, int|null> */
    private array $activeAssignmentIdsByUser = [];

    public function __construct(
        private readonly OvertimePayrollService $overtimePayroll,
        private readonly PayrollRulesEngineService $rulesEngine,
        private readonly PayrollCalculatorService $payrollCalculator,
        private readonly ScheduleRateService $scheduleRateService,
        private readonly TimeSegmentationService $timeSegmentation,
        private readonly AttendanceSessionService $attendanceSession,
        private readonly HolidayCalendarService $holidayCalendar,
        private readonly HolidayService $holidayService,
        private readonly HolidayEligibilityService $holidayEligibility,
        private readonly HolidayPayEvaluationService $holidayPayEvaluation,
        private readonly PolicyResolverService $policyResolver,
        private readonly DataScopeService $dataScopeService,
        private readonly DeductionScheduleService $deductionScheduleService,
        private readonly DeductionApplicationService $deductionApplicationService,
        private readonly LoanAmortizationService $loanAmortizationService,
        private readonly GovernmentDeductionExemptionResolver $governmentExemptionResolver,
        private readonly OvertimeAutoApproveService $overtimeAutoApprove,
        private readonly ?EmploymentPayrollPolicyApplicator $employmentPayrollPolicyApplicator = null,
    ) {}

    public function flushRuntimeCaches(): void
    {
        $this->approvedLeaveForDateCache = [];
        $this->dayStatusCache = [];
        $this->overtimeHoursCache = [];
        $this->overtimeExistsCache = [];
        $this->approvedOvertimeByUserDate = [];
        $this->activePayrollBatchRunId = null;
        $this->activePayrollCompanyId = null;
        $this->activeAssignmentIdsByUser = [];
        $this->attendanceLogExistsCache = [];
        $this->attendanceSession->flushRuntimeCache();
        $this->policyResolver->flushRuntimeCaches();
        $this->holidayService->flushRuntimeCaches();
    }

    /**
     * Load attendance corrections, logs, approved OT stubs, approved leaves, and overtime aggregates once for
     * all employees in the pay window so bulk payslip generation avoids per-employee-per-day queries.
     *
     * Pair with {@see endBulkPayrollAttendancePrefetch()} in a {@code finally} block.
     *
     * @param  list<int>  $userIds
     * @return array{
     *     corrections_ms: float,
     *     ot_stub_ms: float,
     *     logs_ms: float,
     *     load_leaves_ms: float,
     *     load_overtime_ms: float,
     * }
     */
    public function beginBulkPayrollAttendancePrefetch(
        array $userIds,
        Carbon $from,
        Carbon $to,
        ?int $companyId = null,
        ?int $payrollBatchRunId = null
    ): array {
        $out = [
            'corrections_ms' => 0.0,
            'ot_stub_ms' => 0.0,
            'logs_ms' => 0.0,
            'load_leaves_ms' => 0.0,
            'load_overtime_ms' => 0.0,
            'corrections_count' => 0,
            'logs_count' => 0,
            'leave_rows_count' => 0,
            'overtime_rows_count' => 0,
        ];

        $ids = array_values(array_unique(array_map(static fn ($id) => (int) $id, $userIds)));
        if ($ids === []) {
            return $out;
        }

        $this->activePayrollCompanyId = $companyId !== null && $companyId > 0 ? $companyId : null;
        $this->activePayrollBatchRunId = $payrollBatchRunId !== null && $payrollBatchRunId > 0 ? $payrollBatchRunId : null;
        $this->activeAssignmentIdsByUser = $this->resolvePayrollAssignmentIdsForUsers($ids, $to);

        $sessionTimings = $this->attendanceSession->beginBulkPayrollSession(
            $ids,
            $from->toDateString(),
            $to->toDateString()
        );
        $out['corrections_ms'] = (float) ($sessionTimings['corrections_ms'] ?? 0);
        $out['ot_stub_ms'] = (float) ($sessionTimings['ot_stub_ms'] ?? 0);
        $out['logs_ms'] = (float) ($sessionTimings['logs_ms'] ?? 0);
        $out['corrections_count'] = (int) ($sessionTimings['corrections_count'] ?? 0);
        $out['logs_count'] = (int) ($sessionTimings['logs_count'] ?? 0);

        $__t = microtime(true);
        $this->seedBulkLeaveCachesForPayWindow($ids, $from, $to);
        $out['load_leaves_ms'] = (microtime(true) - $__t) * 1000;
        $out['leave_rows_count'] = count($this->approvedLeaveForDateCache);

        $__t = microtime(true);
        $this->seedBulkOvertimeCachesForPayWindow($ids, $from, $to);
        $out['load_overtime_ms'] = (microtime(true) - $__t) * 1000;
        $out['overtime_rows_count'] = count(array_filter($this->overtimeExistsCache));

        $tz = $this->getTimezone();
        $__t = microtime(true);
        $this->seedBulkAttendanceLogExistsCache($ids, $from, $to, $tz);
        $out['seed_attendance_log_cache_ms'] = (microtime(true) - $__t) * 1000;

        $__t = microtime(true);
        $this->holidayCalendar->preloadYearsForDateRange($from->toDateString(), $to->toDateString());
        $this->holidayService->preloadSwapHolidaysForRange($from->toDateString(), $to->toDateString());
        $this->preloadPoliciesForUsers($ids, $from, $to);
        $out['load_compute_context_ms'] = (microtime(true) - $__t) * 1000;

        return $out;
    }

    /**
     * @param  list<int>  $userIds
     */
    private function seedBulkAttendanceLogExistsCache(array $userIds, Carbon $from, Carbon $to, string $tz): void
    {
        /** @var array<string, true> $datesWithLogs */
        $datesWithLogs = [];
        foreach ($this->attendanceSession->bulkLogsByUserId() as $uid => $logs) {
            foreach ($logs as $log) {
                $verifiedAt = $log->verified_at;
                if ($verifiedAt === null) {
                    continue;
                }
                $localDate = $verifiedAt->copy()->timezone($tz)->toDateString();
                $datesWithLogs[(int) $uid.'|'.$localDate.'|'.$tz] = true;
            }
        }

        foreach ($userIds as $uid) {
            $cursor = $from->copy();
            while ($cursor->lessThanOrEqualTo($to)) {
                $dk = $cursor->toDateString();
                $cacheKey = (int) $uid.'|'.$dk.'|'.$tz;
                $this->attendanceLogExistsCache[$cacheKey] = isset($datesWithLogs[$cacheKey]);
                $cursor->addDay();
            }
        }
    }

    /**
     * @param  list<int>  $userIds
     */
    private function preloadPoliciesForUsers(array $userIds, Carbon $from, Carbon $to): void
    {
        $users = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'company_id', 'branch_id']);
        $scopes = [];
        $seen = [];
        foreach ($users as $user) {
            $companyId = $user->getEffectiveCompanyId();
            $branchId = $user->branch_id !== null ? (int) $user->branch_id : null;
            $key = ($companyId ?? 'null').'|'.($branchId ?? 'null');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $scopes[] = ['company_id' => $companyId, 'branch_id' => $branchId];
        }
        if ($scopes === []) {
            return;
        }
        $this->policyResolver->preloadActivePoliciesForDateRange(
            $scopes,
            $from->toDateString(),
            $to->toDateString()
        );
    }

    public function endBulkPayrollAttendancePrefetch(): void
    {
        $this->attendanceSession->endBulkPayrollSession();
    }

    /**
     * @param  list<int>  $userIds
     */
    public function preloadGovernmentExemptionSettings(array $userIds): void
    {
        $this->governmentExemptionResolver->preloadSettings($userIds);
    }

    public function clearGovernmentExemptionPreload(): void
    {
        $this->governmentExemptionResolver->clearPreload();
    }

    /**
     * @param  list<int>  $userIds
     */
    private function seedBulkLeaveCachesForPayWindow(array $userIds, Carbon $from, Carbon $to): void
    {
        $ids = array_values(array_unique(array_map(static fn ($id) => (int) $id, $userIds)));
        if ($ids === []) {
            return;
        }

        $leaves = LeaveRequest::query()
            ->whereIn('user_id', $ids)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->orderByDesc('id')
            ->get();

        /** @var array<int, list<LeaveRequest>> */
        $byUser = [];
        foreach ($leaves as $lr) {
            $uid = (int) $lr->user_id;
            $byUser[$uid][] = $lr;
        }

        foreach ($ids as $uid) {
            $cursor = $from->copy();
            while ($cursor->lessThanOrEqualTo($to)) {
                $dk = $cursor->toDateString();
                $chosen = null;
                foreach ($byUser[$uid] ?? [] as $lr) {
                    $sd = $lr->start_date instanceof Carbon
                        ? $lr->start_date->toDateString()
                        : Carbon::parse((string) $lr->start_date)->toDateString();
                    $ed = $lr->end_date instanceof Carbon
                        ? $lr->end_date->toDateString()
                        : Carbon::parse((string) $lr->end_date)->toDateString();
                    if ($dk >= $sd && $dk <= $ed) {
                        $chosen = $lr;
                        break;
                    }
                }
                $this->approvedLeaveForDateCache[$uid.'|'.$dk] = $chosen;
                $cursor->addDay();
            }
        }
    }

    /**
     * Warm {@see $overtimeHoursCache} / {@see $overtimeExistsCache} for the pay window ±1 day (prev-day OT fallback).
     *
     * @param  list<int>  $userIds
     */
    private function seedBulkOvertimeCachesForPayWindow(array $userIds, Carbon $from, Carbon $to): void
    {
        $ids = array_values(array_unique(array_map(static fn ($id) => (int) $id, $userIds)));
        if ($ids === []) {
            return;
        }

        $fromExt = $from->copy()->startOfDay()->subDay();
        $toExt = $to->copy()->startOfDay()->addDay();

        foreach ($ids as $uid) {
            $cursor = $fromExt->copy();
            while ($cursor->lessThanOrEqualTo($toExt)) {
                $d = $cursor->toDateString();
                $existsKey = $uid.'|'.$d;
                $this->overtimeExistsCache[$existsKey] = false;
                foreach ([Overtime::STATUS_APPROVED, Overtime::STATUS_PENDING] as $st) {
                    $this->overtimeHoursCache[$existsKey.'|'.$st] = 0.0;
                }
                $cursor->addDay();
            }
        }

        $this->approvedOvertimeByUserDate = $this->overtimePayroll->prefetchApprovedByUserDate(
            $ids,
            $from,
            $to,
            $this->activePayrollCompanyId,
            $this->activePayrollBatchRunId,
            $this->activeAssignmentIdsByUser
        );

        foreach ($this->approvedOvertimeByUserDate as $key => $records) {
            [$uidStr, $d] = explode('|', $key, 2);
            $uid = (int) $uidStr;
            $existsKey = $uid.'|'.$d;
            $this->overtimeExistsCache[$existsKey] = true;
            $approvedHours = 0.0;
            foreach ($records as $ot) {
                $approvedHours += (float) ($ot->approved_ot_hours ?? $ot->computed_hours ?? 0);
            }
            $hk = $existsKey.'|'.Overtime::STATUS_APPROVED;
            $this->overtimeHoursCache[$hk] = ($this->overtimeHoursCache[$hk] ?? 0.0) + $approvedHours;
        }

        $pendingRows = Overtime::query()
            ->whereIn('user_id', $ids)
            ->where('status', Overtime::STATUS_PENDING)
            ->whereDate('date', '>=', $fromExt->toDateString())
            ->whereDate('date', '<=', $toExt->toDateString())
            ->get(['user_id', 'date', 'status', 'computed_hours']);

        foreach ($pendingRows as $ot) {
            $d = $ot->date instanceof Carbon
                ? $ot->date->toDateString()
                : Carbon::parse((string) $ot->date)->toDateString();
            $uid = (int) $ot->user_id;
            $existsKey = $uid.'|'.$d;
            $this->overtimeExistsCache[$existsKey] = true;
            $hk = $existsKey.'|'.Overtime::STATUS_PENDING;
            $this->overtimeHoursCache[$hk] = ($this->overtimeHoursCache[$hk] ?? 0.0) + (float) ($ot->computed_hours ?? 0);
        }
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, int|null>
     */
    private function resolvePayrollAssignmentIdsForUsers(array $userIds, Carbon $asOf): array
    {
        $ids = array_values(array_unique(array_map(static fn ($id) => (int) $id, $userIds)));
        if ($ids === []) {
            return [];
        }

        $out = array_fill_keys($ids, null);
        if (! \Illuminate\Support\Facades\Schema::hasTable('employee_organization_assignments')) {
            return $out;
        }

        $rows = EmployeeOrganizationAssignment::query()
            ->whereIn('employee_id', $ids)
            ->where('is_active', true)
            ->where(function ($q) use ($asOf): void {
                $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $asOf->toDateString());
            })
            ->where(function ($q) use ($asOf): void {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $asOf->toDateString());
            })
            ->orderByDesc('is_primary')
            ->orderByDesc('id')
            ->get(['id', 'employee_id']);

        foreach ($rows as $row) {
            $uid = (int) $row->employee_id;
            if (array_key_exists($uid, $out) && $out[$uid] === null) {
                $out[$uid] = (int) $row->id;
            }
        }

        return $out;
    }

    public function getTimezone(): string
    {
        return config('attendance.timezone', config('app.timezone', 'Asia/Manila'));
    }

    /**
     * Schedule + daily rate for a single refund/computation date (historical schedule when applicable).
     *
     * @return array{effective_schedule: array, daily_rate: float, timezone: string}
     */
    public function resolveSingleDayComputationContext(User $user, Carbon $date): array
    {
        $tz = $this->getTimezone();
        $day = $date->copy()->timezone($tz)->startOfDay();
        [$effectiveSchedule] = $this->resolveEffectiveScheduleForDailyComputation($user, $day);
        $computed = $this->computeEmployeePayroll($user, $day->copy(), $day->copy());

        return [
            'effective_schedule' => $effectiveSchedule,
            'daily_rate' => (float) ($computed['daily_rate'] ?? 0),
            'timezone' => $tz,
        ];
    }

    /**
     * Resolve effective schedule for a user (JSON schedule or WorkingSchedule).
     */
    public function resolveEffectiveSchedule(User $user): ?array
    {
        return $this->scheduleRateService->resolveEffectiveSchedule($user);
    }

    /**
     * Schedule for Admin Daily Computation when the employee has no JSON schedule and no WorkingSchedule.
     * Matches typical PH office (Mon–Sat 08:00–17:00 with lunch) so attendance + OT still appear in the list
     * (same expectation as Attendance reports, which do not skip unscheduled employees with punches).
     */
    private function defaultOfficeScheduleFallback(): array
    {
        $grace = (int) config('attendance.grace_period_minutes', 5);
        $otBuf = (int) config('attendance.overtime_buffer_minutes', 15);
        $workDay = [
            'in' => '08:00',
            'out' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'grace_period_minutes' => $grace,
            'early_timeout_minutes' => null,
            'overtime_buffer_minutes' => $otBuf,
        ];
        $out = [];
        foreach (self::DAY_KEYS as $key) {
            $out[$key] = ($key === 'sun') ? null : $workDay;
        }

        return $out;
    }

    /**
     * @return array{0: array, 1: bool} [schedule, usedFallback]
     */
    private function resolveEffectiveScheduleForDailyComputation(User $user, Carbon|string|null $date = null): array
    {
        $assigned = $date !== null
            ? EmployeeScheduleResolver::resolveForDate($user, $date)
            : $this->resolveEffectiveSchedule($user);
        if ($assigned !== null) {
            return [$assigned, false];
        }

        return [$this->defaultOfficeScheduleFallback(), true];
    }

    private function buildScheduleFromWorkingSchedule(?WorkingSchedule $ws): ?array
    {
        return $this->scheduleRateService->buildScheduleFromWorkingSchedule($ws);
    }

    /**
     * Get day key (sun–sat) for a date.
     */
    public function dayKeyForDate(Carbon $date): string
    {
        $w = max(0, min(6, (int) $date->format('w')));

        return self::DAY_KEYS[$w];
    }

    /**
     * Is this date a rest day for the user's schedule?
     */
    public function isRestDay(array $effectiveSchedule, Carbon $date): bool
    {
        $dayKey = $this->dayKeyForDate($date);

        return ! isset($effectiveSchedule[$dayKey]) || $effectiveSchedule[$dayKey] === null;
    }

    /**
     * Get holiday for a date (regular, special, company, double).
     * Also checks swap holidays with coverage.
     *
     * @return array{name: string, type: string}|null
     */
    public function getHolidayForDate(
        string $dateKey,
        ?int $companyId = null,
        ?int $branchId = null,
        ?int $departmentId = null,
        ?int $employeeId = null
    ): ?array
    {
        $row = $this->holidayCalendar->holidayForDate($dateKey, $companyId, $branchId, $departmentId, $employeeId);
        if (! $row) {
            return null;
        }

        return ['name' => $row['name'], 'type' => $row['type']];
    }

    /**
     * Get holiday for a date with full swap coverage resolution for a specific user.
     *
     * @return array{name: string, type: string, is_swap?: bool}|null
     */
    public function getHolidayForUserDate(User $user, string $dateKey): ?array
    {
        $row = $this->holidayService->resolveHolidayForPayroll($user, $dateKey);
        if (! $row) {
            return null;
        }

        return [
            'name' => $row['name'],
            'type' => $row['type'],
            'is_swap' => $row['is_swap'] ?? false,
        ];
    }

    /**
     * Night differential: +10% for work between 10PM and 6AM.
     * Returns 1.10 for ND hours; 1.0 for non-ND.
     */
    public function getNightDifferentialMultiplier(): float
    {
        return (float) (config('payroll.night_differential_multiplier', 1.10));
    }

    /**
     * Split worked minutes into day vs night (10PM–6AM).
     *
     * @return array{day_minutes: int, night_minutes: int}
     */
    public function splitDayAndNightMinutes(
        Carbon $timeIn,
        Carbon $timeOut,
        string $dateKey,
        ?string $tz = null
    ): array {
        $tz = $tz ?? $this->getTimezone();
        $ndStart = (int) config('payroll.night_differential_start_hour', 22); // 10PM
        $ndEnd = (int) config('payroll.night_differential_end_hour', 6);     // 6AM

        $dayMinutes = 0;
        $nightMinutes = 0;

        $in = $timeIn->copy()->timezone($tz);
        $out = $timeOut->copy()->timezone($tz);

        $cursor = $in->copy();
        $stepMinutes = 1;
        $totalMinutes = (int) $in->diffInMinutes($out);

        for ($m = 0; $m < $totalMinutes; $m += $stepMinutes) {
            $minStep = min($stepMinutes, $totalMinutes - $m);
            $hour = (int) $cursor->format('G');
            $isNight = $hour >= $ndStart || $hour < $ndEnd;
            if ($isNight) {
                $nightMinutes += $minStep;
            } else {
                $dayMinutes += $minStep;
            }
            $cursor->addMinutes($minStep);
        }

        return ['day_minutes' => $dayMinutes, 'night_minutes' => $nightMinutes];
    }

    /**
     * Split minutes into regular (≤8h) vs overtime (>8h) and day vs night.
     *
     * @return array{
     *   regular_day: int,
     *   regular_night: int,
     *   ot_day: int,
     *   ot_night: int,
     *   total_minutes: int
     * }
     */
    public function splitRegularAndOvertimeWithND(
        Carbon $timeIn,
        Carbon $timeOut,
        string $dateKey,
        int $requiredMinutes,
        ?string $tz = null
    ): array {
        $tz = $tz ?? $this->getTimezone();
        $workedMinutes = (int) $timeIn->diffInMinutes($timeOut);
        $regularMinutes = min($workedMinutes, $requiredMinutes);
        $otMinutes = max(0, $workedMinutes - $requiredMinutes);

        $regularEnd = $timeIn->copy()->addMinutes($regularMinutes);
        $splitRegular = $this->splitDayAndNightMinutes($timeIn, $regularEnd, $dateKey, $tz);
        $splitOt = $otMinutes > 0
            ? $this->splitDayAndNightMinutes($regularEnd, $timeOut, $dateKey, $tz)
            : ['day_minutes' => 0, 'night_minutes' => 0];

        return [
            'regular_day' => $splitRegular['day_minutes'],
            'regular_night' => $splitRegular['night_minutes'],
            'ot_day' => $splitOt['day_minutes'],
            'ot_night' => $splitOt['night_minutes'],
            'total_minutes' => $workedMinutes,
        ];
    }

    /**
     * Compute hourly rate from daily rate (daily / 8).
     */
    public function hourlyRateFromDaily(float $dailyRate): float
    {
        return $dailyRate / 8.0;
    }

    /**
     * Compute pay for a single day with full breakdown (audit-grade).
     *
     * @return array{
     *   date: string,
     *   is_rest_day: bool,
     *   holiday: array{name: string, type: string}|null,
     *   status: string,
     *   conditions: array,
     *   breakdown: array,
     *   total_pay: float,
     *   worked_minutes: int,
     *   required_minutes: int,
     *   regular_day_minutes: int,
     *   regular_night_minutes: int,
     *   ot_day_minutes: int,
     *   ot_night_minutes: int,
     *   late_deduction_minutes: int,
     *   undertime_deduction_minutes: int,
     *   ...audit fields
     * }
     */
    public function computeDayPayroll(
        User $user,
        string $dateKey,
        ?Carbon $timeIn,
        ?Carbon $timeOut,
        array $effectiveSchedule,
        float $dailyRate,
        ?string $tz = null
    ): array {
        $tz = $tz ?? $this->getTimezone();
        $dayKey = $this->dayKeyForDate(Carbon::parse($dateKey, $tz));
        $daySchedule = $effectiveSchedule[$dayKey] ?? null;
        $isRestDay = $this->isRestDay($effectiveSchedule, Carbon::parse($dateKey, $tz));
        $worked = $timeIn !== null && $timeOut !== null;
        $companyId = $user->getEffectiveCompanyId();
        $branchId = $user->branch_id;
        $policy = $this->policyResolver->getActivePolicy($companyId, $branchId, $dateKey);
        $holidayContext = $this->resolvePayrollEarningsHolidayContext($user, $dateKey, $worked, $policy);
        $holiday = $holidayContext['holiday'];
        $calendarScopeMatch = $holidayContext['calendar_scope_match'];

        // Match multi-option flexible days from punches before required minutes / segmentation.
        // Without this, Default 08:00–17:00 is used and a 12:00–21:00 Option 2 day only pays ~4h.
        if (is_array($daySchedule) && ($timeIn !== null || $timeOut !== null)) {
            $daySchedule = app(ScheduleComputationService::class)
                ->resolveFlexibleShiftForAttendance($dateKey, $daySchedule, $timeIn, $timeOut, $tz)['schedule'];
        }

        // For rest days with clock times, use a reference workday schedule so
        // late/undertime/break deduction runs identically to ordinary workdays.
        $computationSchedule = is_array($daySchedule) ? $daySchedule : null;
        if ($isRestDay && $worked && (! is_array($daySchedule) || empty($daySchedule['in']))) {
            $computationSchedule = AttendanceStatusService::firstWorkdaySchedule($effectiveSchedule);
            if (is_array($computationSchedule) && ($timeIn !== null || $timeOut !== null)) {
                $computationSchedule = app(ScheduleComputationService::class)
                    ->resolveFlexibleShiftForAttendance($dateKey, $computationSchedule, $timeIn, $timeOut, $tz)['schedule'];
            }
        }

        // Phase 2: Rules Engine – resolve rule code and multipliers (policy-aware)
        $holidayPolicy = $holiday !== null
            ? $this->holidayEligibility->resolveEffectivePolicy($policy, $holiday, $companyId)
            : [];
        $resolvedHolidayType = $holiday !== null
            ? $this->holidayEligibility->resolvedPayrollHolidayType($holiday, $holidayPolicy)
            : null;
        $ruleCode = $this->rulesEngine->resolveRuleCode($isRestDay, $resolvedHolidayType);
        $multipliers = $this->rulesEngine->getMultipliersForRule($ruleCode, $policy);
        $holidayEligibility = $holiday !== null
            ? $this->holidayEligibility->determineEligibility(
                $user,
                $holiday,
                $dateKey,
                $worked,
                $policy,
                $calendarScopeMatch
            )
            : null;
        $holidayQualification = $holidayEligibility !== null
            ? [
                'eligible' => $holidayEligibility['eligible'],
                'attendance_requirement_met' => $holidayEligibility['attendance_requirement_met'],
                'reason' => $holidayEligibility['reason'],
                'rule' => $holidayEligibility['rule'],
            ]
            : null;
        if ($holiday !== null && $holidayQualification !== null && ! $holidayQualification['eligible'] && $worked) {
            // Ineligible employees receive ordinary rates instead of holiday premiums.
            $multipliers = $this->rulesEngine->getMultipliersForRule('ORD', $policy);
        }
        $first8 = $multipliers['first_8'];
        $otMult = $multipliers['ot'];
        $ndBase = $multipliers['nd_base'] ?? $first8;
        $ndPremium = (float) ($multipliers['nd_addon'] ?? config('payroll.nd_premium', 0.10));

        $ndConfig = $this->policyResolver->getNdConfig($policy);
        $ndStartHour = $ndConfig['start_hour'] ?? null;
        $ndEndHour = $ndConfig['end_hour'] ?? null;

        $hourlyRate = $this->hourlyRateFromDaily($dailyRate);
        $requiredMinutes = $computationSchedule
            ? AttendanceStatusService::getRequiredWorkingMinutes($dateKey, $computationSchedule, $tz)
            : 0;

        $conditions = [
            'rule_code' => $ruleCode,
            'is_rest_day' => $isRestDay,
            'holiday_type' => $holiday['type'] ?? null,
            'holiday_name' => $holiday['name'] ?? null,
            'first_8' => $first8,
            'ot' => $otMult,
            'nd_base' => $ndBase,
            'holiday_eligible' => $holidayQualification['eligible'] ?? null,
            'holiday_attendance_requirement_met' => $holidayQualification['attendance_requirement_met'] ?? null,
            'holiday_attendance_rule_applied' => $holidayQualification['rule'] ?? null,
            'holiday_eligibility_reason' => $holidayQualification['reason'] ?? null,
            'holiday_employment_type' => $holidayEligibility['employment_type'] ?? null,
            'holiday_policy_match' => $holidayEligibility['policy_match'] ?? null,
            'holiday_unworked_multiplier' => $holiday !== null
                ? $this->holidayEligibility->unworkedMultiplier($holiday, $holidayPolicy)
                : null,
        ];

        $breakdown = [];
        $totalPay = 0.0;
        $workedMinutes = 0;
        $regularDayMinutes = 0;
        $regularNightMinutes = 0;
        $otDayMinutes = 0;
        $otNightMinutes = 0;
        $lateDeductionMinutes = 0;
        $undertimeDeductionMinutes = 0;

        if (! $timeIn || ! $timeOut) {
            $status = $this->resolveDayStatus($user, $dateKey, $daySchedule);
            $breakdown = [];
            $totalPay = 0.0;
            $workedMinutes = 0;
            $regularDayMinutes = 0;
            $regularNightMinutes = 0;

            $holidayPremiumPayForLeave = 0.0;
            $unworkedHolidayApplied = false;
            if ($holiday !== null) {
                $holidayPay = $this->holidayEligibility->computeHolidayPay($user, [
                    'date_key' => $dateKey,
                    'worked' => false,
                    'daily_rate' => $dailyRate,
                    'hourly_rate' => $hourlyRate,
                    'required_minutes' => $requiredMinutes,
                    'is_rest_day' => $isRestDay,
                ], $holiday, $policy);

                if (($holidayPay['holiday_premium_pay'] ?? 0) > 0) {
                    $holidayPremiumPayForLeave = (float) $holidayPay['holiday_premium_pay'];
                    $totalPay = $holidayPremiumPayForLeave;
                    $status = 'holiday';
                    $unworkedHolidayApplied = true;
                    if (is_array($holidayPay['breakdown'] ?? null)) {
                        $breakdown[] = $holidayPay['breakdown'];
                    }
                }
            }

            $nonWorkingHolidayType = $holiday !== null
                ? $this->holidayEligibility->normalizeHolidayType($holiday['type'] ?? null)
                : null;
            if (! $unworkedHolidayApplied
                && in_array($status, ['leave', 'halfday'], true)
                && ! in_array($nonWorkingHolidayType, ['regular', 'double', 'special'], true)) {
                $leave = $this->approvedPrimaryLeaveForDate($user, $dateKey);
                $leaveCredits = app(LeaveCreditService::class);
                if ($leave && $leaveCredits->consumesCredits((string) $leave->type) && ! $isRestDay) {
                    if ($leaveCredits->dateIsPaidLeavePortion($user, $leave, $dateKey)) {
                        $paid = $this->computePaidLeaveCompensationForDay(
                            $daySchedule,
                            $leave,
                            $dailyRate,
                            $hourlyRate,
                            $first8,
                            $requiredMinutes,
                            $holiday
                        );
                        $totalPay = $paid['total_pay'];
                        $breakdown = $paid['breakdown'];
                        $workedMinutes = $paid['worked_minutes'];
                        $regularDayMinutes = $paid['regular_day_minutes'];
                        $regularNightMinutes = $paid['regular_night_minutes'];
                        $holidayPremiumPayForLeave = (float) ($paid['holiday_premium_pay'] ?? 0.0);
                    } else {
                        $breakdown = [[
                            'component' => 'unpaid_leave',
                            'amount' => 0.0,
                            'note' => 'Approved leave without paid leave credits (probationary, exhausted pool, or unpaid portion of request).',
                            'leave_type' => $leave->type,
                        ]];
                    }
                }
            }

            // Approved OT is payable even without a complete IN+OUT pair (rest day / partial punch).
            $noPunchOtComp = $this->computeApprovedOvertimeCompensationForDay(
                $user,
                $dateKey,
                $hourlyRate,
                $policy,
                $ruleCode,
                0,
                $daySchedule,
                $tz
            );
            $noPunchApprovedOtHours = (float) ($noPunchOtComp['payable_hours'] ?? 0);
            $noPunchOtPay = (float) ($noPunchOtComp['ot_pay'] ?? 0);
            $noPunchOtApplied = $noPunchApprovedOtHours;
            $noPunchHasOtRequest = $noPunchApprovedOtHours > 0.0001
                || $this->hasOvertimeRequestForWorkday($user, $dateKey, Carbon::parse($dateKey, $tz)->startOfDay());
            $otDayMinutes = 0;

            $noPunchNdPay = (float) ($noPunchOtComp['nd_pay'] ?? 0);
            $noPunchNdMinutes = (int) ($noPunchOtComp['nd_minutes'] ?? 0);
            $noPunchAllowNd = $noPunchApprovedOtHours > 0.0001;

            if ($noPunchApprovedOtHours > 0.0001 && $noPunchOtPay > 0) {
                $totalPay += $noPunchOtPay;
                $otDayMinutes = (int) round($noPunchApprovedOtHours * 60);
                foreach ($noPunchOtComp['items'] ?? [] as $item) {
                    $payableHours = (float) ($item['payable_hours'] ?? $item['approved_hours'] ?? 0);
                    $breakdown[] = [
                        'component' => 'ot_pay',
                        'overtime_id' => $item['overtime_id'] ?? null,
                        'hours' => $payableHours,
                        'minutes' => (int) round($payableHours * 60),
                        'approved_hours' => (float) ($item['approved_hours'] ?? 0),
                        'rate' => $hourlyRate,
                        'multiplier' => (float) ($item['multiplier'] ?? $otMult),
                        'amount' => (float) ($item['amount'] ?? 0),
                        'ph_ot_rule' => $item['ph_ot_rule'] ?? $ruleCode,
                        'ot_type' => $item['ot_type'] ?? null,
                        'note' => 'Approved overtime without clock logs.',
                        'no_clock' => true,
                    ];
                }
            }
            if ($noPunchAllowNd && $noPunchNdPay > 0) {
                $totalPay += $noPunchNdPay;
                $breakdown[] = [
                    'component' => 'nd_pay',
                    'minutes' => $noPunchNdMinutes,
                    'rate' => $hourlyRate,
                    'premium' => $ndPremium,
                    'multiplier' => $otMult,
                    'amount' => round($noPunchNdPay, 2),
                    'nd_premium_applied' => true,
                    'source' => 'approved_overtime',
                    'approved_overtime_items' => $noPunchOtComp['nd_items'] ?? $noPunchOtComp['items'] ?? [],
                ];
            }

            $base = $this->buildDayResult($dateKey, $isRestDay, $holiday, $status, $conditions, $breakdown, $totalPay, $workedMinutes, $regularDayMinutes, $regularNightMinutes, 0, $noPunchNdMinutes, $requiredMinutes, $lateDeductionMinutes, $undertimeDeductionMinutes);

            $leaveRegularPay = ($holidayPremiumPayForLeave > 0.0001)
                ? round($totalPay - $holidayPremiumPayForLeave - $noPunchOtPay - $noPunchNdPay, 2)
                : round($totalPay - $noPunchOtPay - $noPunchNdPay, 2);

            return array_merge($base, [
                'policy_id' => $policy?->id,
                'policy_snapshot' => $this->policyResolver->buildPolicySnapshot($policy, $ruleCode),
                'regular_pay' => max(0.0, $leaveRegularPay),
                'ot_pay' => $noPunchOtPay,
                'nd_pay' => round($noPunchNdPay, 2),
                'holiday_premium_pay' => round($holidayPremiumPayForLeave, 2),
                'approved_ot_hours' => (float) ($noPunchOtComp['approved_hours'] ?? 0),
                'approved_ot_requested_hours' => (float) ($noPunchOtComp['approved_hours'] ?? 0),
                'actual_rendered_ot_hours' => 0.0,
                'payable_ot_hours' => $noPunchApprovedOtHours,
                'approved_overtime_items' => $noPunchOtComp['items'] ?? [],
                'pending_ot_hours' => 0.0,
                'unapproved_ot_hours' => 0.0,
                'has_overtime_request' => $noPunchHasOtRequest,
                'ot_premium_applied_hours' => round($noPunchOtApplied, 2),
                'ot_premium_ratio' => 0.0,
                'uncovered_ot_hours' => 0.0,
                'nd_premium_applied' => $noPunchAllowNd && $noPunchNdPay > 0,
                'ot_day_minutes' => max(0, ($otDayMinutes ?? 0) - $noPunchNdMinutes),
                'ot_night_minutes' => $noPunchNdMinutes,
            ]);
        }

        $timeInTz = $timeIn->copy()->timezone($tz)->startOfMinute();
        $timeOutTz = $timeOut->copy()->timezone($tz)->startOfMinute();

        // Phase 4: Time Segmentation with ND Regular vs ND OT split (net of meal break when schedule has break)
        $seg = $this->timeSegmentation->segment($timeInTz, $timeOutTz, $tz, $computationSchedule, $dateKey, $ndStartHour, $ndEndHour);
        $regSeg = (int) $seg['regular_minutes'];
        $ndReg = (int) ($seg['nd_regular_minutes'] ?? 0);
        $otDayMinutes = (int) $seg['overtime_minutes'] - (int) ($seg['nd_overtime_minutes'] ?? 0);
        $otNightMinutes = (int) ($seg['nd_overtime_minutes'] ?? 0);
        $workedMinutes = (int) $seg['total_minutes'];

        $clockInResult = null;
        if ($computationSchedule) {
            $clockInResult = AttendanceStatusService::getClockInStatus($computationSchedule, $dateKey, $timeInTz);
            $scheduledEnd = AttendanceStatusService::getScheduledEndForDate($dateKey, $computationSchedule, $tz);
            $earlyTimeout = isset($computationSchedule['early_timeout_minutes']) ? (int) $computationSchedule['early_timeout_minutes'] : null;
            $undertimeDeductionMinutes = AttendanceStatusService::getScheduleAwareUndertimeMinutes(
                $dateKey, $computationSchedule, $timeInTz, $timeOutTz, $tz, $earlyTimeout
            );
        }

        // A completed pair at the schedule's exact half-day unit (e.g., 08:00–12:00 on an
        // 08:00–17:00 schedule with a 12:00–13:00 break) is a Half Day, not Undertime.
        // The same schedule engine used by attendance and the kiosk owns the decision.
        $completedHalfDayPair = $computationSchedule !== null
            && ! $isRestDay
            && app(ScheduleComputationService::class)->isCompletedPairHalfDay(
                $dateKey, $computationSchedule, $timeInTz, $timeOutTz, $tz
            );

        // Tardiness / half-day: cap paid regular minutes (net of segmentation) before pay; OT after scheduled end unchanged.
        $paidReg = $regSeg;
        if ($computationSchedule && $clockInResult !== null) {
            $schedStatus = $clockInResult['status'] ?? '';
            if ($schedStatus === 'late') {
                $bucketMin = (int) ($clockInResult['late_minutes'] ?? 0);
                $cap = max(0, $requiredMinutes - $bucketMin);
                $paidReg = min($regSeg, $cap);
            } elseif ($schedStatus === 'half_day') {
                $paidReg = min($regSeg, AttendanceStatusService::getHalfDayRegularCapMinutes($computationSchedule));
            }
        }

        // Grace: full scheduled net regular pay when clock-in is within ±grace minutes of scheduled start
        // (same window as grace / Present), no fractional pay cut vs segmentation (e.g. 8:01 → 8.00h like 07:59).
        if ($computationSchedule && $clockInResult !== null
            && ($clockInResult['status'] ?? '') === 'on_time'
            && $requiredMinutes > 0
            && filter_var(config('attendance.grace_period_full_regular_pay', true), FILTER_VALIDATE_BOOL)) {
            $schedStart = AttendanceStatusService::getScheduledStartForDate($dateKey, $computationSchedule, $tz);
            if ($schedStart) {
                $graceM = AttendanceStatusService::getGraceMinutes($computationSchedule);
                $actualM = (int) $timeInTz->format('G') * 60 + (int) $timeInTz->format('i');
                $schedM = (int) $schedStart->format('G') * 60 + (int) $schedStart->format('i');
                $diffMin = $actualM - $schedM;
                // Segmentation rounds a punch with seconds up to the next unpaid minute
                // (08:05:15 becomes a six-minute shortfall), while attendance correctly
                // classifies it by its displayed minute as within the 08:05 grace cutoff.
                // Allow that one-minute precision delta so payroll impact and regular pay agree.
                $segmentationPrecisionMinutes = 1;
                if (abs($diffMin) <= $graceM
                    && $undertimeDeductionMinutes === 0
                    && $regSeg >= $requiredMinutes - $graceM - $segmentationPrecisionMinutes) {
                    $paidReg = max($paidReg, $requiredMinutes);
                }
            }
        }

        // Payroll Impact / Payslip base: once the employee fully covers the scheduled shift,
        // regular payable minutes must be the schedule's net required minutes. This prevents
        // 7.98h-style drift from second-level punches or minute segmentation on an 8.00h schedule.
        if ($this->coversScheduledRegularShift(
            $dateKey,
            $computationSchedule,
            $timeInTz,
            $timeOutTz,
            $requiredMinutes,
            $undertimeDeductionMinutes,
            $clockInResult,
            $tz
        )) {
            $paidReg = max($paidReg, $requiredMinutes);
        }

        $graceCreditMinutes = max(0, $paidReg - $regSeg);
        $lateDeductionMinutes = max(0, $regSeg - $paidReg);

        // PH Labor Code Art. 83: normal-hours regular pay is capped at 8h/day.
        // Use a fixed 8-hour cap for regular-pay computation (instead of env-config threshold) so
        // long scheduled shifts never inflate payslip "Regular pay" day-equivalent counts.
        // Any minutes beyond 8h/day must flow through overtime policy, not basic regular pay.
        $regularDailyThresholdMinutes = 8 * 60;
        $regularMinutesOverThreshold = 0;
        if ($regularDailyThresholdMinutes > 0 && $paidReg > $regularDailyThresholdMinutes) {
            $regularMinutesOverThreshold = $paidReg - $regularDailyThresholdMinutes;
            $paidReg = $regularDailyThresholdMinutes;
            // Clamp segmented regular + ND regular so ratio / ND split below stays consistent.
            $regSeg = min($regSeg, $regularDailyThresholdMinutes);
            if ($ndReg > $regularDailyThresholdMinutes) {
                $ndReg = $regularDailyThresholdMinutes;
            }
        }

        $ratio = $regSeg > 0 ? ($paidReg / $regSeg) : 0.0;
        $ndRegPaid = (int) round($ndReg * $ratio);
        $regularDayMinutes = (int) round(($regSeg - $ndReg) * $ratio);
        $regularNightMinutes = $ndRegPaid;
        $deltaPaid = $paidReg - $regularDayMinutes - $regularNightMinutes;
        if ($deltaPaid !== 0) {
            $regularDayMinutes += $deltaPaid;
        }

        // Phase 5 (before pay): OT requests from Overtime module — premium pay on approved (configurable) hours.
        $approvedOtComp = $this->computeApprovedOvertimeCompensationForDay(
            $user,
            $dateKey,
            $hourlyRate,
            $policy,
            $ruleCode,
            (int) $seg['overtime_minutes'],
            $daySchedule,
            $tz
        );
        $approvedOtHours = (float) ($approvedOtComp['approved_hours'] ?? 0);
        $approvedOtRequestedHours = $approvedOtHours;
        $pendingOtHours = $this->sumOvertimeHoursForWorkday($user, $dateKey, $timeInTz, Overtime::STATUS_PENDING);
        $hasOvertimeRequest = $this->hasOvertimeRequestForWorkday($user, $dateKey, $timeInTz);

        $renderedOtMinutes = (int) $seg['overtime_minutes'];
        $approvedOtMinutes = (int) round($approvedOtHours * 60);
        $paidOtMinutes = $this->overtimePayroll->resolvePayableOtMinutes($renderedOtMinutes, $approvedOtMinutes);
        $otPremiumRatio = $renderedOtMinutes > 0
            ? ($paidOtMinutes / $renderedOtMinutes)
            : ($paidOtMinutes > 0 ? 1.0 : 0.0);
        $ndOvertimeMinutesRaw = (int) ($seg['nd_overtime_minutes'] ?? 0);
        $approvedOtNdMinutes = (int) ($approvedOtComp['nd_minutes'] ?? 0);
        $approvedOtNdPay = (float) ($approvedOtComp['nd_pay'] ?? 0);
        $effectiveNdOvertimeMinutes = $approvedOtHours > 0.0001
            ? $approvedOtNdMinutes
            : (int) round($ndOvertimeMinutesRaw * $otPremiumRatio);

        $renderedOtHoursForAudit = (float) ($seg['overtime_hours'] ?? ($renderedOtMinutes / 60.0));
        $uncoveredOtHours = max(0, $renderedOtHoursForAudit - $approvedOtHours - $pendingOtHours);
        $unapprovedOtHours = $hasOvertimeRequest ? $uncoveredOtHours : 0.0;

        // ND premium (pay + weighted-units audit): only when approved OT exists OR day is not plain ordinary
        // (rest/holiday/non-ORD rule or first_8 > 1). Otherwise ND hours still appear in attendance but earn no ND premium.
        $hasCalendarHoliday = $holiday !== null;
        $isPremiumDayContext = $isRestDay || $hasCalendarHoliday || $ruleCode !== 'ORD' || $first8 > 1.00001;
        $allowNdPremium = ($approvedOtHours > 0.00001) || $isPremiumDayContext;

        // Phase 3 + 4: Pay formulas (Labor Code Art. 87 / 93 / 94; ND +10% on applicable hourly rate)
        // First8Pay = (paid_regular_minutes/60) × hourly × first_8 — tardiness already reflected in paidReg
        // OTPay = approved OT minutes only × HWR × ot (rendered OT without approval does not earn OT premium)
        // NDPay = ND_regular_paid × (HWR × nd_base × premium) + ND_ot × (HWR × ot × premium), scaled with OT premium gate
        //
        // Worked holiday minutes receive the applicable holiday rate even for a partial shift.
        // Unworked entitlement is handled in the no-punch branch above.
        $isStatutoryHolidayRate = $holiday !== null && $first8 > 1.00001;
        $qualifiesStatutoryHolidayPremium = $isStatutoryHolidayRate
            && $paidReg > 0
            && ($holidayQualification['eligible'] ?? true);
        $baseRegularPay = ($paidReg / 60.0) * $hourlyRate;
        $holidayIncrementMultiplier = $qualifiesStatutoryHolidayPremium ? max(0.0, $first8 - 1.0) : 0.0;
        $isWorkedSpecialNonWorking = $qualifiesStatutoryHolidayPremium
            && $resolvedHolidayType === 'special'
            && ! $isRestDay;
        $isRestDayWorked = $isRestDay && $paidReg > 0;
        $isRestDayHolidayWorked = $isRestDayWorked && $qualifiesStatutoryHolidayPremium;
        $restDayMultiplier = (float) ($this->rulesEngine->getMultipliersForRule('RD', $policy)['first_8']
            ?? config('payroll.rules.RD.first_8', 1.30));
        $restDayWorkedPay = 0.0;

        // RH: 1.00× stays in regular pay, premium increment on holiday line.
        // SH (special non-working): full 1.30× on holiday line; that day is excluded from regular pay.
        // RD (rest day worked): 1× base in regular_pay + RD increment on rest_day_worked_pay.
        // RHRD/SHRD/DHRD: full statutory rate on one holiday line (no separate rest_day_worked_pay).
        if ($isWorkedSpecialNonWorking) {
            $regularBasePayOnly = 0.0;
            $holidayPremiumPay = round($baseRegularPay * $first8, 2);
        } elseif ($isRestDayHolidayWorked) {
            $regularBasePayOnly = 0.0;
            $restDayWorkedPay = 0.0;
            $holidayIncrementMultiplier = $first8;
            $holidayPremiumPay = round($baseRegularPay * $first8, 2);
        } elseif ($isRestDayWorked) {
            $restDayIncrement = max(0.0, $restDayMultiplier - 1.0);
            $regularBasePayOnly = round($baseRegularPay, 2);
            $holidayPremiumPay = 0.0;
            $restDayWorkedPay = round($baseRegularPay * $restDayIncrement, 2);
        } else {
            $regularBasePayOnly = round($baseRegularPay, 2);
            $holidayPremiumPay = $qualifiesStatutoryHolidayPremium
                ? round($baseRegularPay * $holidayIncrementMultiplier, 2)
                : 0.0;
        }
        $first8Pay = round($regularBasePayOnly + $holidayPremiumPay + $restDayWorkedPay, 2);

        $otPay = (float) ($approvedOtComp['ot_pay'] ?? 0);
        $ndPayRegular = ($ndRegPaid / 60.0) * $hourlyRate * $ndBase * $ndPremium;
        $ndPayOt = $approvedOtHours > 0.0001
            ? $approvedOtNdPay
            : (($effectiveNdOvertimeMinutes / 60.0) * $hourlyRate * $otMult * $ndPremium);
        $ndPay = $allowNdPremium ? ($ndPayRegular + $ndPayOt) : 0.0;

        $totalPay = $first8Pay + $otPay + $ndPay;
        // RH worked: base in regular_pay + premium on holiday line. SH worked (non-RD): full rate on holiday line only.
        // RD worked (no holiday): RD multiplier on rest_day_worked_pay. RHRD/SHRD/DHRD: full statutory rate on holiday line.
        // Unworked entitlement remains a single holiday_premium line in the no-punch branch.
        $isHolidayDay = $qualifiesStatutoryHolidayPremium;

        $ndNightMinutesForBreakdown = $ndRegPaid + $effectiveNdOvertimeMinutes;
        $breakdown[] = ['component' => 'regular_pay', 'minutes' => $paidReg, 'rate' => $hourlyRate, 'multiplier' => 1.0, 'amount' => max(0.0, $regularBasePayOnly)];
        if ($restDayWorkedPay > 0.0001) {
            $breakdown[] = [
                'component' => 'rest_day_worked_pay',
                'minutes' => $paidReg,
                'rate' => $hourlyRate,
                'multiplier' => $restDayMultiplier,
                'amount' => $restDayWorkedPay,
            ];
        }
        if ($regularMinutesOverThreshold > 0) {
            $breakdown[] = [
                'component' => 'regular_hours_over_threshold',
                'minutes' => $regularMinutesOverThreshold,
                'amount' => 0.0,
                'note' => 'Scheduled minutes beyond '.($regularDailyThresholdMinutes / 60).'h daily threshold (Labor Code Art. 83). Excluded from Regular pay — file as overtime to earn premium.',
            ];
        }
        if ($paidOtMinutes > 0 || $otPay > 0) {
            $breakdown[] = [
                'component' => 'ot_pay',
                'minutes' => $paidOtMinutes,
                'rendered_ot_minutes' => $renderedOtMinutes,
                'approved_ot_minutes' => $approvedOtMinutes,
                'rate' => $hourlyRate,
                'multiplier' => $otMult,
                'amount' => round($otPay, 2),
                'approved_overtime_items' => $approvedOtComp['items'] ?? [],
            ];
        }
        if ($approvedOtMinutes > $paidOtMinutes && $approvedOtMinutes > 0) {
            $breakdown[] = [
                'component' => 'ot_payable_basis_adjustment',
                'minutes' => $approvedOtMinutes - $paidOtMinutes,
                'amount' => 0.0,
                'note' => 'Approved OT exceeds rendered OT; payable basis is '.$this->overtimePayroll->payableBasis().'.',
            ];
        }
        $breakdown[] = [
            'component' => 'nd_pay',
            'minutes' => $ndNightMinutesForBreakdown,
            'rate' => $hourlyRate,
            'premium' => $ndPremium,
            'amount' => round($ndPay, 2),
            'nd_premium_applied' => $allowNdPremium,
        ];
        if (! $allowNdPremium && ($ndRegPaid > 0 || $ndOvertimeMinutesRaw > 0)) {
            $breakdown[] = [
                'component' => 'nd_premium_blocked',
                'minutes' => $ndRegPaid + $ndOvertimeMinutesRaw,
                'amount' => 0.0,
                'note' => 'ND premium not applied — ordinary day with no approved overtime (attendance ND hours unchanged).',
            ];
        }
        if ($holidayPremiumPay > 0) {
            $normalizedHolidayType = $this->holidayEligibility->normalizeHolidayType($holiday['type'] ?? null) ?? 'regular';
            $holidayComponentCode = $this->holidayEligibility->holidayPayComponentCode($normalizedHolidayType, false, $isRestDay);
            $holidayName = (string) ($holiday['name'] ?? 'Holiday');
            $breakdown[] = [
                'component' => 'holiday_premium',
                'component_code' => $holidayComponentCode,
                'description' => $this->holidayEligibility->holidayPayDescription($holidayComponentCode, $holidayName),
                'minutes' => $paidReg,
                'rate' => $hourlyRate,
                'multiplier' => $first8,
                'premium_multiplier' => round($holidayIncrementMultiplier, 2),
                'holiday_id' => $holiday['id'] ?? null,
                'holiday_name' => $holidayName,
                'holiday_type' => $holiday['type'] ?? null,
                'amount' => round($holidayPremiumPay, 2),
                'worked' => true,
                'scope_match' => $calendarScopeMatch,
                'coverage_behaviour' => $this->holidayEligibility->coverageBehaviour(
                    $holidayPolicy,
                    in_array($normalizedHolidayType, ['regular', 'double'], true) ? 'regular' : 'special',
                    true
                ),
                'policy_source' => 'policy_settings',
                'multiplier_source' => 'multipliers_tab',
            ];
        }
        if ($graceCreditMinutes > 0) {
            $breakdown[] = [
                'component' => 'grace_period_regular_credit',
                'minutes' => $graceCreditMinutes,
                'amount' => 0.0,
                'note' => 'Full scheduled net regular pay within grace period (no deduction vs segmented minutes).',
            ];
        }
        if ($lateDeductionMinutes > 0 && $daySchedule && $clockInResult !== null) {
            $breakdown[] = [
                'component' => 'tardiness',
                'label' => $clockInResult['late_label'] ?? 'Tardiness',
                'minutes_segmented_regular' => $regSeg,
                'minutes_paid_regular' => $paidReg,
                'minutes_adjustment' => -$lateDeductionMinutes,
                'amount' => 0.0,
            ];
        }

        if ($undertimeDeductionMinutes > 0 && ! $completedHalfDayPair) {
            $breakdown[] = [
                'component' => 'undertime_deduction',
                'minutes' => $undertimeDeductionMinutes,
                'amount' => 0.0,
                'note' => 'Regular pay is based on actual worked regular minutes; undertime minutes are the unpaid scheduled shortfall and are not deducted a second time.',
            ];
        }

        $policySnapshot = $this->policyResolver->buildPolicySnapshot($policy, $ruleCode);

        // Phase 6: Ledger structure
        // Display OT minutes = approved (paid) OT only. Raw rendered OT is kept for audit.
        $paidOtDayMinutes = (int) round($otDayMinutes * $otPremiumRatio);
        $paidOtNightMinutes = (int) round($otNightMinutes * $otPremiumRatio);
        $deltaOtPaid = $paidOtMinutes - ($paidOtDayMinutes + $paidOtNightMinutes);
        if ($deltaOtPaid !== 0) {
            $paidOtDayMinutes += $deltaOtPaid;
        }

        $halfDayLeaveRegularPay = 0.0;
        $dayStatus = 'worked';
        $halfDayLeaveStatus = $this->mergeApprovedHalfDayLeaveCompensation(
            $user,
            $dateKey,
            $daySchedule,
            $dailyRate,
            $hourlyRate,
            $first8,
            $requiredMinutes,
            $holiday,
            $isRestDay,
            $breakdown,
            $totalPay,
            $regularDayMinutes,
            $regularNightMinutes,
            $workedMinutes,
            $halfDayLeaveRegularPay
        );
        $completedHalfDay = false;
        if ($halfDayLeaveStatus !== null) {
            $dayStatus = $halfDayLeaveStatus;
        } elseif ($completedHalfDayPair) {
            // The pair itself is the day's attendance (no leave fill): label it Half Day
            // and carry the missing half on the Half Day reduction row, never Undertime.
            $completedHalfDay = true;
            $undertimeDeductionMinutes = 0;
        }

        return array_merge($this->buildDayResult($dateKey, $isRestDay, $holiday, $dayStatus, $conditions, $breakdown, round($totalPay, 2), $workedMinutes, $regularDayMinutes, $regularNightMinutes, $paidOtDayMinutes, $paidOtNightMinutes, $requiredMinutes, $lateDeductionMinutes, $undertimeDeductionMinutes), [
            'regular_pay' => round($regularBasePayOnly + $halfDayLeaveRegularPay, 2),
            'ot_pay' => round($otPay, 2),
            'nd_pay' => round($ndPay, 2),
            'holiday_premium_pay' => round($holidayPremiumPay, 2),
            'approved_ot_hours' => round($approvedOtHours, 2),
            'approved_ot_requested_hours' => round($approvedOtRequestedHours, 2),
            'actual_rendered_ot_hours' => round($renderedOtMinutes / 60.0, 2),
            'payable_ot_hours' => round($paidOtMinutes / 60.0, 2),
            'approved_overtime_items' => $approvedOtComp['items'] ?? [],
            'pending_ot_hours' => $pendingOtHours,
            'unapproved_ot_hours' => $unapprovedOtHours,
            'has_overtime_request' => $hasOvertimeRequest,
            'ot_premium_applied_hours' => round($paidOtMinutes / 60.0, 2),
            'ot_premium_ratio' => $otPremiumRatio,
            'uncovered_ot_hours' => round($uncoveredOtHours, 2),
            'rendered_ot_day_minutes' => $otDayMinutes,
            'rendered_ot_night_minutes' => $otNightMinutes,
            'nd_premium_applied' => $allowNdPremium,
            'policy_id' => $policy?->id,
            'policy_snapshot' => $policySnapshot,
            'tardiness_label' => $daySchedule && $clockInResult ? ($clockInResult['late_label'] ?? null) : null,
            'tardiness_status' => $daySchedule && $clockInResult ? ($clockInResult['status'] ?? null) : null,
            'segmented_regular_minutes' => $regSeg,
            'paid_regular_minutes' => $paidReg,
            'grace_period_credit_minutes' => $graceCreditMinutes,
            'completed_half_day' => $completedHalfDay,
        ]);
    }

    /**
     * Payable minutes for Attendance / Reports "Payroll Impact (hrs)" — same engine as the payslip daily row:
     * {@see computeDayPayroll()} paid regular (day + night) plus paid OT (day + night).
     *
     * Uses segmentation, tardiness caps, and grace regular credit — not raw
     * {@see AttendanceStatusService::getNetWorkedMinutes()} (total-hours includes pre-shift span that payroll
     * books as OT, which inflated Impact vs the Regular pay line).
     *
     * Missing punches follow the payroll no-punch branch (0 worked pay unless paid leave / policy OT-without-clock);
     * never substitutes full scheduled hours. Schedule resolution matches payroll via
     * {@see resolveEffectiveScheduleForDailyComputation()}.
     *
     * @param  Carbon|null  $timeIn  Log/correction/virtual OT end time in (any TZ); normalized inside computeDayPayroll.
     * @param  Carbon|null  $timeOut
     */
    public function payrollImpactMinutesForAttendanceDisplay(
        User $user,
        string $dateKey,
        ?Carbon $timeIn,
        ?Carbon $timeOut,
        ?string $tz = null
    ): int {
        $tz = $tz ?? $this->getTimezone();
        [$effectiveSchedule] = $this->resolveEffectiveScheduleForDailyComputation($user, $dateKey);
        // Peso amounts use this rate; minute ledger for worked days is invariant for any positive stub.
        $day = $this->computeDayPayroll($user, $dateKey, $timeIn, $timeOut, $effectiveSchedule, 1000.0, $tz);
        $reg = (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0);
        $ot = (int) ($day['ot_day_minutes'] ?? 0) + (int) ($day['ot_night_minutes'] ?? 0);
        $holidayPremium = round((float) ($day['holiday_premium_pay'] ?? 0), 2);
        if ($holidayPremium > 0.0001 && ($reg + $ot) <= 0) {
            $required = (int) ($day['required_minutes'] ?? 0);

            return max(0, $required > 0 ? $required : 480);
        }

        return max(0, $reg + $ot);
    }

    /**
     * True when a worked day covers the whole scheduled regular shift.
     *
     * This is the schedule-based gate used by payroll impact, daily computation, and payslip totals:
     * full scheduled presence earns the schedule's net required minutes as regular base pay, while
     * late, half-day, undertime, and incomplete days continue using the actual/capped regular minutes.
     */
    private function coversScheduledRegularShift(
        string $dateKey,
        ?array $daySchedule,
        Carbon $timeInTz,
        Carbon $timeOutTz,
        int $requiredMinutes,
        int $undertimeDeductionMinutes,
        ?array $clockInResult,
        string $tz
    ): bool {
        if (! $daySchedule || $requiredMinutes <= 0 || $undertimeDeductionMinutes > 0) {
            return false;
        }

        $status = (string) ($clockInResult['status'] ?? '');
        if ($status === 'late' || $status === 'half_day') {
            return false;
        }

        $scheduledStart = AttendanceStatusService::getScheduledStartForDate($dateKey, $daySchedule, $tz);
        $scheduledEnd = AttendanceStatusService::getScheduledEndForDate($dateKey, $daySchedule, $tz);
        if (! $scheduledStart || ! $scheduledEnd) {
            return false;
        }

        $toleranceMinutes = max(0, (int) config('attendance.payroll_schedule_coverage_tolerance_minutes', 2));
        if ($timeInTz->greaterThan($scheduledStart->copy()->addMinutes($toleranceMinutes))) {
            return false;
        }
        if ($timeOutTz->lessThan($scheduledEnd->copy()->subMinutes($toleranceMinutes))) {
            return false;
        }

        $coveredNetMinutes = AttendanceStatusService::getScheduleClippedNetWorkedMinutes(
            $timeInTz,
            $timeOutTz,
            $daySchedule,
            $dateKey,
            $tz
        );

        return $coveredNetMinutes >= max(0, $requiredMinutes - $toleranceMinutes);
    }

    /**
     * Sum OT request hours for the workday. Matches primary payroll date first; if none, matches the
     * previous calendar day ONLY when the clock-in is actually from a different calendar day
     * (true overnight/graveyard shift where OT was filed on the prior date).
     */
    /**
     * Warm approved OT for this employee/period so preview, PDF, and batch paths share one eligibility query.
     */
    private function ensureApprovedOvertimeLoadedForPeriod(User $user, Carbon $from, Carbon $to): void
    {
        if ($this->approvedOvertimeByUserDate !== []) {
            return;
        }

        $this->approvedOvertimeByUserDate = $this->overtimePayroll->prefetchApprovedByUserDate(
            [(int) $user->id],
            $from,
            $to,
            $this->activePayrollCompanyId ?? $user->getEffectiveCompanyId(),
            $this->activePayrollBatchRunId,
            $this->activeAssignmentIdsByUser
        );
    }

    /**
     * @return list<Overtime>
     */
    private function approvedOvertimeRecordsForUserDate(User $user, string $dateKey): array
    {
        $key = (int) $user->id.'|'.$dateKey;
        if (array_key_exists($key, $this->approvedOvertimeByUserDate)) {
            return $this->approvedOvertimeByUserDate[$key];
        }

        return $this->overtimePayroll->fetchApprovedForUserDate(
            (int) $user->id,
            $dateKey,
            $this->activePayrollCompanyId ?? $user->getEffectiveCompanyId(),
            $this->activePayrollBatchRunId,
            $this->activeAssignmentIdsByUser[(int) $user->id] ?? null
        );
    }

    /**
     * @return array{
     *   approved_hours: float,
     *   payable_hours: float,
     *   ot_pay: float,
     *   items: list<array<string, mixed>>,
     *   overtime_ids: list<int>
     * }
     */
    private function computeApprovedOvertimeCompensationForDay(
        User $user,
        string $dateKey,
        float $hourlyRate,
        ?object $policy,
        string $fallbackRuleCode,
        int $renderedOtMinutes,
        ?array $daySchedule = null,
        ?string $tz = null
    ): array {
        return $this->overtimePayroll->computeApprovedOvertimeForDate(
            $user,
            $dateKey,
            $hourlyRate,
            $policy,
            $fallbackRuleCode,
            $renderedOtMinutes,
            $this->activePayrollBatchRunId,
            $this->activePayrollCompanyId ?? $user->getEffectiveCompanyId(),
            $this->activeAssignmentIdsByUser[(int) $user->id] ?? null,
            $this->approvedOvertimeRecordsForUserDate($user, $dateKey),
            $daySchedule,
            $tz
        );
    }

    private function sumOvertimeHoursForWorkday(User $user, string $dateKey, Carbon $timeInTz, string $status): float
    {
        $sumForDate = function (string $d) use ($user, $status): float {
            $cacheKey = ((int) $user->id).'|'.$d.'|'.$status;
            if (array_key_exists($cacheKey, $this->overtimeHoursCache)) {
                return $this->overtimeHoursCache[$cacheKey];
            }

            return $this->overtimeHoursCache[$cacheKey] = (float) Overtime::query()
                ->where('user_id', $user->id)
                ->where('status', $status)
                ->whereDate('date', $d)
                ->sum('computed_hours');
        };

        $primary = $sumForDate($dateKey);
        if ($primary > 0.0001) {
            return $primary;
        }

        $clockInDate = $timeInTz->toDateString();
        if ($clockInDate !== $dateKey && (int) $timeInTz->format('G') < 12) {
            $prevDay = Carbon::parse($dateKey, $timeInTz->timezone)->subDay()->toDateString();

            return $sumForDate($prevDay);
        }

        return 0.0;
    }

    /**
     * True if any Overtime module row exists for this workday (any status).
     * Uses the same date fallback as {@see sumOvertimeHoursForWorkday}: previous calendar day
     * only when the clock-in is from a different calendar day (true overnight shift).
     */
    private function hasOvertimeRequestForWorkday(User $user, string $dateKey, Carbon $timeInTz): bool
    {
        $existsOn = function (string $d) use ($user): bool {
            $cacheKey = ((int) $user->id).'|'.$d;
            if (array_key_exists($cacheKey, $this->overtimeExistsCache)) {
                return $this->overtimeExistsCache[$cacheKey];
            }

            return $this->overtimeExistsCache[$cacheKey] = Overtime::query()
                ->where('user_id', $user->id)
                ->whereDate('date', $d)
                ->exists();
        };

        if ($existsOn($dateKey)) {
            return true;
        }

        $clockInDate = $timeInTz->toDateString();
        if ($clockInDate !== $dateKey && (int) $timeInTz->format('G') < 12) {
            $prevDay = Carbon::parse($dateKey, $timeInTz->timezone)->subDay()->toDateString();

            return $existsOn($prevDay);
        }

        return false;
    }

    private function buildDayResult(
        string $dateKey,
        bool $isRestDay,
        ?array $holiday,
        string $status,
        array $conditions,
        array $breakdown,
        float $totalPay,
        int $workedMinutes,
        int $regularDayMinutes,
        int $regularNightMinutes,
        int $otDayMinutes,
        int $otNightMinutes,
        int $requiredMinutes,
        int $lateDeductionMinutes,
        int $undertimeDeductionMinutes
    ): array {
        return [
            'date' => $dateKey,
            'is_rest_day' => $isRestDay,
            'holiday' => $holiday,
            'status' => $status,
            'conditions' => $conditions,
            'breakdown' => $breakdown,
            'total_pay' => $totalPay,
            'worked_minutes' => $workedMinutes,
            'required_minutes' => $requiredMinutes,
            'regular_day_minutes' => $regularDayMinutes,
            'regular_night_minutes' => $regularNightMinutes,
            'ot_day_minutes' => $otDayMinutes,
            'ot_night_minutes' => $otNightMinutes,
            'late_deduction_minutes' => $lateDeductionMinutes,
            'undertime_deduction_minutes' => $undertimeDeductionMinutes,
        ];
    }

    private function resolveDayStatus(User $user, string $dateKey, ?array $daySchedule): string
    {
        $cacheKey = ((int) $user->id).'|'.$dateKey.'|'.($daySchedule && ! empty($daySchedule['in']) ? 'scheduled' : 'unscheduled');
        if (array_key_exists($cacheKey, $this->dayStatusCache)) {
            return $this->dayStatusCache[$cacheKey];
        }

        $leave = $this->approvedPrimaryLeaveForDate($user, $dateKey);
        if ($leave !== null) {
            return $this->dayStatusCache[$cacheKey] = ((string) $leave->type === 'half_day') ? 'halfday' : 'leave';
        }
        if (! $daySchedule || empty($daySchedule['in'])) {
            return $this->dayStatusCache[$cacheKey] = 'rest_or_unscheduled';
        }

        return $this->dayStatusCache[$cacheKey] = 'absent';
    }

    private function approvedPrimaryLeaveForDate(User $user, string $dateKey): ?LeaveRequest
    {
        $cacheKey = ((int) $user->id).'|'.$dateKey;
        if (array_key_exists($cacheKey, $this->approvedLeaveForDateCache)) {
            return $this->approvedLeaveForDateCache[$cacheKey];
        }

        return $this->approvedLeaveForDateCache[$cacheKey] = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $dateKey)
            ->whereDate('end_date', '>=', $dateKey)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Paid leave (credit-consuming types) when there is no attendance punch: taxable basic pay for the day or half-day.
     *
     * @return array{total_pay: float, breakdown: array<int, array<string, mixed>>, worked_minutes: int, regular_day_minutes: int, regular_night_minutes: int}
     */
    private function computePaidLeaveCompensationForDay(
        ?array $daySchedule,
        LeaveRequest $leave,
        float $dailyRate,
        float $hourlyRate,
        float $first8,
        int $requiredMinutes,
        ?array $holiday = null
    ): array {
        $type = strtolower((string) $leave->type);
        $halfPaidMinutes = $type === 'half_day'
            ? AttendanceStatusService::getHalfDayRegularCapMinutes($daySchedule)
            : 0;
        $factor = $type === 'half_day'
            ? ($requiredMinutes > 0 ? min(1.0, $halfPaidMinutes / $requiredMinutes) : 0.5)
            : 1.0;
        $isHolidayDay = $holiday !== null && $first8 > 1.00001;

        if ($daySchedule && $requiredMinutes > 0) {
            $paidMin = $type === 'half_day' ? $halfPaidMinutes : $requiredMinutes;
            $first8Pay = ($paidMin / 60.0) * $hourlyRate * $first8;
            // On holidays: full day pay → holiday_premium; paid_leave base = 0.
            $holidayPremiumPay = $isHolidayDay ? round($first8Pay, 2) : 0.0;
            $leaveBaseAmount = $isHolidayDay ? 0.0 : round($first8Pay, 2);

            $breakdown = [[
                'component' => 'paid_leave',
                'minutes' => $isHolidayDay ? 0 : $paidMin,
                'rate' => $hourlyRate,
                'multiplier' => 1.0,
                'amount' => $leaveBaseAmount,
                'taxable_compensation' => true,
                'leave_type' => $leave->type,
                'day_fraction' => round($factor, 4),
            ]];
            if ($isHolidayDay) {
                $breakdown[] = [
                    'component' => 'holiday_premium',
                    'minutes' => $paidMin,
                    'rate' => $hourlyRate,
                    'multiplier' => $first8,
                    'premium_multiplier' => round($first8, 2),
                    'holiday_name' => $holiday['name'] ?? null,
                    'holiday_type' => $holiday['type'] ?? null,
                    'amount' => round($holidayPremiumPay, 2),
                ];
            }

            return [
                'total_pay' => round($first8Pay, 2),
                'breakdown' => $breakdown,
                'worked_minutes' => $paidMin,
                'regular_day_minutes' => $paidMin,
                'regular_night_minutes' => 0,
                'holiday_premium_pay' => round($holidayPremiumPay, 2),
            ];
        }

        $amount = round($dailyRate * $factor, 2);
        $approxMin = (int) round(480 * $factor);
        // On holidays: full flat-rate day pay → holiday_premium; leave base = 0.
        $holidayPremiumPayFlat = $isHolidayDay ? $amount : 0.0;
        $leaveBaseFlat = $isHolidayDay ? 0.0 : $amount;

        $breakdown = [[
            'component' => 'paid_leave_daily_flat',
            'day_fraction' => $factor,
            'daily_rate' => $dailyRate,
            'amount' => $leaveBaseFlat,
            'taxable_compensation' => true,
            'leave_type' => $leave->type,
        ]];
        if ($isHolidayDay) {
            $breakdown[] = [
                'component' => 'holiday_premium',
                'minutes' => $approxMin,
                'rate' => $hourlyRate,
                'multiplier' => $first8,
                'premium_multiplier' => round($first8, 2),
                'holiday_name' => $holiday['name'] ?? null,
                'holiday_type' => $holiday['type'] ?? null,
                'amount' => round($holidayPremiumPayFlat, 2),
            ];
        }

        return [
            'total_pay' => $amount,
            'breakdown' => $breakdown,
            'worked_minutes' => $approxMin,
            'regular_day_minutes' => $approxMin,
            'regular_night_minutes' => 0,
            'holiday_premium_pay' => round($holidayPremiumPayFlat, 2),
        ];
    }

    /**
     * When an employee works the working half and has approved paid half-day leave,
     * add 0.5× daily-rate compensation for the leave half on top of worked pay.
     */
    private function mergeApprovedHalfDayLeaveCompensation(
        User $user,
        string $dateKey,
        ?array $daySchedule,
        float $dailyRate,
        float $hourlyRate,
        float $first8,
        int $requiredMinutes,
        ?array $holiday,
        bool $isRestDay,
        array &$breakdown,
        float &$totalPay,
        int &$regularDayMinutes,
        int &$regularNightMinutes,
        int &$workedMinutes,
        float &$leaveRegularPay
    ): ?string {
        if ($isRestDay) {
            return null;
        }

        $leave = $this->approvedPrimaryLeaveForDate($user, $dateKey);
        if ($leave === null || (string) $leave->type !== 'half_day') {
            return null;
        }

        $leaveCredits = app(LeaveCreditService::class);
        if (! $leaveCredits->consumesCredits((string) $leave->type)
            || ! $leaveCredits->dateIsPaidLeavePortion($user, $leave, $dateKey)) {
            return 'halfday';
        }

        $paid = $this->computePaidLeaveCompensationForDay(
            $daySchedule,
            $leave,
            $dailyRate,
            $hourlyRate,
            $first8,
            $requiredMinutes,
            $holiday
        );

        $leaveRegularPay = round((float) ($paid['total_pay'] ?? 0) - (float) ($paid['holiday_premium_pay'] ?? 0), 2);
        $totalPay += (float) ($paid['total_pay'] ?? 0);
        foreach ($paid['breakdown'] as $item) {
            $breakdown[] = $item;
        }
        $regularDayMinutes += (int) ($paid['regular_day_minutes'] ?? 0);
        $regularNightMinutes += (int) ($paid['regular_night_minutes'] ?? 0);
        $workedMinutes += (int) ($paid['worked_minutes'] ?? 0);

        return 'halfday';
    }

    /**
     * Get time in/out for a user and date (logs + corrections).
     */
    public function getTimesForDate(User $user, string $dateKey, string $tz): array
    {
        return $this->attendanceSession->getTimesForDate($user, $dateKey, $tz);
    }

    /**
     * Scheduled shift window for a calendar date (matches Admin → Shifts / schedule JSON).
     */
    public function scheduleLabelForDate(?array $effectiveSchedule, string $dateKey, string $tz): ?string
    {
        if (! $effectiveSchedule) {
            return null;
        }
        $date = Carbon::parse($dateKey, $tz);
        $dayKey = $this->dayKeyForDate($date);
        $day = $effectiveSchedule[$dayKey] ?? null;
        if ($day === null || ! is_array($day)) {
            return 'Rest Day';
        }

        return app(ScheduleComputationService::class)->scheduleLabelForDaySchedule($day, empty($day['in']));
    }

    /**
     * Compute full payroll for an employee over a date range (audit-grade breakdown per day).
     *
     * **Payslip integration:** {@see \App\Services\PayslipService} calls this once per period; the returned `summary`
     * is snapshotted on `payslips.snapshot` — no alternate calculation path. Chain: assigned pay components (via
     * {@see PayrollCalculatorService}), schedule + attendance + holidays per day, {@see DeductionScheduleService} for
     * earning/deduction timing, statutory + loan amortization in the calculator snapshot.
     *
     * @return array{
     *   user_id: int,
     *   from_date: string,
     *   to_date: string,
     *   daily_rate: float,
     *   days: array,
     *   summary: array
     * }
     */
    public function computeEmployeePayroll(
        User $user,
        Carbon $from,
        Carbon $to,
        ?float $overrideDailyRate = null,
        array $periodContext = []
    ): array {
        $timingSink = $periodContext['_timing_sink'] ?? null;
        $__segStart = microtime(true);
        $deductionRosterMode = ! empty($periodContext['deduction_roster_mode']);

        if (empty($periodContext['skip_standing_ot_sync'])) {
            $this->overtimeAutoApprove->ensureStandingOvertimeForPeriod($user, $from, $to);
        }

        $this->activePayrollBatchRunId = isset($periodContext['payroll_batch_run_id'])
            ? (int) $periodContext['payroll_batch_run_id']
            : null;
        if ($this->activePayrollBatchRunId !== null && $this->activePayrollBatchRunId <= 0) {
            $this->activePayrollBatchRunId = null;
        }
        $this->activePayrollCompanyId = isset($periodContext['company_id'])
            ? (int) $periodContext['company_id']
            : null;
        if ($this->activePayrollCompanyId !== null && $this->activePayrollCompanyId <= 0) {
            $this->activePayrollCompanyId = null;
        }

        $tz = $this->getTimezone();
        $isConsultant = $this->isConsultantEmployee($user);
        $regularFixedSemiMonthlyPayroll = false;
        $regularFixedSemiMonthlyGross = 0.0;
        $regularFixedAttendanceDeduction = 0.0;
        $regularFixedAttendanceBreakdown = null;
        $regularPayPresentDayUnits = 0.0;
        $regularFixedPresentDayCapApplied = false;
        $baseRegularPay = 0.0;
        $employmentPolicy = $this->resolveEmploymentPayrollPolicyForComputation($user);
        $consultantPolicy = is_array($employmentPolicy) ? $employmentPolicy : EmploymentPayrollSetting::defaults('consultant');
        $consultantAttendanceEarnings = $isConsultant
            && EmploymentPayrollPolicyApplicator::consultantAttendanceEarningsEnabled($consultantPolicy);
        // "No work, no pay" for consultants: attendance drives basic pay exactly like a regular
        // employee instead of the default fixed/auto-present consultant payroll.
        $consultantNoWorkNoPay = $isConsultant
            && EmploymentPayrollPolicyApplicator::consultantNoWorkNoPayEnabled($consultantPolicy);
        // Consultants are auto-present (paid for the whole period without time in/out) unless the
        // policy asks for real attendance earnings or switches them to no-work-no-pay.
        $consultantAutoPresent = $isConsultant
            && EmploymentPayrollPolicyApplicator::consultantUsesAutoPresentPayroll($consultantPolicy);
        // True while the consultant still gets the flat/fixed payroll presentation.
        $consultantFixedPaySummary = $isConsultant && ! $consultantNoWorkNoPay;
        $consultantPolicyApplicator = $this->employmentPayrollPolicyApplicator
            ?? (function_exists('app') ? app(EmploymentPayrollPolicyApplicator::class) : null);
        $precomputedCompensationSummary = null;
        $consultantSalarySources = null;
        if ($isConsultant) {
            $precomputedCompensationSummary = $this->payrollCalculator->buildEmployeeCompensationSummary($user, [
                'as_of_date' => $to->toDateString(),
                'proration_factor' => 1,
                'include_deduction_schedule_catalog' => false,
                'cache' => false,
            ]);
            $consultantSalarySources = $this->resolveConsultantSalarySources($user, $precomputedCompensationSummary);
            $monthlyBaseForRate = (float) $consultantSalarySources['resolved_monthly'];
        } else {
            $monthlyBaseForRate = $this->resolveMonthlyBaseForDailyRate($user, $to->toDateString());
        }
        [$effectiveSchedule] = $this->resolveEffectiveScheduleForDailyComputation($user);
        if (! array_key_exists((int) $user->id, $this->activeAssignmentIdsByUser)) {
            $this->activeAssignmentIdsByUser[(int) $user->id] = $this->resolvePayrollAssignmentIdsForUsers([(int) $user->id], $to)[(int) $user->id] ?? null;
        }
        $dailyRateDivisorDays = $isConsultant
            ? $this->resolveConsultantWorkingDays($periodContext, $effectiveSchedule)
            : $this->resolveStableScheduleMonthlyDivisor($effectiveSchedule);
        $scheduleMetrics = $this->scheduleRateService->describeForUser(
            $user,
            $monthlyBaseForRate > 0 ? $monthlyBaseForRate : null,
            $to->copy()->startOfDay(),
            $effectiveSchedule
        );
        $scheduledDailyHours = max(0.0, (float) ($scheduleMetrics['working_hours_per_day'] ?? 0));
        // Single source for daily rate across Daily Computation and payroll finalize/payslip:
        // prefer schedule-rate resolver (same path used by daily-computation listings), then payroll fallback.
        $resolvedScheduleDailyRate = $monthlyBaseForRate > 0
            ? $this->scheduleRateService->resolveDailyRate(
                $user,
                $effectiveSchedule,
                null,
                $to->copy()->startOfDay(),
                $monthlyBaseForRate
            )
            : 0.0;
        $dailyRate = $overrideDailyRate
            ?? ($resolvedScheduleDailyRate > 0
                ? $resolvedScheduleDailyRate
                : $this->resolvePayrollDailyRateForPeriod(
                    $user,
                    $from,
                    $to,
                    $monthlyBaseForRate,
                    $effectiveSchedule
                ));
        if ($resolvedScheduleDailyRate > 0 && is_numeric($scheduleMetrics['working_days_per_month'] ?? null)) {
            $dailyRateDivisorDays = max(1, (int) round((float) $scheduleMetrics['working_days_per_month']));
        }
        if ($dailyRate <= 0) {
            if (is_object($timingSink)) {
                $timingSink->load_schedules_ms = ($timingSink->load_schedules_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
            }
            $this->activePayrollBatchRunId = null;
            $this->activePayrollCompanyId = null;

            return [
                'user_id' => $user->id,
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'daily_rate' => $dailyRate,
                'days' => [],
                'summary' => [
                    'total_pay' => 0,
                    'employee_statutory_total' => 0,
                    'employer_statutory_total' => 0,
                    'net_pay' => 0,
                    'statutory_breakdown' => null,
                    'total_worked_minutes' => 0,
                    'total_regular_day_minutes' => 0,
                    'total_regular_night_minutes' => 0,
                    'total_ot_day_minutes' => 0,
                    'total_ot_night_minutes' => 0,
                    'attendance_proration' => [
                        'factor' => 1.0,
                        'scheduled_workdays' => 0.0,
                        'credited_day_units' => 0.0,
                    ],
                ],
            ];
        }

        if (is_object($timingSink)) {
            $timingSink->load_schedules_ms = ($timingSink->load_schedules_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
        }
        $__segStart = microtime(true);

        // ponytail: gov deduction roster only needs schedule-aligned amounts, not per-day attendance engine.
        $runFullDailyComputation = ! $deductionRosterMode
            || ($isConsultant && ($consultantAttendanceEarnings || $consultantNoWorkNoPay));

        if ($runFullDailyComputation) {
            $this->ensureApprovedOvertimeLoadedForPeriod($user, $from, $to);
        }

        $days = [];
        if ($consultantAutoPresent) {
            $days = $this->consultantAutoPresentDays($from, $to);
        } elseif ($runFullDailyComputation) {
            $cursor = $from->copy();
            while ($cursor->lessThanOrEqualTo($to)) {
                $dateKey = $cursor->toDateString();
                [$timeIn, $timeOut] = $this->getTimesForDate($user, $dateKey, $tz);
                [$dayScheduleForDate] = $this->resolveEffectiveScheduleForDailyComputation($user, $dateKey);
                $dayPayroll = $this->computeDayPayroll(
                    $user,
                    $dateKey,
                    $timeIn,
                    $timeOut,
                    $dayScheduleForDate,
                    $dailyRate,
                    $tz
                );
                $allowanceAttendance = $this->resolveAllowanceDayForProration($user, $dateKey, $timeIn, $timeOut, $dayPayroll, $tz);
                $dayPayroll['allowance_attendance_valid'] = $allowanceAttendance['valid'];
                $dayPayroll['allowance_attendance_reason'] = $allowanceAttendance['reason'];
                $dayPayroll['allowance_attendance_sources'] = $allowanceAttendance['sources'];
                $dayPayroll['allowance_proration_day'] = $allowanceAttendance;
                $days[] = $dayPayroll;
                $cursor->addDay();
            }

            $evaluateHolidayPay = ! $isConsultant || (bool) ($consultantPolicy['allow_holiday_pay'] ?? false);
            if ($evaluateHolidayPay) {
                $this->evaluateHolidayPayForPeriod($user, $days, $from, $to, $effectiveSchedule, $dailyRate, $tz);
            }
        }

        if (is_object($timingSink)) {
            $timingSink->daily_iteration_ms = ($timingSink->daily_iteration_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
        }
        $__segStart = microtime(true);

        $totalPay = 0.0;
        $basicPayThisPeriod = 0.0;
        $attendancePremiumPayThisPeriod = 0.0;
        $actualWorkedDayUnits = 0.0;
        $totalWorkedMinutes = 0;
        $totalRegularDay = 0;
        $totalRegularNight = 0;
        $totalOtDay = 0;
        $totalOtNight = 0;
        $dailyBreakdownTotals = [];
        $dailyBreakdownMinutes = [];
        $dailyBreakdownDays = [];
        $dailyBreakdownDayUnits = [];
        if ($runFullDailyComputation) {
        foreach ($days as $d) {
            $dayTotalPay = (float) ($d['total_pay'] ?? 0);
            $regularPaidMinutes = (int) (($d['regular_day_minutes'] ?? 0) + ($d['regular_night_minutes'] ?? 0));
            $requiredMinutes = (int) ($d['required_minutes'] ?? 0);
            // Keep "Regular pay" strictly attendance-driven and schedule-aware:
            // count only worked days that are NOT schedule rest days.
            // Rest-day work (RD), leave credits, and holiday-only premium days must not inflate
            // ordinary regular-pay day counts in payslip preview/generate/finalize.
            $dayStatus = strtolower(trim((string) ($d['status'] ?? '')));
            $dayIsRest = (bool) ($d['is_rest_day'] ?? false);
            $dayBreakdown = (array) ($d['breakdown'] ?? []);
            // halfday = worked half + approved half-day leave; still include the worked regular_pay slice.
            $countsAsOrdinaryRegular = in_array($dayStatus, ['worked', 'halfday'], true) && ! $dayIsRest;
            $regularBasePay = collect($dayBreakdown)
                ->filter(function ($entry) use ($countsAsOrdinaryRegular, $dayIsRest): bool {
                    if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                        return false;
                    }

                    return $countsAsOrdinaryRegular || $dayIsRest;
                })
                ->sum(function ($entry): float {
                    return (float) ($entry['amount'] ?? 0);
                });
            $regularBasePay = round(max(0.0, $regularBasePay), 2);

            // Undertime is deducted by paying only actual worked regular minutes.
            // Do not subtract undertime again here: a 102-minute workday on an 8-hour schedule
            // should pay 102 minutes, while the 378-minute shortfall remains audit metadata.
            $netRegularBasePay = $regularBasePay;

            $dayPremium = round(max(0.0, $dayTotalPay - $netRegularBasePay), 2);

            $totalPay += $dayTotalPay;
            $basicPayThisPeriod += $netRegularBasePay;
            $attendancePremiumPayThisPeriod += $dayPremium;
            $totalWorkedMinutes += (int) ($d['worked_minutes'] ?? 0);
            $totalRegularDay += (int) ($d['regular_day_minutes'] ?? 0);
            $totalRegularNight += (int) ($d['regular_night_minutes'] ?? 0);
            $totalOtDay += (int) ($d['ot_day_minutes'] ?? 0);
            $totalOtNight += (int) ($d['ot_night_minutes'] ?? 0);
            if ($requiredMinutes > 0 && $countsAsOrdinaryRegular
                && ! $this->dayIsWorkedSpecialNonWorkingHolidayExcludedFromRegularPay($d)) {
                // Use regular_pay minutes so half-day leave minutes (merged into regular_* totals)
                // are not counted as attendance-worked day units.
                $workedRegularMinutes = (int) collect($dayBreakdown)
                    ->filter(fn ($entry) => strtolower(trim((string) ($entry['component'] ?? ''))) === 'regular_pay')
                    ->sum(fn ($entry) => max(0, (int) ($entry['minutes'] ?? 0)));
                // Leave-only halfday has no regular_pay component; do not treat paid_leave minutes as worked.
                if ($workedRegularMinutes <= 0 && $dayStatus === 'worked') {
                    $workedRegularMinutes = $regularPaidMinutes;
                }
                if ($workedRegularMinutes > 0) {
                    $actualWorkedDayUnits += min(1.0, $workedRegularMinutes / $requiredMinutes);
                }
            }
            foreach ($dayBreakdown as $entry) {
                $component = strtolower(trim((string) ($entry['component'] ?? '')));
                $amount = (float) ($entry['amount'] ?? 0);
                if ($component === '' || $amount <= 0) {
                    continue;
                }
                // RD worked: 1× base rolls into Regular pay; premium stays on rest_day_worked_pay.
                if ($component === 'regular_pay' && ! $countsAsOrdinaryRegular && ! $dayIsRest) {
                    continue;
                }
                // Accumulate exact (unrounded) amounts to avoid compounding rounding errors across days.
                // The per-line round(…, 2) happens once below when writing the earning line.
                $dailyBreakdownTotals[$component] = (float) ($dailyBreakdownTotals[$component] ?? 0) + $amount;
                $mins = (int) ($entry['minutes'] ?? 0);
                $dailyBreakdownMinutes[$component] = ($dailyBreakdownMinutes[$component] ?? 0) + $mins;
                if (in_array($component, ['paid_leave', 'paid_leave_daily_flat'], true)) {
                    $leaveType = strtolower(trim((string) ($entry['leave_type'] ?? '')));
                    $fraction = array_key_exists('day_fraction', $entry)
                        ? (float) $entry['day_fraction']
                        : ($leaveType === 'half_day' ? 0.5 : 1.0);
                    if ($fraction <= 0 && $mins > 0) {
                        $fraction = $leaveType === 'half_day' ? 0.5 : 1.0;
                    }
                    if ($fraction > 0) {
                        $dailyBreakdownDayUnits[$component] = (float) ($dailyBreakdownDayUnits[$component] ?? 0) + $fraction;
                        $dailyBreakdownDays[$component] = ($dailyBreakdownDays[$component] ?? 0) + 1;
                    }
                } elseif ($mins > 0) {
                    $dailyBreakdownDays[$component] = ($dailyBreakdownDays[$component] ?? 0) + 1;
                }
            }
        }
        }

        // Needed before daily earning lines so "Regular pay" units match regular-rate attendance days
        // (premium holidays excluded — same filter as buildAttendanceDisplaySummary()).
        $attendanceDisplaySummary = $runFullDailyComputation
            ? ($consultantAutoPresent
                ? $this->consultantAttendanceDisplaySummary($days)
                : $this->buildAttendanceDisplaySummary($days, $effectiveSchedule, $tz))
            : ($consultantAutoPresent
                ? $this->consultantAttendanceDisplaySummary($days)
                : []);

        if ($deductionRosterMode) {
            $dailyComputationEarningLines = [];
            $holidayPremiumBreakdown = [];
        } else {
        $componentLabelMap = [
            // Daily Computation is the source of truth for attendance-driven earning add-ons.
            'regular_pay' => 'Regular pay',
            'ot_pay' => 'Overtime',
            'overtime_premium' => 'Overtime',
            'nd_pay' => 'Night differential',
            'night_diff' => 'Night differential',
            'holiday_premium' => 'Holiday premium',
            'rest_day_worked_pay' => 'Rest Day Worked Pay',
            'paid_leave' => 'Leave adjustments',
            'paid_leave_daily_flat' => 'Leave adjustments',
            'attendance_correction' => 'Attendance corrections',
            'unpaid_leave' => 'Unpaid leave',
            'undertime_deduction' => 'Undertime',
        ];
        $componentSortRank = [
            'regular_pay' => 5,
            'undertime_deduction' => 6,
            'ot_pay' => 10,
            'overtime_premium' => 10,
            'nd_pay' => 20,
            'night_diff' => 20,
            'holiday_premium' => 30,
            'rest_day_worked_pay' => 25,
            'attendance_correction' => 40,
            'paid_leave' => 50,
            'paid_leave_daily_flat' => 50,
            'unpaid_leave' => 60,
        ];
        // Regular-pay line amount excludes statutory-holiday base when premium was earned (see $dayIsHolidayForBaseSplit
        // above). $actualWorkedDayUnits still counts those days as "present", so using it for the Regular pay *units*
        // mislabels rows (e.g. "5 days" while amount is 4 × daily rate). Derive day-equivalent from amount ÷ daily rate.
        $dailyComputationEarningLines = collect($dailyBreakdownTotals)
            ->map(function (float $amount, string $component) use ($componentLabelMap, $componentSortRank, $dailyBreakdownMinutes, $dailyBreakdownDays, $dailyBreakdownDayUnits, $dailyRate, $attendanceDisplaySummary): array {
                $mins = (int) ($dailyBreakdownMinutes[$component] ?? 0);
                $dayCount = (int) ($dailyBreakdownDays[$component] ?? 0);

                // Minute-based components leave units = null; the single downstream formatter
                // (PayslipService::formatUnitsAndAmount) derives the canonical display string
                // from minutes_worked. Day-count components keep their day-based label.

                if ($component === 'regular_pay') {
                    $units = null;
                    if ($mins <= 0 && $amount > 0 && $dailyRate > 0) {
                        $hourlyRate = $dailyRate / 8.0;
                        $mins = $hourlyRate > 0 ? (int) round(($amount / $hourlyRate) * 60) : 0;
                    }
                } elseif (in_array($component, ['ot_pay', 'overtime_premium', 'nd_pay', 'night_diff'], true)) {
                    $units = null;
                } elseif ($component === 'holiday_premium') {
                    $units = $dayCount > 0 ? $dayCount.' '.($dayCount === 1 ? 'day' : 'days') : null;
                } elseif (in_array($component, ['paid_leave', 'paid_leave_daily_flat'], true)) {
                    $dayUnits = (float) ($dailyBreakdownDayUnits[$component] ?? $dayCount);
                    $units = $this->formatLeaveAdjustmentDayUnits($dayUnits);
                } else {
                    $units = null;
                }

                // Hourly-rate source of truth:
                // - Regular pay must use payroll daily rate / 8 (exact business rule), not back-derived
                //   from rounded amounts.
                // - Other minute-based components can use an effective rate derived from minutes + amount.
                $effectiveHourlyRate = null;
                if ($mins > 0) {
                    if ($component === 'regular_pay' && $dailyRate > 0) {
                        // Keep the exact rate from daily rate for regular-pay reconciliation.
                        $effectiveHourlyRate = $dailyRate / 8.0;
                    } else {
                        $effectiveHourlyRate = ((float) $amount * 60.0) / (float) $mins;
                    }
                }

                // Canonical amount: recompute from exact minutes × effective rate, rounded once.
                // This eliminates drift from summing individually-rounded per-day amounts.
                $canonicalAmount = ($effectiveHourlyRate !== null && $mins > 0)
                    ? round(($mins / 60.0) * $effectiveHourlyRate, 2)
                    : round($amount, 2);

                $label = $componentLabelMap[$component] ?? Str::headline(str_replace('_', ' ', $component));

                return [
                    'key' => 'daily:'.$component,
                    'label' => $label,
                    'amount' => $canonicalAmount,
                    'units' => $units,
                    'minutes_worked' => $mins,
                    'hourly_rate' => $effectiveHourlyRate,
                    '_sort' => $componentSortRank[$component] ?? 999,
                ];
            })
            ->sortBy('_sort')
            ->map(function (array $line): array {
                unset($line['_sort']);

                return $line;
            })
            ->values()
            ->all();
        $holidayPremiumBreakdown = $this->buildHolidayPremiumBreakdown($days, $dailyRate);
        $perHolidayLines = $this->buildPerHolidayEarningLines($holidayPremiumBreakdown, $dailyRate);
        if ($perHolidayLines !== []) {
            $dailyComputationEarningLines = array_values(array_filter(
                $dailyComputationEarningLines,
                fn (array $line): bool => ($line['key'] ?? '') !== 'daily:holiday_premium'
            ));
            $dailyComputationEarningLines = array_merge($dailyComputationEarningLines, $perHolidayLines);
            usort($dailyComputationEarningLines, function (array $a, array $b): int {
                $rank = [
                    'regular_pay' => 5,
                    'REGULAR_HOLIDAY_WORKED_PAY' => 30,
                    'SPECIAL_HOLIDAY_WORKED_PAY' => 30,
                    'REGULAR_HOLIDAY_PAY' => 30,
                    'SPECIAL_HOLIDAY_PAY' => 30,
                    'REGULAR_HOLIDAY_UNWORKED_PAY' => 30,
                    'SPECIAL_HOLIDAY_UNWORKED_PAY' => 30,
                    'SPECIAL_WORKING_DAY_PAY' => 30,
                    'RESTDAY_REGULAR_HOLIDAY_PAY' => 30,
                    'RESTDAY_SPECIAL_HOLIDAY_PAY' => 30,
                    'RESTDAY_REGULAR_HOLIDAY_UNWORKED_PAY' => 30,
                    'RESTDAY_SPECIAL_HOLIDAY_UNWORKED_PAY' => 30,
                ];
                $aCode = (string) ($a['component_code'] ?? '');
                $bCode = (string) ($b['component_code'] ?? '');
                $aSort = $rank[$aCode] ?? (str_starts_with((string) ($a['key'] ?? ''), 'daily:') ? 10 : 999);
                $bSort = $rank[$bCode] ?? (str_starts_with((string) ($b['key'] ?? ''), 'daily:') ? 10 : 999);

                return $aSort <=> $bSort;
            });
        }
        }

        $attendanceProration = $runFullDailyComputation
            ? ($consultantAutoPresent
                ? $this->consultantAttendanceProration(count($days))
                : $this->computeScheduleAttendanceProrationForPeriod(
                    $days,
                    $dailyRateDivisorDays,
                    $scheduledDailyHours > 0.0 ? $scheduledDailyHours : 8.0
                ))
            : ($consultantAutoPresent
                ? $this->consultantAttendanceProration(count($days))
                : [
                    'factor' => 1.0,
                    'scheduled_workdays' => 0.0,
                    'credited_day_units' => 0.0,
                ]);

        if (is_object($timingSink)) {
            $timingSink->compute_loop_ms = ($timingSink->compute_loop_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
        }
        $__segStart = microtime(true);

        $compensationSummary = $precomputedCompensationSummary ?? $this->payrollCalculator->buildEmployeeCompensationSummary($user, [
            'as_of_date' => $to->toDateString(),
            'proration_factor' => 1,
            'include_deduction_schedule_catalog' => false,
            // Payroll must read fresh calculation-standard metadata (override + pay component default).
            'cache' => $deductionRosterMode,
        ]);
        if ($isConsultant && $consultantSalarySources !== null) {
            $compensationSummary = $this->compensationSummaryWithConsultantSalary(
                $compensationSummary,
                (float) $consultantSalarySources['resolved_monthly'],
                $periodContext,
                $from,
                $to
            );
        }
        $basicSalary = (float) ($compensationSummary['basic_salary'] ?? 0);
        $statutory = $this->payrollCalculator->calculateAllStatutoryContributions($basicSalary, [
            'sss' => $basicSalary,
            'philhealth' => $basicSalary,
            'pagibig' => $basicSalary,
        ]);
        $governmentExemption = $this->governmentExemptionResolver->resolveForEmployee(
            $user,
            GovernmentDeductionExemptionResolver::PAYROLL_REGULAR,
            $from,
            $to
        );
        $payrollExemptionContext = [
            'employee_id' => (int) $user->id,
            'employee_name' => $user->display_name,
            'payroll_run_id' => $this->activePayrollBatchRunId,
            'payroll_period_start' => $from->toDateString(),
            'payroll_period_end' => $to->toDateString(),
        ];
        $statutory = $this->governmentExemptionResolver->applyToStatutory($statutory, $governmentExemption, $payrollExemptionContext);
        $employeeStatutoryFullMonthly = (float) ($statutory['totals']['employee_deduction'] ?? 0);
        $employerStatutoryTotal = (float) ($statutory['totals']['employer_liability'] ?? 0);
        $customDeductionsFullMonthly = (float) ($compensationSummary['totals']['custom_deductions'] ?? 0);

        $taxClassification = is_array($compensationSummary['tax_classification'] ?? null)
            ? $compensationSummary['tax_classification']
            : [];
        // Keep payslip preview/generate/finalize in sync with Compliance Audit:
        // monthly withholding uses BASIC salary gross, then subtract EE mandatory contributions first.
        $grossTaxableMonthly = round(max(0.0, $basicSalary), 2);
        if ($grossTaxableMonthly <= 0.0) {
            $grossTaxableMonthly = (float) ($taxClassification['taxable_total'] ?? 0);
        }
        $monthlyBaseNetOfMandatory = $this->payrollCalculator->monthlyTaxableCompensationForWithholding(
            $grossTaxableMonthly,
            $statutory
        );
        // Single source of truth with Compliance Audit / Government Deductions: same call chain as
        // {@see PayrollCalculatorService::buildEmployeeCompensationSummary}. Do not use cached
        // `compensationSummary['withholding']` here — file-cached compensation can show ₱313.80 in audit while
        // payslip used a stale withholding object (e.g. ₱383.xx). Always merge tax profile + recompute.
        $withholdingPreview = $this->payrollCalculator->calculateWithholdingTax(
            $this->payrollCalculator->mergeEmployeeTaxProfileIntoWithholdingParams($user, [
                'monthly_taxable_compensation' => $monthlyBaseNetOfMandatory,
                'withholding_base_is_net_of_mandatory' => true,
                'withholding_gross_taxable_monthly' => $grossTaxableMonthly,
                'withholding_employee_mandatory_monthly' => (float) data_get($statutory, 'totals.employee_deduction', 0),
                'method' => 'annualized',
                'period_type' => 'monthly',
            ])
        );
        $withholdingMonthlyFull = (float) ($withholdingPreview['withholding_per_month'] ?? 0);
        [$withholdingPreview, $withholdingMonthlyFull] = $this->governmentExemptionResolver->applyToWithholding(
            $withholdingPreview,
            $withholdingMonthlyFull,
            $governmentExemption,
            $payrollExemptionContext
        );

        $refForSchedule = $to->copy()->timezone($tz)->startOfDay();
        $selectedPayDate = ! empty($periodContext['selected_pay_date'])
            ? Carbon::parse((string) $periodContext['selected_pay_date'], $tz)->startOfDay()
            : null;
        $periodStartDate = $periodContext['pay_period_start'] ?? $from->toDateString();
        $periodEndDate = $periodContext['pay_period_end'] ?? $to->toDateString();
        $companyId = $user->getEffectiveCompanyId();

        // Resolve BASIC SALARY schedule metadata (15th/30th/Both) for snapshot/reporting only.
        // Payroll amount itself remains attendance-derived from daily computation.
        $basicScheduleType = DeductionScheduleSetting::SCHEDULE_BOTH;
        $basicLine = collect($compensationSummary['earnings'] ?? [])->first(function ($line) {
            return strtoupper(trim((string) ($line['code'] ?? ''))) === 'BASIC_SALARY';
        });
        $basicPayComponentId = $basicLine['pay_component_id'] ?? null;
        $basicAssignmentId = isset($basicLine['id']) && is_numeric($basicLine['id']) ? (int) $basicLine['id'] : null;
        if ($basicPayComponentId) {
            $basicScheduleType = $this->deductionScheduleService->resolveScheduleType(
                'pay_component:'.((int) $basicPayComponentId),
                $companyId,
                (int) $user->id,
                (int) $basicPayComponentId,
                $basicAssignmentId,
            );
        }
        $basicFactor = $this->deductionScheduleService->factorForScheduleInPeriod(
            $user,
            $basicScheduleType,
            $refForSchedule,
            $selectedPayDate,
            $periodStartDate,
            $periodEndDate
        );
        if (! $runFullDailyComputation && ! $isConsultant && $basicPayThisPeriod <= 0.0001 && $basicSalary > 0) {
            $basicPayThisPeriod = round($basicSalary * $basicFactor, 2);
        }
        // Keep schedule metadata for traceability, but DO NOT override attendance-derived regular pay.
        // Basic pay for payroll/payslip must come from daily computation (worked minutes, leave, holidays, OT context).
        // Overriding here with prorated monthly basic causes inaccurate finalize/preview totals.

        if (is_object($timingSink)) {
            $timingSink->load_pay_components_ms = ($timingSink->load_pay_components_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
        }
        $__segStart = microtime(true);

        $deductionSchedule = $this->deductionScheduleService->summarizeForPayrollComputation(
            $user,
            $refForSchedule,
            array_merge($compensationSummary, [
                '_attendance_proration' => $attendanceProration,
                'totals' => array_merge($compensationSummary['totals'] ?? [], [
                    'withholding_tax' => $withholdingMonthlyFull,
                ]),
                'withholding' => array_merge($compensationSummary['withholding'] ?? [], [
                    'withholding_per_month' => $withholdingMonthlyFull,
                ]),
                'statutory' => $statutory,
                'government_deduction_exemption' => $governmentExemption,
                'pay_period_start' => $periodStartDate,
                'pay_period_end' => $periodEndDate,
                'selected_pay_date' => $selectedPayDate?->toDateString(),
            ])
        );
        if ($isConsultant) {
            $deductionSchedule = $this->deductionScheduleWithoutConsultantSuppressedEarnings(
                $deductionSchedule,
                $consultantPolicy,
                $consultantPolicyApplicator
            );
        }

        if ($isConsultant && ! $consultantNoWorkNoPay) {
            $consultantPeriodBasic = $this->resolveConsultantPeriodBasicPay(
                $user,
                $compensationSummary,
                $deductionSchedule,
                $periodContext,
                $from,
                $to
            );
            $basicPayThisPeriod = (float) $consultantPeriodBasic['amount'];
            $attendancePremiumPayThisPeriod = 0.0;
            $actualWorkedDayUnits = (float) count($days);
            $totalWorkedMinutes = 0;
            $totalRegularDay = 0;
            $totalRegularNight = 0;
            $totalOtDay = 0;
            $totalOtNight = 0;
            $basicScheduleType = (string) $consultantPeriodBasic['schedule_type'];
            $basicFactor = (float) $consultantPeriodBasic['factor'];
            $fixedBasicLine = [
                'key' => 'consultant:basic_pay',
                'label' => 'Basic Pay',
                'name' => 'Basic Pay',
                'category' => 'basic_pay',
                'component_code' => 'BASIC_SALARY',
                'amount' => round($basicPayThisPeriod, 2),
                'resolved_amount' => round($basicPayThisPeriod, 2),
                'full_monthly' => round($basicSalary, 2),
                'schedule_type' => $basicScheduleType,
                'units' => null,
                'minutes_worked' => null,
                'hourly_rate' => null,
                'fixed_payroll' => true,
                'attendance_based' => false,
                'metadata' => [
                    'employment_status' => 'consultant',
                    'consultant_fixed_payroll' => true,
                    'source' => (string) ($consultantSalarySources['salary_source_used'] ?? 'consultant_fixed_salary'),
                    'salary_source_used' => (string) ($consultantSalarySources['salary_source_used'] ?? 'consultant_fixed_salary'),
                ],
            ];
            if ($consultantAttendanceEarnings) {
                $attendanceLines = [];
                foreach ($dailyComputationEarningLines as $line) {
                    if (! is_array($line)) {
                        continue;
                    }
                    if (
                        $consultantPolicyApplicator instanceof EmploymentPayrollPolicyApplicator
                        && $consultantPolicyApplicator->shouldSuppressConsultantEarningLine($line, $consultantPolicy)
                    ) {
                        continue;
                    }
                    $attendanceLines[] = $line;
                    $attendancePremiumPayThisPeriod += round(max(0.0, (float) ($line['amount'] ?? $line['resolved_amount'] ?? 0)), 2);
                }
                $attendancePremiumPayThisPeriod = round($attendancePremiumPayThisPeriod, 2);
                foreach ($days as $d) {
                    $totalWorkedMinutes += (int) ($d['worked_minutes'] ?? 0);
                    $totalRegularDay += (int) ($d['regular_day_minutes'] ?? 0);
                    $totalRegularNight += (int) ($d['regular_night_minutes'] ?? 0);
                    $totalOtDay += (int) ($d['ot_day_minutes'] ?? 0);
                    $totalOtNight += (int) ($d['ot_night_minutes'] ?? 0);
                }
                $dailyComputationEarningLines = array_values(array_merge([$fixedBasicLine], $attendanceLines));
            } else {
                $dailyComputationEarningLines = [$fixedBasicLine];
            }
        } elseif (
            $this->isFixedSemiMonthlySalaryEmployee($user, $isConsultant)
            && $runFullDailyComputation
            && $basicSalary > 0
        ) {
            $regularFixedSemiMonthlyPayroll = true;
            $regularFixedSemiMonthlyGross = round($basicSalary * $basicFactor, 2);
            $regularFixedAttendanceBreakdown = $this->computeFixedRegularAttendanceDeductions($days, $dailyRate);
            $regularFixedFullAttendanceDeduction = round(
                (float) ($regularFixedAttendanceBreakdown['total_deduction'] ?? 0),
                2
            );
            $regularFixedNonAbsenceAttendanceDeduction = $this->sumFixedRegularNonAbsenceAttendanceDeduction(
                $regularFixedAttendanceBreakdown
            );
            $regularPayWorkedDayUnits = $this->countFixedRegularWorkedDayUnits($days);
            $regularPayPresentDayUnits = $this->countFixedRegularPresentDayUnits($days);
            $scheduledRegularDays = max(0, (int) ($regularFixedAttendanceBreakdown['scheduled_days_count'] ?? 0));
            $nearFullFixedRegularCutoff = $scheduledRegularDays > 0
                && ($regularPayPresentDayUnits / $scheduledRegularDays) >= 0.90;
            $presentDayBaseRegularPay = 0.0;
            if ($regularPayPresentDayUnits > 0.0001 && $dailyRate > 0.0001) {
                $presentDayBaseRegularPay = round($regularPayPresentDayUnits * $dailyRate, 2);
            }
            $regularWorkedBasePay = null;
            if ($regularPayWorkedDayUnits > 0.0001 && $dailyRate > 0.0001) {
                $regularWorkedBasePay = round($regularPayWorkedDayUnits * $dailyRate, 2);
            }
            $paidLeavePremiumAmount = round(
                (float) ($dailyBreakdownTotals['paid_leave'] ?? 0)
                + (float) ($dailyBreakdownTotals['paid_leave_daily_flat'] ?? 0),
                2
            );
            $paidLeaveDayUnits = 0.0;
            foreach ($days as $day) {
                if (! is_array($day)) {
                    continue;
                }
                $paidLeaveDayUnits += $this->fixedRegularPaidLeaveDayUnitsFromDay($day);
            }
            $paidLeaveDayUnits = round(max(0.0, $paidLeaveDayUnits), 4);

            $regularFixedPresentDayBasePay = round(
                min($regularFixedSemiMonthlyGross, $presentDayBaseRegularPay),
                2
            );

            $payFullSemiMonthlyGross = $this->shouldPayFixedRegularFullSemiMonthlyGross(
                $regularPayPresentDayUnits,
                $scheduledRegularDays,
                $regularFixedAttendanceBreakdown,
                $nearFullFixedRegularCutoff,
                $paidLeavePremiumAmount <= 0.0001
            );

            if ($payFullSemiMonthlyGross) {
                $baseRegularPay = $regularFixedSemiMonthlyGross;
                $basicPayThisPeriod = round(
                    max(0.0, $baseRegularPay - $regularFixedFullAttendanceDeduction),
                    2
                );
                $regularFixedAttendanceDeduction = $regularFixedFullAttendanceDeduction;
                $accountsAllScheduledDays = $this->fixedRegularAccountsForAllScheduledDays(
                    $regularPayPresentDayUnits,
                    $scheduledRegularDays,
                    $regularFixedAttendanceBreakdown
                );
                $onlyRoundingBelowGross = $regularFixedPresentDayBasePay + 0.005 < $regularFixedSemiMonthlyGross
                    && $regularFixedSemiMonthlyGross - $regularFixedPresentDayBasePay <= 0.50;
                if ($accountsAllScheduledDays) {
                    // ponytail: cutoff may have fewer calendar days than the monthly divisor (e.g. 12 vs 13);
                    // fixed basic is still the full semi-monthly gross — absences deduct on their own rows.
                    $regularFixedPresentDayCapApplied = false;
                    $regularPayDisplayAmount = $regularFixedSemiMonthlyGross;
                } elseif ($onlyRoundingBelowGross) {
                    $regularFixedPresentDayCapApplied = true;
                    $regularPayDisplayAmount = $regularFixedPresentDayBasePay;
                } elseif ($regularFixedPresentDayBasePay + 0.005 < $regularFixedSemiMonthlyGross) {
                    $regularFixedPresentDayCapApplied = true;
                    $regularPayDisplayAmount = $regularFixedPresentDayBasePay;
                } else {
                    $regularFixedPresentDayCapApplied = false;
                    $regularPayDisplayAmount = $regularFixedSemiMonthlyGross;
                }
            } else {
                $baseRegularPay = round(
                    min($regularFixedSemiMonthlyGross, $presentDayBaseRegularPay),
                    2
                );
                $basicPayThisPeriod = round(
                    max(0.0, $baseRegularPay - $regularFixedNonAbsenceAttendanceDeduction),
                    2
                );
                $regularFixedPresentDayCapApplied = $presentDayBaseRegularPay + 0.005 < $regularFixedSemiMonthlyGross;
                $regularFixedAttendanceDeduction = round($regularFixedNonAbsenceAttendanceDeduction, 2);
                if ($regularFixedPresentDayCapApplied) {
                    $regularPayDisplayAmount = $baseRegularPay;
                } elseif ($regularFixedNonAbsenceAttendanceDeduction > 0.0001) {
                    $regularPayDisplayAmount = $baseRegularPay;
                } elseif ($presentDayBaseRegularPay + 0.005 < $regularFixedSemiMonthlyGross) {
                    $regularPayDisplayAmount = $baseRegularPay;
                } else {
                    $regularPayDisplayAmount = $regularFixedSemiMonthlyGross;
                }
            }

            if ($paidLeavePremiumAmount > 0.0001) {
                $attendancePremiumPayThisPeriod = round(
                    max(0.0, $attendancePremiumPayThisPeriod - $paidLeavePremiumAmount),
                    2
                );
                if ($regularFixedPresentDayCapApplied) {
                    // Leave is on its own line; Regular pay headline is worked days only (not present incl. leave).
                    $regularPayDisplayAmount = $regularWorkedBasePay !== null && $regularWorkedBasePay > 0.0001
                        ? round($regularWorkedBasePay, 2)
                        : round(max(0.0, $presentDayBaseRegularPay - $paidLeavePremiumAmount), 2);
                } else {
                    $regularPayGrossDisplay = round(
                        max(0.0, $regularFixedSemiMonthlyGross - $paidLeavePremiumAmount),
                        2
                    );
                    $regularPayDisplayAmount = $regularPayGrossDisplay;
                }
                if (
                    $regularFixedFullAttendanceDeduction <= 0.0001
                    && $regularFixedNonAbsenceAttendanceDeduction <= 0.0001
                    && $scheduledRegularDays > 0
                    && $regularPayPresentDayUnits + 0.0001 >= $scheduledRegularDays
                ) {
                    // Leave fills the cutoff with worked days; Regular pay headline is worked portion only.
                    $regularFixedPresentDayCapApplied = false;
                }
            }

            $leavePayableAmount = round(min($paidLeavePremiumAmount, $basicPayThisPeriod), 2);
            $regularPayableAmount = round(max(0.0, $basicPayThisPeriod - $leavePayableAmount), 2);

            $premiumLines = array_values(array_filter(
                $dailyComputationEarningLines,
                fn (array $line): bool => ($line['key'] ?? '') !== 'daily:regular_pay'
            ));
            if ($paidLeavePremiumAmount > 0.0001) {
                $premiumLines = array_values(array_map(function (array $line) use ($leavePayableAmount, $paidLeavePremiumAmount, $paidLeaveDayUnits): array {
                    $key = (string) ($line['key'] ?? '');
                    if (! in_array($key, ['daily:paid_leave', 'daily:paid_leave_daily_flat'], true)) {
                        return $line;
                    }

                    $line['display_amount'] = round(max(0.0, $paidLeavePremiumAmount), 2);
                    $line['amount'] = $leavePayableAmount;
                    $line['units'] = $this->formatLeaveAdjustmentDayUnits($paidLeaveDayUnits);
                    $line['metadata'] = array_merge(
                        is_array($line['metadata'] ?? null) ? $line['metadata'] : [],
                        [
                            'included_in_fixed_semi_monthly_basic' => true,
                            'leave_day_units' => $paidLeaveDayUnits,
                        ]
                    );

                    return $line;
                }, $premiumLines));
            }

            $regularPayHeadline = $this->resolveFixedRegularRegularPayHeadlineDayUnits(
                (float) $scheduledRegularDays,
                (float) $regularPayPresentDayUnits,
                (bool) $regularFixedPresentDayCapApplied,
                (float) $regularFixedSemiMonthlyGross,
                (float) $regularPayDisplayAmount,
                (float) $paidLeavePremiumAmount,
                (float) $regularPayWorkedDayUnits
            );
            $regularPayUnits = $regularPayHeadline['units'] > 0.0001
                ? $this->formatLeaveAdjustmentDayUnits($regularPayHeadline['units'])
                : null;

            $premiumLines = $this->injectFixedRegularRestDayWorkedDisplayLines($premiumLines, $days, $dailyRate);

            $dailyComputationEarningLines = array_values(array_merge([
                [
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => $paidLeavePremiumAmount > 0.0001 ? $regularPayableAmount : $basicPayThisPeriod,
                    'display_amount' => $regularPayDisplayAmount,
                    'units' => $regularPayUnits,
                    'minutes_worked' => null,
                    'hourly_rate' => $dailyRate > 0 ? round($dailyRate / 8.0, 4) : null,
                    'metadata' => [
                        'regular_fixed_semi_monthly_payroll' => true,
                        'regular_fixed_present_day_cap_applied' => $regularFixedPresentDayCapApplied,
                        'regular_pay_units_basis' => $regularPayHeadline['basis'],
                        'scheduled_regular_day_units' => $scheduledRegularDays,
                        'actual_worked_day_units' => round($regularPayWorkedDayUnits, 4),
                    ],
                ],
            ], $premiumLines));
        } elseif (
            $runFullDailyComputation
            && ! $isConsultant
            && ! $deductionRosterMode
            && $this->usesSeparateRestDayWorkedPayDisplayForEmploymentStatus((string) ($user->employment_status ?? ''))
        ) {
            $dailyComputationEarningLines = $this->applySeparateRestDayWorkedPayDisplayLines(
                $dailyComputationEarningLines,
                $days,
                $dailyRate
            );
        }

        $employeeStatutoryThisPeriod = (float) ($deductionSchedule['employee_statutory_this_period'] ?? $employeeStatutoryFullMonthly);
        $withholdingThisPeriod = (float) ($deductionSchedule['withholding_this_period'] ?? $withholdingMonthlyFull);

        $grossEarnings = (float) ($compensationSummary['totals']['gross_earnings'] ?? 0);
        $nonBasicEarningsThisPeriod = array_key_exists('non_basic_earnings_this_period', $deductionSchedule)
            ? (float) $deductionSchedule['non_basic_earnings_this_period']
            : max(0.0, round($grossEarnings - $basicSalary, 2));
        $grossThisPeriod = round($basicPayThisPeriod + $attendancePremiumPayThisPeriod + $nonBasicEarningsThisPeriod, 2);

        $applyCustomDeductions = $employmentPolicy === null
            || (bool) ($employmentPolicy['apply_custom_deductions'] ?? true);

        // Phase 3 compliance: enforce custom deduction priority + legal minimum take-home + garnishment caps.
        $customLinesForPeriod = $applyCustomDeductions && is_array($deductionSchedule['custom_lines'] ?? null)
            ? $deductionSchedule['custom_lines']
            : [];
        $phase3Deduction = $this->deductionApplicationService->enforcePriorityAndLegalLimitsForPayrollPeriod(
            $user,
            $customLinesForPeriod,
            $grossThisPeriod,
            $employeeStatutoryThisPeriod,
            $withholdingThisPeriod,
            $from,
            $to,
            $actualWorkedDayUnits > 0 ? $actualWorkedDayUnits : null
        );
        if (! $applyCustomDeductions) {
            $phase3Deduction['custom_lines'] = [];
            $phase3Deduction['custom_deductions_this_period'] = 0.0;
        }
        $deductionSchedule['custom_lines'] = $phase3Deduction['custom_lines'];
        $deductionSchedule['custom_deductions_this_period'] = $phase3Deduction['custom_deductions_this_period'];
        $deductionSchedule['legal_warnings'] = $phase3Deduction['legal_warnings'];
        $deductionSchedule['minimum_take_home_floor'] = $phase3Deduction['minimum_take_home_floor'];
        $customDeductionsThisPeriod = (float) $phase3Deduction['custom_deductions_this_period'];
        if (! $applyCustomDeductions) {
            $customDeductionsFullMonthly = 0.0;
        }

        // Statutory (SSS/PhilHealth/Pag-IBIG) before loan/custom deductions — aligns with {@see PayrollCalculatorService::buildEmployeeCompensationSummary} net ordering.
        $netPay = round(
            ($basicPayThisPeriod + $attendancePremiumPayThisPeriod) + $nonBasicEarningsThisPeriod - $employeeStatutoryThisPeriod - $customDeductionsThisPeriod,
            2
        );
        $netPayAfterWithholding = round($netPay - $withholdingThisPeriod, 2);

        if (is_object($timingSink)) {
            $timingSink->load_deductions_ms = ($timingSink->load_deductions_ms ?? 0.0) + (microtime(true) - $__segStart) * 1000;
        }

        $overtimeBreakdown = [];
        $overtimeTotalHours = 0.0;
        $overtimeTotalAmount = 0.0;
        foreach ($days as $day) {
            foreach ((array) ($day['approved_overtime_items'] ?? []) as $item) {
                $overtimeBreakdown[] = $item;
                $overtimeTotalHours += (float) ($item['payable_hours'] ?? $item['approved_hours'] ?? 0);
                $overtimeTotalAmount += (float) ($item['amount'] ?? 0);
            }
        }
        if (! $deductionRosterMode) {
            $this->overtimePayroll->logPayrollOvertimeDebug(
                (int) $user->id,
                $this->activePayrollBatchRunId,
                $this->activePayrollCompanyId,
                $from->toDateString(),
                $to->toDateString(),
                $overtimeBreakdown,
                $overtimeTotalHours,
                $overtimeTotalAmount
            );
        }

        $this->activePayrollBatchRunId = null;

        $payslipEarningLines = $deductionRosterMode
            ? []
            : $this->deductionScheduleService->buildPayslipEarningDisplayLines(
                $deductionSchedule['earning_lines'] ?? []
            );
        if (! $deductionRosterMode && $isConsultant) {
            $payslipEarningLines = array_values(array_filter(
                $payslipEarningLines,
                fn ($line): bool => ! is_array($line) || ! $this->isBasicSalaryLine($line)
            ));
        }

        return [
            'user_id' => $user->id,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'daily_rate' => $dailyRate,
            'daily_rate_divisor_days' => $dailyRateDivisorDays,
            'basic_salary_used' => round($basicSalary, 2),
            'days' => $days,
            'summary' => [
                'total_pay' => round($basicPayThisPeriod + $attendancePremiumPayThisPeriod, 2),
                'basic_pay_this_period' => round($basicPayThisPeriod, 2),
                'employment_type' => (string) ($user->employment_type ?? ''),
                'employment_status' => $isConsultant ? 'consultant' : (string) ($user->employment_status ?? ''),
                'consultant_fixed_payroll' => $isConsultant && ! $consultantNoWorkNoPay,
                'consultant_no_work_no_pay' => $consultantNoWorkNoPay,
                'regular_fixed_semi_monthly_payroll' => $regularFixedSemiMonthlyPayroll,
                'fixed_semi_monthly_basic_gross' => $regularFixedSemiMonthlyPayroll
                    ? round($regularFixedSemiMonthlyGross, 2)
                    : null,
                'semi_monthly_basic_salary' => $regularFixedSemiMonthlyPayroll
                    ? round($regularFixedSemiMonthlyGross, 2)
                    : null,
                'regular_pay_present_day_units' => $regularFixedSemiMonthlyPayroll
                    ? round($regularPayPresentDayUnits ?? 0.0, 4)
                    : null,
                'regular_pay_worked_day_units' => $regularFixedSemiMonthlyPayroll
                    ? round($regularPayWorkedDayUnits ?? 0.0, 4)
                    : null,
                'regular_pay_scheduled_day_units' => $regularFixedSemiMonthlyPayroll
                    ? round((float) ($scheduledRegularDays ?? 0), 4)
                    : null,
                'regular_pay_headline_day_units' => $regularFixedSemiMonthlyPayroll
                    ? round((float) ($regularPayHeadline['units'] ?? 0), 4)
                    : null,
                'regular_pay_units_basis' => $regularFixedSemiMonthlyPayroll
                    ? (string) ($regularPayHeadline['basis'] ?? '')
                    : null,
                'regular_fixed_paid_leave_amount' => $regularFixedSemiMonthlyPayroll
                    ? round($paidLeavePremiumAmount ?? 0.0, 2)
                    : null,
                'regular_fixed_paid_leave_day_units' => $regularFixedSemiMonthlyPayroll
                    ? round($paidLeaveDayUnits ?? 0.0, 4)
                    : null,
                'regular_fixed_present_day_cap_applied' => $regularFixedSemiMonthlyPayroll
                    ? $regularFixedPresentDayCapApplied
                    : null,
                'regular_fixed_present_day_base_pay' => $regularFixedSemiMonthlyPayroll
                    ? round($regularFixedPresentDayBasePay ?? $baseRegularPay ?? 0.0, 2)
                    : null,
                'attendance_deduction' => $regularFixedSemiMonthlyPayroll
                    ? round($regularFixedAttendanceDeduction, 2)
                    : ($consultantFixedPaySummary ? 0.0 : null),
                'attendance_pay_breakdown' => $regularFixedSemiMonthlyPayroll
                    ? $regularFixedAttendanceBreakdown
                    : null,
                'consultant_salary_basis' => $isConsultant ? (string) ($consultantSalarySources['salary_source_used'] ?? '') : null,
                'consultant_fixed_salary' => $isConsultant ? round((float) ($consultantSalarySources['resolved_monthly'] ?? 0), 2) : null,
                'attendance_status' => $consultantFixedPaySummary ? 'Auto Present' : null,
                'absent_days' => $consultantFixedPaySummary ? 0 : null,
                'late_minutes' => $consultantFixedPaySummary ? 0 : null,
                'undertime_minutes' => $consultantFixedPaySummary ? 0 : null,
                'leave_deduction' => $consultantFixedPaySummary ? 0.0 : null,
                'basic_salary_schedule_type' => $basicScheduleType,
                'basic_salary_schedule_factor' => round($basicFactor, 4),
                'attendance_premium_pay_this_period' => round($attendancePremiumPayThisPeriod, 2),
                'gross_pay_this_period' => round($grossThisPeriod, 2),
                'actual_days_worked' => round($actualWorkedDayUnits, 2),
                'daily_rate' => round($dailyRate, 2),
                'employee_statutory_total' => round($employeeStatutoryFullMonthly, 2),
                'employee_statutory_this_period' => round($employeeStatutoryThisPeriod, 2),
                'employer_statutory_total' => round($employerStatutoryTotal, 2),
                'custom_deductions_full_monthly' => round($customDeductionsFullMonthly, 2),
                'custom_deductions_this_period' => round($customDeductionsThisPeriod, 2),
                'net_pay' => $netPay,
                'withholding_tax_monthly_estimate' => round($withholdingMonthlyFull, 2),
                'withholding_tax_this_period_estimate' => round($withholdingThisPeriod, 2),
                'withholding_breakdown' => $withholdingPreview,
                'net_pay_after_withholding_estimate' => $netPayAfterWithholding,
                'statutory_breakdown' => $statutory,
                'government_deduction_exemption' => $governmentExemption,
                'compensation_breakdown' => array_merge($compensationSummary, [
                    'statutory' => $statutory,
                    'withholding' => $withholdingPreview,
                    'government_deduction_exemption' => $governmentExemption,
                    'totals' => array_merge($compensationSummary['totals'] ?? [], [
                        'employee_statutory_deductions' => round($employeeStatutoryFullMonthly, 2),
                        'withholding_tax' => round($withholdingMonthlyFull, 2),
                    ]),
                ]),
                'deduction_schedule' => $deductionSchedule,
                'legal_warnings' => $phase3Deduction['legal_warnings'],
                'minimum_take_home_floor' => $phase3Deduction['minimum_take_home_floor'],
                'outstanding_loans_for_final_pay' => $deductionRosterMode
                    ? []
                    : $this->loanAmortizationService->outstandingLoanSummary($user),
                'non_basic_earnings_this_period' => round($nonBasicEarningsThisPeriod, 2),
                'payslip_deduction_lines' => $deductionRosterMode
                    ? []
                    : $this->deductionScheduleService->buildPayslipDeductionDisplayLines(
                        $deductionSchedule['government'] ?? [],
                        $withholdingMonthlyFull
                    ),
                'payslip_custom_deduction_lines' => $this->deductionScheduleService->buildPayslipCustomDeductionDisplayLines(
                    $deductionSchedule['custom_lines'] ?? []
                ),
                'payslip_earning_lines' => $payslipEarningLines,
                'daily_computation_earning_lines' => $dailyComputationEarningLines,
                'attendance_display_summary' => $attendanceDisplaySummary,
                'holiday_premium_breakdown' => $holidayPremiumBreakdown,
                'total_worked_minutes' => $totalWorkedMinutes,
                'total_regular_day_minutes' => $totalRegularDay,
                'total_regular_night_minutes' => $totalRegularNight,
                'total_ot_day_minutes' => $totalOtDay,
                'total_ot_night_minutes' => $totalOtNight,
                'overtime_breakdown' => $overtimeBreakdown,
                'overtime_total_hours' => round($overtimeTotalHours, 2),
                'overtime_total_amount' => round($overtimeTotalAmount, 2),
                'ot_payable_basis' => $this->overtimePayroll->payableBasis(),
                'daily_rate_divisor_days' => $dailyRateDivisorDays,
                'attendance_proration' => $deductionSchedule['attendance_proration'] ?? $attendanceProration,
            ],
        ];

        return $this->applyEmploymentPayrollPolicy($user, $result);
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return array<string, mixed>
     */
    private function applyEmploymentPayrollPolicy(User $user, array $computed): array
    {
        if ((bool) ($user->is_execom ?? false)) {
            return $computed;
        }

        $applicator = $this->employmentPayrollPolicyApplicator
            ?? (function_exists('app') ? app(EmploymentPayrollPolicyApplicator::class) : null);

        if (! $applicator instanceof EmploymentPayrollPolicyApplicator) {
            return $computed;
        }

        return $applicator->applyToComputation(
            $user,
            $computed,
            $this->activePayrollCompanyId
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveEmploymentPayrollPolicyForComputation(User $user): ?array
    {
        if ((bool) ($user->is_execom ?? false)) {
            return null;
        }

        try {
            $resolver = function_exists('app') ? app(EmploymentPayrollPolicyResolver::class) : null;
            if (! $resolver instanceof EmploymentPayrollPolicyResolver) {
                return null;
            }

            return $resolver->resolveForEmployee($user, $this->activePayrollCompanyId);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * For each scheduled workday in the pay period (non-rest with required minutes > 0),
     * retain attendance and approved leave day-units for component-specific proration.
     * Per-component leave settings determine whether a leave unit is payable.
     * Valid attendance is not reduced by
     * tardiness, undertime, or early timeout — allowance proration is day-based, so lateness
     * is deducted from Regular pay hours only, never from the allowance proration.
     *
     * Used only when a pay component has is_proratable — others keep full semi-monthly schedule amounts.
     *
     * @param  array<int, array<string, mixed>>  $days
     * @return array{factor: float, scheduled_workdays: float, credited_day_units: float, allowance: array<string, mixed>}
     */
    private function computeScheduleAttendanceProrationForPeriod(
        array $days,
        int $monthlyDivisorDays,
        float $scheduledDailyHours
    ): array
    {
        $scheduled = 0.0;
        $credited = 0.0;
        $payableDays = 0.0;
        $unpaidAbsentDays = 0.0;
        $nonDeductibleDays = 0.0;
        $presentDays = 0.0;
        $approvedPaidLeaveDays = 0.0;
        $approvedUnpaidLeaveDays = 0.0;
        $unpaidAbsenceWithoutLeaveDays = 0.0;
        $approvedCorrectionDays = 0.0;
        $unworkedHolidayDays = 0.0;
        $attendanceCounted = [];
        $attendanceExcluded = [];
        $unpaidAbsences = [];

        foreach ($days as $d) {
            $dateKey = (string) ($d['date'] ?? '');
            $resolution = is_array($d['allowance_proration_day'] ?? null) ? $d['allowance_proration_day'] : null;
            $isRest = (bool) ($d['is_rest_day'] ?? false);
            $isHoliday = is_array($d['holiday'] ?? null);
            $required = (int) ($d['required_minutes'] ?? 0);
            if ($resolution !== null && ! (bool) ($resolution['scheduled_deductible_day'] ?? false)) {
                if ($dateKey !== '') {
                    $nonDeductibleDays += 1.0;
                    $attendanceExcluded[] = [
                        'date' => $dateKey,
                        'status' => (string) ($d['status'] ?? ''),
                        'reason' => (string) ($resolution['reason'] ?? 'non_deductible_day'),
                        'sources' => $resolution['sources'] ?? [],
                    ];
                }
                continue;
            }
            if ($resolution === null && ($isRest || $required <= 0)) {
                if ($dateKey !== '') {
                    $nonDeductibleDays += 1.0;
                    $attendanceExcluded[] = [
                        'date' => $dateKey,
                        'status' => (string) ($d['status'] ?? ''),
                        'reason' => $isRest ? 'rest_day' : 'no_required_minutes',
                    ];
                }
                continue;
            }
            $scheduled += 1.0;

            $status = strtolower(trim((string) ($d['status'] ?? '')));
            $isUnpaidAbsent = $resolution !== null
                ? (bool) ($resolution['unpaid_absent_day'] ?? false)
                : ! (bool) ($d['allowance_attendance_valid'] ?? false);
            if ($isUnpaidAbsent && $this->dayQualifiesForUnworkedHolidayAllowanceProration($d)) {
                $resolution = [
                    'payable_day_unit' => 1.0,
                    'reason' => 'unworked_holiday_pay',
                    'sources' => array_merge(
                        is_array($resolution) ? ($resolution['sources'] ?? []) : (array) ($d['allowance_attendance_sources'] ?? []),
                        ['unworked_holiday_pay' => true]
                    ),
                ];
                $isUnpaidAbsent = false;
            }
            if ($isUnpaidAbsent) {
                $isApprovedUnpaidLeave = $resolution !== null
                    && (bool) data_get($resolution, 'sources.approved_unpaid_leave', false);
                $unpaidDayUnit = $isApprovedUnpaidLeave
                    ? max(0.0, min(1.0, (float) ($resolution['leave_day_unit'] ?? 1.0)))
                    : 1.0;
                $unpaidAbsentDays += $unpaidDayUnit;
                if ($isApprovedUnpaidLeave) {
                    $approvedUnpaidLeaveDays += $unpaidDayUnit;
                } else {
                    $unpaidAbsenceWithoutLeaveDays += $unpaidDayUnit;
                }
                if ($dateKey !== '') {
                    $row = [
                        'date' => $dateKey,
                        'status' => $status,
                        'required_minutes' => $required,
                        'reason' => $resolution !== null
                            ? (string) ($resolution['reason'] ?? 'unpaid_absence')
                            : (string) ($d['allowance_attendance_reason'] ?? 'unpaid_absence'),
                        'sources' => $resolution['sources'] ?? ($d['allowance_attendance_sources'] ?? []),
                        'leave_day_unit' => $isApprovedUnpaidLeave ? round($unpaidDayUnit, 6) : null,
                    ];
                    $attendanceExcluded[] = $row;
                    $unpaidAbsences[] = $row;
                }
                continue;
            }

            // Allowance proration is day-based: any scheduled workday that is not an unpaid
            // absence credits a day-unit regardless of tardiness, undertime, or early
            // timeout. Half-day paid leave credits 0.5; worked half + leave half = 1.0 via attendance.
            $regularPaidMinutes = max(0, (int) (($d['regular_day_minutes'] ?? 0) + ($d['regular_night_minutes'] ?? 0)));
            $dayFraction = (float) ($resolution['payable_day_unit'] ?? 1.0);

            $credited += $dayFraction;
            $payableDays += $dayFraction;
            $reason = $resolution !== null ? (string) ($resolution['reason'] ?? 'payable_day') : 'payable_day';
            $sources = $resolution['sources'] ?? [];
            if ($reason === 'approved_paid_leave') {
                $approvedPaidLeaveDays += $dayFraction;
            } elseif ($reason === 'approved_attendance_correction' || (bool) ($sources['approved_correction'] ?? false)) {
                $approvedCorrectionDays += $dayFraction;
            } elseif ($reason === 'unworked_holiday_pay') {
                $unworkedHolidayDays += $dayFraction;
            } else {
                $presentDays += $dayFraction;
            }
            $attendanceCounted[] = [
                'date' => $dateKey,
                'status' => $status,
                'required_minutes' => $required,
                'paid_regular_minutes' => $regularPaidMinutes,
                'payable_day_unit' => round($dayFraction, 6),
                'reason' => $reason,
                'sources' => $sources,
            ];
        }
        $factor = $scheduled > 0.0 ? max(0.0, min(1.0, $credited / $scheduled)) : 1.0;
        $monthlyDivisorDays = max(1, $monthlyDivisorDays);

        return [
            'factor' => round($factor, 6),
            'scheduled_workdays' => round($scheduled, 4),
            'credited_day_units' => round($credited, 4),
            'unpaid_absent_days' => round($unpaidAbsentDays, 4),
            'payable_day_units' => round($payableDays, 4),
            'non_deductible_days' => round($nonDeductibleDays, 4),
            'allowance' => [
                'worked_day_units' => round($payableDays, 6),
                'payable_day_units' => round($payableDays, 6),
                'present_day_units' => round($presentDays, 6),
                'approved_paid_leave_day_units' => round($approvedPaidLeaveDays, 6),
                'approved_unpaid_leave_day_units' => round($approvedUnpaidLeaveDays, 6),
                'unpaid_absence_without_leave_day_units' => round($unpaidAbsenceWithoutLeaveDays, 6),
                'approved_correction_day_units' => round($approvedCorrectionDays, 6),
                'unworked_holiday_day_units' => round($unworkedHolidayDays, 6),
                'unpaid_absent_days' => round($unpaidAbsentDays, 6),
                'non_deductible_days' => round($nonDeductibleDays, 6),
                'worked_minutes' => 0,
                'converted_hours' => 0.0,
                'daily_hours' => round(max(0.0, $scheduledDailyHours), 4),
                'monthly_divisor_days' => $monthlyDivisorDays,
                'divisor_source' => 'stable_schedule_monthly',
                'proration_basis' => 'unpaid_absent_days',
                'attendance_counted' => $attendanceCounted,
                'attendance_excluded' => $attendanceExcluded,
                'unpaid_absences' => $unpaidAbsences,
            ],
        ];
    }

    /**
     * Centralized attendance and leave-day resolver for proratable allowances/components.
     * Present days require a complete IN+OUT pair (raw logs and/or approved correction).
     * Half-day, tardiness, and undertime still count when the pair is complete.
     * Approved leave follows separate paid/unpaid rules.
     *
     * @return array<string, mixed>
     */
    private function resolveAllowanceDayForProration(
        User $user,
        string $dateKey,
        ?Carbon $timeIn,
        ?Carbon $timeOut,
        array $dayPayroll,
        string $tz
    ): array {
        $status = strtolower(trim((string) ($dayPayroll['status'] ?? '')));
        $isRest = (bool) ($dayPayroll['is_rest_day'] ?? false);
        $isHoliday = is_array($dayPayroll['holiday'] ?? null);
        $required = (int) ($dayPayroll['required_minutes'] ?? 0);

        if ($isRest || $required <= 0) {
            return [
                'valid' => false,
                'scheduled_deductible_day' => false,
                'payable_day' => false,
                'unpaid_absent_day' => false,
                'reason' => $isRest ? 'rest_day' : 'no_scheduled_workday',
                'sources' => [
                    'rest_day' => $isRest,
                    'holiday' => $isHoliday,
                    'scheduled_workday' => false,
                ],
            ];
        }

        // Scheduled holidays count toward the cutoff divisor. Unworked RH/SNWH entitlement is
        // applied later in computeScheduleAttendanceProrationForPeriod after holiday pay eval.
        $attendance = $this->resolveAllowanceAttendanceValidity($user, $dateKey, $timeIn, $timeOut, $tz);
        if ((bool) ($attendance['valid'] ?? false)) {
            return array_merge($attendance, [
                'scheduled_deductible_day' => true,
                'payable_day' => true,
                'unpaid_absent_day' => false,
                'payable_day_unit' => 1.0,
            ]);
        }

        $leave = $this->approvedPrimaryLeaveForDate($user, $dateKey);
        if ($leave !== null) {
            $leaveCredits = app(LeaveCreditService::class);
            $isPaidLeave = $leaveCredits->consumesCredits((string) $leave->type)
                && $leaveCredits->dateIsPaidLeavePortion($user, $leave, $dateKey);

            $payableDayUnit = ((string) $leave->type === 'half_day') ? 0.5 : 1.0;

            return [
                'valid' => $isPaidLeave,
                'scheduled_deductible_day' => true,
                'payable_day' => $isPaidLeave,
                'unpaid_absent_day' => ! $isPaidLeave,
                'leave_day_unit' => $payableDayUnit,
                'payable_day_unit' => $isPaidLeave ? $payableDayUnit : 0.0,
                'reason' => $isPaidLeave ? 'approved_paid_leave' : 'approved_unpaid_leave',
                'sources' => array_merge($attendance['sources'] ?? [], [
                    'approved_leave' => true,
                    'approved_paid_leave' => $isPaidLeave,
                    'approved_unpaid_leave' => ! $isPaidLeave,
                    'leave_type' => (string) $leave->type,
                ]),
            ];
        }

        return [
            'valid' => false,
            'scheduled_deductible_day' => true,
            'payable_day' => false,
            'unpaid_absent_day' => true,
            'reason' => $status === 'absent' ? 'absent_without_leave' : (string) ($attendance['reason'] ?? 'unpaid_absence'),
            'sources' => $attendance['sources'] ?? [],
        ];
    }

    /**
     * Allowance eligibility is strict:
     * actual attendance must have a valid IN and OUT from raw logs and/or approved correction.
     * Approved OT windows must never turn an incomplete log into an allowance day.
     *
     * @return array{valid: bool, reason: string, sources: array<string, bool>}
     */
    private function resolveAllowanceAttendanceValidity(
        User $user,
        string $dateKey,
        ?Carbon $timeIn,
        ?Carbon $timeOut,
        string $tz
    ): array {
        if ($this->attendanceSession->isBulkPayrollMode()) {
            return $this->attendanceSession->allowanceAttendanceValidityForPayroll($user, $dateKey, $tz);
        }

        $sources = [
            'raw_clock_in' => false,
            'raw_clock_out' => false,
            'approved_correction' => false,
            'approved_correction_time_in' => false,
            'approved_correction_time_out' => false,
        ];

        $correction = AttendanceCorrection::query()
            ->where('user_id', $user->id)
            ->whereDate('date', $dateKey)
            ->where('approved', true)
            ->where(function ($q) {
                $q->where('pending_approval', false)->orWhereNull('pending_approval');
            })
            ->whereNull('rejected_at')
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->first();

        if ($correction) {
            $sources['approved_correction'] = true;
            $sources['approved_correction_time_in'] = $correction->time_in !== null;
            $sources['approved_correction_time_out'] = $correction->time_out !== null;
        }

        $dayStartUtc = Carbon::parse($dateKey, $tz)->startOfDay()->setTimezone('UTC');
        $dayEndUtc = Carbon::parse($dateKey, $tz)->endOfDay()->setTimezone('UTC');
        $sources['raw_clock_in'] = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereBetween('verified_at', [$dayStartUtc, $dayEndUtc])
            ->where('type', AttendanceLog::TYPE_CLOCK_IN)
            ->exists();

        $sources['raw_clock_out'] = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereBetween('verified_at', [$dayStartUtc, $dayEndUtc])
            ->where('type', AttendanceLog::TYPE_CLOCK_OUT)
            ->exists();

        $hasValidInOut = ($timeIn !== null && $timeOut !== null)
            && (($sources['raw_clock_in'] || $sources['approved_correction_time_in'])
                && ($sources['raw_clock_out'] || $sources['approved_correction_time_out']));
        $valid = $hasValidInOut;
        $hasIn = ($sources['raw_clock_in'] || $sources['approved_correction_time_in']);
        $hasOut = ($sources['raw_clock_out'] || $sources['approved_correction_time_out']);
        $reason = $valid
            ? ($sources['approved_correction'] ? 'approved_attendance_correction' : 'valid_attendance_session')
            : (($hasIn xor $hasOut) ? 'incomplete_attendance_pair' : 'missing_attendance_or_approved_correction');

        return [
            'valid' => $valid,
            'reason' => $reason,
            'sources' => $sources,
        ];
    }

    /**
     * Monthly basic to daily rate for payroll. Uses a stable schedule divisor:
     * 5 days/week => 22, 6 days/week => 26.
     *
     * @param  Carbon  $from  Retained for call-site compatibility.
     */
    private function resolvePayrollDailyRateForPeriod(
        User $user,
        Carbon $from,
        Carbon $to,
        float $monthlyBaseForRate,
        ?array $effectiveSchedule
    ): float {
        $reference = $to->copy()->startOfDay();

        if ($monthlyBaseForRate > 0) {
            $divisor = $this->resolveStableScheduleMonthlyDivisor($effectiveSchedule);
            if ($divisor > 0) {
                return round($monthlyBaseForRate / $divisor, 2);
            }
        }

        if ($monthlyBaseForRate <= 0) {
            return 0.0;
        }

        // Fallback when schedule is unresolved.
        return $this->scheduleRateService->resolveDailyRate(
            $user,
            $effectiveSchedule,
            null,
            $reference,
            $monthlyBaseForRate,
        );
    }

    /**
     * Monthly base for daily-rate derivation.
     * The Salary tab is authoritative: an empty/zero monthly salary means no base pay.
     */
    private function resolveMonthlyBaseForDailyRate(User $user, string $asOfDate): float
    {
        $salaryTabBase = (float) ($user->monthly_salary ?? 0);
        if ($salaryTabBase > 0) {
            return round($salaryTabBase, 2);
        }

        return 0.0;
    }

    private function isConsultantEmployee(User $user): bool
    {
        $status = Str::of((string) ($user->employment_status ?? ''))
            ->lower()
            ->replace(['-', ' '], '_')
            ->trim()
            ->toString();
        $type = Str::of((string) ($user->employment_type ?? ''))
            ->lower()
            ->replace(['-', ' '], '_')
            ->trim()
            ->toString();

        return $status === 'consultant' || $type === 'consultant';
    }

    /**
     * Employees with Employment Status = Regular receive fixed semi-monthly basic pay
     * (monthly salary × schedule factor), with attendance adjustments deducted afterward.
     * Employment type is not used for this rule; consultants and other statuses are excluded.
     */
    private function isFixedSemiMonthlySalaryEmployee(User $user, bool $isConsultant): bool
    {
        if ($isConsultant || (bool) ($user->is_execom ?? false)) {
            return false;
        }

        return EmploymentStatus::tryFromStored((string) ($user->employment_status ?? ''))?->payrollBasis() === EmploymentStatus::Regular;
    }

    /**
     * True when present-day units are at least 90% of scheduled regular days.
     * That branch pays the fixed semi-monthly gross, so an unworked half has to be an explicit row.
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function fixedRegularNearFullCutoff(array $days): bool
    {
        $scheduledDays = 0;
        foreach ($days as $day) {
            if (! is_array($day)) {
                continue;
            }
            $requiredMinutes = max(0, (int) ($day['required_minutes'] ?? 0));
            if ($requiredMinutes <= 0 || (bool) ($day['is_rest_day'] ?? false)) {
                continue;
            }
            $scheduledDays++;
        }
        if ($scheduledDays <= 0) {
            return false;
        }

        return ($this->countFixedRegularPresentDayUnits($days) / $scheduledDays) >= 0.90;
    }

    /**
     * Fixed semi-monthly basic uses the full schedule factor when every scheduled day in the
     * cutoff is accounted for as present, absence, or unpaid leave — even below the 90% present
     * ratio. Absences and unpaid leave stay on their own rows and deduct from the fixed gross,
     * even when the cutoff has more scheduled days than the semi-monthly divisor covers.
     *
     * A nonzero gross/rate keeps historical present-day snapshots on their paid basis: when
     * "gross minus absences" would pay less than the days actually present, this returns false.
     *
     * @param  array<string, mixed>  $breakdown
     */
    public function fixedRegularAccountsForAllScheduledDays(
        float $presentDayUnits,
        int $scheduledDays,
        array $breakdown,
        float $fixedGross = 0.0,
        float $dailyRate = 0.0
    ): bool {
        if ($scheduledDays <= 0 || $presentDayUnits <= 0.0001) {
            return false;
        }

        $accounted = $presentDayUnits
            + $this->fixedRegularAbsenceDayUnitsFromBreakdown($breakdown)
            + $this->fixedRegularUnpaidLeaveDayUnitsFromBreakdown($breakdown);

        if ($accounted + 0.01 < (float) $scheduledDays) {
            return false;
        }

        if ($fixedGross > 0.0001 && $dailyRate > 0.0001) {
            $fullGrossNet = $fixedGross - $this->sumFixedRegularAttendanceRowDeductions(
                $breakdown,
                ['late', 'undertime', 'half_day', 'absence', 'unpaid_leave']
            );
            $presentDayNet = min($fixedGross, $presentDayUnits * $dailyRate)
                - $this->sumFixedRegularAttendanceRowDeductions($breakdown, ['late', 'undertime', 'half_day']);

            return $fullGrossNet + 0.005 >= $presentDayNet;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $breakdown
     * @param  list<string>  $keys
     */
    private function sumFixedRegularAttendanceRowDeductions(array $breakdown, array $keys): float
    {
        $total = 0.0;
        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (is_array($row) && in_array(strtolower(trim((string) ($row['key'] ?? ''))), $keys, true)) {
                $total += max(0.0, (float) ($row['deduction_amount'] ?? 0));
            }
        }

        return round($total, 2);
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    public function shouldPayFixedRegularFullSemiMonthlyGross(
        float $presentDayUnits,
        int $scheduledDays,
        array $breakdown,
        bool $nearFullCutoff,
        bool $includeAccountsAllScheduledPath = true,
        float $fixedGross = 0.0,
        float $dailyRate = 0.0
    ): bool {
        if ($nearFullCutoff) {
            return true;
        }

        if (! $includeAccountsAllScheduledPath) {
            return false;
        }

        return $this->fixedRegularAccountsForAllScheduledDays($presentDayUnits, $scheduledDays, $breakdown, $fixedGross, $dailyRate);
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    private function fixedRegularAbsenceDayUnitsFromBreakdown(array $breakdown): float
    {
        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (strtolower(trim((string) ($row['key'] ?? ''))) !== 'absence') {
                continue;
            }

            return max(0.0, (float) ($row['count'] ?? 0));
        }

        return 0.0;
    }

    /**
     * @param  array<string, mixed>  $breakdown
     */
    private function fixedRegularUnpaidLeaveDayUnitsFromBreakdown(array $breakdown): float
    {
        foreach (is_array($breakdown['rows'] ?? null) ? $breakdown['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (strtolower(trim((string) ($row['key'] ?? ''))) !== 'unpaid_leave') {
                continue;
            }

            return max(0.0, (float) ($row['count'] ?? 0));
        }

        return 0.0;
    }

    /**
     * Attendance reductions applied against fixed semi-monthly basic pay for regular employees.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private function computeFixedRegularAttendanceDeductions(array $days, float $dailyRate): array
    {
        $hourlyRate = $dailyRate > 0 ? $dailyRate / 8.0 : 0.0;
        $scheduledDays = 0;
        $lateMinutes = 0;
        $lateCount = 0;
        $halfDayCount = 0;
        $halfDayDeductionMinutes = 0;
        $halfDayReferenceMinutes = 0;
        $absenceDays = 0.0;
        $absenceMinutes = 0;
        $undertimeCount = 0;
        $undertimeMinutes = 0;
        $unpaidLeaveDays = 0.0;
        $unpaidLeaveMinutes = 0;
        $lateAmountRunning = 0.0;
        $undertimeAmountRunning = 0.0;
        // At or above 90% present, basic stays the fixed semi-monthly gross and only
        // these rows reduce it. Below that, present-day units already omit an unworked
        // half, so charging it here would deduct the same half twice.
        $nearFullFixedRegularCutoff = $this->fixedRegularNearFullCutoff($days);

        foreach ($days as $day) {
            if (! is_array($day)) {
                continue;
            }

            $requiredMinutes = max(0, (int) ($day['required_minutes'] ?? 0));
            if ($requiredMinutes <= 0 || (bool) ($day['is_rest_day'] ?? false)) {
                continue;
            }

            $scheduledDays++;
            $status = strtolower(trim((string) ($day['status'] ?? '')));
            $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
            $ordinaryRegularPayAmount = $this->fixedRegularOrdinaryRegularPayAmount($day);

            // Worked special holiday paid only on holiday_premium (regular_pay amount = 0) is not
            // an ordinary-day Regular pay reduction; tardiness there must not inflate the Late row.
            if ($holidayPremiumPay > 0.0001 && $ordinaryRegularPayAmount <= 0.0001) {
                continue;
            }

            $hasUnpaidLeave = false;
            foreach ((array) ($day['breakdown'] ?? []) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'unpaid_leave') {
                    continue;
                }
                $hasUnpaidLeave = true;
                $leaveType = strtolower(trim((string) ($entry['leave_type'] ?? '')));
                $fraction = $leaveType === 'half_day' ? 0.5 : 1.0;
                $unpaidLeaveDays += $fraction;
                $unpaidLeaveMinutes += (int) round($requiredMinutes * $fraction);
            }

            if ($status === 'absent' && ! $hasUnpaidLeave) {
                $absenceDays += 1.0;
                $absenceMinutes += $requiredMinutes;
            }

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

                if ($nearFullFixedRegularCutoff) {
                    $paidLeaveUnits = $this->fixedRegularPaidLeaveDayUnitsFromDay($day);
                    $attendanceRegularMinutes = 0;
                    foreach ((array) ($day['breakdown'] ?? []) as $entry) {
                        if (! is_array($entry)) {
                            continue;
                        }
                        if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                            continue;
                        }
                        $attendanceRegularMinutes += max(0, (int) ($entry['minutes'] ?? 0));
                    }
                    // Paid half-day leave covers one half. The other half was not worked,
                    // and the fixed gross still includes it until this row deducts it.
                    if ($paidLeaveUnits > 0.0001 && $paidLeaveUnits + 0.0001 < 1.0 && $attendanceRegularMinutes <= 0) {
                        $unworkedFraction = min(0.5, max(0.0, 1.0 - $paidLeaveUnits));
                        $halfDayDeductionMinutes += (int) round($requiredMinutes * $unworkedFraction);

                        continue;
                    }
                }
            }

            // Completed pair at the schedule's exact half-day unit (e.g., 08:00–12:00):
            // the scheduled day still counts toward Regular earnings; the missing half is
            // carried by this Half Day row instead of an Undertime row.
            if (! empty($day['completed_half_day'])) {
                $halfDayBaselineMinutes = (int) round($requiredMinutes / 2.0);
                $halfDayCount++;
                $halfDayDeductionMinutes += $halfDayBaselineMinutes;

                continue;
            }

            $dayLateMinutes = max(0, (int) ($day['late_deduction_minutes'] ?? 0));
            $dayUndertimeMinutes = max(0, (int) ($day['undertime_deduction_minutes'] ?? 0));
            $tardinessStatus = strtolower(trim((string) ($day['tardiness_status'] ?? '')));

            if ($status !== 'halfday' && $tardinessStatus === 'half_day') {
                $paidRegularMinutes = max(0, (int) ($day['paid_regular_minutes'] ?? 0));
                if ($paidRegularMinutes <= 0) {
                    $paidRegularMinutes = max(
                        0,
                        (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0)
                    );
                }
                $halfDayBaselineMinutes = (int) round($requiredMinutes / 2.0);
                $halfDayShortfallMinutes = max(0, $halfDayBaselineMinutes - $paidRegularMinutes);
                $halfDayCount++;
                $halfDayDeductionMinutes += $halfDayShortfallMinutes;
                if ($halfDayShortfallMinutes <= 0) {
                    $halfDayReferenceMinutes += $halfDayBaselineMinutes;
                }
            } elseif ($status !== 'absent' && ! $hasUnpaidLeave) {
                $dayRegularPayShortfall = $this->resolveFixedRegularDayRegularPayShortfall($day, $dailyRate);
                if ($dayRegularPayShortfall > 0.0001) {
                    $shortfallMinutes = $hourlyRate > 0
                        ? (int) round(($dayRegularPayShortfall / $hourlyRate) * 60.0)
                        : 0;
                    if ($dayLateMinutes > 0 && $dayUndertimeMinutes > 0) {
                        $lateCount++;
                        $undertimeCount++;
                        $lateMinutes += $dayLateMinutes;
                        $undertimeMinutes += $dayUndertimeMinutes;
                        $split = $this->splitFixedRegularDayShortfallByTardinessMinutes(
                            $dayRegularPayShortfall,
                            $dayLateMinutes,
                            $dayUndertimeMinutes
                        );
                        $lateAmountRunning += $split['late'];
                        $undertimeAmountRunning += $split['undertime'];
                    } elseif ($dayUndertimeMinutes > 0) {
                        $undertimeCount++;
                        $undertimeMinutes += max($shortfallMinutes, $dayUndertimeMinutes);
                        $policyLateMinutes = $this->tardinessLabelMinutes((string) ($day['tardiness_label'] ?? ''));
                        $showPolicyLate = $policyLateMinutes !== null
                            && $policyLateMinutes > 0
                            && $policyLateMinutes <= 120
                            && ($tardinessStatus === 'late' || $dayLateMinutes > 0);
                        if ($showPolicyLate) {
                            $lateCount++;
                            $displayLate = $dayLateMinutes > 0
                                ? max($dayLateMinutes, $policyLateMinutes)
                                : $policyLateMinutes;
                            $lateMinutes += $displayLate;
                            $dayLateAmount = round(min(
                                $dayRegularPayShortfall,
                                ($displayLate / 60.0) * $hourlyRate
                            ), 2);
                            $lateAmountRunning += $dayLateAmount;
                            $undertimeAmountRunning += round($dayRegularPayShortfall - $dayLateAmount, 2);
                        } else {
                            $undertimeAmountRunning += $dayRegularPayShortfall;
                        }
                    } elseif ($tardinessStatus === 'late' || $dayLateMinutes > 0) {
                        $lateCount++;
                        $lateMinutes += $shortfallMinutes > 0
                            ? $shortfallMinutes
                            : $dayLateMinutes;
                        $lateAmountRunning += $dayRegularPayShortfall;
                    }
                } elseif ($status !== 'halfday' && $dayUndertimeMinutes > 0) {
                    $undertimeCount++;
                    $undertimeMinutes += $dayUndertimeMinutes;
                }
            }
        }

        $lateAmount = round($lateAmountRunning > 0.0001 ? $lateAmountRunning : (($lateMinutes / 60.0) * $hourlyRate), 2);
        $halfDayDeductionAmount = round(($halfDayDeductionMinutes / 60.0) * $hourlyRate, 2);
        $absenceAmount = round(($absenceMinutes / 60.0) * $hourlyRate, 2);
        $undertimeAmount = round($undertimeAmountRunning > 0.0001 ? $undertimeAmountRunning : (($undertimeMinutes / 60.0) * $hourlyRate), 2);
        $unpaidLeaveAmount = round($dailyRate * $unpaidLeaveDays, 2);
        $halfDayDisplayMinutes = $halfDayDeductionMinutes > 0
            ? $halfDayDeductionMinutes
            : $halfDayReferenceMinutes;
        $halfDayDisplayAmount = round(($halfDayDisplayMinutes / 60.0) * $hourlyRate, 2);

        return [
            'available' => $days !== [],
            'is_fixed_pay' => false,
            'regular_fixed_semi_monthly_payroll' => true,
            'scheduled_days_count' => $scheduledDays,
            'rows' => [
                [
                    'key' => 'scheduled_regular_days',
                    'label' => 'Scheduled regular days',
                    'details' => $scheduledDays.' '.($scheduledDays === 1 ? 'day' : 'days'),
                    'count' => $scheduledDays,
                    'minutes' => null,
                    'amount' => null,
                ],
                [
                    'key' => 'late',
                    'label' => 'Late',
                    'details' => $this->formatFixedRegularAttendanceDuration($lateMinutes),
                    'count' => $lateCount,
                    'minutes' => $lateMinutes,
                    'amount' => $lateAmount,
                    'deduction_amount' => $lateAmount,
                ],
                [
                    'key' => 'half_day',
                    'label' => 'Half day',
                    'details' => $this->formatFixedRegularAttendanceDuration($halfDayDisplayMinutes),
                    'count' => $halfDayCount,
                    'minutes' => $halfDayDisplayMinutes,
                    'amount' => $halfDayDisplayAmount,
                    'deduction_minutes' => $halfDayDeductionMinutes,
                    'deduction_amount' => $halfDayDeductionAmount,
                ],
                [
                    'key' => 'absence',
                    'label' => 'Absences',
                    'details' => $absenceDays.' '.($absenceDays === 1.0 ? 'day' : 'days'),
                    'count' => $absenceDays,
                    'minutes' => $absenceMinutes,
                    'amount' => $absenceAmount,
                    'deduction_amount' => $absenceAmount,
                ],
                [
                    'key' => 'undertime',
                    'label' => 'Undertime',
                    'details' => $this->formatFixedRegularAttendanceDuration($undertimeMinutes),
                    'count' => $undertimeCount,
                    'minutes' => $undertimeMinutes,
                    'amount' => $undertimeAmount,
                    'deduction_amount' => $undertimeAmount,
                ],
                [
                    'key' => 'unpaid_leave',
                    'label' => 'Unpaid leave',
                    'details' => $unpaidLeaveDays.' '.($unpaidLeaveDays === 1.0 ? 'day' : 'days'),
                    'count' => $unpaidLeaveDays,
                    'minutes' => $unpaidLeaveMinutes,
                    'amount' => $unpaidLeaveAmount,
                    'deduction_amount' => $unpaidLeaveAmount,
                ],
            ],
            'total_deduction' => round(
                $lateAmount + $halfDayDeductionAmount + $absenceAmount + $undertimeAmount + $unpaidLeaveAmount,
                2
            ),
            'total_deduction_units_label' => '—',
            'note' => 'Fixed semi-monthly basic pay minus applicable late, undertime, absence, and unpaid leave adjustments.',
        ];
    }

    /**
     * Payable attendance reductions for fixed semi-monthly Regular pay when present-day cap applies.
     * Absences and unpaid leave are already reflected in present-day units and are not deducted again here.
     *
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
     * Regular-pay shortfall vs the scheduled daily rate for fixed semi-monthly payroll.
     * Matches day-based payroll, where tardiness is reflected in reduced regular_pay even
     * when late_deduction_minutes is zero after grace or full-shift coverage.
     *
     * @param  array<string, mixed>  $day
     */
    /**
     * Split one day's regular-pay shortfall across late vs undertime using attendance minutes
     * so the larger undertime bucket keeps the larger peso share (single day's loss, no double count).
     *
     * @return array{late: float, undertime: float}
     */
    private function splitFixedRegularDayShortfallByTardinessMinutes(
        float $dayRegularPayShortfall,
        int $lateMinutes,
        int $undertimeMinutes
    ): array {
        $shortfall = round(max(0.0, $dayRegularPayShortfall), 2);
        $lateMin = max(0, $lateMinutes);
        $utMin = max(0, $undertimeMinutes);
        $total = $lateMin + $utMin;
        if ($shortfall <= 0.0001 || $total <= 0) {
            return ['late' => 0.0, 'undertime' => $shortfall];
        }

        $latePart = round($shortfall * ($lateMin / $total), 2);

        return [
            'late' => $latePart,
            'undertime' => round($shortfall - $latePart, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $day
     */
    private function fixedRegularOrdinaryRegularPayAmount(array $day): float
    {
        $amount = max(0.0, (float) ($day['regular_pay'] ?? 0));
        foreach ((array) ($day['breakdown'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (strtolower(trim((string) ($entry['component'] ?? ''))) === 'regular_pay') {
                $amount = max($amount, max(0.0, (float) ($entry['amount'] ?? 0)));
            }
        }

        return round($amount, 2);
    }

    private function resolveFixedRegularDayRegularPayShortfall(array $day, float $dailyRate): float
    {
        $requiredMinutes = max(0, (int) ($day['required_minutes'] ?? 0));
        if ($requiredMinutes <= 0 || $dailyRate <= 0.0001 || (bool) ($day['is_rest_day'] ?? false)) {
            return 0.0;
        }

        $status = strtolower(trim((string) ($day['status'] ?? '')));
        if ($status === 'absent') {
            return 0.0;
        }

        foreach ((array) ($day['breakdown'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (strtolower(trim((string) ($entry['component'] ?? ''))) === 'unpaid_leave') {
                return 0.0;
            }
        }

        $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
        $actualRegularPay = $this->fixedRegularOrdinaryRegularPayAmount($day);
        if ($holidayPremiumPay > 0.0001 && $actualRegularPay <= 0.0001) {
            // Worked holiday pay replaces the separate regular-pay line; do not treat it as tardiness.
            return 0.0;
        }

        $expectedRegularPay = $dailyRate;
        if ($status === 'halfday') {
            $hasPaidLeave = collect((array) ($day['breakdown'] ?? []))
                ->contains(fn ($entry) => is_array($entry)
                    && in_array(strtolower(trim((string) ($entry['component'] ?? ''))), ['paid_leave', 'paid_leave_daily_flat'], true));
            if ($hasPaidLeave) {
                $expectedRegularPay = round($dailyRate / 2.0, 2);
            }
        }

        return round(max(0.0, $expectedRegularPay - $actualRegularPay), 2);
    }

    /**
     * Regular pay "units" on fixed semi-monthly payslips: scheduled days only when the employee
     * earns the full fixed basic for the cutoff; otherwise present (+ paid leave) day units.
     *
     * @return array{units: float, basis: string}
     */
    public function resolveFixedRegularRegularPayHeadlineDayUnits(
        float $scheduledRegularDays,
        float $regularPayPresentDayUnits,
        bool $regularFixedPresentDayCapApplied,
        float $regularFixedSemiMonthlyGross,
        float $regularPayDisplayAmount,
        float $paidLeavePremiumAmount = 0.0,
        float $regularPayWorkedDayUnits = 0.0
    ): array {
        if ($paidLeavePremiumAmount > 0.0001 && $regularPayWorkedDayUnits > 0.0001) {
            return [
                'units' => round($regularPayWorkedDayUnits, 4),
                'basis' => 'worked_regular_days',
            ];
        }

        $targetFullDisplay = round(max(0.0, $regularFixedSemiMonthlyGross - $paidLeavePremiumAmount), 2);
        $presentCoversSchedule = $scheduledRegularDays <= 0.0001
            || $regularPayPresentDayUnits + 0.0001 >= $scheduledRegularDays;
        $showsFullFixedBasic = ! $regularFixedPresentDayCapApplied
            && $presentCoversSchedule
            && $targetFullDisplay > 0.0001
            && $regularPayDisplayAmount + 0.02 >= $targetFullDisplay;

        if ($showsFullFixedBasic && $scheduledRegularDays > 0.0001) {
            return [
                'units' => round($scheduledRegularDays, 4),
                'basis' => 'scheduled_regular_days',
            ];
        }

        if ($regularPayPresentDayUnits > 0.0001) {
            return [
                'units' => round($regularPayPresentDayUnits, 4),
                'basis' => 'present_regular_days',
            ];
        }

        if ($scheduledRegularDays > 0.0001) {
            return [
                'units' => round($scheduledRegularDays, 4),
                'basis' => 'scheduled_regular_days',
            ];
        }

        return ['units' => 0.0, 'basis' => 'present_regular_days'];
    }

    /**
     * Fixed semi-monthly payslip: rest-day 1× base and 30% increment as separate earning lines.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    public function injectFixedRegularRestDayWorkedDisplayLines(array $lines, array $days, float $dailyRate): array
    {
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            if (str_contains($key, 'rest_day_worked_base') || ! empty($metadata['rest_day_worked_base'])) {
                return $lines;
            }
        }

        $baseAmount = 0.0;
        $baseMinutes = 0;
        foreach ($days as $day) {
            if (! is_array($day) || ! (bool) ($day['is_rest_day'] ?? false)) {
                continue;
            }

            $dayBase = max(0.0, (float) ($day['regular_pay'] ?? 0));
            if ($dayBase <= 0.0001) {
                foreach ((array) ($day['breakdown'] ?? []) as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                        continue;
                    }
                    $dayBase = max($dayBase, max(0.0, (float) ($entry['amount'] ?? 0)));
                }
            }
            if ($dayBase <= 0.0001 && $dailyRate > 0.0001) {
                $hasPremium = collect((array) ($day['breakdown'] ?? []))
                    ->contains(fn ($entry) => is_array($entry)
                        && strtolower(trim((string) ($entry['component'] ?? ''))) === 'rest_day_worked_pay'
                        && (float) ($entry['amount'] ?? 0) > 0.0001);
                if ($hasPremium) {
                    $dayBase = round($dailyRate, 2);
                }
            }
            if ($dayBase <= 0.0001) {
                continue;
            }

            $baseAmount += $dayBase;
            $mins = max(
                0,
                (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0)
            );
            if ($mins <= 0) {
                $mins = max(0, (int) ($day['required_minutes'] ?? 480));
            }
            $baseMinutes += $mins;
        }

        $baseAmount = round($baseAmount, 2);
        if ($baseAmount <= 0.0001) {
            return $lines;
        }

        $hourlyRate = $dailyRate > 0 ? round($dailyRate / 8.0, 4) : null;
        $baseLine = [
            'key' => 'daily:rest_day_worked_base',
            'label' => 'Rest Day Worked Pay',
            'amount' => $baseAmount,
            'display_amount' => $baseAmount,
            'units' => null,
            'minutes_worked' => $baseMinutes > 0 ? $baseMinutes : null,
            'hourly_rate' => $hourlyRate,
            'component_code' => 'REST_DAY_WORKED_BASE',
            'metadata' => [
                'rest_day_worked_base' => true,
                'display_split_applied' => true,
            ],
        ];

        $out = [];
        $baseInserted = false;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = strtolower(trim((string) ($line['key'] ?? '')));
            $isRestPremium = str_contains($key, 'rest_day_worked')
                && ! str_contains($key, 'rest_day_worked_base');
            if ($isRestPremium && ! $baseInserted) {
                $out[] = $baseLine;
                $baseInserted = true;
            }
            if ($isRestPremium) {
                $fullAmount = round((float) ($line['amount'] ?? 0), 2);
                if ($fullAmount > ($baseAmount * 0.35) + 0.02) {
                    $line['amount'] = round($baseAmount * 0.30, 2);
                }
                $line['label'] = 'Rest Day Worked Pay (30% Additional)';
                $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
                $metadata['display_split_applied'] = true;
                $metadata['rest_day_worked_increment'] = true;
                if (isset($metadata['gross_statutory_amount'])) {
                    unset($metadata['gross_statutory_amount']);
                }
                $line['metadata'] = $metadata;
            }
            $out[] = $line;
        }

        if (! $baseInserted) {
            $out[] = $baseLine;
        }

        return array_values($out);
    }

    public function usesSeparateRestDayWorkedPayDisplayForEmploymentStatus(?string $employmentStatus): bool
    {
        $status = EmploymentStatus::tryFromStored((string) ($employmentStatus ?? ''))?->payrollBasis();

        return $status === EmploymentStatus::Probationary
            || $status === EmploymentStatus::ProjectBased;
    }

    /**
     * Probationary / project-based daily payslips: Rest Day Worked Pay 1× base and 30% increment as separate lines.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    public function applySeparateRestDayWorkedPayDisplayLines(array $lines, array $days, float $dailyRate): array
    {
        if ($lines === [] || $days === []) {
            return $lines;
        }

        $lines = $this->injectFixedRegularRestDayWorkedDisplayLines($lines, $days, $dailyRate);

        $restDayBaseAmount = 0.0;
        $restDayBaseMinutes = 0;
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $metadata = is_array($line['metadata'] ?? null) ? $line['metadata'] : [];
            if (! empty($metadata['rest_day_worked_base'])) {
                $restDayBaseAmount = round((float) ($line['amount'] ?? 0), 2);
                $restDayBaseMinutes = max(0, (int) ($line['minutes_worked'] ?? 0));
                break;
            }
        }
        if ($restDayBaseAmount <= 0.0001) {
            return $lines;
        }

        foreach ($lines as $idx => $line) {
            if (! is_array($line) || ($line['key'] ?? '') !== 'daily:regular_pay') {
                continue;
            }
            $lines[$idx]['amount'] = round(max(0.0, (float) ($line['amount'] ?? 0) - $restDayBaseAmount), 2);
            if (is_numeric($line['display_amount'] ?? null)) {
                $lines[$idx]['display_amount'] = round(
                    max(0.0, (float) $line['display_amount'] - $restDayBaseAmount),
                    2
                );
            }
            if ((int) ($line['minutes_worked'] ?? 0) > 0) {
                $lines[$idx]['minutes_worked'] = max(0, (int) $line['minutes_worked'] - $restDayBaseMinutes);
            }
            break;
        }

        return array_values($lines);
    }

    /**
     * Worked present-day units for fixed semi-monthly Regular pay headline (excludes paid leave).
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function countFixedRegularWorkedDayUnits(array $days): float
    {
        return $this->countFixedRegularAttendanceDayUnits($days, false);
    }

    /**
     * Present-day units for fixed semi-monthly cap logic (includes approved paid leave).
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function countFixedRegularPresentDayUnits(array $days): float
    {
        return $this->countFixedRegularAttendanceDayUnits($days, true);
    }

    /**
     * @param  list<array<string, mixed>>  $days
     */
    private function countFixedRegularAttendanceDayUnits(array $days, bool $includePaidLeave): float
    {
        $units = 0.0;

        foreach ($days as $day) {
            if (! is_array($day)) {
                continue;
            }

            if ((bool) ($day['is_rest_day'] ?? false)) {
                continue;
            }

            $attendanceRegularMinutes = 0;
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
                $attendanceRegularMinutes += max(0, (int) ($entry['minutes'] ?? 0));
            }

            $holidayPremiumPay = max(0.0, (float) ($day['holiday_premium_pay'] ?? 0));
            if ($attendanceRegularMinutes <= 0 && $holidayPremiumPay > 0.0001) {
                $units += 1.0;

                continue;
            }

            if ($includePaidLeave) {
                $paidLeaveDayUnits = $this->fixedRegularPaidLeaveDayUnitsFromDay($day);
                if ($paidLeaveDayUnits > 0.0001 && $attendanceRegularMinutes <= 0) {
                    $units += $paidLeaveDayUnits;

                    continue;
                }
            }

            $status = strtolower(trim((string) ($day['status'] ?? '')));
            if ($attendanceRegularMinutes <= 0 && $status === 'worked') {
                $attendanceRegularMinutes = max(
                    0,
                    (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0)
                );
            }
            if ($attendanceRegularMinutes <= 0) {
                continue;
            }

            $tardinessStatus = strtolower(trim((string) ($day['tardiness_status'] ?? '')));
            if (! empty($day['completed_half_day'])) {
                // Completed half-day pair: the day still counts as a scheduled regular
                // day in the Regular pay headline; the missing half is carried by the
                // Half Day row (see computeFixedRegularAttendanceDeductions).
                $units += 1.0;

                continue;
            }
            if ($status === 'halfday' || $tardinessStatus === 'half_day') {
                $units += 0.5;

                continue;
            }

            $units += 1.0;
        }

        return round(max(0.0, $units), 4);
    }

    /**
     * @param  array<string, mixed>  $day
     */
    private function fixedRegularPaidLeaveDayUnitsFromDay(array $day): float
    {
        $units = 0.0;

        foreach ((array) ($day['breakdown'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $component = strtolower(trim((string) ($entry['component'] ?? '')));
            if (! in_array($component, ['paid_leave', 'paid_leave_daily_flat'], true)) {
                continue;
            }
            if ((float) ($entry['amount'] ?? 0) <= 0.0001) {
                continue;
            }

            $leaveType = strtolower(trim((string) ($entry['leave_type'] ?? '')));
            $fraction = array_key_exists('day_fraction', $entry)
                ? (float) $entry['day_fraction']
                : ($leaveType === 'half_day' ? 0.5 : 1.0);
            if ($fraction <= 0) {
                $fraction = $leaveType === 'half_day' ? 0.5 : 1.0;
            }

            $units += $fraction;
        }

        return round(max(0.0, $units), 4);
    }

    /**
     * Build fixed semi-monthly attendance breakdown rows for payslip display refresh.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    public function buildFixedRegularAttendancePayBreakdown(array $days, float $dailyRate): array
    {
        return $this->computeFixedRegularAttendanceDeductions($days, $dailyRate);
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

    private function formatFixedRegularAttendanceDuration(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 mins';
        }

        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;
        if ($hours > 0 && $remaining > 0) {
            return $hours.' hr'.($hours === 1 ? '' : 's').' '.$remaining.' min'.($remaining === 1 ? '' : 's');
        }
        if ($hours > 0) {
            return $hours.' hr'.($hours === 1 ? '' : 's');
        }

        return $remaining.' min'.($remaining === 1 ? '' : 's');
    }

    /**
     * @return array{employee_compensation_salary:float,employee_monthly_salary:float,consultant_fixed_salary:float,resolved_monthly:float,salary_source_used:?string}
     */
    private function resolveConsultantSalarySources(User $employee, array $compensation): array
    {
        $compensationBasic = round(max(0.0, (float) ($compensation['basic_salary'] ?? 0)), 2);
        $employeeMonthly = round(max(0.0, (float) ($employee->monthly_salary ?? $employee->monthly_rate ?? 0)), 2);
        $consultantFixed = round(max(0.0, (float) ($employee->consultant_fixed_salary ?? 0)), 2);

        $source = null;
        $resolvedMonthly = 0.0;
        if ($compensationBasic > 0.0) {
            $source = 'employee_compensation_basic_salary';
            $resolvedMonthly = $compensationBasic;
        } elseif ($employeeMonthly > 0.0) {
            $source = 'employee_monthly_salary';
            $resolvedMonthly = $employeeMonthly;
        } elseif ($consultantFixed > 0.0) {
            $source = 'consultant_fixed_salary';
            $resolvedMonthly = $consultantFixed;
        }

        return [
            'employee_compensation_salary' => $compensationBasic,
            'employee_monthly_salary' => $employeeMonthly,
            'consultant_fixed_salary' => $consultantFixed,
            'resolved_monthly' => $resolvedMonthly,
            'salary_source_used' => $source,
        ];
    }

    /**
     * @param  array<string, mixed>  $compensation
     * @param  array<string, mixed>  $periodContext
     * @return array<string, mixed>
     */
    private function compensationSummaryWithConsultantSalary(
        array $compensation,
        float $monthlyFixedSalary,
        array $periodContext,
        Carbon $from,
        Carbon $to
    ): array {
        $earnings = [];
        $hasBasic = false;
        foreach ((array) ($compensation['earnings'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $code = strtoupper(trim((string) ($line['code'] ?? '')));
            if ($code === 'BASIC_SALARY') {
                $hasBasic = true;
                $line['computed_amount'] = $monthlyFixedSalary;
                $line['configured_value'] = $monthlyFixedSalary;
                $line['name'] = $line['name'] ?? 'Basic Pay';
                $line['is_basic_salary_line'] = true;
            }
            $earnings[] = $line;
        }
        if (! $hasBasic) {
            $earnings[] = [
                'id' => null,
                'pay_component_id' => null,
                'code' => 'BASIC_SALARY',
                'name' => 'Basic Pay',
                'computed_amount' => $monthlyFixedSalary,
                'configured_value' => $monthlyFixedSalary,
                'is_basic_salary_line' => true,
            ];
        }

        $totals = is_array($compensation['totals'] ?? null) ? $compensation['totals'] : [];
        $grossEarnings = collect($earnings)->sum(function ($line): float {
            return is_array($line) ? max(0.0, (float) ($line['computed_amount'] ?? 0)) : 0.0;
        });
        $preview = is_array($periodContext['pay_cycle_preview'] ?? null) ? $periodContext['pay_cycle_preview'] : null;

        return array_merge($compensation, [
            'basic_salary' => $monthlyFixedSalary,
            'basic_pay' => $monthlyFixedSalary,
            'monthly_salary' => $monthlyFixedSalary,
            'fixed_salary' => $monthlyFixedSalary,
            'earnings' => $earnings,
            'totals' => array_merge($totals, [
                'gross_earnings' => round($grossEarnings, 2),
            ]),
            'pay_period_start' => (string) ($periodContext['pay_period_start'] ?? $from->toDateString()),
            'pay_period_end' => (string) ($periodContext['pay_period_end'] ?? $to->toDateString()),
            'selected_pay_date' => (string) ($periodContext['selected_pay_date'] ?? $to->toDateString()),
            'pay_cycle_preview' => $preview,
            'pay_cycle_code' => (string) ($periodContext['pay_cycle_code'] ?? data_get($preview, 'pay_cycle_code', data_get($preview, 'code', ''))),
            'semi_month_segment' => data_get($periodContext, 'semi_month_segment', data_get($preview, 'semi_month_segment')),
            '_attendance_proration' => $this->consultantAttendanceProration(
                max(1, $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1)
            ),
        ]);
    }

    /**
     * @param  array<string, mixed>  $deductionSchedule
     * @return array<string, mixed>
     */
    private function deductionScheduleWithoutConsultantSuppressedEarnings(
        array $deductionSchedule,
        ?array $policy = null,
        ?EmploymentPayrollPolicyApplicator $applicator = null,
    ): array {
        $lines = [];
        $nonBasicThisPeriod = 0.0;
        foreach ((array) ($deductionSchedule['earning_lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->isConsultantSuppressedEarningLine($line, $policy, $applicator)) {
                continue;
            }

            $lines[] = $line;
            if (empty($line['is_basic_salary_line'])) {
                $nonBasicThisPeriod += max(0.0, (float) ($line['scheduled_this_period'] ?? 0));
            }
        }

        $deductionSchedule['earning_lines'] = array_values($lines);
        $deductionSchedule['non_basic_earnings_this_period'] = round($nonBasicThisPeriod, 2);

        return $deductionSchedule;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>|null  $policy
     */
    private function isConsultantSuppressedEarningLine(
        array $line,
        ?array $policy = null,
        ?EmploymentPayrollPolicyApplicator $applicator = null,
    ): bool {
        if ($applicator instanceof EmploymentPayrollPolicyApplicator && is_array($policy)) {
            return $applicator->shouldSuppressConsultantEarningLine($line, $policy);
        }

        if (! empty($line['is_basic_salary_line'])) {
            return false;
        }

        $code = strtolower(trim((string) ($line['code'] ?? $line['component_code'] ?? $line['key'] ?? '')));
        $name = strtolower(trim((string) ($line['name'] ?? $line['label'] ?? '')));
        $category = strtolower(trim((string) ($line['category'] ?? '')));
        $haystack = str_replace(['-', ' '], '_', $code.' '.$name.' '.$category);

        return str_contains($haystack, 'holiday')
            || str_contains($haystack, 'overtime')
            || str_contains($haystack, 'ot_pay')
            || str_contains($haystack, 'night_diff')
            || str_contains($haystack, 'night_differential')
            || str_contains($haystack, 'paid_leave')
            || str_contains($haystack, 'unpaid_leave')
            || str_contains($haystack, 'leave_adjustment');
    }

    /**
     * @return array{amount:float,factor:float,schedule_type:string}
     */
    private function resolveConsultantPeriodBasicPay(
        User $employee,
        array $compensationForSchedule,
        array $deductionSchedule,
        array $periodContext,
        Carbon $from,
        Carbon $to
    ): array {
        foreach (is_array($deductionSchedule['earning_lines'] ?? null) ? $deductionSchedule['earning_lines'] : [] as $line) {
            if (! is_array($line) || ! $this->isBasicSalaryLine($line)) {
                continue;
            }

            $amount = round(max(0.0, (float) ($line['scheduled_this_period'] ?? $line['amount'] ?? 0)), 2);
            $resolution = is_array($line['pay_component_resolution'] ?? null) ? $line['pay_component_resolution'] : [];

            return [
                'amount' => $amount,
                'factor' => (float) ($resolution['divisor_applied'] ?? ($amount > 0 && (float) ($compensationForSchedule['basic_salary'] ?? 0) > 0
                    ? round($amount / (float) $compensationForSchedule['basic_salary'], 6)
                    : 0.0)),
                'schedule_type' => (string) ($line['earning_schedule_type'] ?? $resolution['resolved_schedule'] ?? 'both'),
            ];
        }

        $selectedPayDate = ! empty($periodContext['selected_pay_date'])
            ? Carbon::parse((string) $periodContext['selected_pay_date'])->startOfDay()
            : $to->copy()->startOfDay();
        $basicLine = collect($compensationForSchedule['earnings'] ?? [])->first(
            fn ($row) => is_array($row) && strtoupper(trim((string) ($row['code'] ?? ''))) === 'BASIC_SALARY'
        );
        if (! is_array($basicLine)) {
            $basicLine = [
                'code' => 'BASIC_SALARY',
                'name' => 'Basic Pay',
                'computed_amount' => (float) ($compensationForSchedule['basic_salary'] ?? 0),
                'configured_value' => (float) ($compensationForSchedule['basic_salary'] ?? 0),
                'is_basic_salary_line' => true,
            ];
        }

        $resolution = $this->deductionScheduleService->resolvePayComponentAmount($basicLine, [
            'user' => $employee,
            'reference_date' => $to->copy()->startOfDay(),
            'selected_pay_date' => $selectedPayDate,
            'segment' => data_get($periodContext, 'pay_cycle_preview.semi_month_segment')
                ?? data_get($periodContext, 'semi_month_segment'),
            'pay_cycle_preview' => is_array($periodContext['pay_cycle_preview'] ?? null) ? $periodContext['pay_cycle_preview'] : null,
            'pay_cycle_code' => (string) ($periodContext['pay_cycle_code'] ?? ''),
            'pay_period_start' => (string) ($periodContext['pay_period_start'] ?? $from->toDateString()),
            'pay_period_end' => (string) ($periodContext['pay_period_end'] ?? $to->toDateString()),
            'period_start' => (string) ($periodContext['pay_period_start'] ?? $from->toDateString()),
            'period_end' => (string) ($periodContext['pay_period_end'] ?? $to->toDateString()),
        ]);
        $amount = round(max(0.0, (float) ($resolution['applied_amount'] ?? 0)), 2);

        return [
            'amount' => $amount,
            'factor' => (float) ($resolution['divisor_applied'] ?? 0.0),
            'schedule_type' => (string) ($resolution['resolved_schedule'] ?? 'both'),
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function isBasicSalaryLine(array $line): bool
    {
        $code = strtoupper(trim((string) ($line['component_code'] ?? $line['code'] ?? $line['key'] ?? '')));
        $label = strtolower(trim((string) ($line['label'] ?? $line['name'] ?? '')));

        return $code === 'BASIC_SALARY'
            || str_contains($code, 'BASIC_SALARY')
            || $label === 'basic salary'
            || $label === 'basic pay'
            || $label === 'regular pay / fixed salary'
            || $label === 'regular pay';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function consultantAutoPresentDays(Carbon $from, Carbon $to): array
    {
        $days = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $days[] = [
                'date' => $cursor->toDateString(),
                'is_rest_day' => false,
                'holiday' => null,
                'status' => 'auto_present',
                'conditions' => ['rule_code' => 'consultant_auto_present'],
                'breakdown' => [],
                'total_pay' => 0.0,
                'worked_minutes' => 0,
                'required_minutes' => 0,
                'regular_day_minutes' => 0,
                'regular_night_minutes' => 0,
                'ot_day_minutes' => 0,
                'ot_night_minutes' => 0,
                'late_deduction_minutes' => 0,
                'undertime_deduction_minutes' => 0,
                'regular_pay' => 0.0,
                'ot_pay' => 0.0,
                'nd_pay' => 0.0,
                'holiday_premium_pay' => 0.0,
                'approved_ot_hours' => 0.0,
                'unapproved_ot_hours' => 0.0,
                'allowance_attendance_valid' => true,
                'allowance_attendance_reason' => 'consultant_auto_present',
                'allowance_attendance_sources' => ['consultant_auto_present' => true],
                'allowance_proration_day' => [
                    'valid' => true,
                    'reason' => 'consultant_auto_present',
                    'sources' => ['consultant_auto_present' => true],
                    'scheduled_deductible_day' => false,
                    'unpaid_absent_day' => false,
                ],
                'attendance_status' => 'Consultant Auto Present',
                'status_label' => 'Consultant Auto Present',
                'source' => 'consultant_auto_present',
                'late_deduction' => 0.0,
                'undertime_deduction' => 0.0,
                'absence_deduction' => 0.0,
                'leave_deduction' => 0.0,
                'payroll_impact' => 0.0,
                'payroll_impact_deduction' => 0.0,
                'overtime_pay' => 0.0,
                'holiday_pay' => 0.0,
                'night_differential' => 0.0,
            ];
            $cursor->addDay();
        }

        return $days;
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return array<string, mixed>
     */
    private function consultantAttendanceDisplaySummary(array $days): array
    {
        $count = count($days);

        return [
            'attendance_status' => 'Consultant Auto Present',
            'status_label' => 'Consultant Auto Present',
            'working_days_count' => $count,
            'presence_days_count' => $count,
            'lines' => array_values(array_map(static fn (array $day): array => [
                'date' => (string) ($day['date'] ?? ''),
                'attendance_status' => 'Consultant Auto Present',
                'status' => 'auto_present',
                'status_label' => 'Consultant Auto Present',
                'source' => 'consultant_auto_present',
                'payroll_impact' => 0.0,
                'payroll_impact_deduction' => 0.0,
            ], $days)),
            'total_regular_hours' => 0.0,
            'total_presence_regular_hours' => 0.0,
            'absent_days' => 0,
            'absent_days_count' => 0,
            'late_minutes' => 0,
            'undertime_minutes' => 0,
            'leave_deduction' => 0.0,
            'unpaid_leave_days_count' => 0,
            'payroll_impact' => 0.0,
            'payroll_impact_deduction' => 0.0,
            'payroll_note' => 'Consultants are treated as present for Regular Payroll; fixed Basic Pay is independent from attendance logs.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function consultantAttendanceProration(int $dayCount): array
    {
        $payable = (float) max(0, $dayCount);

        return [
            'factor' => 1.0,
            'scheduled_workdays' => $payable,
            'credited_day_units' => $payable,
            'payable_day_units' => $payable,
            'unpaid_absent_days' => 0.0,
            'source' => 'consultant_fixed_basic_pay',
            'allowance' => [
                'worked_day_units' => $payable,
                'payable_day_units' => $payable,
                'present_day_units' => $payable,
                'approved_paid_leave_day_units' => 0.0,
                'approved_unpaid_leave_day_units' => 0.0,
                'approved_correction_day_units' => 0.0,
                'unpaid_absent_days' => 0.0,
                'monthly_divisor_days' => max(1.0, $payable),
                'divisor_source' => 'consultant_auto_present',
                'proration_basis' => 'consultant_auto_present',
                'attendance_counted' => [],
                'attendance_excluded' => [],
                'unpaid_absences' => [],
            ],
        ];
    }

    /**
     * @return int<1, max>
     */
    private function resolveConsultantWorkingDays(array $periodContext, ?array $effectiveSchedule = null): int
    {
        foreach (['company_working_days', 'working_days_per_month', 'daily_rate_divisor_days'] as $key) {
            if (isset($periodContext[$key]) && is_numeric($periodContext[$key])) {
                return max(1, (int) round((float) $periodContext[$key]));
            }
        }

        if (is_array($effectiveSchedule) && $effectiveSchedule !== []) {
            return $this->resolveStableScheduleMonthlyDivisor($effectiveSchedule);
        }

        try {
            return max(1, (int) config('payroll.working_days_per_month', 22));
        } catch (\Throwable) {
            return 22;
        }
    }

    /**
     * Schedule-based monthly divisor for payroll daily rate.
     * 5 days/week => 22, 6 days/week => 26, else config fallback.
     */
    private function resolveStableScheduleMonthlyDivisor(?array $effectiveSchedule): int
    {
        $workingDaysPerWeek = 0;
        if (is_array($effectiveSchedule) && $effectiveSchedule !== []) {
            foreach (self::DAY_KEYS as $dayKey) {
                $cfg = $effectiveSchedule[$dayKey] ?? null;
                if (! is_array($cfg)) {
                    continue;
                }
                $in = trim((string) ($cfg['in'] ?? ''));
                $out = trim((string) ($cfg['out'] ?? ''));
                if ($in !== '' && $out !== '') {
                    $workingDaysPerWeek++;
                }
            }
        }

        if ($workingDaysPerWeek > 0) {
            return max(1, (int) round(($workingDaysPerWeek * 52) / 12));
        }

        return max(1, (int) config('payroll.working_days_per_month', 22));
    }

    /**
     * Eligible unworked RH/SNWH pay counts as a paid day for allowance prorate even without attendance.
     */
    private function dayQualifiesForUnworkedHolidayAllowanceProration(array $day): bool
    {
        $evaluation = is_array($day['holiday_pay_evaluation'] ?? null) ? $day['holiday_pay_evaluation'] : null;
        if ($evaluation !== null) {
            if ((bool) ($evaluation['worked'] ?? false)) {
                return false;
            }

            $shouldCreateUnworked = (bool) ($evaluation['should_create_unworked_holiday_pay'] ?? false);
            $amount = round((float) ($evaluation['amount'] ?? 0), 2);
            if ($shouldCreateUnworked && $amount > 0.0001) {
                return true;
            }
        }

        return $this->dayIsPremiumHolidayExcludedFromRegularAttendanceSummary($day);
    }

    /**
     * Worked special non-working holiday: full SH rate is on the holiday line, not regular pay.
     */
    private function dayIsWorkedSpecialNonWorkingHolidayExcludedFromRegularPay(array $day): bool
    {
        if (strtolower(trim((string) ($day['status'] ?? ''))) !== 'worked') {
            return false;
        }

        $holiday = $day['holiday'] ?? null;
        if (! is_array($holiday)) {
            return false;
        }

        if ($this->holidayEligibility->normalizeHolidayType($holiday['type'] ?? null) !== 'special') {
            return false;
        }

        return round((float) ($day['holiday_premium_pay'] ?? 0), 2) > 0.0001;
    }

    /**
     * True when calendar premium (first_8 > 1) holiday pay is booked as holiday_premium, not 1× regular base.
     * Matches computeEmployeePayroll() $dayIsHolidayForBaseSplit — those dates must not appear as "regular working days"
     * on payslips (minutes still exist in attendance; pay is under Holiday premium).
     */
    private function dayIsPremiumHolidayExcludedFromRegularAttendanceSummary(array $day): bool
    {
        $status = strtolower(trim((string) ($day['status'] ?? '')));
        // Unworked statutory holiday: pay is holiday-only, not an ordinary regular working day.
        if ($status !== 'holiday') {
            return false;
        }

        return is_array($day['holiday'] ?? null)
            && round((float) ($day['holiday_premium_pay'] ?? 0), 2) > 0.0001;
    }

    /**
     * Payslip unit label for leave adjustment day fractions (supports half-day 0.5).
     */
    private function formatLeaveAdjustmentDayUnits(float $dayUnits): ?string
    {
        if ($dayUnits <= 0) {
            return null;
        }
        $rounded = round($dayUnits, 2);
        $label = rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
        if ($label === '') {
            $label = '0';
        }

        return $label.' '.((abs($rounded - 1.0) < 0.00001) ? 'day' : 'days');
    }

    /**
     * Attendance-backed regular minutes from the day breakdown (excludes paid leave minutes).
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
     * @param  array<int, array<string, mixed>>  $days
     * @param  array<string, mixed>  $effectiveSchedule
     * @return array<string, mixed>
     */
    private function buildAttendanceDisplaySummary(array $days, array $effectiveSchedule, string $tz): array
    {
        $lines = [];
        $presenceDayUnits = 0.0;
        $regularRateDayUnits = 0.0;
        $totalMinutesRegularRateDays = 0;
        $totalMinutesAllPresence = 0;

        foreach ($days as $day) {
            $dateKey = (string) ($day['date'] ?? '');
            if ($dateKey === '') {
                continue;
            }
            $dayKey = $this->dayKeyForDate(Carbon::parse($dateKey, $tz));
            // Schedule module = single source of truth for rest days.
            $dayCfgForRestCheck = $effectiveSchedule[$dayKey] ?? null;
            $dayIsScheduledRestDay = ($day['is_rest_day'] ?? false) === true || $dayCfgForRestCheck === null;
            $status = strtolower(trim((string) ($day['status'] ?? '')));
            $attendanceRegularMinutes = $this->attendanceBackedRegularPayMinutes($day);
            // Leave-only halfday/leave sets regular_* from paid_leave; that is not attendance presence.
            if ($attendanceRegularMinutes <= 0 && $status === 'worked') {
                $attendanceRegularMinutes = (int) (($day['regular_day_minutes'] ?? 0) + ($day['regular_night_minutes'] ?? 0));
            }
            $dayHasActualAttendance = $attendanceRegularMinutes > 0 || (int) ($day['worked_minutes'] ?? 0) > 0;
            if ($dayIsScheduledRestDay && ! $dayHasActualAttendance) {
                continue;
            }
            // Regular-pay day display: attendance-backed regular_pay only (not leave credits).
            if ($attendanceRegularMinutes <= 0) {
                continue;
            }
            if ($dayIsScheduledRestDay) {
                // Worked rest day: 1× base is on Regular pay; count as one headline day.
                $totalMinutesAllPresence += $attendanceRegularMinutes;
                $presenceDayUnits += 1.0;
                $regularRateDayUnits += 1.0;
                $totalMinutesRegularRateDays += $attendanceRegularMinutes;

                continue;
            }

            // Present calendar day = 1 unit on Regular pay (half-day worked still counts as 1 day).
            $dayUnit = 1.0;

            $totalMinutesAllPresence += $attendanceRegularMinutes;
            $presenceDayUnits += $dayUnit;

            // Worked SH: full rate on holiday line. Unworked RH/SH: holiday-only pay.
            if ($this->dayIsPremiumHolidayExcludedFromRegularAttendanceSummary($day)
                || $this->dayIsWorkedSpecialNonWorkingHolidayExcludedFromRegularPay($day)) {
                continue;
            }

            $dayCfg = $effectiveSchedule[$dayKey] ?? null;
            $shift = (is_array($dayCfg) && ! empty($dayCfg['in']) && ! empty($dayCfg['out']))
                ? $this->humanShiftLabel((string) $dayCfg['in'], (string) $dayCfg['out'])
                : 'Worked / paid day';
            $lines[] = [
                'date' => $dateKey,
                'shift' => $shift,
            ];
            $totalMinutesRegularRateDays += $attendanceRegularMinutes;
            $regularRateDayUnits += $dayUnit;
        }

        return [
            'working_days_count' => round($regularRateDayUnits, 4),
            'presence_days_count' => round($presenceDayUnits, 4),
            'lines' => $lines,
            'total_regular_hours' => round($totalMinutesRegularRateDays / 60, 2),
            'total_presence_regular_hours' => round($totalMinutesAllPresence / 60, 2),
        ];
    }

    private function humanShiftLabel(string $in, string $out): string
    {
        $toDisplay = function (string $raw): string {
            $value = trim(substr($raw, 0, 5));
            if ($value === '') {
                return '—';
            }
            [$h, $m] = array_pad(explode(':', $value), 2, '00');
            $hour = (int) $h;
            $minute = str_pad((string) ((int) $m), 2, '0', STR_PAD_LEFT);
            $suffix = $hour >= 12 ? 'PM' : 'AM';
            $displayHour = $hour % 12;
            if ($displayHour === 0) {
                $displayHour = 12;
            }

            return $displayHour.':'.$minute.' '.$suffix;
        };

        return $toDisplay($in).' - '.$toDisplay($out);
    }

    /**
     * Admin Daily Computation: one row per scoped active employee per calendar day in the range.
     * Times and pay use {@see getTimesForDate} (approved attendance corrections override raw logs) and
     * {@see computeDayPayroll} — same chain as payroll.
     *
     * @return array{data: array<int, array>, meta: array<string, mixed>, summary: array<string, mixed>}
     */
    public function dailyComputationLogsForAdmin(
        User $actor,
        Carbon $from,
        Carbon $to,
        ?string $search,
        ?string $statusFilter,
        ?int $companyId,
        int $page,
        int $perPage
    ): array {
        $startedAt = microtime(true);
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $tz = $this->getTimezone();

        $baseEmployeeQuery = User::query()->payrollEmployees()->active();

        $this->dataScopeService->restrictEmployeeQuery($actor, $baseEmployeeQuery);

        if ($search !== null && $search !== '') {
            $like = '%'.$search.'%';
            $baseEmployeeQuery->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('employee_code', 'like', $like)
                    ->orWhere('email', 'like', $like);
            });
        }

        if ($companyId !== null) {
            $baseEmployeeQuery->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhereHas('branch', fn ($b) => $b->where('company_id', $companyId))
                    ->orWhereHas('departmentRelation', fn ($d) => $d->whereHas('branch', fn ($b) => $b->where('company_id', $companyId)));
            });
            $baseEmployeeQuery->where(function ($q) use ($companyId) {
                $q->whereDoesntHave('companyHeadships')
                    ->orWhereHas('companyHeadships', fn ($c) => $c->where('id', $companyId));
            });
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, User> $scopedEmployees */
        $scopedEmployees = (clone $baseEmployeeQuery)
            ->with(['company', 'branch', 'departmentRelation.branch.company', 'workingSchedule', 'companyHeadships'])
            ->orderByLastName()
            ->get();

        if ($scopedEmployees->isEmpty()) {
            return [
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from_date' => $from->toDateString(),
                    'to_date' => $to->toDateString(),
                    'status_filter' => $statusFilter ?? 'all',
                ],
                'summary' => [
                    'anomaly_count' => 0,
                    'total_ot_hours' => 0.0,
                    'total_nd_hours' => 0.0,
                    'total_rendered_hours' => 0.0,
                    'total_regular_hours' => 0.0,
                    'total_rendered_display' => '00:00',
                    'total_regular_display' => '00:00',
                    'total_nd_display' => '00:00',
                    'unique_employees' => 0,
                    'total_logs' => 0,
                    'ot_basis' => (string) config('payroll.ot_basis', 'schedule_end'),
                ],
            ];
        }

        $grid = $this->buildDailyComputationGrid($scopedEmployees, $from, $to);
        $totalGrid = count($grid);

        $scheduleCache = [];
        $scheduleFallbackCache = [];
        $dailyRateCache = [];

        foreach ($scopedEmployees as $emp) {
            [$sched, $fallback] = $this->resolveEffectiveScheduleForDailyComputation($emp);
            $scheduleCache[$emp->id] = $sched;
            $scheduleFallbackCache[$emp->id] = $fallback;
            $monthlyBase = $this->resolveMonthlyBaseForDailyRate($emp, $to->toDateString());
            $dailyRateCache[$emp->id] = $this->resolvePayrollDailyRateForPeriod($emp, $from, $to, $monthlyBase, $sched);
        }

        $offset = ($page - 1) * $perPage;
        $pageCells = array_slice($grid, $offset, $perPage);

        $usersById = $scopedEmployees->keyBy('id');
        $pageRows = [];

        foreach ($pageCells as $cell) {
            /** @var User|null $user */
            $user = $usersById->get($cell['user_id']);
            if (! $user) {
                continue;
            }
            $dateKey = $cell['date'];
            [$sched] = $this->resolveEffectiveScheduleForDailyComputation($user, $dateKey);
            $dailyRate = (float) ($dailyRateCache[$user->id] ?? 0.0);
            [$timeIn, $timeOut] = $this->getTimesForDate($user, $dateKey, $tz);
            $day = $this->computeDayPayroll($user, $dateKey, $timeIn, $timeOut, $sched, $dailyRate, $tz);
            $pageRows[] = $this->mapDayPayrollToDailyComputationRow(
                $user,
                $dateKey,
                $day,
                $timeIn,
                $timeOut,
                $dailyRate,
                (bool) ($scheduleFallbackCache[$user->id] ?? false),
                $sched,
                $tz
            );
        }

        $pageRows = $this->enrichDailyComputationRows($pageRows, $from, $to);

        $summary = $this->summarizeDailyComputationEngineGrid(
            $scopedEmployees,
            $grid,
            $scheduleCache,
            $dailyRateCache,
            $tz
        );

        Log::info('Admin daily computation engine grid completed', [
            'actor_user_id' => (int) $actor->id,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'search' => $search !== null && $search !== '',
            'status_filter' => $statusFilter ?? 'all',
            'company_id' => $companyId,
            'page' => $page,
            'per_page' => $perPage,
            'rows_returned' => count($pageRows),
            'total_pairs' => $totalGrid,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return [
            'data' => $pageRows,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil(max(1, $totalGrid) / $perPage)),
                'per_page' => $perPage,
                'total' => $totalGrid,
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'status_filter' => $statusFilter ?? 'all',
            ],
            'summary' => $summary,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, User>  $scopedEmployees
     * @return array<int, array{user_id: int, date: string}>
     */
    private function buildDailyComputationGrid($scopedEmployees, Carbon $from, Carbon $to): array
    {
        $dates = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lessThanOrEqualTo($end)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        $grid = [];
        foreach ($scopedEmployees as $emp) {
            foreach ($dates as $d) {
                $grid[] = ['user_id' => (int) $emp->id, 'date' => $d];
            }
        }

        $byId = $scopedEmployees->keyBy('id');
        usort($grid, function (array $a, array $b) use ($byId): int {
            $cmp = strcmp($b['date'], $a['date']);
            if ($cmp !== 0) {
                return $cmp;
            }
            $nameA = (string) ($byId->get($a['user_id'])?->employeeListingSortKey() ?? '');
            $nameB = (string) ($byId->get($b['user_id'])?->employeeListingSortKey() ?? '');

            return strcmp($nameA, $nameB);
        });

        return $grid;
    }

    /**
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>
     */
    private function mapDayPayrollToDailyComputationRow(
        User $user,
        string $dateKey,
        array $day,
        ?Carbon $timeIn,
        ?Carbon $timeOut,
        float $computedDailyRate,
        bool $usedScheduleFallback,
        array $effectiveSchedule,
        string $tz
    ): array {
        $regularMinutes = (int) (($day['regular_day_minutes'] ?? 0) + ($day['regular_night_minutes'] ?? 0));
        $paidOtMinutes = (int) (($day['ot_day_minutes'] ?? 0) + ($day['ot_night_minutes'] ?? 0));
        $ndMinutes = (int) (($day['regular_night_minutes'] ?? 0) + ($day['ot_night_minutes'] ?? 0));
        $rawRenderedOtMinutes = (int) (($day['rendered_ot_day_minutes'] ?? $day['ot_day_minutes'] ?? 0) + ($day['rendered_ot_night_minutes'] ?? $day['ot_night_minutes'] ?? 0));
        $renderedMinutes = $regularMinutes + $rawRenderedOtMinutes;
        $paidOtHours = round($paidOtMinutes / 60, 2);
        $rawRenderedOtHours = round($rawRenderedOtMinutes / 60, 2);
        $approvedOtHours = round((float) ($day['approved_ot_hours'] ?? 0), 2);
        $approvedOtRequestedHours = round((float) ($day['approved_ot_requested_hours'] ?? $approvedOtHours), 2);
        $pendingOtHours = round((float) ($day['pending_ot_hours'] ?? 0), 2);
        $unapprovedOtHours = round((float) ($day['unapproved_ot_hours'] ?? 0), 2);

        $conditions = is_array($day['conditions'] ?? null) ? $day['conditions'] : [];
        $ruleCode = isset($conditions['rule_code']) && is_string($conditions['rule_code']) ? $conditions['rule_code'] : 'ORD';

        $needsReview = ((int) ($day['late_deduction_minutes'] ?? 0) > 0) || ($unapprovedOtHours > 0.01);
        $rowStatus = $needsReview ? 'needs_review' : 'valid';

        $holidayName = is_array($day['holiday'] ?? null) ? ($day['holiday']['name'] ?? null) : null;
        $holidayType = $conditions['holiday_type'] ?? (is_array($day['holiday'] ?? null) ? ($day['holiday']['type'] ?? null) : null);

        $flags = [];
        if ($unapprovedOtHours > 0.01) {
            $flags[] = 'UNAPPROVED_OT';
        }
        if ((int) ($day['late_deduction_minutes'] ?? 0) > 0) {
            $flags[] = 'LATE_DEDUCTION';
        }
        $dayStatus = (string) ($day['status'] ?? '');
        if ((! $timeIn || ! $timeOut) && $dayStatus !== 'leave' && ! ($day['is_rest_day'] ?? false)) {
            $flags[] = 'MISSING_TIME';
        }
        $hasNoPunchOtPay = (! $timeIn || ! $timeOut) && $approvedOtHours > 0.01;
        if ($hasNoPunchOtPay) {
            $flags[] = 'APPROVED_OT_NO_CLOCK';
        }

        $totalPay = (float) ($day['total_pay'] ?? 0);
        $engineStatus = (string) ($day['status'] ?? '');
        $payNote = null;
        if ($totalPay <= 0.0001) {
            if ($engineStatus === 'absent') {
                $payNote = 'No pay (absent)';
            } elseif ($engineStatus === 'leave') {
                $payNote = 'No pay (leave — unpaid or no credits)';
            } elseif ($engineStatus === 'rest_or_unscheduled') {
                $payNote = 'No pay (not scheduled / rest)';
            } else {
                $payNote = 'No pay';
            }
        }

        $scheduleLabel = $this->scheduleLabelForDate($effectiveSchedule, $dateKey, $tz);

        $timeInStr = $timeIn ? $timeIn->copy()->timezone($tz)->format('H:i:s') : '—';
        $timeOutStr = $timeOut ? $timeOut->copy()->timezone($tz)->format('H:i:s') : '—';

        return [
            'id' => ((int) $user->id).'-'.$dateKey,
            'user_id' => (int) $user->id,
            'employeeId' => $user->employee_code ? (string) $user->employee_code : 'EMP-'.((int) $user->id),
            'name' => (string) ($user->display_name ?? ''),
            'department' => $user->department ? (string) $user->department : null,
            'position' => $user->position ? (string) $user->position : null,
            'company_name' => $this->resolveCompanyDisplayName($user),
            'monthly_salary' => $user->monthly_salary !== null ? (string) $user->monthly_salary : null,
            'monthly_rate' => $user->monthly_rate !== null ? (string) $user->monthly_rate : null,
            'stored_daily_rate' => round((float) ($user->daily_rate ?? 0), 2),
            'effective_daily_rate' => round($computedDailyRate, 2),
            'schedule_rate_basis' => $usedScheduleFallback ? 'default_office' : 'employee_schedule',
            'profile_image' => $user->profile_image ? (string) $user->profile_image : null,
            'initials' => $this->initialsFromName((string) ($user->display_name ?? '')),
            'avatarColor' => $this->avatarColorForUserId((int) $user->id),
            'schedule_label' => $scheduleLabel,
            'schedule_source' => $usedScheduleFallback ? 'fallback' : 'assigned',
            'date' => $dateKey,
            'ot_basis' => (string) config('payroll.ot_basis', 'schedule_end'),
            'totalHrs' => $this->floatHoursToHhMm($renderedMinutes / 60),
            'regular' => $this->floatHoursToHhMm($regularMinutes / 60),
            'ot' => $this->floatHoursToHhMm($paidOtHours),
            'rendered_ot_hours' => $paidOtHours,
            'raw_rendered_ot_hours' => $rawRenderedOtHours,
            'ot_status' => $this->otWorkflowStatus(
                $rawRenderedOtHours,
                max($approvedOtHours, $approvedOtRequestedHours),
                $pendingOtHours,
                (bool) ($day['has_overtime_request'] ?? false)
            ),
            'nd' => $this->floatHoursToHhMm($ndMinutes / 60),
            'policy_snapshot' => $day['policy_snapshot'] ?? null,
            'dayType' => $this->dayTypeBadgeFromRuleCode($ruleCode),
            'rule' => $ruleCode,
            'ruleTooltip' => $this->ruleTooltipForCode($ruleCode, is_string($holidayName) ? $holidayName : null),
            'status' => $rowStatus,
            'holiday_name' => $holidayName ? (string) $holidayName : null,
            'holiday_type' => $holidayType ? (string) $holidayType : 'none',
            'rules_engine_holiday_type' => $holidayType ? (string) $holidayType : 'none',
            'is_rest_day' => (bool) ($day['is_rest_day'] ?? false),
            'first_8_multiplier' => (float) ($conditions['first_8'] ?? 1.0),
            'ot_multiplier' => (float) ($conditions['ot'] ?? 1.25),
            'approved_ot_hours' => $approvedOtHours,
            'approved_ot_requested_hours' => $approvedOtRequestedHours,
            'pending_ot_hours' => $pendingOtHours,
            'unapproved_ot_hours' => $unapprovedOtHours,
            'has_overtime_request' => (bool) ($day['has_overtime_request'] ?? false),
            'ot_premium_applied_hours' => round((float) ($day['ot_premium_applied_hours'] ?? 0), 2),
            'uncovered_ot_hours' => round((float) ($day['uncovered_ot_hours'] ?? 0), 2),
            'nd_premium_applied' => (bool) ($day['nd_premium_applied'] ?? false),
            'total_pay' => round($totalPay, 2),
            'regular_pay' => round((float) ($day['regular_pay'] ?? 0), 2),
            'ot_pay' => round((float) ($day['ot_pay'] ?? 0), 2),
            'nd_pay' => round((float) ($day['nd_pay'] ?? 0), 2),
            'holiday_premium_pay' => round((float) ($day['holiday_premium_pay'] ?? 0), 2),
            'conditions' => $conditions,
            'breakdown' => is_array($day['breakdown'] ?? null) ? $day['breakdown'] : [],
            'time_in' => $timeInStr,
            'time_out' => $timeOutStr,
            'tardiness_label' => $day['tardiness_label'] ?? null,
            'tardiness_status' => $day['tardiness_status'] ?? null,
            'late_deduction_minutes' => (int) ($day['late_deduction_minutes'] ?? 0),
            'segmented_regular_minutes' => (int) ($day['segmented_regular_minutes'] ?? $regularMinutes),
            'paid_regular_minutes' => (int) ($day['paid_regular_minutes'] ?? $regularMinutes),
            'grace_period_credit_minutes' => (int) ($day['grace_period_credit_minutes'] ?? 0),
            'regular_night_minutes' => (int) ($day['regular_night_minutes'] ?? 0),
            'ot_night_minutes' => (int) ($day['ot_night_minutes'] ?? 0),
            'expanded' => [
                'flags' => $flags,
                'comment' => $payNote,
            ],
            'pay_status' => $totalPay > 0.0001 ? 'payable' : 'no_pay',
            'pay_note' => $payNote,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, User>  $scopedEmployees
     * @param  array<int, array{user_id: int, date: string}>  $grid
     */
    private function summarizeDailyComputationEngineGrid(
        $scopedEmployees,
        array $grid,
        array $scheduleCache,
        array $dailyRateCache,
        string $tz
    ): array {
        $pairLimit = 2000;
        $totalPairs = count($grid);
        if ($totalPairs > $pairLimit) {
            return [
                'anomaly_count' => null,
                'total_ot_hours' => null,
                'total_nd_hours' => null,
                'total_rendered_hours' => null,
                'total_regular_hours' => null,
                'total_rendered_display' => '—',
                'total_regular_display' => '—',
                'total_nd_display' => '—',
                'unique_employees' => $scopedEmployees->count(),
                'total_logs' => $totalPairs,
                'ot_basis' => (string) config('payroll.ot_basis', 'schedule_end'),
                'summary_truncated' => true,
                'summary_note' => 'Totals omitted for large range; narrow dates for on-screen aggregates.',
            ];
        }

        $usersById = $scopedEmployees->keyBy('id');
        $anomaly = 0;
        $totalOtMin = 0;
        $totalNdMin = 0;
        $totalRenderedMin = 0;
        $totalRegularMin = 0;

        foreach ($grid as $cell) {
            $user = $usersById->get($cell['user_id']);
            if (! $user) {
                continue;
            }
            $dateKey = $cell['date'];
            [$sched] = $this->resolveEffectiveScheduleForDailyComputation($user, $dateKey);
            $dailyRate = (float) ($dailyRateCache[$user->id] ?? 0.0);
            [$timeIn, $timeOut] = $this->getTimesForDate($user, $dateKey, $tz);
            $day = $this->computeDayPayroll($user, $dateKey, $timeIn, $timeOut, $sched, $dailyRate, $tz);
            if (((int) ($day['late_deduction_minutes'] ?? 0) > 0) || ((float) ($day['unapproved_ot_hours'] ?? 0) > 0.01)) {
                $anomaly++;
            }
            $totalOtMin += (int) ($day['ot_day_minutes'] ?? 0) + (int) ($day['ot_night_minutes'] ?? 0);
            $rawRenderedOt = (int) ($day['rendered_ot_day_minutes'] ?? $day['ot_day_minutes'] ?? 0) + (int) ($day['rendered_ot_night_minutes'] ?? $day['ot_night_minutes'] ?? 0);
            $totalNdMin += (int) ($day['regular_night_minutes'] ?? 0) + (int) ($day['ot_night_minutes'] ?? 0);
            $reg = (int) ($day['regular_day_minutes'] ?? 0) + (int) ($day['regular_night_minutes'] ?? 0);
            $totalRegularMin += $reg;
            $totalRenderedMin += $reg + $rawRenderedOt;
        }

        $totalOtHours = round($totalOtMin / 60, 2);
        $totalNdHours = round($totalNdMin / 60, 2);
        $totalRenderedHours = round($totalRenderedMin / 60, 2);
        $totalRegularHours = round($totalRegularMin / 60, 2);

        return [
            'anomaly_count' => $anomaly,
            'total_ot_hours' => $totalOtHours,
            'total_nd_hours' => $totalNdHours,
            'total_rendered_hours' => $totalRenderedHours,
            'total_regular_hours' => $totalRegularHours,
            'total_rendered_display' => $this->floatHoursToHhMm($totalRenderedHours),
            'total_regular_display' => $this->floatHoursToHhMm($totalRegularHours),
            'total_nd_display' => $this->floatHoursToHhMm($totalNdHours),
            'unique_employees' => $scopedEmployees->count(),
            'total_logs' => $totalPairs,
            'ot_basis' => (string) config('payroll.ot_basis', 'schedule_end'),
            'summary_truncated' => false,
            'summary_note' => null,
        ];
    }

    /**
     * One correction row for Admin Daily Computation detail (modal) — same query as table aggregates.
     *
     * Duration: uses {@see AttendanceStatusService::getNetWorkedMinutes} (minus unpaid break) when schedule exists;
     * for presence-filing “missing punch” kinds that cover a full scheduled day, uses required net hours from schedule.
     *
     * @return array<string, mixed>
     */
    private function serializeAttendanceCorrectionForDailyComputation(
        AttendanceCorrection $c,
        string $tz,
        ?User $user,
        ?string $dateKey
    ): array {
        $rejected = $c->rejected_at !== null;
        $finalApproved = ! $rejected && (bool) $c->approved && ! (bool) $c->pending_approval;
        $status = $rejected ? 'rejected' : ($finalApproved ? 'approved' : 'pending');

        $ti = $c->time_in ? $c->time_in->copy()->timezone($tz) : null;
        $to = $c->time_out ? $c->time_out->copy()->timezone($tz) : null;

        $issueKind = strtolower(trim((string) ($c->issue_kind ?? '')));
        $isMissingPunchKind = in_array($issueKind, ['both', 'missing_in', 'missing_out'], true);

        $scheduledNetMin = 0;
        $daySchedule = null;
        if ($user && $dateKey && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateKey)) {
            $effective = EmployeeScheduleResolver::resolveForDate($user, $dateKey);
            if (is_array($effective)) {
                $dayKey = EmployeeScheduleResolver::dayKeyForDate(Carbon::parse($dateKey, $tz));
                $candidate = $effective[$dayKey] ?? null;
                if (is_array($candidate) && ! empty($candidate['in']) && ! empty($candidate['out'])) {
                    $daySchedule = $candidate;
                    $scheduledNetMin = AttendanceStatusService::getRequiredWorkingMinutes($dateKey, $daySchedule, $tz);
                }
            }
        }

        $correctedHours = null;
        $rawClockMinutes = null;
        $durationBasis = null;
        if ($ti && $to) {
            $rawClockMinutes = abs((int) $ti->diffInMinutes($to));
            if ($daySchedule !== null && $scheduledNetMin > 0) {
                $netFromPunch = AttendanceStatusService::getNetWorkedMinutes($ti, $to, $daySchedule, $dateKey, $tz);
                $fullDayToleranceMin = 15;
                $coversFullScheduledDay = $netFromPunch >= max(0, $scheduledNetMin - $fullDayToleranceMin);
                // Full shift: missing-punch kinds, or legacy rows with no issue_kind that still cover a full scheduled day.
                if ($coversFullScheduledDay && ($isMissingPunchKind || $issueKind === '')) {
                    $displayMin = $scheduledNetMin;
                    $durationBasis = 'schedule';
                } else {
                    $displayMin = $netFromPunch;
                    $durationBasis = 'net_worked';
                }
                $correctedHours = round($displayMin / 60, 2);
            } else {
                $correctedHours = round($rawClockMinutes / 60, 2);
                $durationBasis = 'raw_clock';
            }
        }

        $scheduledHours = $scheduledNetMin > 0 ? round($scheduledNetMin / 60, 2) : null;
        $requestedSpanHours = $rawClockMinutes !== null ? round($rawClockMinutes / 60, 2) : null;

        return [
            'id' => $c->id,
            'status' => $status,
            'reason_code' => is_string($c->reason_code) && trim($c->reason_code) !== '' ? trim($c->reason_code) : null,
            'remarks' => is_string($c->remarks) && trim($c->remarks) !== '' ? trim($c->remarks) : null,
            'issue_kind' => is_string($c->issue_kind) && trim($c->issue_kind) !== '' ? trim($c->issue_kind) : null,
            'time_in' => $ti ? $ti->format('H:i:s') : null,
            'time_out' => $to ? $to->format('H:i:s') : null,
            'corrected_hours' => $correctedHours,
            'duration_basis' => $durationBasis,
            'scheduled_net_hours' => $scheduledHours,
            'scheduled_hours' => $scheduledHours,
            'requested_clock_span_hours' => $requestedSpanHours,
            'raw_clock_hours' => $requestedSpanHours,
            'filed_at' => $c->filed_at?->toIso8601String(),
            'approved_at' => $c->approved_at?->toIso8601String(),
            'rejected_at' => $c->rejected_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function enrichDailyComputationRows(array $rows, Carbon $from, Carbon $to): array
    {
        if ($rows === []) {
            return $rows;
        }

        $tz = $this->getTimezone();
        $userIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) ($r['user_id'] ?? 0),
            $rows
        )));
        $userIds = array_values(array_filter($userIds, static fn (int $id): bool => $id > 0));
        if ($userIds === []) {
            return $rows;
        }

        $users = User::query()
            ->whereIn('id', $userIds)
            ->with(['workingSchedule:id,name,time_in,time_out,break_start,break_end'])
            ->get([
                'id',
                'department',
                'position',
                'profile_image',
                'monthly_salary',
                'monthly_rate',
                'daily_rate',
                'working_schedule_id',
                'schedule',
            ])
            ->keyBy('id');

        $fromUtc = $from->copy()->setTimezone($tz)->startOfDay()->setTimezone('UTC');
        $toUtc = $to->copy()->setTimezone($tz)->endOfDay()->setTimezone('UTC');
        $attendanceLogs = AttendanceLog::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('verified_at', [$fromUtc, $toUtc])
            ->orderBy('verified_at')
            ->get(['user_id', 'type', 'verified_at']);

        $attendanceByUserDate = [];
        foreach ($attendanceLogs as $log) {
            $dateKey = $log->verified_at?->copy()->timezone($tz)->toDateString();
            if (! $dateKey) {
                continue;
            }
            $k = $log->user_id.'|'.$dateKey;
            $bucket = $attendanceByUserDate[$k] ?? [
                'has_in' => false,
                'has_out' => false,
                'first_in' => null,
                'last_out' => null,
                'count' => 0,
            ];
            $bucket['count'] = (int) $bucket['count'] + 1;
            if ($log->type === AttendanceLog::TYPE_CLOCK_IN) {
                $bucket['has_in'] = true;
                $bucket['first_in'] = $bucket['first_in'] ?? $log->verified_at?->copy()->timezone($tz)->format('H:i:s');
            } elseif ($log->type === AttendanceLog::TYPE_CLOCK_OUT) {
                $bucket['has_out'] = true;
                $bucket['last_out'] = $log->verified_at?->copy()->timezone($tz)->format('H:i:s');
            }
            $attendanceByUserDate[$k] = $bucket;
        }

        $corrections = AttendanceCorrection::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
        $correctionsByUserDate = [];
        $correctionItemsByUserDate = [];
        foreach ($corrections as $correction) {
            $dateKey = $correction->date?->toDateString();
            if (! $dateKey) {
                continue;
            }
            $k = $correction->user_id.'|'.$dateKey;
            $bucket = $correctionsByUserDate[$k] ?? [
                'total' => 0,
                'approved' => 0,
                'pending' => 0,
                'rejected' => 0,
                'latest_remark' => null,
                'latest_reason' => null,
            ];
            $bucket['total'] = (int) $bucket['total'] + 1;
            if ($correction->rejected_at !== null) {
                $bucket['rejected'] = (int) $bucket['rejected'] + 1;
            } elseif ((bool) $correction->approved && ! (bool) $correction->pending_approval) {
                $bucket['approved'] = (int) $bucket['approved'] + 1;
            } else {
                $bucket['pending'] = (int) $bucket['pending'] + 1;
            }
            if (is_string($correction->remarks) && trim($correction->remarks) !== '') {
                $bucket['latest_remark'] = trim($correction->remarks);
            }
            if (is_string($correction->reason_code) && trim($correction->reason_code) !== '') {
                $bucket['latest_reason'] = trim($correction->reason_code);
            }
            $correctionsByUserDate[$k] = $bucket;

            $items = $correctionItemsByUserDate[$k] ?? [];
            $items[] = $this->serializeAttendanceCorrectionForDailyComputation(
                $correction,
                $tz,
                $users->get($correction->user_id),
                $correction->date?->toDateString()
            );
            $correctionItemsByUserDate[$k] = $items;
        }

        $leaves = LeaveRequest::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_PENDING])
            ->whereDate('start_date', '<=', $to->toDateString())
            ->whereDate('end_date', '>=', $from->toDateString())
            ->orderByDesc('id')
            ->get([
                'id', 'user_id', 'type', 'status', 'start_date', 'end_date', 'half_type', 'notes',
                'leave_credits_charged', 'leave_unpaid_credit_days', 'pending_approval', 'filed_at', 'reviewed_at',
            ]);
        $leaveItemsByUserDate = [];
        foreach ($leaves as $leave) {
            $cursor = Carbon::parse($leave->start_date->toDateString(), $tz)->startOfDay();
            $end = Carbon::parse($leave->end_date->toDateString(), $tz)->startOfDay();
            $totalSpanDays = max(1, (int) $cursor->diffInDays($end) + 1);
            while ($cursor->lessThanOrEqualTo($end)) {
                $d = $cursor->toDateString();
                if ($d >= $from->toDateString() && $d <= $to->toDateString()) {
                    $k = $leave->user_id.'|'.$d;
                    $dayFraction = ((string) $leave->type === 'half_day') ? 0.5 : 1.0;
                    $leaveItemsByUserDate[$k][] = [
                        'id' => $leave->id,
                        'type' => (string) ($leave->type ?? 'leave'),
                        'status' => (string) ($leave->status ?? ''),
                        'start_date' => $leave->start_date->toDateString(),
                        'end_date' => $leave->end_date->toDateString(),
                        'half_type' => $leave->half_type ? (string) $leave->half_type : null,
                        'notes' => is_string($leave->notes) && trim($leave->notes) !== '' ? mb_substr(trim($leave->notes), 0, 480) : null,
                        'leave_credits_charged' => $leave->leave_credits_charged !== null ? (float) $leave->leave_credits_charged : null,
                        'leave_unpaid_credit_days' => $leave->leave_unpaid_credit_days !== null ? (float) $leave->leave_unpaid_credit_days : null,
                        'pending_approval' => (bool) $leave->pending_approval,
                        'day_fraction' => $dayFraction,
                        'request_span_days' => $totalSpanDays,
                        'filed_at' => $leave->filed_at?->toIso8601String(),
                        'reviewed_at' => $leave->reviewed_at?->toIso8601String(),
                    ];
                }
                $cursor->addDay();
            }
        }

        $payrollRules = config('payroll.rules', []);
        $overtimes = Overtime::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'date', 'status', 'computed_hours', 'ot_type', 'ph_ot_rule', 'reason', 'approved_at', 'rejected_at']);

        $otByUserDate = [];
        $otItemsByUserDate = [];
        foreach ($overtimes as $ot) {
            $dateKey = $ot->date?->toDateString();
            if (! $dateKey) {
                continue;
            }
            $k = $ot->user_id.'|'.$dateKey;
            $bucket = $otByUserDate[$k] ?? [
                'approved_hours' => 0.0,
                'pending_hours' => 0.0,
                'rejected_hours' => 0.0,
                'all_hours' => 0.0,
                'types' => [],
                'rules' => [],
                'approved_ot_end_time' => null,
            ];
            $hrs = (float) ($ot->computed_hours ?? 0);
            $bucket['all_hours'] += $hrs;
            if ($ot->status === Overtime::STATUS_APPROVED) {
                $bucket['approved_hours'] += $hrs;
                if ($ot->expected_end_time && ($bucket['approved_ot_end_time'] === null
                    || $ot->expected_end_time->format('H:i') > $bucket['approved_ot_end_time'])) {
                    $bucket['approved_ot_end_time'] = $ot->expected_end_time->format('H:i');
                }
            } elseif ($ot->status === Overtime::STATUS_PENDING) {
                $bucket['pending_hours'] += $hrs;
            } else {
                $bucket['rejected_hours'] += $hrs;
            }
            if (is_string($ot->ot_type) && trim($ot->ot_type) !== '') {
                $bucket['types'][trim($ot->ot_type)] = true;
            }
            if (is_string($ot->ph_ot_rule) && trim($ot->ph_ot_rule) !== '') {
                $bucket['rules'][trim($ot->ph_ot_rule)] = true;
            }
            $otByUserDate[$k] = $bucket;

            $ruleCode = is_string($ot->ph_ot_rule) && trim($ot->ph_ot_rule) !== '' ? strtoupper(trim($ot->ph_ot_rule)) : null;
            $ruleRow = $ruleCode && isset($payrollRules[$ruleCode]) ? $payrollRules[$ruleCode] : null;
            $otMult = $ruleRow ? (float) ($ruleRow['ot'] ?? 1.25) : (float) ($payrollRules['ORD']['ot'] ?? 1.25);
            $first8Mult = $ruleRow ? (float) ($ruleRow['first_8'] ?? 1.0) : 1.0;
            $otItemsByUserDate[$k][] = [
                'id' => $ot->id,
                'status' => (string) ($ot->status ?? ''),
                'computed_hours' => round($hrs, 2),
                'ot_type' => is_string($ot->ot_type) && trim($ot->ot_type) !== '' ? trim($ot->ot_type) : null,
                'ph_ot_rule' => $ruleCode,
                'ot_multiplier' => round($otMult, 2),
                'first_8_multiplier' => round($first8Mult, 2),
                'reason' => is_string($ot->reason) && trim($ot->reason) !== '' ? mb_substr(trim($ot->reason), 0, 400) : null,
                'approved_at' => $ot->approved_at?->toIso8601String(),
                'rejected_at' => $ot->rejected_at?->toIso8601String(),
                'expected_end_time' => $ot->expected_end_time?->format('H:i'),
                'schedule_end' => $ot->schedule_end?->format('H:i'),
            ];
        }

        $components = EmployeeCompensationComponent::query()
            ->whereIn('user_id', $userIds)
            ->where('is_active', true)
            ->where(function ($q) use ($to) {
                $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $to->toDateString());
            })
            ->where(function ($q) use ($from) {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString());
            })
            ->get(['user_id', 'name', 'type', 'category', 'value']);
        $componentsByUser = [];
        foreach ($components as $component) {
            $uid = (int) $component->user_id;
            $bucket = $componentsByUser[$uid] ?? ['basic' => 0.0, 'allowances' => 0.0];
            $name = strtolower(trim((string) ($component->name ?? '')));
            $type = strtolower(trim((string) ($component->type ?? '')));
            $category = strtolower(trim((string) ($component->category ?? '')));
            $value = (float) ($component->value ?? 0);
            $isBasic = $name === 'basic salary' || $type === 'basic' || $category === 'basic';
            if ($isBasic) {
                $bucket['basic'] += $value;
            } else {
                $bucket['allowances'] += $value;
            }
            $componentsByUser[$uid] = $bucket;
        }

        $deductions = EmployeeDeduction::query()
            ->whereIn('user_id', $userIds)
            ->where('is_active', true)
            ->where(function ($q) use ($to) {
                $q->whereNull('start_date')->orWhereDate('start_date', '<=', $to->toDateString());
            })
            ->where(function ($q) use ($from) {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from->toDateString());
            })
            ->with(['deductionType:id,name'])
            ->get(['id', 'user_id', 'deduction_type_id', 'amount']);
        $deductionsByUser = [];
        foreach ($deductions as $deduction) {
            $uid = (int) $deduction->user_id;
            $bucket = $deductionsByUser[$uid] ?? ['government' => 0.0, 'automated' => 0.0, 'total' => 0.0];
            $name = strtolower(trim((string) ($deduction->deductionType?->name ?? '')));
            $deductionType = strtolower(trim((string) ($deduction->deductionType?->type ?? '')));
            $isGovernment = $deductionType === 'government'
                || (
                    ! PayslipGovernmentDeductionBuckets::textLooksLikeLoan($name)
                    && ! str_contains($name, 'loan')
                    && (str_contains($name, 'sss') || str_contains($name, 'philhealth') || str_contains($name, 'pag-ibig') || str_contains($name, 'withholding'))
                );
            $amount = (float) ($deduction->amount ?? 0);
            if ($isGovernment) {
                $bucket['government'] += $amount;
            } else {
                $bucket['automated'] += $amount;
            }
            $bucket['total'] += $amount;
            $deductionsByUser[$uid] = $bucket;
        }

        foreach ($rows as &$row) {
            $uid = (int) ($row['user_id'] ?? 0);
            $date = (string) ($row['date'] ?? '');
            $key = $uid.'|'.$date;
            $user = $users->get($uid);
            $attendance = $attendanceByUserDate[$key] ?? [];
            $correction = $correctionsByUserDate[$key] ?? [];
            $correctionItems = $correctionItemsByUserDate[$key] ?? [];
            $leaveItems = $leaveItemsByUserDate[$key] ?? [];
            $primaryApprovedLeave = null;
            foreach ($leaveItems as $li) {
                if (($li['status'] ?? '') === LeaveRequest::STATUS_APPROVED) {
                    $primaryApprovedLeave = $li;
                    break;
                }
            }
            $primaryLeaveForDisplay = $primaryApprovedLeave ?? ($leaveItems[0] ?? null);
            $leave = $primaryLeaveForDisplay ? [
                'type' => $primaryLeaveForDisplay['type'],
                'status' => $primaryLeaveForDisplay['status'],
            ] : null;
            $hasApprovedLeaveThisDay = $primaryApprovedLeave !== null;
            $ot = $otByUserDate[$key] ?? [];
            $otRawItems = $otItemsByUserDate[$key] ?? [];
            $dailyForOtEstimate = (float) ($row['effective_daily_rate'] ?? 0);
            $hourlyForOt = $dailyForOtEstimate > 0 ? $dailyForOtEstimate / 8.0 : 0.0;
            $otDetailItems = [];
            foreach ($otRawItems as $item) {
                $h = (float) ($item['computed_hours'] ?? 0);
                $mult = (float) ($item['ot_multiplier'] ?? 1.25);
                $isAppr = ($item['status'] ?? '') === Overtime::STATUS_APPROVED;
                $item['estimated_ot_pay'] = ($isAppr && $h > 0.0001 && $hourlyForOt > 0)
                    ? round($h * $hourlyForOt * $mult, 2)
                    : null;
                $otDetailItems[] = $item;
            }
            $comp = $componentsByUser[$uid] ?? ['basic' => 0.0, 'allowances' => 0.0];
            $ded = $deductionsByUser[$uid] ?? ['government' => 0.0, 'automated' => 0.0, 'total' => 0.0];

            $row['department'] = $row['department'] ?? $user?->department;
            $row['position'] = $row['position'] ?? $user?->position;
            $row['profile_image'] = $row['profile_image'] ?? $user?->profile_image;
            $row['profile_image_url'] = $user?->profile_image_url;
            $row['schedule'] = [
                'id' => $user?->workingSchedule?->id,
                'name' => $user?->workingSchedule?->name,
                'time_in' => $user?->workingSchedule?->time_in,
                'time_out' => $user?->workingSchedule?->time_out,
            ];

            [$sessionIn, $sessionOut] = $user
                ? $this->getTimesForDate($user, $date, $tz)
                : [null, null];
            $row['attendance_record'] = [
                'has_time_in' => $sessionIn !== null,
                'has_time_out' => $sessionOut !== null,
                'time_in' => $sessionIn ? $sessionIn->copy()->timezone($tz)->format('H:i:s') : ($attendance['first_in'] ?? null),
                'time_out' => $sessionOut ? $sessionOut->copy()->timezone($tz)->format('H:i:s') : ($attendance['last_out'] ?? null),
                'log_count' => (int) ($attendance['count'] ?? 0),
            ];
            $row['correction_applied'] = ((int) ($correction['approved'] ?? 0) > 0);
            $row['attendance_corrections'] = [
                'count' => (int) ($correction['total'] ?? 0),
                'approved_count' => (int) ($correction['approved'] ?? 0),
                'pending_count' => (int) ($correction['pending'] ?? 0),
                'rejected_count' => (int) ($correction['rejected'] ?? 0),
                'latest_remark' => $correction['latest_remark'] ?? null,
                'reason_code' => $correction['latest_reason'] ?? null,
                'items' => $correctionItems,
            ];

            $row['leave_record'] = $leave;
            $row['leave_records'] = [
                'count' => count($leaveItems),
                'items' => $leaveItems,
            ];
            $row['leave_status'] = $primaryLeaveForDisplay
                ? strtoupper((string) ($primaryLeaveForDisplay['status'] ?? '')).' · '.strtoupper((string) ($primaryLeaveForDisplay['type'] ?? 'leave'))
                : null;
            $row['overtime_record'] = [
                'hours' => round((float) ($ot['all_hours'] ?? 0.0), 2),
                'approved_hours' => round((float) ($ot['approved_hours'] ?? 0.0), 2),
                'pending_hours' => round((float) ($ot['pending_hours'] ?? 0.0), 2),
                'rejected_hours' => round((float) ($ot['rejected_hours'] ?? 0.0), 2),
                'approved_ot_end_time' => $ot['approved_ot_end_time'] ?? null,
                'types' => array_keys((array) ($ot['types'] ?? [])),
                'rules' => array_keys((array) ($ot['rules'] ?? [])),
                'items' => $otDetailItems,
                'engine_ot_pay' => round((float) ($row['ot_pay'] ?? 0), 2),
                'rendered_multiplier' => [
                    'first_8' => round((float) ($row['first_8_multiplier'] ?? 1.0), 2),
                    'ot' => round((float) ($row['ot_multiplier'] ?? 1.25), 2),
                ],
            ];

            $row['pay_components_preview'] = [
                'basic_salary' => round((float) ($comp['basic'] ?? 0.0), 2),
                'allowances' => round((float) ($comp['allowances'] ?? 0.0), 2),
            ];
            $row['government_deductions_preview'] = round((float) ($ded['government'] ?? 0.0), 2);
            $row['automated_deductions_preview'] = round((float) ($ded['automated'] ?? 0.0), 2);
            $row['deductions_preview_total'] = round((float) ($ded['total'] ?? 0.0), 2);
            $row['daily_pay_preview'] = round((float) ($row['total_pay'] ?? 0.0), 2);

            $hasApprovedCorrection = ((int) ($correction['approved'] ?? 0) > 0);
            $hasFullSession = $sessionIn !== null && $sessionOut !== null;

            $status = 'Absent';
            if ($hasApprovedLeaveThisDay) {
                $status = 'On leave';
            } elseif ((int) ($row['late_deduction_minutes'] ?? 0) > 0 && $hasFullSession) {
                $status = 'Late';
            } elseif ($hasFullSession && $hasApprovedCorrection) {
                $status = 'Corrected';
            } elseif ($hasFullSession) {
                $status = 'Present';
            } elseif ($sessionIn !== null || $sessionOut !== null) {
                $status = 'Incomplete';
            } elseif ((bool) ($row['is_rest_day'] ?? false)) {
                $status = 'Rest Day';
            }
            $row['attendance_status'] = $status;
        }
        unset($row);

        return $rows;
    }

    private function hasAnyAttendanceLogForDate(User $user, string $dateKey, string $tz): bool
    {
        $cacheKey = ((int) $user->id).'|'.$dateKey.'|'.$tz;
        if (array_key_exists($cacheKey, $this->attendanceLogExistsCache)) {
            return $this->attendanceLogExistsCache[$cacheKey];
        }

        if ($this->attendanceSession->isBulkPayrollMode()) {
            return $this->attendanceLogExistsCache[$cacheKey] = $this->attendanceSession->hasAnyVerifiedLogOnLocalDate(
                (int) $user->id,
                $dateKey,
                $tz
            );
        }

        $dayStart = Carbon::parse($dateKey, $tz)->startOfDay();
        $dayEnd = Carbon::parse($dateKey, $tz)->endOfDay();

        return $this->attendanceLogExistsCache[$cacheKey] = AttendanceLog::query()
            ->where('user_id', $user->id)
            ->whereBetween('verified_at', [$dayStart->copy()->setTimezone('UTC'), $dayEnd->copy()->setTimezone('UTC')])
            ->exists();
    }

    /**
     * Workflow state for OT: attendance-rendered hours vs Overtime module (requests + approved/pending hours).
     *
     * @return 'none'|'not_filed'|'approved'|'pending_review'|'partial_pending'|'unapproved'
     */
    private function otWorkflowStatus(float $renderedHours, float $approvedHours, float $pendingHours, bool $hasOvertimeRequest): string
    {
        if ($renderedHours <= 0.01) {
            return 'none';
        }
        if (! $hasOvertimeRequest) {
            return 'not_filed';
        }
        if ($approvedHours + 0.01 >= $renderedHours) {
            return 'approved';
        }
        if ($approvedHours + $pendingHours + 0.01 >= $renderedHours) {
            return 'pending_review';
        }
        if ($pendingHours > 0.01) {
            return 'partial_pending';
        }

        return 'unapproved';
    }

    private function floatHoursToHhMm(float $hours): string
    {
        $totalM = (int) round($hours * 60);
        $totalM = max(0, $totalM);

        return sprintf('%02d:%02d', intdiv($totalM, 60), $totalM % 60);
    }

    /**
     * Human-readable company for the row (aligned with {@see User::getEffectiveCompanyId()} ordering).
     */
    private function resolveCompanyDisplayName(User $user): ?string
    {
        $head = $user->relationLoaded('companyHeadships')
            ? $user->companyHeadships->first()
            : $user->companyHeadships()->first();
        if ($head && ! empty($head->name)) {
            return $head->name;
        }
        if ($user->company_id && $user->company) {
            return $user->company->name;
        }
        if ($user->branch_id && $user->branch?->company) {
            return $user->branch->company->name;
        }
        if ($user->department_id && $user->departmentRelation?->branch?->company) {
            return $user->departmentRelation->branch->company->name;
        }

        return null;
    }

    private function initialsFromName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $a = strtoupper(mb_substr($parts[0] ?? '?', 0, 1));
        $b = strtoupper(mb_substr($parts[1] ?? ($parts[0] ?? '?'), 0, 1));

        return $a.$b;
    }

    private function avatarColorForUserId(int $id): string
    {
        $colors = [
            'bg-slate-500', 'bg-emerald-600', 'bg-blue-600', 'bg-violet-600',
            'bg-rose-600', 'bg-amber-600', 'bg-cyan-600', 'bg-indigo-600',
        ];

        return $colors[$id % count($colors)];
    }

    private function dayTypeBadgeFromRuleCode(string $ruleCode): string
    {
        return match ($ruleCode) {
            'RD' => 'REST DAY',
            'RH', 'RHRD', 'SH', 'SHRD', 'DH', 'DHRD' => 'HOLIDAY',
            default => 'ORDINARY',
        };
    }

    private function ruleTooltipForCode(string $ruleCode, ?string $holidayName): string
    {
        $map = [
            'ORD' => 'Ordinary day — pay uses work after scheduled shift end as rendered OT (not net−8h); 1.00× non-OT work, OT ×1.25; ND +10% (10PM–6AM)',
            'RD' => 'Rest Day — 1.30× first 8h, OT 1.69×; ND +10% on (HWR×1.30) / OT ND on (HWR×1.69)',
            'RH' => 'Regular holiday worked — 2.00× first 8h, OT 2.60×; ND +10% on premium rates',
            'RHRD' => 'Regular holiday + rest day — 2.60× first 8h, OT 3.38×; ND +10% on premium rates',
            'SH' => 'Special holiday — 1.30× first 8h, OT 1.69×; ND +10% on premium rates',
            'SHRD' => 'Special holiday + rest day — 1.50× first 8h, OT 1.95×; ND +10% on premium rates',
            'DH' => 'Double holiday — 3.00× first 8h, OT 3.90× (per company calendar)',
            'DHRD' => 'Double holiday + rest day — 3.00× first 8h, OT 3.90×',
        ];
        $base = $map[$ruleCode] ?? ($ruleCode.' — PH rules engine');
        if ($holidayName) {
            return $holidayName.': '.$base;
        }

        return $base;
    }

    /**
     * Policy-first pass: generate unworked holiday pay even when no attendance_log exists.
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function evaluateHolidayPayForPeriod(
        User $user,
        array &$days,
        Carbon $from,
        Carbon $to,
        array $effectiveSchedule,
        float $dailyRate,
        string $tz
    ): array {
        $run = $this->activePayrollBatchRunId !== null
            ? PayrollBatchRun::query()->find($this->activePayrollBatchRunId)
            : null;
        $daysByDate = [];
        foreach ($days as $index => $day) {
            $key = (string) ($day['date'] ?? '');
            if ($key !== '') {
                $daysByDate[$key] = $index;
            }
        }

        $evaluations = [];
        $periodHolidays = $this->holidayService->holidaysForPayrollPeriod(
            $user,
            $from->toDateString(),
            $to->toDateString()
        );

        foreach ($periodHolidays as $holidayRow) {
            $dateKey = (string) ($holidayRow['date'] ?? '');
            if ($dateKey === '') {
                continue;
            }

            $cursor = Carbon::parse($dateKey, $tz);
            $index = $daysByDate[$dateKey] ?? null;
            $evaluation = $this->holidayPayEvaluation->evaluateHoliday(
                $user,
                $holidayRow,
                $cursor,
                $run,
                [
                    'daily_rate' => $dailyRate,
                    'hourly_rate' => $dailyRate > 0 ? $dailyRate / 8 : 0,
                    'required_minutes' => $index !== null
                        ? max(1, (int) ($days[$index]['required_minutes'] ?? 480))
                        : 480,
                    'paid_regular_minutes' => $index !== null
                        ? (int) (($days[$index]['regular_day_minutes'] ?? 0) + ($days[$index]['regular_night_minutes'] ?? 0))
                        : 0,
                ]
            );
            $evaluations[] = $evaluation;

            if ($index !== null) {
                $days[$index]['holiday_pay_evaluation'] = $evaluation;
                if (! is_array($days[$index]['holiday'] ?? null)) {
                    $days[$index]['holiday'] = [
                        'id' => $holidayRow['id'] ?? $evaluation['holiday_id'] ?? null,
                        'name' => $holidayRow['name'] ?? $evaluation['holiday_name'] ?? 'Holiday',
                        'type' => $holidayRow['type'] ?? $evaluation['holiday_type'] ?? null,
                    ];
                }
            }

            $worked = (bool) ($evaluation['worked'] ?? false);
            $shouldCreate = (bool) ($evaluation['should_create_holiday_pay'] ?? false);
            $shouldCreateWorked = (bool) ($evaluation['should_create_worked_holiday_pay'] ?? false);
            $shouldCreateUnworked = (bool) ($evaluation['should_create_unworked_holiday_pay'] ?? false);
            $evaluationAmount = round((float) ($evaluation['amount'] ?? 0), 2);

            if ($worked) {
                $existingPremium = $index !== null
                    ? round((float) ($days[$index]['holiday_premium_pay'] ?? 0), 2)
                    : 0.0;
                $lineCreated = $existingPremium > 0.0001 || (($shouldCreateWorked || $shouldCreate) && $evaluationAmount > 0.0001);
                if ($lineCreated && $index !== null && $existingPremium < $evaluationAmount) {
                    $normalizedType = $this->holidayEligibility->normalizeHolidayType($evaluation['holiday_type'] ?? null);
                    if ($normalizedType === 'special') {
                        $this->applyWorkedSpecialNonWorkingPremiumToDay($days, $index, $evaluation, $dailyRate);
                    } else {
                        $this->applyUnworkedOrMissingHolidayPremiumToDay($days, $index, $evaluation, $dailyRate);
                    }
                }
                $this->logHolidayPayEvaluation(
                    $evaluation,
                    $lineCreated,
                    $lineCreated ? null : ($evaluation['skip_reason'] ?? 'worked_holiday_premium_not_applied')
                );

                continue;
            }

            if ((! $shouldCreateUnworked && ! $shouldCreate) || $evaluationAmount <= 0.0001) {
                $this->logHolidayPayEvaluation($evaluation, false, $evaluation['skip_reason'] ?? 'not_eligible');
                continue;
            }

            $existingPremium = $index !== null
                ? round((float) ($days[$index]['holiday_premium_pay'] ?? 0), 2)
                : 0.0;

            if ($existingPremium > 0.0001) {
                $this->logHolidayPayEvaluation($evaluation, true, null);
                continue;
            }

            if ($index !== null) {
                $this->applyUnworkedOrMissingHolidayPremiumToDay($days, $index, $evaluation, $dailyRate);
                $lineCreated = round((float) ($days[$index]['holiday_premium_pay'] ?? 0), 2) > 0.0001;
                $this->logHolidayPayEvaluation($evaluation, $lineCreated, $lineCreated ? null : 'payroll_component_not_created');
                continue;
            }

            [$scheduleForHolidayDate] = $this->resolveEffectiveScheduleForDailyComputation($user, $dateKey);
            $dayPayroll = $this->computeDayPayroll(
                $user,
                $dateKey,
                null,
                null,
                $scheduleForHolidayDate,
                $dailyRate,
                $tz
            );
            $dayPayroll['holiday_pay_evaluation'] = $evaluation;
            $days[] = $dayPayroll;
            $daysByDate[$dateKey] = count($days) - 1;
            $this->applyUnworkedOrMissingHolidayPremiumToDay($days, $daysByDate[$dateKey], $evaluation, $dailyRate);

            $lineCreated = round((float) ($days[$daysByDate[$dateKey]]['holiday_premium_pay'] ?? 0), 2) > 0.0001;
            $this->logHolidayPayEvaluation($evaluation, $lineCreated, $lineCreated ? null : 'payroll_component_not_created');
        }

        return $evaluations;
    }

    /**
     * Worked special non-working (SH): one line at the full statutory rate (e.g. 1.30×).
     * Unlike RH (1.00× regular + premium increment), SH replaces the ordinary regular base.
     *
     * @param  list<array<string, mixed>>  $days
     */
    private function applyWorkedSpecialNonWorkingPremiumToDay(
        array &$days,
        int $index,
        array $evaluation,
        float $dailyRate
    ): void {
        $amount = round((float) ($evaluation['amount'] ?? 0), 2);
        if ($amount <= 0.0001) {
            return;
        }

        $breakdown = is_array($days[$index]['breakdown'] ?? null) ? $days[$index]['breakdown'] : [];
        $regularBaseRemoved = 0.0;
        foreach ($breakdown as &$entry) {
            if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'regular_pay') {
                continue;
            }
            $regularBaseRemoved = round((float) ($entry['amount'] ?? 0), 2);
            $entry['amount'] = 0.0;
        }
        unset($entry);

        $previousPremium = round((float) ($days[$index]['holiday_premium_pay'] ?? 0), 2);
        $previousTotal = round((float) ($days[$index]['total_pay'] ?? 0), 2);
        $days[$index]['holiday_premium_pay'] = $amount;
        $days[$index]['total_pay'] = round($previousTotal - $regularBaseRemoved + ($amount - $previousPremium), 2);
        $days[$index]['regular_pay'] = 0.0;
        $days[$index]['conditions']['holiday_eligible'] = true;

        $normalizedType = $this->holidayEligibility->normalizeHolidayType($evaluation['holiday_type'] ?? null) ?? 'special';
        $isRestDay = (bool) ($days[$index]['is_rest_day'] ?? false);
        $componentCode = (string) ($evaluation['component_code'] ?? $this->holidayEligibility->holidayPayComponentCode(
            $normalizedType,
            false,
            $isRestDay
        ));
        $holidayName = (string) ($evaluation['holiday_name'] ?? 'Holiday');
        $multiplier = round((float) ($evaluation['multiplier'] ?? $days[$index]['conditions']['first_8'] ?? 1.3), 2);
        $hourlyRate = $dailyRate > 0 ? $dailyRate / 8 : 0;
        $paidMinutes = (int) (($days[$index]['regular_day_minutes'] ?? 0) + ($days[$index]['regular_night_minutes'] ?? 0));

        $hasPremiumLine = false;
        foreach ($breakdown as &$entry) {
            if (strtolower(trim((string) ($entry['component'] ?? ''))) === 'holiday_premium') {
                $hasPremiumLine = true;
                $entry['component_code'] = $componentCode;
                $entry['description'] = $this->holidayEligibility->holidayPayDescription($componentCode, $holidayName);
                $entry['minutes'] = $paidMinutes > 0 ? $paidMinutes : (int) ($days[$index]['required_minutes'] ?? 480);
                $entry['rate'] = $hourlyRate;
                $entry['multiplier'] = $multiplier;
                $entry['premium_multiplier'] = $multiplier;
                $entry['amount'] = $amount;
                $entry['worked'] = true;
                $entry['unworked'] = false;
                break;
            }
        }
        unset($entry);

        if (! $hasPremiumLine) {
            $breakdown[] = [
                'component' => 'holiday_premium',
                'component_code' => $componentCode,
                'description' => $this->holidayEligibility->holidayPayDescription($componentCode, $holidayName),
                'minutes' => $paidMinutes > 0 ? $paidMinutes : (int) ($days[$index]['required_minutes'] ?? 480),
                'rate' => $hourlyRate,
                'multiplier' => $multiplier,
                'premium_multiplier' => $multiplier,
                'holiday_id' => $evaluation['holiday_id'] ?? null,
                'holiday_name' => $holidayName,
                'holiday_type' => $evaluation['holiday_type'] ?? null,
                'amount' => $amount,
                'worked' => true,
                'unworked' => false,
            ];
        }

        $days[$index]['breakdown'] = $breakdown;
    }

    /**
     * @param  list<array<string, mixed>>  $days
     */
    private function applyUnworkedOrMissingHolidayPremiumToDay(
        array &$days,
        int $index,
        array $evaluation,
        float $dailyRate
    ): void {
        $amount = round((float) ($evaluation['amount'] ?? 0), 2);
        if ($amount <= 0.0001) {
            return;
        }

        $worked = (bool) ($evaluation['worked'] ?? false);
        if (! $worked && (bool) ($days[$index]['is_rest_day'] ?? false)) {
            return;
        }

        $previousPremium = round((float) ($days[$index]['holiday_premium_pay'] ?? 0), 2);
        $previousTotal = round((float) ($days[$index]['total_pay'] ?? 0), 2);
        $days[$index]['holiday_premium_pay'] = $amount;
        $days[$index]['total_pay'] = round($previousTotal + ($amount - $previousPremium), 2);
        if (! ($evaluation['worked'] ?? false)) {
            $days[$index]['status'] = 'holiday';
        }
        $days[$index]['conditions']['holiday_eligible'] = true;

        $normalizedType = $this->holidayEligibility->normalizeHolidayType($evaluation['holiday_type'] ?? null) ?? 'regular';
        $isRestDay = (bool) ($days[$index]['is_rest_day'] ?? false);
        $componentCode = (string) ($evaluation['component_code'] ?? $this->holidayEligibility->holidayPayComponentCode(
            $normalizedType,
            ! $worked,
            $isRestDay
        ));
        $holidayName = (string) ($evaluation['holiday_name'] ?? 'Holiday');
        $breakdown = is_array($days[$index]['breakdown'] ?? null) ? $days[$index]['breakdown'] : [];
        $hasPremiumLine = false;
        foreach ($breakdown as $entry) {
            if (strtolower(trim((string) ($entry['component'] ?? ''))) === 'holiday_premium') {
                $hasPremiumLine = true;
                break;
            }
        }
        if (! $hasPremiumLine) {
            $hourlyRate = $dailyRate > 0 ? $dailyRate / 8 : 0;
            $requiredMinutes = (int) ($days[$index]['required_minutes'] ?? 480);
            $breakdown[] = [
                'component' => 'holiday_premium',
                'component_code' => $componentCode,
                'description' => $this->holidayEligibility->holidayPayDescription($componentCode, $holidayName),
                'minutes' => $worked
                    ? (int) (($days[$index]['regular_day_minutes'] ?? 0) + ($days[$index]['regular_night_minutes'] ?? 0))
                    : ($requiredMinutes > 0 ? $requiredMinutes : 480),
                'rate' => $hourlyRate,
                'multiplier' => $evaluation['multiplier'] ?? 1.0,
                'holiday_id' => $evaluation['holiday_id'] ?? null,
                'holiday_name' => $holidayName,
                'holiday_type' => $evaluation['holiday_type'] ?? null,
                'amount' => $amount,
                'worked' => $worked,
                'unworked' => ! $worked,
            ];
            $days[$index]['breakdown'] = $breakdown;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    private function buildHolidayPremiumBreakdown(array $days, float $dailyRate): array
    {
        unset($dailyRate);
        $holidayPresenceToleranceMin = 3;
        $breakdown = [];
        $seen = [];

        foreach ($days as $d) {
            $holidayEvaluation = is_array($d['holiday_pay_evaluation'] ?? null)
                ? $d['holiday_pay_evaluation']
                : null;
            if ($holidayEvaluation === null) {
                // computeDayPayroll may already book holiday_premium (with description + component_code)
                // even when the period evaluation pass did not attach holiday_pay_evaluation.
                $holidayEvaluation = $this->synthesizeHolidayEvaluationFromDayBreakdown($d);
            }
            if ($holidayEvaluation === null) {
                continue;
            }

            $dateKey = (string) ($holidayEvaluation['date'] ?? $d['date'] ?? '');
            $holidayId = $holidayEvaluation['holiday_id'] ?? ($d['holiday']['id'] ?? null);
            $identity = ((string) $holidayId).'|'.$dateKey;
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;

            $holiday = is_array($d['holiday'] ?? null) ? $d['holiday'] : [];
            $dayBreakdown = is_array($d['breakdown'] ?? null) ? $d['breakdown'] : [];
            $holidayPremiumAmountFromBreakdown = collect($dayBreakdown)
                ->filter(fn ($entry) => strtolower(trim((string) ($entry['component'] ?? ''))) === 'holiday_premium')
                ->sum(fn ($entry) => (float) ($entry['amount'] ?? 0));
            $hasPaidLeave = collect($dayBreakdown)->contains(function ($entry) {
                $component = strtolower(trim((string) ($entry['component'] ?? '')));

                return $component === 'paid_leave' || $component === 'paid_leave_daily_flat';
            });
            $regularMinutes = (int) (($d['regular_day_minutes'] ?? 0) + ($d['regular_night_minutes'] ?? 0));
            $hours = round($regularMinutes / 60, 2);
            $multiplier = round((float) (($d['conditions']['first_8'] ?? $holidayEvaluation['multiplier'] ?? 1.0)), 2);
            $status = strtolower(trim((string) ($d['status'] ?? '')));
            $requiredForDay = (int) ($d['required_minutes'] ?? 0);
            $fullScheduledPresence = $requiredForDay <= 0
                ? $regularMinutes > 0
                : $regularMinutes >= max(0, $requiredForDay - $holidayPresenceToleranceMin);

            $evaluationAmount = round((float) ($holidayEvaluation['amount'] ?? 0), 2);
            $dayAmount = round(max(0.0, (float) $holidayPremiumAmountFromBreakdown), 2);
            $dayPremiumPay = round((float) ($d['holiday_premium_pay'] ?? 0), 2);

            $worked = (bool) ($holidayEvaluation['worked'] ?? ($status === 'worked'));
            if ($worked) {
                // RH worked: premium increment only (regular line has 1.00×). SH worked: full rate on holiday line.
                $amount = max($dayAmount, $dayPremiumPay);
            } else {
                $amount = max($dayAmount, $dayPremiumPay, $evaluationAmount);
            }

            $shouldCreateWorked = (bool) ($holidayEvaluation['should_create_worked_holiday_pay'] ?? false);
            $shouldCreateUnworked = (bool) ($holidayEvaluation['should_create_unworked_holiday_pay'] ?? false);
            $shouldCreate = (bool) ($holidayEvaluation['should_create_holiday_pay'] ?? false);

            if ($worked) {
                $multiplier = round((float) ($holidayEvaluation['multiplier'] ?? $d['conditions']['first_8'] ?? 1.0), 2);
                $eligible = ($shouldCreateWorked || $shouldCreate || ($fullScheduledPresence && $amount > 0.0001))
                    && $amount > 0.0001;
            } else {
                $unworkedMultiplier = (float) ($holidayEvaluation['multiplier'] ?? $d['conditions']['holiday_unworked_multiplier'] ?? 1.0);
                $multiplier = round($unworkedMultiplier > 0 ? $unworkedMultiplier : 1.0, 2);
                $eligible = ($shouldCreateUnworked || $shouldCreate || ($status === 'holiday' && ($d['conditions']['holiday_eligible'] ?? false)))
                    && $amount > 0.0001;
                if ($eligible && $hours <= 0) {
                    $hours = round(max(1, $requiredForDay > 0 ? $requiredForDay : 480) / 60, 2);
                }
            }

            $breakdown[] = [
                'date' => $dateKey,
                'holiday_id' => $holidayId,
                'holiday_name' => (string) ($holidayEvaluation['holiday_name'] ?? $holiday['name'] ?? 'Holiday'),
                'holiday_type' => (string) ($holidayEvaluation['holiday_type'] ?? $holiday['type'] ?? ''),
                'rule_code' => (string) ($holidayEvaluation['rule_code'] ?? $d['conditions']['rule_code'] ?? ''),
                'is_rest_day' => (bool) ($d['is_rest_day'] ?? false),
                'multiplier' => $multiplier,
                'hours' => $hours,
                'attendance_status' => $status,
                'eligible' => $eligible && $amount > 0.0001,
                'amount' => $eligible ? $amount : 0.0,
                'worked' => $worked,
                'qualified' => (bool) ($holidayEvaluation['qualified'] ?? $eligible),
                'reason' => $holidayEvaluation['reason'] ?? null,
                'pay_type' => $holidayEvaluation['pay_type'] ?? ($worked ? 'holiday_work_pay' : 'holiday_pay'),
                'multiplier_source' => $holidayEvaluation['multiplier_source'] ?? 'multipliers_tab',
                'policy_source' => $holidayEvaluation['policy_source'] ?? 'policy_settings',
                'scope_match' => (bool) ($holidayEvaluation['holiday_scope_match'] ?? true),
                'coverage_behaviour' => $holidayEvaluation['coverage_behaviour'] ?? null,
                'component_code' => $holidayEvaluation['component_code'] ?? null,
                'description' => $holidayEvaluation['description'] ?? null,
            ];
        }

        usort($breakdown, fn (array $a, array $b): int => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));

        return $breakdown;
    }

    /**
     * Rebuild a minimal holiday evaluation from an already-booked holiday_premium day line.
     * Used when computeDayPayroll paid the holiday but the period evaluation pass did not attach
     * holiday_pay_evaluation (so payslips would otherwise fall back to a generic "Holiday premium").
     *
     * @param  array<string, mixed>  $day
     * @return array<string, mixed>|null
     */
    private function synthesizeHolidayEvaluationFromDayBreakdown(array $day): ?array
    {
        $entries = collect(is_array($day['breakdown'] ?? null) ? $day['breakdown'] : [])
            ->filter(function ($entry): bool {
                if (! is_array($entry)) {
                    return false;
                }
                if (strtolower(trim((string) ($entry['component'] ?? ''))) !== 'holiday_premium') {
                    return false;
                }

                return round((float) ($entry['amount'] ?? 0), 2) > 0.0001;
            })
            ->values();
        if ($entries->isEmpty()) {
            return null;
        }

        $entry = $entries->first();
        $holiday = is_array($day['holiday'] ?? null) ? $day['holiday'] : [];
        $worked = (bool) ($entry['worked'] ?? false);
        $dateKey = substr((string) ($day['date'] ?? ''), 0, 10);

        return [
            'date' => $dateKey,
            'holiday_id' => $entry['holiday_id'] ?? $holiday['id'] ?? null,
            'holiday_name' => (string) ($entry['holiday_name'] ?? $holiday['name'] ?? 'Holiday'),
            'holiday_type' => (string) ($entry['holiday_type'] ?? $holiday['type'] ?? ''),
            'worked' => $worked,
            'qualified' => true,
            'amount' => round((float) ($entry['amount'] ?? 0), 2),
            'multiplier' => (float) ($entry['multiplier'] ?? $entry['premium_multiplier'] ?? 1),
            'component_code' => $entry['component_code'] ?? null,
            'description' => $entry['description'] ?? null,
            'should_create_holiday_pay' => true,
            'should_create_worked_holiday_pay' => $worked,
            'should_create_unworked_holiday_pay' => ! $worked,
            'holiday_scope_match' => true,
            'pay_type' => $worked ? 'holiday_work_pay' : 'holiday_pay',
            'rule_code' => $day['conditions']['rule_code'] ?? null,
        ];
    }

    /** @param array<string, mixed> $evaluation */
    /** @return array{holiday: ?array, calendar_scope_match: bool} */
    private function resolvePayrollEarningsHolidayContext(User $user, string $dateKey, bool $worked, ?Policy $policy): array
    {
        $resolution = $this->holidayService->resolveHolidayForPayrollEarnings($user, $dateKey);
        if ($resolution['holiday'] === null) {
            return ['holiday' => null, 'calendar_scope_match' => false];
        }

        $holidayRow = array_merge($resolution['holiday'], ['date' => $dateKey]);
        $scopeMatch = $this->holidayService->holidayCoversEmployee($holidayRow, $user);
        if ($scopeMatch) {
            return [
                'holiday' => $holidayRow,
                'calendar_scope_match' => true,
            ];
        }

        $policy ??= $this->policyResolver->getActivePolicy(
            $user->getEffectiveCompanyId(),
            $user->branch_id,
            $dateKey
        );
        $resolvedPolicy = $this->holidayEligibility->resolveEffectivePolicy(
            $policy,
            $holidayRow,
            $user->getEffectiveCompanyId()
        );
        $normalizedType = $this->holidayEligibility->normalizeHolidayType($holidayRow['type'] ?? null);
        $kind = in_array($normalizedType, ['regular', 'double'], true) ? 'regular' : 'special';
        if (! $this->holidayEligibility->mayPayOutsideHolidayCoverage($resolvedPolicy, $kind, $worked, $holidayRow)) {
            return ['holiday' => null, 'calendar_scope_match' => false];
        }

        return [
            'holiday' => $holidayRow,
            'calendar_scope_match' => false,
        ];
    }

    /**
     * Payroll earnings holiday: respects calendar scope unless policy ignores coverage.
     *
     * @return array<string, mixed>|null
     */
    private function resolvePayrollEarningsHoliday(User $user, string $dateKey, bool $worked, ?Policy $policy): ?array
    {
        return $this->resolvePayrollEarningsHolidayContext($user, $dateKey, $worked, $policy)['holiday'];
    }

    private function logHolidayPayEvaluation(array $evaluation, bool $lineItemCreated, ?string $skipReason): void
    {
        Log::info('holiday_pay_evaluation', [
            'employee_id' => $evaluation['employee_id'] ?? null,
            'employee_company' => $evaluation['employee_company'] ?? null,
            'employment_type' => $evaluation['employment_type'] ?? null,
            'holiday_id' => $evaluation['holiday_id'] ?? null,
            'holiday_name' => $evaluation['holiday_name'] ?? null,
            'holiday_type' => $evaluation['holiday_type'] ?? null,
            'holiday_date' => $evaluation['date'] ?? null,
            'holiday_scope' => $evaluation['holiday_scope'] ?? null,
            'scope_match' => (bool) ($evaluation['scope_match'] ?? $evaluation['holiday_scope_match'] ?? false),
            'coverage_behaviour' => $evaluation['coverage_behaviour'] ?? null,
            'eligible_for_holiday_evaluation' => (bool) ($evaluation['eligible_for_holiday_evaluation'] ?? false),
            'worked_on_holiday' => (bool) ($evaluation['worked_on_holiday'] ?? $evaluation['worked'] ?? false),
            'unworked_policy' => $evaluation['unworked_policy'] ?? null,
            'employment_type_allowed' => (bool) ($evaluation['employment_type_allowed'] ?? $evaluation['employment_type_match'] ?? false),
            'multiplier_loaded' => $evaluation['multiplier_loaded'] ?? $evaluation['multiplier'] ?? null,
            'component_code' => $evaluation['component_code'] ?? null,
            'amount' => $evaluation['amount'] ?? null,
            'line_item_created' => $lineItemCreated,
            'skip_reason' => $skipReason,
            'policy_found' => (bool) ($evaluation['policy_found'] ?? false),
            'multiplier' => $evaluation['multiplier'] ?? null,
            'multiplier_source' => $evaluation['multiplier_source'] ?? null,
            'should_create_holiday_pay' => (bool) ($evaluation['should_create_holiday_pay'] ?? false),
            'should_create_worked_holiday_pay' => (bool) ($evaluation['should_create_worked_holiday_pay'] ?? false),
            'should_create_unworked_holiday_pay' => (bool) ($evaluation['should_create_unworked_holiday_pay'] ?? false),
        ]);
    }

    /**
     * Per-holiday payslip lines (REGULAR_HOLIDAY_PAY / SPECIAL_HOLIDAY_PAY).
     *
     * @param  list<array<string, mixed>>  $holidayPremiumBreakdown
     * @return list<array<string, mixed>>
     */
    private function buildPerHolidayEarningLines(array $holidayPremiumBreakdown, float $dailyRate): array
    {
        $lines = [];
        foreach ($holidayPremiumBreakdown as $item) {
            if (! ($item['eligible'] ?? false)) {
                continue;
            }
            $amount = round((float) ($item['amount'] ?? 0), 2);
            if ($amount <= 0.0001) {
                continue;
            }

            $dateKey = (string) ($item['date'] ?? '');
            $holidayName = (string) ($item['holiday_name'] ?? 'Holiday');
            $normalizedType = $this->holidayEligibility->normalizeHolidayType($item['holiday_type'] ?? null);
            $rawComponentCode = trim((string) ($item['component_code'] ?? ''));
            $componentCode = $rawComponentCode !== ''
                ? $rawComponentCode
                : $this->holidayEligibility->holidayPayComponentCode(
                    $normalizedType,
                    ! (bool) ($item['worked'] ?? false),
                    (bool) ($item['is_rest_day'] ?? false)
                );
            $description = trim((string) ($item['description'] ?? ''));
            if ($description === '') {
                $description = $this->holidayEligibility->holidayPayDescription($componentCode, $holidayName);
            }
            $worked = (bool) ($item['worked'] ?? false);
            $hours = (float) ($item['hours'] ?? 0);
            $minutes = $hours > 0
                ? (int) round($hours * 60)
                : ($worked ? 0 : ($dailyRate > 0 ? 480 : 0));
            $multiplier = round((float) ($item['multiplier'] ?? 1.0), 2);
            $baseHourly = $dailyRate > 0 ? $dailyRate / 8.0 : null;
            // RH worked (non-RD): premium increment only. SH worked (non-RD): full statutory rate.
            // RHRD/SHRD/DHRD worked: full statutory rate on the holiday line.
            $lineHourly = $baseHourly;
            if ($worked && $baseHourly !== null && $multiplier > 1.00001) {
                if ($normalizedType === 'special' && ! (bool) ($item['is_rest_day'] ?? false)) {
                    $lineHourly = round($baseHourly * $multiplier, 4);
                } elseif ((bool) ($item['is_rest_day'] ?? false)) {
                    $lineHourly = round($baseHourly * $multiplier, 4);
                } else {
                    $lineHourly = round($baseHourly * max(0.0, $multiplier - 1.0), 4);
                }
            } elseif (! $worked && $baseHourly !== null && $multiplier > 0) {
                $lineHourly = round($baseHourly * $multiplier, 4);
            }

            $lines[] = [
                'key' => 'holiday:'.$dateKey.':'.($item['holiday_id'] ?? '0').':'.$componentCode,
                'component_code' => $componentCode,
                'label' => $description,
                'description' => $description,
                'amount' => $amount,
                'units' => $worked ? null : '1 day',
                'minutes_worked' => $minutes,
                'hourly_rate' => $lineHourly,
                'metadata' => [
                    'holiday_id' => $item['holiday_id'] ?? null,
                    'holiday_name' => $item['holiday_name'] ?? null,
                    'holiday_type' => $item['holiday_type'] ?? null,
                    'holiday_date' => $dateKey,
                    'worked' => (bool) ($item['worked'] ?? false),
                    'unworked' => ! (bool) ($item['worked'] ?? false),
                    'scope_match' => (bool) ($item['scope_match'] ?? true),
                    'coverage_behaviour' => $item['coverage_behaviour'] ?? null,
                    'qualified' => (bool) ($item['qualified'] ?? true),
                    'reason' => $item['reason'] ?? null,
                    'pay_type' => $item['pay_type'] ?? null,
                    'policy_source' => $item['policy_source'] ?? 'policy_settings_holiday_pay',
                    'multiplier_source' => $item['multiplier_source'] ?? 'policy_settings_multipliers',
                    'multiplier' => $item['multiplier'] ?? null,
                ],
            ];
        }

        return $lines;
    }
}
