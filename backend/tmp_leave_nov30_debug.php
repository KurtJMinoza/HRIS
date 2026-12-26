<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\LeaveCreditService;

$lcs = app(LeaveCreditService::class);

$lr = LeaveRequest::find(628);
if ($lr) {
    echo "Leave 628:\n";
    print_r($lr->only([
        'id', 'user_id', 'type', 'start_date', 'end_date', 'status', 'days',
        'leave_credits_charged', 'leave_unpaid_credit_days', 'reason',
    ]));
    $u = User::find($lr->user_id);
    echo "billable days: " . $lcs->billableCreditDays($lr) . "\n";
    echo "pay status: " . $lcs->leavePayStatusForDate($u, $lr, '2026-11-30') . "\n";
}

echo "\nEdquila leaves (user 1648 or name like Edquila):\n";
$ed = User::query()->where('last_name', 'Edquila')->orWhere('name', 'like', '%Edquila%')->get(['id', 'name']);
foreach ($ed as $u) {
    echo "User {$u->id} {$u->name}\n";
    $rows = LeaveRequest::query()
        ->where('user_id', $u->id)
        ->whereDate('start_date', '<=', '2026-11-30')
        ->whereDate('end_date', '>=', '2026-11-30')
        ->get();
    foreach ($rows as $row) {
        echo '  #' . $row->id . " {$row->type} {$row->status} charged={$row->leave_credits_charged} unpaid={$row->leave_unpaid_credit_days} days={$row->days}\n";
        echo '  billable=' . $lcs->billableCreditDays($row) . ' pay=' . $lcs->leavePayStatusForDate($u, $row, '2026-11-30') . "\n";
    }
}

echo "\nVacation approved spanning 2026-11-30:\n";
$all = LeaveRequest::query()
    ->where('type', 'vacation')
    ->where('status', LeaveRequest::STATUS_APPROVED)
    ->whereDate('start_date', '<=', '2026-11-30')
    ->whereDate('end_date', '>=', '2026-11-30')
    ->get();
foreach ($all as $row) {
    $u = User::find($row->user_id);
    echo "#{$row->id} {$u?->name} charged={$row->leave_credits_charged} billable=" . $lcs->billableCreditDays($row) . "\n";
}