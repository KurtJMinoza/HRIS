<?php

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Area;
use App\Models\Branch;
use App\Models\OrganizationPositionAssignment;
use App\Models\OrganizationUnit;
use App\Models\User;
use App\Services\FlexibleImmediateApproverResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

foreach (Area::query()->where('area_name', 'like', '%JHOWEL%')->orWhere('area_code', 'like', '%JHOWEL%')->get() as $a) {
    echo "AREA id={$a->id} {$a->area_name} ({$a->area_code}) manager={$a->area_manager_employee_id}\n";
    foreach (Branch::query()->where('area_id', $a->id)->get(['id', 'name', 'code']) as $b) {
        $cnt = User::query()->withoutGlobalScopes()->where('branch_id', $b->id)->whereIn('role', User::ROSTER_ELIGIBLE_ROLES)->count();
        echo "  branch {$b->id} {$b->name} ({$b->code}) employees={$cnt}\n";
    }
}

$users = [
    'EMP-1856' => 'Jhowel',
    'EMP-1778' => 'Siason',
    'EMP-1750' => 'Brylle',
];
foreach ($users as $code => $label) {
    $u = User::query()->withoutGlobalScopes()->where('employee_code', $code)->first();
    if (! $u) {
        echo "missing {$code}\n";
        continue;
    }
    $b = Branch::query()->find($u->branch_id);
    echo "{$label}: id={$u->id} branch={$u->branch_id} ".($b->name ?? '')." area_id=".($b->area_id ?? 'null')."\n";
}

$jhowel = User::query()->withoutGlobalScopes()->where('employee_code', 'EMP-1856')->first();
if ($jhowel) {
    echo "\nJhowel org assignments:\n";
    OrganizationPositionAssignment::query()
        ->with(['positionType', 'organizationUnit', 'activeBranchScopes', 'activeDepartmentScopes'])
        ->where('employee_id', $jhowel->id)
        ->where('is_active', true)
        ->get()
        ->each(function ($a) {
            $unit = $a->organizationUnit;
            echo "  #{$a->id} level={$a->organization_level} unit=".($unit->name ?? $unit->legacy_source_type.'#'.$unit->legacy_source_id).' type='.($a->positionType->position_name ?? '')."\n";
            foreach ($a->activeBranchScopes ?? [] as $s) {
                echo "    branch scope {$s->scope_branch_id}\n";
            }
        });
}

$resolver = app(FlexibleImmediateApproverResolver::class);
foreach (User::query()->withoutGlobalScopes()->where('employee_code', 'EMP-1856')->get() as $emp) {
    $imm = $resolver->resolveImmediateApprover($emp, 'leave', $emp);
    echo "\nJhowel own immediate approver: ".json_encode($imm ? ['id' => $imm['approver_id'], 'name' => $imm['approver_name'], 'rule' => $imm['routing_rule']] : null)."\n";
}

foreach (Branch::query()->whereIn('name', ['ALIJIS', 'SUM-AG'])->orWhere('name', 'like', '%ALIJIS%')->get() as $b) {
    $sample = User::query()->withoutGlobalScopes()->where('branch_id', $b->id)->where('id', '!=', $jhowel?->id)->first();
    if ($sample) {
        $imm = $resolver->resolveImmediateApprover($sample, 'leave', $sample);
        echo "Sample {$sample->employee_code} {$sample->name} @ {$b->name}: approver ".($imm['approver_name'] ?? '?')." id=".($imm['approver_id'] ?? '?')."\n";
    }
}