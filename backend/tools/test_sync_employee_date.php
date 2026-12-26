<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;
use App\Services\AttendanceSummarySyncService;

$employeeId = (int) ($argv[1] ?? 1638);
$date = (string) ($argv[2] ?? '2026-09-24');

app(AttendanceSummarySyncService::class)->syncEmployeeDate($employeeId, $date);

$summary = AttendanceDailySummary::query()
    ->where('employee_id', $employeeId)
    ->where('date', $date)
    ->first(['formatted_time_in', 'formatted_time_out', 'status']);

echo json_encode($summary?->toArray() ?? ['error' => 'no summary row'], JSON_PRETTY_PRINT) . PHP_EOL;
