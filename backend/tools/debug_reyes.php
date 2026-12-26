<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;
use Carbon\Carbon;

$user = User::query()
    ->where('last_name', 'like', '%Reyes%')
    ->where(function ($q) {
        $q->where('first_name', 'like', '%Maria%')
            ->orWhere('name', 'like', '%Maria Isabel%')
            ->orWhere('name', 'like', '%Reyes%');
    })
    ->get(['id', 'employee_code', 'first_name', 'last_name', 'name', 'employment_status']);

foreach ($user as $u) {
    echo json_encode($u->only(['id', 'employee_code', 'first_name', 'last_name', 'name', 'employment_status'])).PHP_EOL;
}

$reyes = User::query()
    ->where('last_name', 'Reyes')
    ->where('first_name', 'like', '%Maria%')
    ->first();

if (! $reyes) {
    $reyes = User::query()->where('employee_code', 'like', '%169%')->where('last_name', 'like', '%Reyes%')->first();
}

if (! $reyes) {
    echo "Reyes not found\n";
    exit(1);
}

echo "\nUsing: ".json_encode($reyes->only(['id', 'employee_code', 'first_name', 'last_name']))."\n";

$from = Carbon::parse('2026-08-26');
$to = Carbon::parse('2026-09-10');

$result = app(PayrollComputationService::class)->computeEmployeePayroll($reyes, $from, $to, null, [
    'pay_period_start' => $from->toDateString(),
    'pay_period_end' => $to->toDateString(),
    'selected_pay_date' => '2026-09-15',
]);

$s = $result['summary'] ?? [];
echo "\n=== SUMMARY ===\n";
foreach ([
    'regular_fixed_semi_monthly_payroll',
    'basic_pay_this_period',
    'semi_monthly_basic_salary',
    'fixed_semi_monthly_basic_gross',
    'daily_rate',
    'regular_pay_present_day_units',
    'regular_pay_worked_day_units',
    'attendance_deduction',
] as $k) {
    echo "$k=".json_encode($s[$k] ?? null)."\n";
}

foreach ((array) ($s['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo 'line:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-').' units='.($line['units'] ?? '-')."\n";
}

$bd = $s['attendance_pay_breakdown'] ?? [];
echo "\nattendance total_deduction=".json_encode($bd['total_deduction'] ?? null)."\n";
echo 'regular_pay_after_reductions='.json_encode($bd['regular_pay_after_reductions'] ?? null)."\n";
echo 'fixed_basic_after='.json_encode($bd['fixed_basic_pay_after_reductions'] ?? null)."\n";
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').' ded='.json_encode($row['deduction_amount'] ?? $row['amount'] ?? null).' count='.json_encode($row['count'] ?? null)."\n";
}

echo "\n=== DAYS ===\n";
foreach ($result['days'] ?? [] as $day) {
    if (! is_array($day)) {
        continue;
    }
    $st = $day['status'] ?? '?';
    if ($st === 'rest_or_unscheduled') {
        continue;
    }
    echo ($day['date'] ?? '?')." status=$st tardiness=".($day['tardiness_status'] ?? '-').' halfday_min='.($day['halfday_deduction_minutes'] ?? 0)." absent?\n";
}

$snap = ['summary' => $s, 'days' => $result['days'], 'daily_computation_days' => $result['days']];
$view = app(PayslipService::class)->normalizeSnapshotForPayslipView($snap);
$vs = $view['summary'] ?? [];
echo "\nVIEW after_red=".json_encode($vs['attendance_pay_breakdown']['regular_pay_after_reductions'] ?? null)."\n";
echo 'VIEW total_deduction='.json_encode($vs['attendance_pay_breakdown']['total_deduction'] ?? null)."\n";
echo 'VIEW display_gross='.json_encode($vs['display_gross_pay'] ?? null)."\n";
echo 'VIEW display_net='.json_encode($vs['display_net_pay'] ?? null)."\n";
