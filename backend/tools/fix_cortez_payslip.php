<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\EmployeeOrganizationAssignment;
use App\Models\User;
use App\Services\PayrollEmployeeEligibilityService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1842;
$hireDate = '2026-09-04';
$periodStart = Carbon::parse('2026-08-26');
$periodEnd = Carbon::parse('2026-09-10');

DB::transaction(function () use ($userId, $hireDate): void {
    $user = User::query()->lockForUpdate()->findOrFail($userId);

    $user->update([
        'payroll_effective_date' => $hireDate,
        'basic_salary' => $user->basic_salary ?? 50000,
    ]);

    EmployeeOrganizationAssignment::query()
        ->where('employee_id', $userId)
        ->where('id', 520)
        ->update([
            'effective_from' => $hireDate,
            'include_in_payroll' => true,
        ]);
});

$user = User::find($userId);
echo "=== After fix ===\n";
echo 'hire_date='.($user->hire_date ?? 'null')."\n";
echo 'payroll_effective_date='.($user->payroll_effective_date ?? 'null')."\n";
echo 'created_at='.$user->created_at."\n";

$svc = app(PayrollEmployeeEligibilityService::class);
$evaluation = $svc->evaluateEmployeeEligibility($user, 3, $periodStart, $periodEnd);
echo 'included='.($evaluation['included'] ? 'YES' : 'NO')."\n";
echo 'reason='.($evaluation['exclusion_reason'] ?? 'none')."\n";
echo 'payroll_start='.$evaluation['payroll_start_date']."\n";

$ids = $svc->query(3, null, null, $periodStart, $periodEnd)->pluck('users.id');
echo 'eligible_count='.$ids->count().' contains_1842='.($ids->contains(1842) ? 'YES' : 'NO')."\n";
