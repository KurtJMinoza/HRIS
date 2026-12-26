<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;
use Carbon\Carbon;

$user = User::query()->where('employee_code', 'EMP-1724')->first()
    ?? User::query()->where('last_name', 'Abelarde')->where('first_name', 'Aaron')->first();

if (! $user) {
    echo "Not found\n";
    exit(1);
}

echo json_encode($user->only(['id', 'employee_code', 'first_name', 'last_name', 'employment_status']))."\n";

$from = Carbon::parse($argv[1] ?? '2026-08-26');
$to = Carbon::parse($argv[2] ?? '2026-09-10');

$result = app(PayrollComputationService::class)->computeEmployeePayroll($user, $from, $to, null, [
    'pay_period_start' => $from->toDateString(),
    'pay_period_end' => $to->toDateString(),
]);

$s = $result['summary'] ?? [];
foreach ([
    'regular_fixed_semi_monthly_payroll',
    'basic_pay_this_period',
    'fixed_semi_monthly_basic_gross',
    'semi_monthly_basic_salary',
    'daily_rate',
    'regular_pay_present_day_units',
    'regular_pay_worked_day_units',
    'regular_fixed_present_day_cap_applied',
    'regular_fixed_present_day_base_pay',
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
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').' ded='.json_encode($row['deduction_amount'] ?? null).' count='.json_encode($row['count'] ?? null)."\n";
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
    $leave = '';
    foreach ((array) ($day['breakdown'] ?? []) as $entry) {
        if (is_array($entry) && str_contains(strtolower((string) ($entry['component'] ?? '')), 'leave')) {
            $leave .= ($entry['component'] ?? '').' ';
        }
    }
    echo ($day['date'] ?? '?')." status=$st leave=$leave\n";
}

$snap = ['summary' => $s, 'days' => $result['days'], 'daily_computation_days' => $result['days']];
$view = app(PayslipService::class)->normalizeSnapshotForPayslipView($snap);
$vs = $view['summary'] ?? [];
$vbd = $vs['attendance_pay_breakdown'] ?? [];
echo "\nVIEW after_red=".json_encode($vbd['regular_pay_after_reductions'] ?? null)."\n";
echo 'VIEW total_ded='.json_encode($vbd['total_deduction'] ?? null)."\n";
echo 'VIEW display_gross='.json_encode($vs['display_gross_pay'] ?? null)."\n";
echo 'VIEW display_net='.json_encode($vs['display_net_pay'] ?? null)."\n";
