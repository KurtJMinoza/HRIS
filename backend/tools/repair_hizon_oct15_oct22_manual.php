<?php

/**
 * Manual attendance for Hizon, Jessiechael Tresvalles (EMP-1652 / user 1652):
 * 2026-10-15 and 2026-10-22, 8:00 AM – 5:00 PM.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\ManualAttendanceService;
use Carbon\Carbon;

$userId = 1652;
$dates = ['2026-10-15', '2026-10-22'];
$tz = 'Asia/Manila';

$employee = User::query()->withoutGlobalScopes()->find($userId);
if (! $employee) {
    fwrite(STDERR, "Employee {$userId} not found.\n");
    exit(1);
}

$admin = User::query()->find(1648);
if (! $admin) {
    fwrite(STDERR, "Admin actor 1648 not found.\n");
    exit(1);
}

echo "Employee: {$employee->name} ({$employee->employee_code}, user id {$userId})\n";
echo 'Dates: '.implode(', ', $dates)." (08:00–17:00 {$tz})\n";

$service = app(ManualAttendanceService::class);

$result = $service->storeManyDates([
    'employee_id' => $userId,
    'dates' => $dates,
    'segments' => [['time_in' => '08:00', 'time_out' => '17:00']],
    'reason_code' => 'administrative_correction',
    'manual_remarks' => 'HR manual attendance — 8 AM to 5 PM',
    'conflict_action' => 'replace',
], $admin);

echo 'Saved: '.$result['saved']."\n";
echo 'Created IDs: '.json_encode($result['created_ids'])."\n";
if ($result['failed'] !== []) {
    echo 'Failed: '.json_encode($result['failed'], JSON_PRETTY_PRINT)."\n";
}

foreach ($dates as $date) {
    echo "\n=== {$date} ===\n";
    $summary = AttendanceDailySummary::query()
        ->where('employee_id', $userId)
        ->whereDate('date', $date)
        ->first();
    echo 'Summary: '.json_encode($summary?->only(['time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";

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
        echo "  Log id={$row->id} type={$row->type} manila={$t} auth={$row->authentication_method}\n";
    }
}

echo "\nDone.\n";
