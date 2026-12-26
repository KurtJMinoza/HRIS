<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;

$userId = 1691;
$user = User::find($userId);
if (! $user) {
    echo "User {$userId} not found\n";
    exit(1);
}

echo "=== User {$user->name} ===\n";
echo 'employment_status='.($user->employment_status ?? 'null')."\n";
echo 'employment_type='.($user->employment_type ?? 'null')."\n";
echo 'monthly_salary='.($user->monthly_salary ?? 'null')."\n";
echo 'basic_salary='.($user->basic_salary ?? 'null')."\n\n";

$p = Payslip::query()->where('user_id', $userId)->orderByDesc('id')->first();
if (! $p) {
    echo "No payslip\n";
    exit(1);
}

echo "Payslip id={$p->id} batch={$p->payroll_batch_run_id}\n";
$snap = is_string($p->snapshot) ? json_decode($p->snapshot, true) : $p->snapshot;
$summary = is_array($snap['summary'] ?? null) ? $snap['summary'] : [];

foreach ([
    'regular_fixed_semi_monthly_payroll',
    'fixed_semi_monthly_basic_gross',
    'semi_monthly_basic_salary',
    'basic_pay_this_period',
    'attendance_deduction',
    'monthly_basic_salary',
    'daily_rate',
] as $key) {
    echo "{$key}=".json_encode($summary[$key] ?? null)."\n";
}

$breakdown = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
echo "\nattendance_pay_breakdown.total_deduction=".json_encode($breakdown['total_deduction'] ?? null)."\n";
echo 'regular_pay_after_reductions='.json_encode($breakdown['regular_pay_after_reductions'] ?? null)."\n";
echo "rows:\n";
foreach ((array) ($breakdown['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    echo '  '.($row['key'] ?? '?').' ded='.($row['deduction_amount'] ?? 'null').' amt='.($row['amount'] ?? 'null').' details='.($row['details'] ?? '')."\n";
}

echo "\nregular pay lines:\n";
foreach ((array) ($summary['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    $key = strtolower((string) ($line['key'] ?? ''));
    if (! str_contains($key, 'regular')) {
        continue;
    }
    echo json_encode([
        'key' => $line['key'] ?? null,
        'amount' => $line['amount'] ?? null,
        'display_amount' => $line['display_amount'] ?? null,
        'units' => $line['units'] ?? null,
        'metadata' => $line['metadata'] ?? null,
    ], JSON_PRETTY_PRINT)."\n";
}

echo "\nabsent/halfday/leave days:\n";
$viewSvc = app(\App\Services\PayslipService::class);
$viewSnap = $viewSvc->frozenSnapshotForPayslipView($snap);
$viewSummary = is_array($viewSnap['summary'] ?? null) ? $viewSnap['summary'] : [];
echo "\n=== After frozenSnapshotForPayslipView ===\n";
foreach ((array) ($viewSummary['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    $key = strtolower((string) ($line['key'] ?? ''));
    if (! str_contains($key, 'regular')) {
        continue;
    }
    echo 'regular line amount='.($line['amount'] ?? 'null').' display='.($line['display_amount'] ?? 'null')."\n";
}
$viewBd = is_array($viewSummary['attendance_pay_breakdown'] ?? null) ? $viewSummary['attendance_pay_breakdown'] : [];
echo 'after_reductions='.($viewBd['regular_pay_after_reductions'] ?? 'null').' total_deduction='.($viewBd['total_deduction'] ?? 'null')."\n";
foreach ((array) ($viewBd['rows'] ?? []) as $row) {
    if (! is_array($row)) {
        continue;
    }
    if (($row['key'] ?? '') === 'attendance_adjustment') {
        echo '  STILL HAS attendance_adjustment ded='.($row['deduction_amount'] ?? '')."\n";
    }
}

echo "\nabsent/halfday/leave days:\n";
foreach ((array) ($snap['days'] ?? $snap['daily_computation_days'] ?? []) as $day) {
    if (! is_array($day)) {
        continue;
    }
    $status = strtolower((string) ($day['status'] ?? ''));
    if (! in_array($status, ['absent', 'halfday', 'leave', 'worked'], true)) {
        continue;
    }
    if ($status === 'worked' && empty($day['late_deduction_minutes']) && empty($day['undertime_deduction_minutes'])) {
        continue;
    }
    echo ($day['date'] ?? '?')." status={$status} regular_pay=".($day['regular_pay'] ?? 'null');
    foreach ((array) ($day['breakdown'] ?? []) as $entry) {
        if (is_array($entry)) {
            echo ' ['.($entry['component'] ?? '').']';
        }
    }
    echo "\n";
}
