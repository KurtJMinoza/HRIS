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
$missingIds = [1670, 1702, 1688, 1782, 1770]; // Reyes, Zaspa, Sembrano, Tumbagahan, Petras

$admin = User::query()->where('role', 'admin')->where('is_active', true)->first();
$controller = app(AttendanceMonitoringController::class);

foreach ($missingIds as $userId) {
    $user = User::find($userId);
    echo "\n=== User #{$userId} {$user?->display_name} ===\n";
    echo "active={$user?->is_active} exclude_attendance=".($user?->exclude_from_attendance ? 'yes' : 'no');
    echo " company_id={$user?->company_id} dept={$user?->department_id}\n";

    $inScope = User::query()->attendanceEmployees()->active()->whereKey($userId)->exists();
    echo "in attendanceEmployees scope: ".($inScope ? 'yes' : 'NO')."\n";

    $logs = AttendanceLog::query()->where('user_id', $userId)
        ->whereEffectiveStampBetween(
            Carbon::parse($today, $tz)->startOfDay()->timezone('UTC'),
            Carbon::parse($today, $tz)->endOfDay()->timezone('UTC'),
        )->get(['id', 'type', 'verified_at', 'created_at']);
    echo "logs today: ".$logs->count()."\n";
    foreach ($logs as $log) {
        echo "  #{$log->id} {$log->type} ".AttendanceLog::punchInstant($log)?->timezone($tz)->format('H:i:s')."\n";
    }

    $request = Request::create('/api/admin/attendance', 'GET', [
        'from_date' => $today,
        'to_date' => $today,
        'employee_id' => $userId,
        'per_page' => 25,
    ]);
    $request->setUserResolver(fn () => $admin);
    $response = $controller->index($request);
    $data = json_decode($response->getContent(), true);
    $row = $data['rows'][0] ?? null;
    if ($row) {
        echo "monitoring row: in=".($row['formatted_time_in'] ?? '-')." out=".($row['formatted_time_out'] ?? '-')." status=".($row['status'] ?? '-')."\n";
    } else {
        echo "monitoring row: NONE (total=".($data['meta']['total'] ?? 0).")\n";
    }
}
