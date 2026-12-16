<?php

namespace Tests\Unit;

use App\Models\Branch;
use App\Models\BranchGeofence;
use App\Models\Company;
use App\Models\EmployeeGeofenceAssignment;
use App\Models\User;
use App\Services\GeofenceValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GeofenceCrossBranchEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_branch_without_cross_branch_rejects_other_branch_selection(): void
    {
        $company = Company::query()->create(['name' => 'Cross Branch Geofence Co']);
        $home = Branch::query()->create([
            'name' => 'BAGO',
            'company_id' => $company->id,
            'geofence_enabled' => true,
            'geofence_enforcement_mode' => 'enforce',
            'geofence_allow_cross_branch' => false,
        ]);
        $other = Branch::query()->create([
            'name' => 'SUM-AG',
            'company_id' => $company->id,
            'geofence_enabled' => true,
            'geofence_enforcement_mode' => 'enforce',
            'geofence_allow_cross_branch' => true,
        ]);

        $employee = User::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $home->id,
            'is_active' => true,
        ]);

        $homeFence = BranchGeofence::query()->create([
            'company_id' => $company->id,
            'branch_id' => $home->id,
            'name' => 'BAGO geofence 1',
            'type' => 'circle',
            'device_scope' => 'all_devices',
            'center_lat' => 10.532808,
            'center_lng' => 122.8349328,
            'radius_meters' => 24,
            'is_active' => true,
            'status' => 'active',
            'enforcement_mode' => 'enforce',
            'priority' => 1,
            'accuracy_threshold_meters' => 150,
            'ownership_type' => 'shared',
        ]);
        BranchGeofence::query()->create([
            'company_id' => $company->id,
            'branch_id' => $other->id,
            'name' => 'SUM-AG geofence 1',
            'type' => 'circle',
            'device_scope' => 'all_devices',
            'center_lat' => 10.6103853,
            'center_lng' => 122.9247828,
            'radius_meters' => 23,
            'is_active' => true,
            'status' => 'active',
            'enforcement_mode' => 'enforce',
            'priority' => 1,
            'accuracy_threshold_meters' => 150,
            'ownership_type' => 'shared',
        ]);

        EmployeeGeofenceAssignment::query()->create([
            'employee_id' => (int) $employee->id,
            'geofence_id' => (int) $homeFence->id,
            'assignment_type' => 'permanent',
            'validation_mode' => 'any_assigned_geofence',
            'is_primary' => true,
            'effective_start_date' => now()->subDay()->toDateString(),
            'effective_end_date' => null,
            'status' => 'active',
            'clock_in_applies' => true,
            'clock_out_applies' => true,
        ]);

        $service = app(GeofenceValidationService::class);

        $rejected = $service->validateForEmployee($employee, 10.532808, 122.8349328, 10, [
            'device_type' => 'mobile',
            'branch_id' => (int) $other->id,
            'log' => false,
        ]);
        $allowedHome = $service->validateForEmployee($employee, 10.532808, 122.8349328, 10, [
            'device_type' => 'mobile',
            'log' => false,
        ]);
        $outsideOtherSite = $service->validateForEmployee($employee, 10.6103853, 122.9247828, 10, [
            'device_type' => 'mobile',
            'log' => false,
        ]);

        $this->assertFalse($rejected['allowed']);
        $this->assertSame('failed', $rejected['validation_status']);
        $this->assertSame('branch_mismatch', $rejected['failure_reason']);
        $this->assertTrue($allowedHome['allowed']);
        $this->assertSame('inside', $allowedHome['validation_status']);
        $this->assertFalse($outsideOtherSite['allowed']);
        $this->assertSame('outside', $outsideOtherSite['validation_status']);
    }
}
