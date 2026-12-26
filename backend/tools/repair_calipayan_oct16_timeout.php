<?php

/**
 * Remove clock_out only for Calipayan, Carmelo Ramos on 2026-10-16.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use Carbon\Carbon;

$date = '2026-10-16';
$tz = 'Asia/Manila';
$apply = in_array('--apply', $argv ?? [], true);

$user = User::query()
    ->withoutGlobalScopes()
    ->where('last_name', 'like', '%Calipayan%')
    ->where('first_name', 'like', '%Carmelo%')
    ->first();

if (! $user) {
    fwrite(STDERR, "Employee Calipayan, Carmelo Ramos not found.\n");
    exit(1);
}

$userId = (int) $user->id;
echo "User: {$user->name} (id={$userId}, code={$user->employee_code})\n";
echo ($apply ? "APPLY\n" : "DRY RUN (pass --apply to delete)\n");

$startUtc = Carbon::parse($date, $tz)->startOfDay()->utc();
$endUtc = Carbon::parse($date, $tz)->endOfDay()->utc();

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween($startUtc, $endUtc)
    ->orderBy('verified_at')
    ->get();

echo "Logs on {$date}:\n";
$outs = [];
foreach ($logs as $log) {
    $manila = AttendanceLog::punchInstant($log)?->copy()->timezone($tz);
    echo sprintf(
        "  id=%d type=%s manila=%s method=%s\n",
        $log->id,
        $log->type,
        $manila?->format('Y-m-d h:i:s A') ?? 'null',
        $log->authentication_method ?? $log->method ?? 'null'
    );
    if ($log->type === AttendanceLog::TYPE_CLOCK_OUT) {
        $outs[] = $log;
    }
}

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Current daily summary:\n";
echo $summary
    ? json_encode($summary->only(['id', 'date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n"
    : "  (none)\n";

if (count($outs) === 0) {
    fwrite(STDERR, "No clock_out found on {$date}.\n");
    exit(1);
}

if (! $apply) {
    echo 'Would delete '.count($outs)." clock_out log(s), then sync daily summary.\n";
    exit(0);
}

foreach ($outs as $log) {
    $manila = AttendanceLog::punchInstant($log)?->timezone($tz);
    echo "Deleting attendance_log id={$log->id} (clock_out ".$manila?->format('Y-m-d h:i:s A')." {$tz})\n";
    $log->delete();
}

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Synced daily summary:\n";
echo $summary
    ? json_encode($summary->only(['id', 'date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n"
    : "  (none)\n";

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
