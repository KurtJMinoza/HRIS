<?php

/**
 * Remove erroneous clock_out for Mahusay, Lovely Jane on 2026-09-25 07:30 AM only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use Carbon\Carbon;

$userId = 1843;
$date = '2026-09-25';
$tz = 'Asia/Manila';
$logId = 49666;

$log = AttendanceLog::query()->whereKey($logId)->where('user_id', $userId)->first();
if (! $log) {
    fwrite(STDERR, "Attendance log {$logId} not found for user {$userId}.\n");
    exit(1);
}

if ($log->type !== AttendanceLog::TYPE_CLOCK_OUT) {
    fwrite(STDERR, "Log {$logId} is type={$log->type}, expected clock_out.\n");
    exit(1);
}

$instant = AttendanceLog::punchInstant($log);
$manila = $instant?->copy()->timezone($tz);
if (! $manila || $manila->toDateString() !== $date || $manila->format('H:i') !== '07:30') {
    fwrite(STDERR, "Safety check failed: log {$logId} manila time is ".$manila?->format('Y-m-d H:i:s A')."\n");
    exit(1);
}

echo "Deleting attendance_log id={$logId} (clock_out {$manila->format('Y-m-d h:i:s A')} {$tz})\n";
$log->delete();

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Synced daily summary:\n";
if ($summary) {
    echo json_encode($summary->only(['id', 'date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";
} else {
    echo "  (no summary row)\n";
}

$remaining = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->orderBy('verified_at')
    ->get(['id', 'type', 'verified_at']);

echo "Remaining logs on {$date}:\n";
foreach ($remaining as $row) {
    $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$row->id} type={$row->type} manila={$t}\n";
}

echo "Done.\n";
