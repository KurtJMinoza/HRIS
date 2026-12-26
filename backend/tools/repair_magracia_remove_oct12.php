<?php

/**
 * Remove Oct 12, 2026 attendance for Magracia, Girly Arizala (EMP-1717 / user 1717).
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\PayrollDailyRecordSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1717;
$date = '2026-10-12';
$correctionId = 2678;
$tz = 'Asia/Manila';

$user = User::query()->withoutGlobalScopes()->find($userId);
if (! $user) {
    fwrite(STDERR, "User {$userId} not found.\n");
    exit(1);
}

echo "Employee: {$user->name} (user id {$userId})\n";
echo "Removing attendance for {$date}\n";

DB::transaction(function () use ($userId, $date, $correctionId, $tz) {
    $rangeStart = Carbon::parse($date, $tz)->startOfDay()->utc();
    $rangeEnd = Carbon::parse($date, $tz)->endOfDay()->utc();

    $logs = AttendanceLog::query()
        ->where('user_id', $userId)
        ->where(function ($q) use ($rangeStart, $rangeEnd) {
            $q->whereEffectiveStampBetween($rangeStart, $rangeEnd)
                ->orWhereBetween('created_at', [$rangeStart, $rangeEnd]);
        })
        ->get();

    foreach ($logs as $log) {
        $t = AttendanceLog::punchInstant($log)?->timezone($tz)->format('Y-m-d h:i:s A');
        echo "Deleting log id={$log->id} type={$log->type} manila={$t}\n";
        $log->delete();
    }

    $correction = AttendanceCorrection::query()->whereKey($correctionId)->where('user_id', $userId)->first();
    if ($correction) {
        echo "Deleting correction id={$correction->id} status={$correction->status}\n";
        $correction->delete();
    } else {
        echo "Correction {$correctionId} not found (may already be removed).\n";
    }

    AttendanceCorrection::query()
        ->where('user_id', $userId)
        ->whereDate('date', $date)
        ->each(function (AttendanceCorrection $row) {
            echo "Deleting extra correction id={$row->id}\n";
            $row->delete();
        });
});

SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

$user = User::query()->find($userId);
if ($user) {
    app(PayrollDailyRecordSyncService::class)->syncDayForUser($user, $date);
}

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();

echo "\nDaily summary after cleanup:\n";
if (! $summary) {
    echo "  (no summary row)\n";
} else {
    echo json_encode($summary->only([
        'date', 'time_in', 'time_out', 'status', 'presence_label', 'total_hours', 'has_correction',
    ]), JSON_PRETTY_PRINT)."\n";
}

$remainingLogs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->count();

echo "Remaining logs on {$date}: {$remainingLogs}\n";
echo "Done.\n";
