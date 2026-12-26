<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Division;
use App\Models\OrganizationPositionAssignment;
use App\Models\OrganizationUnit;
use App\Models\User;
use App\Services\HrApprovalChainResolver;

$magbanua = User::query()->where('last_name', 'Magbanua')->where('first_name', 'like', '%Edmund%')->first();
$satorre = User::query()->where('last_name', 'Satorre')->where('first_name', 'like', '%Engelbert%')->first();
$div = Division::query()->where('name', 'like', '%ENGELBERT%')->first();

$out = [
    'magbanua' => $magbanua?->only(['id', 'first_name', 'last_name', 'department_id', 'division_id', 'company_id', 'branch_id']),
    'satorre' => $satorre?->only(['id', 'first_name', 'last_name', 'department_id', 'division_id']),
    'division' => $div?->only(['id', 'name', 'division_head_id', 'company_id', 'branch_id']),
];

if ($div) {
    $unit = OrganizationUnit::query()
        ->where('legacy_source_type', 'division')
        ->where('legacy_source_id', $div->id)
        ->first();
    $out['organization_unit_id'] = $unit?->id;

    if ($unit) {
        $assignments = OrganizationPositionAssignment::query()
            ->with(['employee', 'positionType', 'activeDepartmentScopes'])
            ->where('organization_unit_id', $unit->id)
            ->active()
            ->get();
        $out['assignments'] = $assignments->map(fn ($a) => [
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
}

if ($div) {
    $employees = User::query()
        ->where('division_id', $div->id)
        ->get(['id', 'first_name', 'last_name', 'department_id', 'division_id']);
    $out['division_employees'] = $employees->map(fn ($u) => $u->only(['id', 'first_name', 'last_name', 'department_id']))->all();
}

if ($magbanua) {
    $resolver = app(HrApprovalChainResolver::class);
    $chain = $resolver->resolveApprovalChain($magbanua, 'leave', $magbanua);
    $out['approval_chain_summary'] = collect($chain)->map(fn ($s) => [
        'level' => $s['approval_level'] ?? null,
        'approver_id' => $s['approver_id'] ?? null,
        'approver_name' => $s['approver_name'] ?? null,
    ])->all();
}

echo json_encode($out, JSON_PRETTY_PRINT).PHP_EOL;
