<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use Carbon\Carbon;

$userId = 1696;
$tz = 'Asia/Manila';

foreach (['2026-10-14', '2026-10-17'] as $date) {
    echo "=== {$date} ===\n";
    $summary = AttendanceDailySummary::query()
        ->where('employee_id', $userId)
        ->whereDate('date', $date)
        ->first();
    if ($summary) {
        echo json_encode($summary->only(['date', 'time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";
    } else {
        echo "No summary\n";
    }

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
