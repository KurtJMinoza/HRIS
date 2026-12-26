<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$users = User::query()
    ->where('name', 'like', '%Derayal%')
    ->orWhere('name', 'like', '%Ritchelle%')
    ->orWhere('name', 'like', '%Pacenio%')
    ->get(['id', 'name', 'employee_code', 'employment_status', 'employment_type', 'monthly_salary']);

if ($users->isEmpty()) {
    echo "No matching user\n";
    exit(1);
}

foreach ($users as $user) {
    echo "=== User {$user->id} {$user->name} ({$user->employee_code}) ===\n";
    echo 'employment_status='.($user->employment_status ?? 'null')."\n";
    echo 'employment_type='.($user->employment_type ?? 'null')."\n";
    echo 'monthly_salary='.($user->monthly_salary ?? 'null')."\n";
    echo "\n";

    $payslips = Payslip::query()
        ->where('user_id', $user->id)
        ->orderByDesc('id')
        ->limit(3)
        ->get();

    foreach ($payslips as $p) {
        echo "--- Payslip id={$p->id} batch={$p->payroll_batch_run_id} ---\n";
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
            'from_date',
            'to_date',
        ] as $key) {
            echo "{$key}=".json_encode($summary[$key] ?? null)."\n";
        }

        $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
        echo 'attendance total_deduction='.json_encode($breakdown['total_deduction'] ?? null)."\n";
        echo 'regular_pay_after_reductions='.json_encode($breakdown['regular_pay_after_reductions'] ?? null)."\n";
        foreach ((array) ($breakdown['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            echo '  row '.($row['key'] ?? '?').' ded='.($row['deduction_amount'] ?? 'null').' details='.($row['details'] ?? '')."\n";
        }

        echo "stored regular pay lines:\n";
        foreach ((array) ($summary['daily_computation_earning_lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = strtolower((string) ($line['key'] ?? ''));
            if (! str_contains($key, 'regular')) {
                continue;
            }
            echo json_encode([
                'amount' => $line['amount'] ?? null,
                'display_amount' => $line['display_amount'] ?? null,
                'units' => $line['units'] ?? null,
                'metadata' => $line['metadata'] ?? null,
            ], JSON_PRETTY_PRINT)."\n";
        }

        $viewSvc = app(PayslipService::class);
        $viewSnap = $viewSvc->frozenSnapshotForPayslipView($snap);
        $viewSummary = is_array($viewSnap['summary'] ?? null) ? $viewSnap['summary'] : [];
        echo "after view transform regular pay lines:\n";
        foreach ((array) ($viewSummary['daily_computation_earning_lines'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $key = strtolower((string) ($line['key'] ?? ''));
            if (! str_contains($key, 'regular')) {
                continue;
            }
            echo json_encode([
                'amount' => $line['amount'] ?? null,
                'display_amount' => $line['display_amount'] ?? null,
                'units' => $line['units'] ?? null,
                'computed_amount' => $line['computed_amount'] ?? null,
            ], JSON_PRETTY_PRINT)."\n";
        }

        $viewBreakdown = is_array($viewSummary['attendance_pay_breakdown'] ?? null) ? $viewSummary['attendance_pay_breakdown'] : [];
        echo 'view total_deduction='.json_encode($viewBreakdown['total_deduction'] ?? null)."\n";
        echo 'view regular_pay_after_reductions='.json_encode($viewBreakdown['regular_pay_after_reductions'] ?? null)."\n";

        echo "absent days in snapshot:\n";
        foreach ((array) ($snap['days'] ?? $summary['days'] ?? []) as $day) {
            if (! is_array($day)) {
                continue;
            }
            $status = strtolower((string) ($day['status'] ?? ''));
            if ($status === 'absent' || str_contains($status, 'absent')) {
                echo json_encode([
                    'date' => $day['date'] ?? null,
                    'status' => $day['status'] ?? null,
                    'regular_pay' => $day['regular_pay'] ?? null,
                ])."\n";
            }
        }
        echo "\n";
    }
}
