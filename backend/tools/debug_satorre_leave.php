<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Department;
use App\Models\LeaveRequest;
use App\Models\OrganizationPositionAssignment;
use App\Models\OrganizationUnit;
use App\Models\User;
use App\Services\ApprovalWorkflowSettingService;
use App\Services\HrApprovalChainResolver;
use App\Services\OrganizationLeadershipService;

$satorre = User::query()->find(1687);
$leave = LeaveRequest::query()->find(281);

$dept = $satorre?->department_id ? Department::query()->find($satorre->department_id) : null;

$unit = null;
$assignments = [];
if ($dept) {
    $unit = app(OrganizationLeadershipService::class)->resolveUnit('department', (int) $dept->id);
    $assignments = OrganizationPositionAssignment::query()
        ->with(['employee', 'positionType', 'activeDepartmentScopes'])
        ->where('organization_unit_id', $unit->id)
        ->active()
        ->get()
        ->map(fn ($a) => [
            'id' => $a->id,
            'employee_id' => $a->employee_id,
            'employee_name' => $a->employee?->display_name,
            'position' => $a->positionType?->position_name,
            'scopes' => $a->activeDepartmentScopes->map(fn ($s) => [
                'scope_type' => $s->scope_type,
                'scope_id' => $s->scope_id,
                'request_type' => $s->request_type,
            ])->all(),
        ])->all();
}

$workflow = app(ApprovalWorkflowSettingService::class)->resolveSetting('leave');

echo json_encode([
    'leave' => $leave?->only(['id', 'user_id', 'leave_type_id', 'start_date', 'end_date', 'reason', 'status', 'pending_approval']),
    'leave_type' => $leave?->leaveType?->name ?? $leave?->leaveType?->code,
    'satorre' => $satorre?->only(['id', 'first_name', 'last_name', 'department_id', 'division_id', 'company_id', 'branch_id']),
    'department' => $dept?->only(['id', 'name', 'department_head_id']),
    'department_head' => $dept?->departmentHead?->display_name,
    'assignments' => $assignments,
    'workflow_leave' => $workflow,
    'chain' => app(HrApprovalChainResolver::class)->resolveApprovalChain($satorre, 'leave', $satorre),
], JSON_PRETTY_PRINT) . PHP_EOL;
