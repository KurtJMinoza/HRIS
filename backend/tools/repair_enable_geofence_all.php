<?php
require __DIR__.'/../vendor/autoload.php';
$a=require __DIR__.'/../bootstrap/app.php';$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Services\GeofenceValidationService;
use App\Services\EmployeeGeofenceAssignmentService;
use App\Services\EmployeeGeofenceResolver;
$actor = App\Models\User::findOrFail(1648);
$now = now();

// 1. Branch-level
$branchIds = DB::table('branches')->where(fn($q)=>$q->where('geofence_enabled',0)->orWhere('geofence_enforcement_mode','!=','enforce'))->pluck('id');
DB::table('branches')->whereIn('id',$branchIds)->update(['geofence_enabled'=>1,'geofence_enforcement_mode'=>'enforce','updated_at'=>$now]);
foreach($branchIds as $b) GeofenceValidationService::forgetBranchCache((int)$b);
echo "branches enforced: ".json_encode($branchIds)."\n";

// 2. Geofence-level
$g = DB::table('branch_geofences')->whereNull('deleted_at')->where('enforcement_mode','!=','enforce')->get(['id','branch_id']);
DB::table('branch_geofences')->whereIn('id',$g->pluck('id'))->update(['enforcement_mode'=>'enforce','updated_by'=>$actor->id,'updated_at'=>$now]);
foreach($g->pluck('branch_id')->unique() as $b) GeofenceValidationService::forgetBranchCache((int)$b);
echo "geofences enforced: ".json_encode($g->pluck('id'))."\n";

// 3. Location-only assignments
$emps = DB::table('employee_geofence_assignments')->where('validation_mode','location_only')->whereNotIn('status',['removed','replaced'])->whereNull('deleted_at')->pluck('employee_id')->unique();
$svc = app(EmployeeGeofenceAssignmentService::class);
foreach($emps as $e){ $svc->setLocationOnlyMode((int)$e,false,$actor,'Geofence enforcement re-enabled for all employees.'); EmployeeGeofenceResolver::forgetEmployeeCache((int)$e); }
echo "location-only removed for: ".json_encode($emps)."\n";
GeofenceValidationService::forgetGlobalCache();

// Verify
echo "--- remaining non-enforce\n";
echo "branches: ".DB::table('branches')->where(fn($q)=>$q->where('geofence_enabled',0)->orWhere('geofence_enforcement_mode','!=','enforce'))->count()."\n";
echo "geofences: ".DB::table('branch_geofences')->whereNull('deleted_at')->where('enforcement_mode','!=','enforce')->count()."\n";
echo "location_only: ".DB::table('employee_geofence_assignments')->where('validation_mode','location_only')->whereNotIn('status',['removed','replaced'])->whereNull('deleted_at')->count()."\n";
