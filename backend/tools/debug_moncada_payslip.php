<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollComputationService;
use App\Services\PayslipService;

$user = User::query()
    ->where('name', 'like', '%Moncada%')
    ->orWhere('name', 'like', '%Darwin%')
    ->first();

if (! $user) {
    echo "Employee not found\n";
    exit(1);
}

echo "=== {$user->name} (id={$user->id}) ===\n";
echo 'monthly_salary='.($user->monthly_salary ?? 'null')."\n\n";

$p = Payslip::query()->where('user_id', $user->id)->where('id', 17423)->first()
    ?? Payslip::query()->where('user_id', $user->id)->orderByDesc('id')->first();

if (! $p) {
    echo "No payslip\n";
    exit(1);
}

echo "Payslip id={$p->id} batch={$p->payroll_batch_run_id}\n";
$snap = is_string($p->snapshot) ? json_decode($p->snapshot, true) : $p->snapshot;
$summary = is_array($snap['summary'] ?? null) ? $snap['summary'] : [];
$days = (array) ($snap['days'] ?? $snap['daily_computation_days'] ?? []);
$dailyRate = (float) ($summary['daily_rate'] ?? ($snap['daily_rate'] ?? 0));

foreach ([
    'regular_fixed_semi_monthly_payroll',
    'fixed_semi_monthly_basic_gross',
    'basic_pay_this_period',
    'attendance_deduction',
    'monthly_basic_salary',
    'daily_rate',
] as $key) {
    echo "{$key}=".json_encode($summary[$key] ?? null)."\n";
}

$bd = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
echo "\nStored breakdown total_deduction=".($bd['total_deduction'] ?? 'null')."\n";
echo 'after_reductions='.($bd['regular_pay_after_reductions'] ?? 'null')."\n";
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').': details='.($row['details'] ?? '').' ded='.($row['deduction_amount'] ?? 'null')."\n";
}

$compute = new \ReflectionMethod(PayrollComputationService::class, 'computeFixedRegularAttendanceDeductions');
$compute->setAccessible(true);
$shortfall = new \ReflectionMethod(PayrollComputationService::class, 'resolveFixedRegularDayRegularPayShortfall');
$shortfall->setAccessible(true);
$svc = app(PayrollComputationService::class);

