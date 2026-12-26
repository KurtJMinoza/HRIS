<?php

/**
 * Add missing clock_in for Minoza, Kurt Jerelle on 2026-10-31 at 8:05 AM.
 * Preserves existing face-recognition clock_out at ~5:00 PM.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\PayrollDailyRecordSyncService;
use App\Services\PresenceFilingAttendanceLogSyncService;
use Carbon\Carbon;

$userId = 1806;
$date = '2026-10-31';
$tz = 'Asia/Manila';
$targetTimeInLocal = '2026-10-31 08:05:00';
$faceClockOutLogId = 58383;

$user = User::query()->withoutGlobalScopes()->find($userId);
if (! $user) {
    fwrite(STDERR, "User {$userId} not found.\n");
    exit(1);
}

$timeInUtc = Carbon::parse($targetTimeInLocal, $tz)->utc();
$syncActor = User::query()->find(1648) ?? $user;

echo "Employee: {$user->name} (user id {$userId})\n";
echo "Date: {$date}\n";
echo 'Adding clock_in (Manila): '.$timeInUtc->copy()->timezone($tz)->format('Y-m-d h:i:s A')."\n";

$syncResult = app(PresenceFilingAttendanceLogSyncService::class)->syncApprovedCorrectionToLogs(
    $user,
    $date,
    $timeInUtc,
    null,
    $syncActor,
    null,
    'Admin HR',
    'missing_in',
    null,
    false,
    AttendanceLog::AUTH_METHOD_ADMIN_MANUAL,
);

echo 'Applied time_in (Manila): '.($syncResult['applied_time_in']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";
echo 'Preserved time_out (Manila): '.($syncResult['applied_time_out']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";

// Restore original auth on untouched face-recognition clock_out.
AttendanceLog::query()
    ->whereKey($faceClockOutLogId)
    ->where('type', AttendanceLog::TYPE_CLOCK_OUT)
    ->update(['authentication_method' => AttendanceLog::AUTH_METHOD_FACE]);

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);
app(PayrollDailyRecordSyncService::class)->syncDayForUser($user, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Daily summary:\n";
echo json_encode($summary?->only(['date', 'time_in', 'time_out', 'status', 'presence_label', 'total_hours', 'late_minutes']), JSON_PRETTY_PRINT)."\n";

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->orderBy('verified_at')
    ->get(['id', 'type', 'verified_at', 'created_at', 'authentication_method']);

echo "Logs on {$date}:\n";
foreach ($logs as $row) {
    $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$row->id} type={$row->type} manila={$t} auth={$row->authentication_method}\n";
}

echo "Done.\n";
