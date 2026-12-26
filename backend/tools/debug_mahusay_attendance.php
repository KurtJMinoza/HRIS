<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceCorrection;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use Carbon\Carbon;

$userId = 1843;
$tz = 'Asia/Manila';
$date = '2026-09-25';
$startUtc = Carbon::parse($date, $tz)->startOfDay()->utc();
$endUtc = Carbon::parse($date, $tz)->endOfDay()->utc();

$user = User::query()->find($userId);
echo "User: {$user->display_name} (id={$userId})\n\n";

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween($startUtc, $endUtc)
    ->orderBy('verified_at')
    ->orderBy('created_at')
    ->get();

echo "Attendance logs on {$date} ({$tz}):\n";
foreach ($logs as $log) {
    $instant = AttendanceLog::punchInstant($log);
    $manila = $instant?->copy()->timezone($tz)->format('Y-m-d H:i:s A');
    echo sprintf(
        "  id=%d type=%s verified_at=%s created_at=%s manila=%s method=%s\n",
        $log->id,
        $log->type,
        $log->verified_at,
        $log->created_at,
        $manila ?? 'null',
        $log->authentication_method ?? $log->method ?? 'null',
    );
}

$summary = AttendanceDailySummary::query()
    ->where('user_id', $userId)
    ->whereDate('attendance_date', $date)
    ->first();

echo "\nDaily summary:\n";
echo $summary ? json_encode($summary->only([
    'id', 'attendance_date', 'clock_in', 'clock_out', 'time_in', 'time_out', 'status',
]), JSON_PRETTY_PRINT) . "\n" : "  none\n";

$corrections = AttendanceCorrection::query()
    ->where('user_id', $userId)
    ->whereDate('affected_date', $date)
    ->get();

echo "\nCorrections:\n";
foreach ($corrections as $c) {
    echo sprintf(
        "  id=%d status=%s time_in=%s time_out=%s\n",
        $c->id,
        $c->status,
        $c->time_in,
        $c->time_out,
    );
}
