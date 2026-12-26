<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Http\Controllers\Admin\AttendanceMonitoringController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

$tz = config('attendance.timezone', 'Asia/Manila');
$today = Carbon::now($tz)->toDateString();

$recentUserIds = AttendanceLog::query()
    ->whereDate('verified_at', $today)
    ->orWhere(function ($q) use ($today) {
        $q->whereNull('verified_at')->whereDate('created_at', $today);
    })
    ->orderByDesc('id')
    ->limit(20)
    ->pluck('user_id')
    ->unique()
    ->values();

echo "Today={$today} tz={$tz}\n\n";

$admin = User::query()->where('role', 'admin')->where('is_active', true)->first()
    ?? User::query()->where('is_active', true)->first();

if (! $admin) {
    echo "No admin user found\n";
    exit(1);
}

$controller = app(AttendanceMonitoringController::class);
$request = Request::create('/api/admin/attendance', 'GET', [
    'from_date' => $today,
    'to_date' => $today,
    'per_page' => 100,
]);
$request->setUserResolver(fn () => $admin);

$response = $controller->index($request);
$data = json_decode($response->getContent(), true);
$rowsByEmp = collect($data['rows'] ?? [])->keyBy('employee_id');

echo "Monitoring rows today: ".count($data['rows'] ?? [])."\n";
echo "Cache hit: ".(($data['meta']['cache_hit'] ?? false) ? 'yes' : 'no')."\n\n";

foreach ($recentUserIds as $userId) {
    $user = User::find($userId, ['id', 'first_name', 'last_name', 'exclude_from_attendance']);
    $log = AttendanceLog::query()->where('user_id', $userId)
        ->whereEffectiveStampBetween(
            Carbon::parse($today, $tz)->startOfDay()->timezone('UTC'),
            Carbon::parse($today, $tz)->endOfDay()->timezone('UTC'),
        )
        ->orderByDesc('id')
        ->first();

    $row = $rowsByEmp->get($userId);
    $summary = AttendanceDailySummary::query()
        ->where('employee_id', $userId)
        ->where('date', $today)
        ->first(['time_in', 'formatted_time_in', 'status']);

    echo sprintf(
        "User #%d %s | log=%s %s | monitoring: in=%s out=%s status=%s | summary: in=%s status=%s | exclude=%s\n",
        $userId,
        $user?->display_name ?? '?',
        $log?->type ?? 'none',
        AttendanceLog::punchInstant($log)?->timezone($tz)->format('H:i') ?? '-',
        $row['formatted_time_in'] ?? $row['time_in'] ?? '-',
        $row['formatted_time_out'] ?? $row['time_out'] ?? '-',
        $row['status'] ?? 'MISSING',
        $summary?->formatted_time_in ?? $summary?->time_in ?? '-',
        $summary?->status ?? 'none',
        $user?->exclude_from_attendance ? 'yes' : 'no',
    );
}
