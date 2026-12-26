<?php

/**
 * Robina, Mark (EMP-1671 / user 1671) ? Wed 2026-11-18 (Manila).
 * Target: clock_in 07:30 AM, clock_out 07:33 PM.
 *
 * Existing: one face-recognized punch at 07:30 AM stored as clock_out (log 62048).
 * Fix: that face punch becomes the clock_in (face evidence kept), and a new
 * admin-manual clock_out at 07:33 PM is added.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\OvertimeService;
use App\Services\PayrollDailyRecordSyncService;
use App\Services\PayrollPeriodMutationGuard;
use App\Services\PayslipService;
use App\Support\AttendanceCorrectionModuleCache;
use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Services\AdminAttendanceCacheService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1671;
$dateKey = '2026-11-18';
$tz = 'Asia/Manila';
$faceLogId = 62048;
$timeInUtc = Carbon::parse("{$dateKey} 07:30:00", $tz)->utc();
$timeOutUtc = Carbon::parse("{$dateKey} 19:33:00", $tz)->utc();

$employee = User::query()->withoutGlobalScopes()->findOrFail($userId);
$admin = User::query()->findOrFail(1648);

// 1. Preconditions: the only log is the face clock_out at 07:30 AM Manila.
$face = AttendanceLog::query()->findOrFail($faceLogId);
if ((int) $face->user_id !== $userId || $face->type !== AttendanceLog::TYPE_CLOCK_OUT
    || $face->verified_at?->utc()->format('Y-m-d H:i') !== $timeInUtc->format('Y-m-d H:i')) {
    fwrite(STDERR, "Log {$faceLogId} does not match expected state. Aborting.\n");
    exit(1);
}
$windowLogs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereBetween('verified_at', [Carbon::parse($dateKey, $tz)->startOfDay()->utc(), Carbon::parse($dateKey, $tz)->endOfDay()->utc()])
    ->count();
if ($windowLogs !== 1) {
    fwrite(STDERR, "Expected 1 log on {$dateKey}, found {$windowLogs}. Aborting.\n");
    exit(1);
}

// 2. Payroll lock check (same guard the manual attendance service uses).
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

// 3. Apply in one transaction.
DB::transaction(function () use ($face, $employee, $admin, $timeOutUtc, $userId) {
    // Overtime fields were computed for the old clock_out; clear them so they are recalculated.
    $face->forceFill([
        'type' => AttendanceLog::TYPE_CLOCK_IN,
        'time_in_clicked_at' => $face->verified_at,
        'time_out_clicked_at' => null,
        'overtime_hours' => null,
        'night_hours' => null,
        'premium_type' => null,
        'calculated_pay_factor' => null,
    ])->save();

    AttendanceLog::query()->create([
        'user_id' => $userId,
        'type' => AttendanceLog::TYPE_CLOCK_OUT,
        'verified_at' => $timeOutUtc,
        'time_out_clicked_at' => $timeOutUtc,
        'server_received_at' => now(),
        'validation_completed_at' => now(),
        'processing_delay_seconds' => 0,
        'authentication_method' => AttendanceLog::AUTH_METHOD_ADMIN_MANUAL,
    ]);
});

// 4. Downstream sync, mirroring ManualAttendanceService::afterMutation.
app(OvertimeService::class)->syncActualClockOutToFiledOvertime($employee, $dateKey, $timeOutUtc, $admin);
SyncAttendanceDailySummaryJob::dispatchSync($userId, $dateKey);
app(PayrollDailyRecordSyncService::class)->syncDayForUser($employee, $dateKey);
app(\App\Services\PayslipService::class)->refreshDraftPayslipsCoveringDates($employee, [$dateKey]);
AdminAttendanceCacheService::invalidateAffected($userId, $dateKey, (int) ($employee->company_id ?? 0) ?: null, (int) ($employee->branch_id ?? 0) ?: null);

// 5. Verify.
echo "Logs on {$dateKey} (Manila):\n";
foreach (AttendanceLog::query()->where('user_id', $userId)
    ->whereBetween('verified_at', [Carbon::parse($dateKey, $tz)->startOfDay()->utc(), Carbon::parse($dateKey, $tz)->endOfDay()->utc()])
    ->orderBy('verified_at')->get() as $row) {
    echo "  id={$row->id} type={$row->type} manila=".$row->verified_at->timezone($tz)->format('Y-m-d h:i:s A')." auth={$row->authentication_method}\n";
}
$summary = AttendanceDailySummary::query()->where('employee_id', $userId)->whereDate('date', $dateKey)->first();
echo 'Summary: '.json_encode($summary?->only(['time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";
echo "Done.\n";

