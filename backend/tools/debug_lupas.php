<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;
use Carbon\Carbon;

$user = User::query()
    ->where('last_name', 'like', '%Lupas%')
    ->where('first_name', 'like', '%Danny%')
    ->first();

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
    'regular_fixed_present_day_cap_applied',
    'regular_fixed_paid_leave_amount',
    'attendance_deduction',
] as $k) {
    echo "$k=".json_encode($s[$k] ?? null)."\n";
}

echo "\nEarning lines:\n";
foreach ((array) ($s['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  '.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-').' units='.($line['units'] ?? '-')."\n";
}
foreach ((array) ($s['payslip_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  payslip:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}

$bd = $s['attendance_pay_breakdown'] ?? [];
echo "\nattendance total_deduction=".json_encode($bd['total_deduction'] ?? null)."\n";
echo 'regular_pay_after_reductions='.json_encode($bd['regular_pay_after_reductions'] ?? null)."\n";
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').' ded='.json_encode($row['deduction_amount'] ?? null)."\n";
}

$snap = ['summary' => $s, 'days' => $result['days'], 'daily_computation_days' => $result['days']];
$payslipService = app(PayslipService::class);
$view = $payslipService->normalizeSnapshotForPayslipView($snap);
$vs = $view['summary'] ?? [];
$totals = $payslipService->payslipDisplayTotalsFromSnapshot($view);
$lineTotals = $payslipService->payslipLineTotalsFromSnapshot($view);

echo "\nVIEW display_gross=".json_encode($vs['display_gross_pay'] ?? null)."\n";
echo 'VIEW display_net='.json_encode($vs['display_net_pay'] ?? null)."\n";
echo 'totals gross='.json_encode($totals['gross_pay'] ?? null)."\n";
echo 'totals net='.json_encode($totals['net_pay'] ?? null)."\n";
echo 'lineTotals net='.json_encode($lineTotals['net_pay'] ?? null)."\n";
echo 'lineTotals deductions='.json_encode($lineTotals['total_deductions'] ?? null)."\n";
