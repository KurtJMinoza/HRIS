<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\LeaveCreditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$lcs = app(LeaveCreditService::class);
$year = (int) ($argv[1] ?? 2026);
$repairOnly = in_array('--repair-only', $argv, true);

$billableWorkingDatesOld = function (User $user, string $start, string $end) use ($lcs): array {
    $reflection = new ReflectionClass($lcs);
    $method = $reflection->getMethod('billableWorkingDatesForUser');
    $method->setAccessible(true);

    return $method->invoke($lcs, $user, $start, $end);
};

$userCols = Schema::getColumnListing('users');
$hasCompanyId = in_array('company_id', $userCols, true);

$leaves = LeaveRequest::query()
    ->where('status', LeaveRequest::STATUS_APPROVED)
    ->whereIn('type', ['vacation', 'sick', 'emergency', 'other', 'half_day'])
    ->whereYear('start_date', '<=', $year)
    ->whereYear('end_date', '>=', $year)
    ->orderBy('id')
    ->get();

$holidayOnly = [];
$affectedUserIds = [];

foreach ($leaves as $leave) {
    $user = User::query()->find($leave->user_id);
    if (! $user) {
        continue;
    }

    $start = $leave->start_date->toDateString();
    $end = $leave->end_date->toDateString();
    $oldDates = $billableWorkingDatesOld($user, $start, $end);
    $newBillable = $lcs->billableCreditDays($leave);

    if ($oldDates !== [] || $newBillable <= 0) {
        continue;
    }

    $charged = $leave->leave_credits_charged;
    $chargedNum = ($charged === null || $charged === '') ? null : (float) $charged;
    $needsRepair = $chargedNum === null || $chargedNum < $newBillable;

    $companyName = null;
    $companyId = $hasCompanyId ? $user->company_id : null;
    if ($companyId) {
        $companyName = DB::table('companies')->where('id', $companyId)->value('name');
    }
    if (! $companyName && Schema::hasTable('employments')) {
        $emp = DB::table('employments')
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', now()->toDateString());
            })
            ->orderByDesc('id')
            ->first();
        if ($emp && ! empty($emp->company_id)) {
            $companyId = $emp->company_id;
            $companyName = DB::table('companies')->where('id', $companyId)->value('name');
        }
    }
    if (! $companyName) {
        $companyName = DB::table('attendance_daily_summaries')
            ->where('employee_id', $user->id)
            ->whereNotNull('company_name')
            ->where('company_name', '!=', '')
            ->orderByDesc('date')
            ->value('company_name');
    }

    $row = [
        'leave_id' => $leave->id,
        'user_id' => $user->id,
        'employee_code' => $user->employee_code,
        'name' => $user->name,
        'company_id' => $companyId,
        'company_name' => $companyName ?? '—',
        'start' => $start,
        'new_billable' => $newBillable,
        'charged' => $chargedNum,
        'needs_repair' => $needsRepair,
    ];

    if ($repairOnly && ! $needsRepair) {
        continue;
    }

    $holidayOnly[] = $row;
    if ($needsRepair) {
        $affectedUserIds[$user->id] = true;
    }
}

echo "Year: {$year}" . ($repairOnly ? ' (needs repair only)' : '') . "\n\n";

// Company rollup
$byCompany = [];
foreach ($holidayOnly as $r) {
    $c = $r['company_name'];
    if (! isset($byCompany[$c])) {
        $byCompany[$c] = ['employees' => [], 'leaves' => 0, 'needs_repair' => 0];
    }
    $byCompany[$c]['employees'][$r['user_id']] = $r['name'];
    $byCompany[$c]['leaves']++;
    if ($r['needs_repair']) {
        $byCompany[$c]['needs_repair']++;
    }
}

ksort($byCompany);
echo "By company:\n";
foreach ($byCompany as $company => $stats) {
    $empCount = count($stats['employees']);
    echo "  {$company}: {$empCount} employee(s), {$stats['leaves']} leave(s), {$stats['needs_repair']} need repair\n";
    foreach ($stats['employees'] as $uid => $name) {
        echo "    - {$name}\n";
    }
}

echo "\nTotals: " . count($holidayOnly) . ' leave(s), ' . count(array_unique(array_column($holidayOnly, 'user_id'))) . " unique employee(s)\n";
if (! $repairOnly) {
    echo 'Need repair: ' . count($affectedUserIds) . " employee(s)\n";
}