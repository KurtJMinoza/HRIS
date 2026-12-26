<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\EmployeeCompensationComponent;
use App\Models\EmployeeOrganizationAssignment;
use App\Models\PayrollBatchRun;
use App\Models\PayrollEmployee;
use App\Models\User;
use App\Services\PayrollEmployeeEligibilityService;
use Carbon\Carbon;

$userId = 1842;
$periodStart = Carbon::parse('2026-08-26');
$periodEnd = Carbon::parse('2026-09-10');

$user = User::find($userId);
echo "=== User {$user->name} ({$user->employee_code}) ===\n";
echo 'company_id='.$user->company_id."\n";
echo 'created_at='.$user->created_at."\n";
echo 'hire_date='.($user->hire_date ?? 'null')."\n";
echo 'date_hired='.($user->date_hired ?? 'null')."\n";
echo 'payroll_effective_date='.($user->payroll_effective_date ?? 'null')."\n";
echo 'basic_salary='.($user->basic_salary ?? 'null')."\n";
echo 'exclude_from_payroll='.(int) $user->exclude_from_payroll."\n\n";

echo "=== Organization assignments ===\n";
EmployeeOrganizationAssignment::query()
    ->where('employee_id', $userId)
    ->orderByDesc('id')
    ->get()
    ->each(function ($a) use ($periodStart, $periodEnd) {
        $fromOk = $a->effective_from === null || Carbon::parse($a->effective_from)->toDateString() <= $periodEnd->toDateString();
        $toOk = $a->effective_to === null || Carbon::parse($a->effective_to)->toDateString() >= $periodStart->toDateString();
        echo json_encode([
            'id' => $a->id,
            'company_id' => $a->company_id,
            'assignment_type' => $a->assignment_type,
            'is_primary' => (bool) $a->is_primary,
            'include_in_payroll' => (bool) $a->include_in_payroll,
            'is_active' => (bool) $a->is_active,
            'effective_from' => optional($a->effective_from)->toDateString(),
            'effective_to' => optional($a->effective_to)->toDateString(),
            'active_in_period' => $fromOk && $toOk,
        ])."\n";
    });

echo "\n=== Compensation ===\n";
EmployeeCompensationComponent::query()
    ->where('user_id', $userId)
    ->orderByDesc('id')
    ->limit(5)
    ->get()
    ->each(fn ($c) => print_r($c->toArray()));

$svc = app(PayrollEmployeeEligibilityService::class);
$ids = $svc->query(3, null, null, $periodStart, $periodEnd)->pluck('users.id')->map(fn ($id) => (int) $id);
echo "\n=== Eligibility ACI Aug26-Sep10 ===\n";
echo 'count='.$ids->count().' contains_1842='.($ids->contains(1842) ? 'YES' : 'NO')."\n";

echo "\n=== Batches ===\n";
PayrollBatchRun::query()
    ->whereDate('pay_period_start', $periodStart)
    ->whereDate('pay_period_end', $periodEnd)
    ->where('company_id', 3)
    ->orderByDesc('id')
    ->get(['id', 'status', 'employee_count', 'finalized_at'])
    ->each(function ($b) use ($userId) {
        $in = PayrollEmployee::query()->where('payroll_batch_run_id', $b->id)->where('user_id', $userId)->exists();
        echo "batch {$b->id} status={$b->status} count={$b->employee_count} has_user=".($in ? 'Y' : 'N')."\n";
    });
