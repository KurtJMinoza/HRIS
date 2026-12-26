<?php

/**
 * Mangolayon, Lynneth Bautista (user 1696):
 * - 2026-10-14: add missing clock_in at 7:56 AM only.
 * - 2026-10-17: add missing clock_out at 6:15 PM.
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

$userId = 1696;
$clockOutLogIdOct14 = 54470;
$clockInLogIdOct17 = 55048;
$tz = 'Asia/Manila';

$user = User::query()->withoutGlobalScopes()->find($userId);
if (! $user) {
    fwrite(STDERR, "User {$userId} not found.\n");
    exit(1);
}

$syncActor = User::query()->find(1648) ?? $user;
$syncService = app(PresenceFilingAttendanceLogSyncService::class);
$payrollSync = app(PayrollDailyRecordSyncService::class);

echo "Employee: {$user->name} (user id {$userId})\n\n";

// --- Oct 14: time-in only at 7:56 AM (remove erroneous timeout clock_out) ---
$dateOct14 = '2026-10-14';
$timeInUtc = Carbon::parse('2026-10-14 07:56:00', $tz)->utc();

echo "=== {$dateOct14}: time-in only at 7:56 AM ===\n";

$erroneousOut = AttendanceLog::query()->find($clockOutLogIdOct14);
if ($erroneousOut && $erroneousOut->type === AttendanceLog::TYPE_CLOCK_OUT) {
    $outManila = AttendanceLog::punchInstant($erroneousOut)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "Removing erroneous clock_out id={$clockOutLogIdOct14} ({$outManila})\n";
    $erroneousOut->delete();
}

echo 'Adding clock_in (Manila): '.$timeInUtc->copy()->timezone($tz)->format('Y-m-d h:i:s A')."\n";

$syncResult14 = $syncService->syncApprovedCorrectionToLogs(
    $user,
    $dateOct14,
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

echo 'Applied time_in (Manila): '.($syncResult14['applied_time_in']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";
echo 'Time_out (Manila): '.($syncResult14['applied_time_out']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";

SyncAttendanceDailySummaryJob::dispatchSync($userId, $dateOct14);
$payrollSync->syncDayForUser($user, $dateOct14);

$summary14 = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $dateOct14)
    ->first();

echo "Daily summary:\n";
echo json_encode($summary14?->only(['date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";

// --- Oct 17: missing clock_out at 6:15 PM ---
$dateOct17 = '2026-10-17';
$timeOutUtc = Carbon::parse('2026-10-17 18:15:00', $tz)->utc();

echo "\n=== {$dateOct17}: adding clock_out ===\n";
echo 'Target (Manila): '.$timeOutUtc->copy()->timezone($tz)->format('Y-m-d h:i:s A')."\n";

$syncResult17 = $syncService->syncApprovedCorrectionToLogs(
    $user,
    $dateOct17,
    null,
    $timeOutUtc,
    $syncActor,
    null,
    'Admin HR',
    'missing_out',
    null,
    false,
    AttendanceLog::AUTH_METHOD_ADMIN_MANUAL,
);

echo 'Preserved time_in (Manila): '.($syncResult17['applied_time_in']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";
echo 'Applied time_out (Manila): '.($syncResult17['applied_time_out']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";

AttendanceLog::query()
    ->whereKey($clockInLogIdOct17)
    ->where('type', AttendanceLog::TYPE_CLOCK_IN)
    ->update(['authentication_method' => AttendanceLog::AUTH_METHOD_FACE]);

SyncAttendanceDailySummaryJob::dispatchSync($userId, $dateOct17);
$payrollSync->syncDayForUser($user, $dateOct17);

$summary17 = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $dateOct17)
    ->first();

echo "Daily summary:\n";
echo json_encode($summary17?->only(['date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";

foreach ([$dateOct14, $dateOct17] as $date) {
    echo "\nLogs on {$date}:\n";
    $logs = AttendanceLog::query()
        ->where('user_id', $userId)
        ->whereEffectiveStampBetween(
            Carbon::parse($date, $tz)->startOfDay()->utc(),
            Carbon::parse($date, $tz)->endOfDay()->utc(),
        )
        ->orderBy('verified_at')
        ->get(['id', 'type', 'verified_at', 'authentication_method']);

    foreach ($logs as $row) {
        $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
        echo "  id={$row->id} type={$row->type} manila={$t} auth={$row->authentication_method}\n";
    }
}

echo "\nDone.\n";
