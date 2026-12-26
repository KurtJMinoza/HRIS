<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;

$users = User::query()
    ->where('last_name', 'Edquila')
    ->orWhere('name', 'like', '%Edquila%')
    ->get(['id', 'name', 'employee_code', 'leave_credits']);

foreach ($users as $u) {
    echo "User {$u->id} {$u->name} credits={$u->leave_credits}\n";
    $leaves = LeaveRequest::query()
        ->where('user_id', $u->id)
        ->where(function ($q) {
            $q->whereDate('start_date', '<=', '2026-11-30')
                ->whereDate('end_date', '>=', '2026-11-30');
        })
        ->get();
    foreach ($leaves as $lr) {
        echo json_encode($lr->only([
            'id', 'type', 'start_date', 'end_date', 'status',
            'leave_credits_charged', 'leave_unpaid_credit_days', 'days', 'reason',
        ]), JSON_PRETTY_PRINT) . "\n";
    }
}

$recent = LeaveRequest::query()
    ->where('type', 'vacation')
    ->whereDate('start_date', '2026-11-30')
    ->whereDate('end_date', '2026-11-30')
    ->orderByDesc('id')
    ->limit(15)
    ->get();
echo "\nAll vacation 2026-11-30 single-day:\n";
foreach ($recent as $lr) {
    $u = User::find($lr->user_id);
    echo "#{$lr->id} {$u?->name} status={$lr->status} charged={$lr->leave_credits_charged}\n";
}