<?php

namespace Tests\Unit;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\EmployeeOrganizationAssignment;
use App\Models\User;
use App\Services\BranchEmployeeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchEmployeeResolverMembershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_non_primary_primary_assignment_does_not_list_employee_on_old_branch(): void
    {
        $company = Company::query()->create(['name' => 'Geofence Dup Co']);
        $home = Branch::query()->create([
            'name' => 'BAGO',
            'company_id' => $company->id,
        ]);
        $old = Branch::query()->create([
            'name' => 'SUM-AG',
            'company_id' => $company->id,
        ]);
        $department = Department::query()->create([
            'name' => 'BAGO - MCHISI - NOUIE',
            'branch_id' => $home->id,
            'company_id' => $company->id,
        ]);

        $employee = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $home->id,
            'department_id' => $department->id,
            'is_active' => true,
            'role' => User::ROLE_EMPLOYEE,
        ]);

        EmployeeOrganizationAssignment::query()->create([
            'employee_id' => $employee->id,
            'organization_unit_id' => $old->id,
            'assignment_type' => EmployeeOrganizationAssignment::TYPE_PRIMARY,
            'company_id' => $company->id,
            'branch_id' => $old->id,
            'is_primary' => false,
            'include_in_payroll' => false,
            'effective_from' => now()->subMonths(2)->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ]);

        EmployeeOrganizationAssignment::query()->create([
            'employee_id' => $employee->id,
            'organization_unit_id' => $home->id,
            'assignment_type' => EmployeeOrganizationAssignment::TYPE_PRIMARY,
            'company_id' => $company->id,
            'branch_id' => $home->id,
            'department_id' => $department->id,
            'is_primary' => true,
            'include_in_payroll' => false,
            'effective_from' => now()->subMonths(2)->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ]);

        $resolver = app(BranchEmployeeResolver::class);

        $homeIds = $resolver->getEmployeesByBranch((int) $home->id)->pluck('id')->all();
        $oldIds = $resolver->getEmployeesByBranch((int) $old->id)->pluck('id')->all();

        $this->assertContains((int) $employee->id, array_map('intval', $homeIds));
        $this->assertNotContains((int) $employee->id, array_map('intval', $oldIds));
        $this->assertCount(1, array_filter($homeIds, fn ($id) => (int) $id === (int) $employee->id));
    }

    public function test_non_primary_home_branch_assignment_still_lists_when_no_other_primary_exists(): void
    {
        $company = Company::query()->create(['name' => 'Geofence Solo Co']);
        $branch = Branch::query()->create([
            'name' => 'BAGO',
            'company_id' => $company->id,
        ]);
        $elsewhere = Branch::query()->create([
            'name' => 'Other',
            'company_id' => $company->id,
        ]);

        $employee = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $elsewhere->id,
            'is_active' => true,
            'role' => User::ROLE_EMPLOYEE,
        ]);

        EmployeeOrganizationAssignment::query()->create([
            'employee_id' => $employee->id,
            'organization_unit_id' => $branch->id,
            'assignment_type' => EmployeeOrganizationAssignment::TYPE_PRIMARY,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_primary' => false,
            'include_in_payroll' => false,
            'effective_from' => now()->subMonth()->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ]);

        $ids = app(BranchEmployeeResolver::class)
            ->getEmployeesByBranch((int) $branch->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->assertContains((int) $employee->id, $ids);
    }
}
