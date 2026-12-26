<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\OrgApprovalRecord;
use App\Models\User;
use App\Services\HrApprovalChainResolver;

$geneblazo = User::query()
    ->where('last_name', 'Geneblazo')
    ->where('first_name', 'like', '%Raniel%')
    ->first();

$leaves = LeaveRequest::query()
    ->where('status', LeaveRequest::STATUS_PENDING)
    ->where('pending_approval', true)
    ->where(function ($q) {
        $q->whereDate('start_date', '2026-09-22')
            ->orWhereDate('start_date', '2026-09-24');
    })
    ->with(['user', 'filedBy'])
    ->orderByDesc('id')
    ->limit(20)
    ->get();

$resolver = app(HrApprovalChainResolver::class);
$out = ['geneblazo' => $geneblazo?->only(['id', 'first_name', 'last_name', 'department_id', 'division_id', 'role'])];

foreach ($leaves as $leave) {
    $employee = $leave->user;
    if (! $employee) {
        continue;
    }

    $records = OrgApprovalRecord::query()
        ->where('module_type', 'leave')
        ->where('request_id', $leave->id)
        ->orderBy('sequence_order')
        ->get(['sequence_order', 'approver_role', 'approver_id', 'approver_name', 'approval_status']);

    $chain = $resolver->resolveApprovalChain($employee, 'leave', $employee);

    $out['leaves'][] = [
        'leave_id' => $leave->id,
        'employee' => $employee->display_name,
        'employee_id' => $employee->id,
        'leave_type' => $leave->leave_type,
        'start_date' => $leave->start_date,
        'reason' => $leave->reason,
        'records' => $records->toArray(),
        'resolved_chain' => collect($chain)->map(fn ($s) => [
            'level' => $s['approval_level'] ?? null,
            'approver_id' => $s['approver_id'] ?? null,
            'approver_name' => $s['approver_name'] ?? null,
        ])->all(),
    ];
}

echo json_encode($out, JSON_PRETTY_PRINT) . PHP_EOL;
