<?php

/**
 * Fix Custodio, Rodolfo Vicente — Sep 14, 2026 clock out: 4:00 AM → 4:00 PM.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\PresenceFilingAttendanceLogSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1738;
$correctionId = 2333;
$date = '2026-09-14';
$tz = 'Asia/Manila';
$targetTimeOutLocal = '2026-09-14 16:00:00';

$user = User::query()->find($userId);
$correction = AttendanceCorrection::query()->whereKey($correctionId)->where('user_id', $userId)->first();

if (! $user || ! $correction) {
    fwrite(STDERR, "User {$userId} or correction {$correctionId} not found.\n");
    exit(1);
}

$targetOutUtc = Carbon::parse($targetTimeOutLocal, $tz)->utc();
$previousOut = $correction->time_out?->copy();

echo "Employee: {$user->name} (user id {$userId})\n";
echo "Date: {$date}\n";
echo 'Previous correction time_out (Manila): '.($previousOut?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";
echo 'New correction time_out (Manila): '.$targetOutUtc->copy()->timezone($tz)->format('Y-m-d h:i:s A')."\n";

DB::transaction(function () use ($correction, $targetOutUtc, $user, $date, $tz): void {
    $correction->forceFill(['time_out' => $targetOutUtc])->save();

    $syncActor = User::query()->find((int) ($correction->attendance_logs_synced_by ?? $correction->final_approved_by ?? 1648))
        ?? $user;

    $syncResult = app(PresenceFilingAttendanceLogSyncService::class)->syncApprovedCorrectionToLogs(
        $user,
        $date,
        null,
        $targetOutUtc,
        $syncActor,
        (int) $correction->id,
        'Admin HR',
        $correction->resolvedIssueKind(),
        null,
        false,
    );

    $correction->forceFill([
        'is_incomplete_record' => ! ($syncResult['applied_time_in'] && $syncResult['applied_time_out']),
        'attendance_logs_synced_at' => now(),
        'attendance_logs_synced_by' => $syncActor->id,
    ])->save();

    echo 'Sync applied_time_out (Manila): '.($syncResult['applied_time_out']?->copy()->timezone($tz)->format('Y-m-d h:i:s A') ?? 'null')."\n";
});

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "Daily summary:\n";
echo json_encode($summary?->only(['date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->orderBy('verified_at')
    ->get(['id', 'type', 'verified_at', 'authentication_method']);

echo "Logs on {$date}:\n";
foreach ($logs as $row) {
    $t = AttendanceLog::punchInstant($row)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$row->id} type={$row->type} manila={$t} auth={$row->authentication_method}\n";
}

echo "Done.\n";
