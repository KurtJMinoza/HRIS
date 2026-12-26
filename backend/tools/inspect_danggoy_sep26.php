<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceCorrection;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use Carbon\Carbon;

$userId = 1791;
$date = '2026-09-26';
$tz = 'Asia/Manila';

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween(
        Carbon::parse($date, $tz)->startOfDay()->utc(),
        Carbon::parse($date, $tz)->endOfDay()->utc(),
    )
    ->orderBy('verified_at')
    ->get();

echo "Logs on {$date}:\n";
foreach ($logs as $log) {
    $manila = AttendanceLog::punchInstant($log)?->timezone($tz)->format('Y-m-d h:i:s A');
    echo "  id={$log->id} type={$log->type} manila={$manila} auth={$log->authentication_method}\n";
}

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $userId)
    ->whereDate('date', $date)
    ->first();
echo 'Summary: '.json_encode($summary?->only(['time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";

$corrections = AttendanceCorrection::query()->where('user_id', $userId)->whereDate('date', $date)->get();
foreach ($corrections as $c) {
    echo "Correction #{$c->id} status={$c->status} time_out=".($c->time_out?->timezone($tz)->format('h:i A') ?? 'null')."\n";
}
