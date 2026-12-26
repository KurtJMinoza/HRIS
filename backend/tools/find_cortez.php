<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u = App\Models\User::query()
    ->where('last_name', 'Cortez')
    ->where('first_name', 'like', '%Rocelyn%')
    ->first(['id', 'employee_code', 'email', 'first_name', 'last_name', 'middle_name']);
echo json_encode($u?->toArray(), JSON_PRETTY_PRINT);
