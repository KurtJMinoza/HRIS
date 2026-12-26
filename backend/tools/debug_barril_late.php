<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$user = User::query()
    ->where('name', 'like', '%Barril%')
    ->orWhere('name', 'like', '%Baldivas%')
    ->first();

if (! $user) {
    $user = User::query()->where('employee_code', 'like', '%Barril%')->first();
}

if (! $user) {
    echo "Employee not found\n";
    exit(1);
}

echo "=== {$user->name} (id={$user->id}, code=".($user->employee_code ?? 'n/a').") ===\n";
echo 'status='.($user->employment_status ?? '').' type='.($user->employment_type ?? '')."\n\n";

$p = Payslip::query()->where('user_id', $user->id)->orderByDesc('id')->first();
if (! $p) {
    echo "No payslip\n";
    exit(1);
}

echo "Payslip id={$p->id} batch={$p->payroll_batch_run_id}\n";
$snap = is_string($p->snapshot) ? json_decode($p->snapshot, true) : $p->snapshot;
$summary = is_array($snap['summary'] ?? null) ? $snap['summary'] : [];

echo 'regular_fixed='.json_encode($summary['regular_fixed_semi_monthly_payroll'] ?? null)."\n";
echo 'daily_rate='.($summary['daily_rate'] ?? 'null')."\n";
echo 'basic_pay_this_period='.($summary['basic_pay_this_period'] ?? 'null')."\n";
echo 'attendance_deduction='.($summary['attendance_deduction'] ?? 'null')."\n\n";

$bd = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
echo 'attendance breakdown total_deduction='.($bd['total_deduction'] ?? 'null')."\n";
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').': details='.($row['details'] ?? '').' ded='.($row['deduction_amount'] ?? 'null')."\n";
}

$days = (array) ($snap['days'] ?? $snap['daily_computation_days'] ?? []);
echo "\nDays with late/tardiness:\n";
foreach ($days as $day) {
    if (! is_array($day)) {
        continue;
    }
    $late = (int) ($day['late_deduction_minutes'] ?? 0);
    $ut = (int) ($day['undertime_deduction_minutes'] ?? 0);
    $label = (string) ($day['tardiness_label'] ?? '');
    $status = (string) ($day['tardiness_status'] ?? '');
    if ($late <= 0 && $ut <= 0 && $label === '' && $status === '') {
        continue;
    }
    echo ($day['date'] ?? '?').' status='.($day['status'] ?? '')." late_ded={$late} ut={$ut} tardiness_status={$status} label={$label}\n";
    echo '  worked_min='.($day['worked_minutes'] ?? 0).' required='.($day['required_minutes'] ?? 0).' regular_pay='.($day['regular_pay'] ?? 0)."\n";
    foreach ((array) ($day['breakdown'] ?? []) as $entry) {
        if (! is_array($entry)) {
            continue;
        }
        $comp = (string) ($entry['component'] ?? '');
        if (in_array($comp, ['regular_pay', 'late_deduction'], true) || str_contains($comp, 'late')) {
            echo "  [{$comp}] mins=".($entry['minutes'] ?? '').' amt='.($entry['amount'] ?? '')."\n";
        }
    }
}

$view = app(PayslipService::class)->frozenSnapshotForPayslipView($snap);
$viewBd = is_array($view['summary']['attendance_pay_breakdown'] ?? null) ? $view['summary']['attendance_pay_breakdown'] : [];
echo "\n=== After view processing ===\n";
foreach ((array) ($viewBd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    if (in_array($row['key'] ?? '', ['late', 'undertime', 'half_day', 'attendance_adjustment'], true)) {
        echo '  '.($row['key'] ?? '?').': details='.($row['details'] ?? '').' ded='.($row['deduction_amount'] ?? 'null')."\n";
    }
}
echo 'after_reductions='.($viewBd['regular_pay_after_reductions'] ?? 'null')."\n";

$compute = new \ReflectionMethod(\App\Services\PayrollComputationService::class, 'computeFixedRegularAttendanceDeductions');
$compute->setAccessible(true);
$recomputed = $compute->invoke(app(\App\Services\PayrollComputationService::class), $days, (float) ($summary['daily_rate'] ?? 0));
echo "\n=== Recomputed fixed attendance deductions ===\n";
echo 'total_deduction='.($recomputed['total_deduction'] ?? 'null')."\n";
foreach ((array) ($recomputed['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    if (in_array($row['key'] ?? '', ['late', 'absence', 'undertime'], true)) {
        echo '  '.($row['key'] ?? '?').': details='.($row['details'] ?? '').' ded='.($row['deduction_amount'] ?? 'null')."\n";
    }
}
echo 'expected net='.round((float) ($summary['fixed_semi_monthly_basic_gross'] ?? 10000) - (float) ($recomputed['total_deduction'] ?? 0), 2)."\n";