$recomputed = $compute->invoke($svc, $days, $dailyRate);
echo "\n=== Recomputed deductions ===\n";
echo 'total_deduction='.($recomputed['total_deduction'] ?? 'null')."\n";
foreach ((array) ($recomputed['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').': details='.($row['details'] ?? '').' ded='.($row['deduction_amount'] ?? 'null')."\n";
}
$gross = (float) ($summary['fixed_semi_monthly_basic_gross'] ?? 8250);
echo 'expected net from recompute='.round($gross - (float) ($recomputed['total_deduction'] ?? 0), 2)."\n";
$countMethod = new \ReflectionMethod(PayrollComputationService::class, 'countFixedRegularPresentDayUnits');
$countMethod->setAccessible(true);
$presentUnits = (float) $countMethod->invoke($svc, $days);
$deductionBased = round($gross - (float) ($recomputed['total_deduction'] ?? 0), 2);
$presentCapped = round($presentUnits * $dailyRate, 2);
$simulatedNet = round(min($deductionBased, $presentCapped), 2);
echo "presentUnits={$presentUnits} presentCapped={$presentCapped} deductionBased={$deductionBased} simulatedNet={$simulatedNet}\n";

$dayBasedRegular = 0.0;
echo "\n=== Per-day regular pay ===\n";
foreach ($days as $day) {
    if (! is_array($day)) {
        continue;
    }
    $required = (int) ($day['required_minutes'] ?? 0);
    if ($required <= 0 || (bool) ($day['is_rest_day'] ?? false)) {
        continue;
    }
    $status = (string) ($day['status'] ?? '');
    $regPay = max(0.0, (float) ($day['regular_pay'] ?? 0));
    $dayBasedRegular += $regPay;
    $sf = $shortfall->invoke($svc, $day, $dailyRate);
    $label = (string) ($day['tardiness_label'] ?? '');
    $lateDed = (int) ($day['late_deduction_minutes'] ?? 0);
    if ($sf > 0.0001 || $lateDed > 0 || $label !== '' && $label !== 'Present') {
        echo ($day['date'] ?? '?')." status={$status} regular_pay={$regPay} shortfall={$sf} late_ded={$lateDed} label={$label}\n";
    }
}
echo "Sum day-based regular_pay={$dayBasedRegular}\n";

$presentDays = 0.0;
$scheduled = 0;
echo "\n=== All scheduled days ===\n";
foreach ($days as $day) {
    if (! is_array($day)) {
        continue;
    }
    $required = (int) ($day['required_minutes'] ?? 0);
    if ($required <= 0 || (bool) ($day['is_rest_day'] ?? false)) {
        continue;
    }
    $scheduled++;
    $status = (string) ($day['status'] ?? '');
    $regPay = max(0.0, (float) ($day['regular_pay'] ?? 0));
    $mins = 0;
    foreach ((array) ($day['breakdown'] ?? []) as $entry) {
        if (is_array($entry) && ($entry['component'] ?? '') === 'regular_pay') {
            $mins += (int) ($entry['minutes'] ?? 0);
        }
    }
    if (in_array($status, ['worked', 'halfday'], true) && $regPay > 0) {
        $presentDays += $mins > 0 ? round($mins / $required, 4) : 1.0;
    }
    echo ($day['date'] ?? '?')." status={$status} regPay={$regPay} mins={$mins}/{$required} label=".($day['tardiness_label'] ?? '')."\n";
}
echo "scheduled={$scheduled} presentDays≈{$presentDays}\n";
echo '8250 - dailyRate='.round(8250 - $dailyRate, 2)."\n";
echo '12 * dailyRate='.round(12 * $dailyRate, 2)."\n";
foreach ((array) ($summary['daily_computation_earning_lines'] ?? []) as $line) {
    if (is_array($line) && str_contains(strtolower((string) ($line['key'] ?? '')), 'holiday')) {
        echo 'holiday line: '.json_encode($line)."\n";
    }
}
foreach ((array) ($summary['payslip_earning_lines'] ?? []) as $line) {
    if (is_array($line) && (str_contains(strtolower((string) ($line['label'] ?? '')), 'leave') || str_contains(strtolower((string) ($line['key'] ?? '')), 'leave'))) {
        echo 'leave earning: '.json_encode($line)."\n";
    }
}
echo 'unworked holiday units='.($summary['unworked_holiday_present_day_units'] ?? 'null')."\n";
foreach ($days as $day) {
    if (! is_array($day) || ($day['date'] ?? '') !== '2026-08-31') {
        continue;
    }
    echo "\nAug 31 day: ".json_encode($day, JSON_PRETTY_PRINT)."\n";
    echo 'Aug 31 shortfall='.$shortfall->invoke($svc, $day, $dailyRate)."\n";
}
foreach ($days as $day) {
    if (! is_array($day) || ($day['status'] ?? '') !== 'leave') {
        continue;
    }
    echo ($day['date'] ?? '?').' leave shortfall='.$shortfall->invoke($svc, $day, $dailyRate)."\n";
}
echo '13 * dailyRate='.round(13 * $dailyRate, 2)."\n";
echo '14 * dailyRate='.round(14 * $dailyRate, 2)."\n";
echo 'User expected net (7615.44) implies deduction='.round($gross - 7615.44, 2)."\n";

$view = app(PayslipService::class)->frozenSnapshotForPayslipView($snap);
$viewSummary = is_array($view['summary'] ?? null) ? $view['summary'] : [];
$viewBd = is_array($viewSummary['attendance_pay_breakdown'] ?? null) ? $viewSummary['attendance_pay_breakdown'] : [];
$snap['summary']['regular_fixed_present_day_cap_applied'] = true;
$snap['summary']['regular_pay_present_day_units'] = $presentUnits;
foreach ((array) ($snap['summary']['daily_computation_earning_lines'] ?? []) as $i => $line) {
    if (is_array($line) && str_contains(strtolower((string) ($line['key'] ?? '')), 'regular')) {
        $snap['summary']['daily_computation_earning_lines'][$i]['amount'] = $simulatedNet;
        $snap['summary']['daily_computation_earning_lines'][$i]['display_amount'] = $simulatedNet;
        $snap['summary']['daily_computation_earning_lines'][$i]['metadata']['regular_fixed_present_day_cap_applied'] = true;
    }
}
$view2 = app(PayslipService::class)->frozenSnapshotForPayslipView($snap);
$view2Summary = is_array($view2['summary'] ?? null) ? $view2['summary'] : [];
$view2Bd = is_array($view2Summary['attendance_pay_breakdown'] ?? null) ? $view2Summary['attendance_pay_breakdown'] : [];
echo "\n=== After view (simulated cap flag) ===\n";
echo 'total_deduction='.($view2Bd['total_deduction'] ?? 'null')."\n";
echo 'after_reductions='.($view2Bd['regular_pay_after_reductions'] ?? 'null')."\n";
foreach ((array) ($view2Summary['daily_computation_earning_lines'] ?? []) as $line) {
    if (is_array($line) && str_contains(strtolower((string) ($line['key'] ?? '')), 'regular')) {
        echo 'regular line amount='.($line['amount'] ?? '').' display='.($line['display_amount'] ?? '')."\n";
    }
}
