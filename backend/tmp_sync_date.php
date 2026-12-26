<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

app(\App\Services\AttendanceSummarySyncService::class)->syncEmployeeDate((int) ($argv[1] ?? 0), (string) ($argv[2] ?? ''));