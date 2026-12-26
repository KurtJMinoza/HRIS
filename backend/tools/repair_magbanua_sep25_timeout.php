<?php

/**
 * Remove clock_out for Magbanua, Edmund Narvaza on 2026-09-25 ~12:02 PM only.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use Carbon\Carbon;

$date = '2026-09-25';
$tz = 'Asia/Manila';
$targetTime = '12:02';

$user = User::query()
    ->where('last_name', 'like', '%Magbanua%')
    ->where('first_name', 'like', '%Edmund%')
    ->first();

if (! $user) {
    $user = User::query()
        ->where('last_name', 'Magbanua')
        ->where('first_name', 'Edmund')
        ->first();
}

if (! $user) {
    fwrite(STDERR, "Employee Magbanua, Edmund Narvaza not found.\n");
    exit(1);
}

$userId = (int) $user->id;
echo "User: {$user->display_name} (id={$userId})\n";

$startUtc = Carbon::parse($date, $tz)->startOfDay()->utc();
$endUtc = Carbon::parse($date, $tz)->endOfDay()->utc();

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->where('type', AttendanceLog::TYPE_CLOCK_OUT)
    ->whereEffectiveStampBetween($startUtc, $endUtc)
    ->orderBy('verified_at')
    ->get();

echo "Clock-out logs on {$date}:\n";
$candidates = [];
foreach ($logs as $log) {
    $manila = AttendanceLog::punchInstant($log)?->copy()->timezone($tz);
    $line = sprintf(
        '  id=%d manila=%s method=%s',
        $log->id,
        $manila?->format('Y-m-d h:i:s A') ?? 'null',
        $log->authentication_method ?? $log->method ?? 'null',
    );
    echo $line . "\n";
    if ($manila && $manila->toDateString() === $date && $manila->format('H:i') === $targetTime) {
        $candidates[] = $log;
    }
}

if (count($candidates) !== 1) {
    fwrite(STDERR, 'Expected exactly one clock_out at 12:02 PM, found ' . count($candidates) . ".\n");
    exit(1);
}

$log = $candidates[0];
$manila = AttendanceLog::punchInstant($log)->timezone($tz);
echo "Deleting attendance_log id={$log->id} (clock_out {$manila->format('Y-m-d h:i:s A')} {$tz})\n";
$log->delete();

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Synced daily summary:\n";
echo $summary
    ? json_encode($summary->only(['id', 'date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT) . "\n"
    : "  (no summary row)\n";

$remaining = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween($startUtc, $endUtc)
    ->orderBy('verified_at')
    ->get(['id', 'type', 'verified_at']);

echo "Remaining logs on {$date}:\n";
foreach ($remaining as $row) {
    $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$row->id} type={$row->type} manila={$t}\n";
}

echo "Done.\n";
