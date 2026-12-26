<?php

/**
 * AREA JHOWEL — Pabilando, Jhowel (1856) area head for ALIJIS + SUM-AG.
 * Ensures leadership assignment + supervisor for Jhowel → Siason (1778),
 * then resyncs pending approval chains for the area and its branches.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Area;
use App\Models\Branch;
use App\Models\User;
use App\Services\EmployeeLevelResolver;
use App\Services\FlexibleImmediateApproverResolver;
use App\Services\LegacyOrganizationMirrorService;
use App\Services\OrganizationLeadershipService;
use App\Services\OrgApprovalWorkflowService;

$areaId = (int) ($argv[1] ?? 8);
$jhowelId = (int) ($argv[2] ?? 1856);
$siasonId = (int) ($argv[3] ?? 1778);
$branchIds = [16, 27]; // ALIJIS, SUM-AG

$area = Area::query()->findOrFail($areaId);
$jhowel = User::query()->withoutGlobalScopes()->findOrFail($jhowelId);
$siason = User::query()->withoutGlobalScopes()->findOrFail($siasonId);

$area->forceFill([
    'area_manager_employee_id' => $jhowelId,
    'status' => 'active',
])->save();

foreach ($branchIds as $branchId) {
    Branch::query()->whereKey($branchId)->update(['area_id' => $areaId, 'updated_at' => now()]);
}

app(LegacyOrganizationMirrorService::class)->sync($area);
Branch::query()->whereIn('id', $branchIds)->orderBy('id')->get()
    ->each(fn (Branch $branch) => app(LegacyOrganizationMirrorService::class)->sync($branch));

$previousManager = (int) ($area->getOriginal('area_manager_employee_id') ?? 0);
app(OrganizationLeadershipService::class)->upsertLegacyHeadAssignment(
    'area',
    $areaId,
    $jhowelId,
    $previousManager > 0 && $previousManager !== $jhowelId ? $previousManager : null,
);

if ((int) ($jhowel->supervisor_id ?? 0) !== $siasonId) {
    $jhowel->forceFill(['supervisor_id' => $siasonId])->save();
    app(LegacyOrganizationMirrorService::class)->syncUserAssignment($jhowel->fresh());
}

app(EmployeeLevelResolver::class)->syncCachedLevel($jhowelId, 'area_head_repair');
foreach ($branchIds as $branchId) {
    User::query()->withoutGlobalScopes()->where('branch_id', $branchId)->pluck('id')
        ->each(fn (int $uid) => app(EmployeeLevelResolver::class)->syncCachedLevel($uid, 'area_branch_resync'));
}

$workflow = app(OrgApprovalWorkflowService::class);
$types = OrganizationLeadershipService::pendingFilingResyncTypes();
$resynced = ['area' => $workflow->resyncPendingRequestChains($types, 'area', $areaId)];
foreach ($branchIds as $branchId) {
    $resynced['branch_'.$branchId] = $workflow->resyncPendingRequestChains($types, 'branch', $branchId);
}

$resolver = app(FlexibleImmediateApproverResolver::class);
$jhowelApprover = $resolver->resolveImmediateApprover($jhowel, 'leave', $jhowel);
$sample = User::query()->withoutGlobalScopes()->where('branch_id', 27)->where('id', '!=', $jhowelId)->first();
$sampleApprover = $sample ? $resolver->resolveImmediateApprover($sample, 'leave', $sample) : null;

$employeeCount = User::query()->withoutGlobalScopes()
    ->whereIn('branch_id', $branchIds)
    ->whereIn('role', User::ROSTER_ELIGIBLE_ROLES)
    ->where('is_system_user', false)
    ->count();

echo json_encode([
    'area' => $area->area_name,
    'area_manager' => $jhowel->name,
    'branches' => Branch::query()->whereIn('id', $branchIds)->pluck('name', 'id'),
    'roster_employees' => $employeeCount,
    'jhowel_supervisor_id' => (int) $jhowel->fresh()->supervisor_id,
    'jhowel_immediate_approver_leave' => $jhowelApprover['approver_name'] ?? null,
    'sample_sum_ag_approver_leave' => $sampleApprover['approver_name'] ?? null,
    'pending_resync_counts' => $resynced,
], JSON_PRETTY_PRINT).PHP_EOL;