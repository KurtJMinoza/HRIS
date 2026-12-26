<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Division;
use App\Models\OrganizationPositionAssignment;
use App\Services\OrganizationLeadershipAssignmentScopeService;
use App\Services\OrganizationLeadershipService;
use App\Services\OrgApprovalWorkflowService;

$divisionId = (int) ($argv[1] ?? 20);
$division = Division::query()->findOrFail($divisionId);

if ($division->division_head_id) {
    app(OrganizationLeadershipService::class)->upsertLegacyHeadAssignment(
        'division',
        $divisionId,
        (int) $division->division_head_id,
    );
}

$unit = app(OrganizationLeadershipService::class)->resolveUnit('division', $divisionId);
$assignments = OrganizationPositionAssignment::query()
    ->with(['activeDepartmentScopes', 'positionType'])
    ->where('organization_unit_id', $unit->id)
    ->active()
    ->get();

foreach ($assignments as $assignment) {
    if (! (bool) ($assignment->positionType?->can_approve ?? true)) {
        continue;
    }

    if ($assignment->activeDepartmentScopes->isEmpty()) {
        app(OrganizationLeadershipAssignmentScopeService::class)->syncAssignmentScopes(
            $assignment,
            [
                'department_scope_mode' => 'all',
                'scope_request_type' => 'all',
            ],
            'division',
            $divisionId,
        );
    }
}

$synced = app(OrgApprovalWorkflowService::class)->resyncPendingRequestChains(
    ['leave', 'overtime'],
    'division',
    $divisionId,
);

echo json_encode([
    'division_id' => $divisionId,
    'division_name' => $division->name,
    'division_head_id' => $division->division_head_id,
    'resynced_pending_requests' => $synced,
], JSON_PRETTY_PRINT).PHP_EOL;
