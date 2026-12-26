<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;
use Carbon\Carbon;

$user = User::query()->where('employee_code', 'EMP-1700')->first();
$from = Carbon::parse('2026-08-26');
$to = Carbon::parse('2026-09-10');

$result = app(PayrollComputationService::class)->computeEmployeePayroll($user, $from, $to, null, [
    'pay_period_start' => $from->toDateString(),
    'pay_period_end' => $to->toDateString(),
    'selected_pay_date' => '2026-09-15',
]);

$s = $result['summary'] ?? [];
echo "=== COMPUTE ===\n";
foreach ([
    'basic_pay_this_period',
    'attendance_premium_pay_this_period',
    'gross_pay_this_period',
    'non_basic_earnings_this_period',
    'net_pay',
    'net_pay_after_withholding_estimate',
    'attendance_deduction',
    'employee_statutory_this_period',
    'custom_deductions_this_period',
    'withholding_tax_this_period_estimate',
] as $k) {
    echo "$k=".json_encode($s[$k] ?? null)."\n";
}

echo "\nearning lines:\n";
foreach ((array) ($s['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo ($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-').' units='.($line['units'] ?? '-')."\n";
}
foreach ((array) ($s['payslip_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo 'payslip:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?')."\n";
}

$bd = $s['attendance_pay_breakdown'] ?? [];
echo "\nattendance total_deduction=".json_encode($bd['total_deduction'] ?? null)."\n";
echo 'regular_pay_after_reductions='.json_encode($bd['regular_pay_after_reductions'] ?? null)."\n";
echo 'fixed_basic_after_reductions='.json_encode($bd['fixed_basic_pay_after_reductions'] ?? null)."\n";

$snap = ['summary' => $s, 'days' => $result['days'], 'daily_computation_days' => $result['days']];
$view = app(PayslipService::class)->frozenSnapshotForPayslipView($snap);
$vs = $view['summary'] ?? [];

echo "\n=== VIEW ===\n";
foreach ([
    'display_gross_pay',
    'display_net_pay',
    'basic_pay_this_period',
    'net_pay',
    'gross_pay_this_period',
] as $k) {
    echo "$k=".json_encode($vs[$k] ?? null)."\n";
}

$p = Payslip::query()->where('user_id', $user->id)->orderByDesc('id')->first();
if ($p) {
    echo "\n=== STORED PAYSLIP id={$p->id} ===\n";
    echo 'gross_pay='.json_encode($p->gross_pay)."\n";
    echo 'net_pay='.json_encode($p->net_pay)."\n";
    echo 'status='.json_encode($p->status)."\n";
}
