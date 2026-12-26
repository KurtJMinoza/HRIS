<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;
use Carbon\Carbon;

$user = User::query()->where('employee_code', 'EMP-1703')->first();
$from = Carbon::parse('2026-08-26');
$to = Carbon::parse('2026-09-10');

$result = app(PayrollComputationService::class)->computeEmployeePayroll($user, $from, $to, null, [
    'pay_period_start' => $from->toDateString(),
    'pay_period_end' => $to->toDateString(),
    'selected_pay_date' => '2026-09-15',
]);

$s = $result['summary'] ?? [];
$snap = ['summary' => $s, 'days' => $result['days'], 'daily_computation_days' => $result['days']];
$view = app(PayslipService::class)->normalizeSnapshotForPayslipView($snap);
$vs = $view['summary'] ?? [];

echo 'display_gross='.($vs['display_gross_pay'] ?? '?')."\n";
echo 'display_net='.($vs['display_net_pay'] ?? '?')."\n";
echo 'custom_ded='.json_encode($vs['custom_deductions_this_period'] ?? null)."\n";

foreach ((array) ($vs['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo ($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}

$bd = $vs['attendance_pay_breakdown'] ?? [];
echo 'total_ded='.json_encode($bd['total_deduction'] ?? null)."\n";
echo 'after_red='.json_encode($bd['regular_pay_after_reductions'] ?? null)."\n";
echo 'fixed_after='.json_encode($bd['fixed_basic_pay_after_reductions'] ?? null)."\n";
echo 'near_full_present='.json_encode($vs['regular_pay_present_day_units'] ?? null)."\n";
