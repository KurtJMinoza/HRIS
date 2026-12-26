<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\OrgApprovalRecord;
use App\Models\User;
use App\Services\OrgApprovalWorkflowService;

$magbanua = User::query()->whereKey(1658)->firstOrFail();
$leaves = LeaveRequest::query()
    ->where('user_id', $magbanua->id)
    ->where('status', LeaveRequest::STATUS_PENDING)
    ->orderByDesc('id')
    ->get();

$service = app(OrgApprovalWorkflowService::class);
$out = [];

foreach ($leaves as $leave) {
    $before = OrgApprovalRecord::query()
        ->where('request_type', 'leave')
        ->where('request_id', $leave->id)
        ->orderBy('step_order')
        ->get(['step_order', 'approver_role', 'approver_id', 'status'])
        ->all();

    $service->resyncPendingFilingChainsForEmployees([(int) $magbanua->id], ['leave']);

    $after = OrgApprovalRecord::query()
        ->where('request_type', 'leave')
        ->where('request_id', $leave->id)
        ->orderBy('step_order')
        ->get(['step_order', 'approver_role', 'approver_id', 'status'])
        ->all();

    $out[] = [
        'leave_id' => $leave->id,
        'pending_approval' => $leave->fresh()->pending_approval,
        'before' => $before,
        'after' => $after,
    ];
}

echo json_encode($out, JSON_PRETTY_PRINT).PHP_EOL;
