<?php

/**
 * Bernabe, Neziah Dizon (EMP-001830 / user 1830) — Fri 2026-11-13 (Manila).
 * Change clock_in from 08:09 AM to 07:59 AM. Keep face evidence and clock_out.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\AdminAttendanceCacheService;
use App\Services\OvertimeService;
use App\Services\PayrollDailyRecordSyncService;
use App\Services\PayrollPeriodMutationGuard;
use App\Services\PayslipService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1830;
$dateKey = '2026-11-13';
$tz = 'Asia/Manila';
$clockInLogId = 61193;
$targetInUtc = Carbon::parse("{$dateKey} 07:59:00", $tz)->utc();
$expectedOldInUtcMinute = Carbon::parse("{$dateKey} 08:09:00", $tz)->utc()->format('Y-m-d H:i');

$employee = User::query()->withoutGlobalScopes()->findOrFail($userId);
$admin = User::query()->findOrFail(1648);

$log = AttendanceLog::query()->findOrFail($clockInLogId);
if ((int) $log->user_id !== $userId
    || $log->type !== AttendanceLog::TYPE_CLOCK_IN
    || $log->verified_at?->utc()->format('Y-m-d H:i') !== $expectedOldInUtcMinute) {
    fwrite(STDERR, "Log {$clockInLogId} does not match expected 08:09 AM clock_in. Aborting.\n");
    exit(1);
}

try {
    app(PayrollPeriodMutationGuard::class)->assertMutableForUserWindow(
        $userId,
        Carbon::parse($dateKey, $tz)->startOfDay(),
        Carbon::parse($dateKey, $tz)->startOfDay(),
    );
} catch (\Throwable $e) {
    fwrite(STDERR, 'Payroll lock: '.$e->getMessage()."\n");
    exit(1);
}

DB::transaction(function () use ($log, $targetInUtc) {
    $log->forceFill([
        'verified_at' => $targetInUtc,
        'time_in_clicked_at' => $targetInUtc,
        // Keep face auth / location / scores. Clear OT fields so downstream can recompute from the day pair.
        'overtime_hours' => null,
        'night_hours' => null,
        'premium_type' => null,
        'calculated_pay_factor' => null,
    ])->save();
});

$clockOut = AttendanceLog::query()
    ->where('user_id', $userId)
    ->where('type', AttendanceLog::TYPE_CLOCK_OUT)
    ->whereBetween('verified_at', [
        Carbon::parse($dateKey, $tz)->startOfDay()->utc(),
        Carbon::parse($dateKey, $tz)->endOfDay()->utc(),
    ])
    ->orderBy('verified_at')
    ->first();

app(OvertimeService::class)->syncActualClockOutToFiledOvertime($employee, $dateKey, $clockOut?->verified_at, $admin);
SyncAttendanceDailySummaryJob::dispatchSync($userId, $dateKey);
app(PayrollDailyRecordSyncService::class)->syncDayForUser($employee, $dateKey);
app(PayslipService::class)->refreshDraftPayslipsCoveringDates($employee, [$dateKey]);
AdminAttendanceCacheService::invalidateAffected(
    $userId,
    $dateKey,
    (int) ($employee->company_id ?? 0) ?: null,
    (int) ($employee->branch_id ?? 0) ?: null,
);

echo "Logs on {$dateKey} (Manila):\n";
foreach (AttendanceLog::query()->where('user_id', $userId)
    ->whereBetween('verified_at', [
        Carbon::parse($dateKey, $tz)->startOfDay()->utc(),
        Carbon::parse($dateKey, $tz)->endOfDay()->utc(),
    ])->orderBy('verified_at')->get() as $row) {
    echo "  id={$row->id} type={$row->type} manila=".$row->verified_at->timezone($tz)->format('Y-m-d h:i:s A')." auth={$row->authentication_method}\n";
}
$summary = AttendanceDailySummary::query()->where('employee_id', $userId)->whereDate('date', $dateKey)->first();
echo 'Summary: '.json_encode($summary?->only(['time_in', 'time_out', 'status', 'total_hours', 'late_minutes']), JSON_PRETTY_PRINT)."\n";
echo "Done.\n";
