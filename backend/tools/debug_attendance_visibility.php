<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceLog;
use App\Models\User;
use App\Http\Controllers\Admin\AttendanceMonitoringController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

$tz = config('attendance.timezone', 'Asia/Manila');
$today = Carbon::now($tz)->toDateString();

$recent = AttendanceLog::query()
    ->with('user:id,first_name,last_name,employee_code')
    ->orderByDesc('id')
    ->limit(15)
    ->get(['id', 'user_id', 'type', 'verified_at', 'created_at', 'authentication_method']);

echo "Recent punches:\n";
foreach ($recent as $log) {
    $instant = AttendanceLog::punchInstant($log);
    echo sprintf(
        "#%d %s %s %s verified=%s created=%s punch_date=%s\n",
        $log->id,
        $log->user?->display_name ?? $log->user_id,
        $log->type,
        $log->authentication_method,
        $log->verified_at?->toDateTimeString() ?? 'null',
        $log->created_at?->toDateTimeString() ?? 'null',
        $instant?->copy()->timezone($tz)->toDateString() ?? 'null',
    );
}

$problem = AttendanceLog::query()
    ->whereDate('created_at', '>=', Carbon::now($tz)->subDays(3)->toDateString())
    ->whereNull('verified_at')
    ->count();

echo "\nLogs last 3 days with null verified_at: {$problem}\n";
