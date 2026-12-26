<?php

/**
 * Jabana, Joseph Durana — Sep 17, 2026: fix clock_out 2:40 AM → 2:40 PM.
 * Pending correction exists; update log + correction then sync summary.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use Carbon\Carbon;

$userId = 1758;
$date = '2026-09-17';
$tz = 'Asia/Manila';
$logId = 47952;
$correctionId = 2354;
$targetOutUtc = Carbon::parse('2026-09-17 14:40:00', $tz)->utc();

$log = AttendanceLog::query()->whereKey($logId)->where('user_id', $userId)->first();
if (! $log || $log->type !== AttendanceLog::TYPE_CLOCK_OUT) {
    fwrite(STDERR, "Clock-out log {$logId} not found.\n");
    exit(1);
}

$before = AttendanceLog::punchInstant($log)?->copy()->timezone($tz)->format('Y-m-d h:i:s A');
echo "Updating log #{$logId}: {$before} → ".$targetOutUtc->copy()->timezone($tz)->format('Y-m-d h:i:s A')."\n";

$log->forceFill([
    'verified_at' => $targetOutUtc,
    'created_at' => $targetOutUtc,
])->save();

$correction = AttendanceCorrection::query()->whereKey($correctionId)->where('user_id', $userId)->first();
if ($correction) {
    $correction->forceFill(['time_out' => $targetOutUtc])->save();
    echo "Updated pending correction #{$correctionId} time_out to 2:40 PM\n";
}

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo 'Summary: '.json_encode($summary?->only([
    'time_in', 'time_out', 'status', 'total_hours', 'presence_label', 'presence_issue',
]), JSON_PRETTY_PRINT)."\n";

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->orderBy('verified_at')
    ->get();

echo "Logs on {$date}:\n";
foreach ($logs as $row) {
    $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$row->id} type={$row->type} manila={$t}\n";
}

echo "Done.\n";
