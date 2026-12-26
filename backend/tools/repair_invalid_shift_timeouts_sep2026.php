<?php

/**
 * Fix invalid-shift time-outs (AM → PM) for Bernadez and Jabana, Sep 11/16/17 2026.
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

$tz = 'Asia/Manila';

/** @var list<array{user_id:int,date:string,time_out_local:string,label:string}> */
$fixes = [
    [
        'user_id' => 1731,
        'date' => '2026-09-11',
        'time_out_local' => '2026-09-11 17:00:00',
        'label' => 'Bernadez, Vernejel Contreras — Sep 11: 5:00 AM → 5:00 PM',
    ],
    [
        'user_id' => 1758,
        'date' => '2026-09-16',
        'time_out_local' => '2026-09-16 17:00:00',
        'label' => 'Jabana, Joseph Durana — Sep 16: 5:00 AM → 5:00 PM',
    ],
    [
        'user_id' => 1758,
        'date' => '2026-09-17',
        'time_out_local' => '2026-09-17 14:40:00',
        'label' => 'Jabana, Joseph Durana — Sep 17: 2:40 AM → 2:40 PM',
    ],
];

function inspectCase(int $userId, string $date, string $tz): void
{
    $summary = AttendanceDailySummary::query()
        ->where('employee_id', $userId)
        ->whereDate('date', $date)
        ->first();

    echo "  Summary: ".json_encode($summary?->only([
        'time_in', 'time_out', 'status', 'total_hours', 'presence_label',
    ]))."\n";

    $corrections = AttendanceCorrection::query()
        ->where('user_id', $userId)
        ->whereDate('date', $date)
        ->orderBy('id')
        ->get();

    foreach ($corrections as $correction) {
        echo '  Correction #'.$correction->id
            .' status='.$correction->status
            .' issue='.$correction->issue_kind
            .' time_out='.($correction->time_out?->copy()->timezone($tz)->format('Y-m-d h:i A') ?? 'null')
            ."\n";
    }

    $logs = AttendanceLog::query()
        ->where('user_id', $userId)
        ->whereEffectiveStampBetween(
            Carbon::parse($date, $tz)->startOfDay()->utc(),
            Carbon::parse($date, $tz)->endOfDay()->utc(),
        )
        ->orderBy('verified_at')
        ->get();

    foreach ($logs as $log) {
        $manila = AttendanceLog::punchInstant($log)?->copy()->timezone($tz)->format('Y-m-d h:i:s A');
        echo "  Log #{$log->id} {$log->type} manila={$manila} auth={$log->authentication_method}\n";
    }
}

function applyFix(array $fix, string $tz): void
{
    $userId = (int) $fix['user_id'];
    $date = $fix['date'];
    $targetOutUtc = Carbon::parse($fix['time_out_local'], $tz)->utc();

    $user = User::query()->find($userId);
    if (! $user) {
        throw new RuntimeException("User {$userId} not found.");
    }

    $correction = AttendanceCorrection::query()
        ->where('user_id', $userId)
        ->whereDate('date', $date)
        ->where('status', 'approved')
        ->orderByDesc('id')
        ->first();

    if (! $correction) {
        throw new RuntimeException("No approved correction found for user {$userId} on {$date}.");
    }

    $previousOut = $correction->time_out?->copy();

    DB::transaction(function () use ($correction, $targetOutUtc, $user, $date, $tz, $previousOut): void {
        $correction->forceFill(['time_out' => $targetOutUtc])->save();

        $syncActor = User::query()->find((int) (
            $correction->attendance_logs_synced_by
            ?? $correction->final_approved_by
            ?? $correction->approved_by
            ?? 1648
        )) ?? $user;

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

        echo '  Correction #'.$correction->id.' time_out: '
            .($previousOut?->copy()->timezone($tz)->format('h:i A') ?? 'null')
            .' → '
            .$targetOutUtc->copy()->timezone($tz)->format('h:i A')."\n";
    });

    SyncAttendanceDailySummaryJob::dispatchSync($userId, $date);

    $summary = AttendanceDailySummary::query()
        ->where('employee_id', $userId)
        ->whereDate('date', $date)
        ->first();

    echo '  Updated summary: '.json_encode($summary?->only([
        'time_in', 'time_out', 'status', 'total_hours', 'presence_label', 'presence_issue',
    ]))."\n";
}

foreach ($fixes as $fix) {
    echo "\n{$fix['label']}\n";
    echo "Before:\n";
    inspectCase((int) $fix['user_id'], $fix['date'], $tz);

    try {
        applyFix($fix, $tz);
        echo "After:\n";
        inspectCase((int) $fix['user_id'], $fix['date'], $tz);
    } catch (Throwable $e) {
        fwrite(STDERR, '  ERROR: '.$e->getMessage()."\n");
    }
}

echo "\nDone.\n";
