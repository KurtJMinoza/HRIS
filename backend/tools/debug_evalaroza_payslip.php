<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$user = User::query()
    ->where('employee_code', 'EMP-1700')
    ->orWhere('name', 'like', '%Evalaroza%')
    ->first();

if (! $user) {
    echo "User not found\n";
    exit(1);
}

echo "=== User {$user->id} {$user->name} ({$user->employee_code}) ===\n";
echo 'employment_status='.($user->employment_status ?? 'null')."\n";
echo 'employment_type='.($user->employment_type ?? 'null')."\n";
echo 'monthly_salary='.($user->monthly_salary ?? 'null')."\n\n";

$p = Payslip::query()
    ->where('user_id', $user->id)
    ->orderByDesc('id')
    ->first();

if (! $p) {
    echo "No payslip\n";
    exit(1);
}

echo "Payslip id={$p->id} batch={$p->payroll_batch_run_id} period={$p->pay_period_start} to {$p->pay_period_end}\n";
$snap = is_string($p->snapshot) ? json_decode($p->snapshot, true) : $p->snapshot;
$summary = is_array($snap['summary'] ?? null) ? $snap['summary'] : [];

foreach ([
    'regular_fixed_semi_monthly_payroll',
    'fixed_semi_monthly_basic_gross',
    'basic_pay_this_period',
    'attendance_deduction',
    'daily_rate',
    'regular_pay_present_day_units',
    'regular_fixed_present_day_cap_applied',
    'monthly_basic_salary',
    'semi_monthly_basic_salary',
] as $key) {
    echo "{$key}=".json_encode($summary[$key] ?? null)."\n";
}

$breakdown = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
echo 'attendance total_deduction='.json_encode($breakdown['total_deduction'] ?? null)."\n";
echo 'regular_pay_after_reductions='.json_encode($breakdown['regular_pay_after_reductions'] ?? null)."\n";
echo 'scheduled_days='.json_encode($breakdown['scheduled_days_count'] ?? null)."\n";
foreach ((array) ($breakdown['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  row '.($row['key'] ?? '?').' ded='.($row['deduction_amount'] ?? 'null').' details='.($row['details'] ?? '')."\n";
}

echo "\nstored regular pay lines:\n";
foreach ((array) ($summary['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    if (! str_contains(strtolower((string) ($line['key'] ?? '')), 'regular')) {
        continue;
    }
    echo json_encode($line, JSON_PRETTY_PRINT)."\n";
}

$viewSvc = app(PayslipService::class);
$viewSnap = $viewSvc->frozenSnapshotForPayslipView($snap);
$viewSummary = is_array($viewSnap['summary'] ?? null) ? $viewSnap['summary'] : [];
echo "\nafter view transform:\n";
foreach ((array) ($viewSummary['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line) || ! str_contains(strtolower((string) ($line['key'] ?? '')), 'regular')) {
        continue;
    }
    echo json_encode([
        'amount' => $line['amount'] ?? null,
        'display_amount' => $line['display_amount'] ?? null,
        'units' => $line['units'] ?? null,
    ], JSON_PRETTY_PRINT)."\n";
}

$days = is_array($snap['days'] ?? null) ? $snap['days'] : (is_array($summary['days'] ?? null) ? $summary['days'] : []);
echo "\nday statuses:\n";
foreach ($days as $day) {
    if (! is_array($day)) {
        continue;
    }
    echo ($day['date'] ?? '?').' status='.($day['status'] ?? '?')
        .' regular_pay='.($day['regular_pay'] ?? 'null')
        .' late='.($day['late_deduction_minutes'] ?? 0)
        .' ut='.($day['undertime_deduction_minutes'] ?? 0)."\n";
}
