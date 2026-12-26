<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;

$targets = [
    ['last' => 'Magbanua', 'first' => 'Reymund'],
    ['last' => 'Pruevas', 'first' => 'Alejandro'],
];

foreach ($targets as $t) {
    $user = User::query()->withoutGlobalScopes()
        ->where('last_name', 'like', "%{$t['last']}%")
        ->where('first_name', 'like', "%{$t['first']}%")
        ->first();
    if (! $user) {
        echo "NOT FOUND {$t['last']}\n";
        continue;
    }

    echo "\n================ {$user->name} id={$user->id} {$user->employee_code}\n";
    echo "type={$user->employment_type} status={$user->employment_status} monthly={$user->monthly_salary} monthly_rate={$user->monthly_rate} daily={$user->daily_rate} hourly={$user->hourly_rate} company={$user->company_id} branch={$user->branch_id} sched={$user->working_schedule_id} paycycle={$user->pay_cycle_id}\n";

    $p = Payslip::query()
        ->where('user_id', $user->id)
        ->whereDate('pay_period_start', '2026-09-26')
        ->orderByDesc('id')
        ->first();
    if (! $p) {
        echo "no payslip for 2026-09-26\n";
        continue;
    }
    echo "payslip id={$p->id} batch={$p->payroll_batch_run_id} status=".($p->status ?? '?')." period={$p->pay_period_start}..{$p->pay_period_end}\n";
    foreach (['gross_pay', 'total_earnings', 'total_deductions', 'net_pay'] as $col) {
        if (array_key_exists($col, $p->getAttributes())) {
            echo "  {$col}={$p->{$col}}\n";
        }
    }

    $snap = is_string($p->snapshot) ? json_decode($p->snapshot, true) : $p->snapshot;
    $summary = is_array($snap['summary'] ?? null) ? $snap['summary'] : [];
    echo "summary scalar keys:\n";
    foreach ($summary as $k => $v) {
        if (is_scalar($v) || $v === null) {
            echo "  {$k}=".json_encode($v)."\n";
        }
    }

    echo "earning lines:\n";
    foreach ((array) ($summary['daily_computation_earning_lines'] ?? []) as $line) {
        if (is_array($line)) {
            echo '  '.json_encode(array_intersect_key($line, array_flip(['key', 'label', 'units', 'rate', 'amount', 'display_amount'])))."\n";
        }
    }

    $breakdown = is_array($summary['attendance_pay_breakdown'] ?? null) ? $summary['attendance_pay_breakdown'] : [];
    echo 'attendance breakdown: total_deduction='.json_encode($breakdown['total_deduction'] ?? null).' scheduled_days='.json_encode($breakdown['scheduled_days_count'] ?? null)."\n";
    foreach ((array) ($breakdown['rows'] ?? []) as $row) {
        if (is_array($row)) {
            echo '  row '.($row['key'] ?? '?').' ded='.($row['deduction_amount'] ?? 'null').' '.($row['details'] ?? '')."\n";
        }
    }

    echo 'after_reductions='.json_encode($breakdown['regular_pay_after_reductions'] ?? null).' fixed_after='.json_encode($breakdown['fixed_basic_pay_after_reductions'] ?? null)."\n";
    echo 'snapshot top keys: '.implode(',', array_keys($snap))."\n";
    $days = $snap['daily_computation_days'] ?? $snap['days'] ?? $summary['daily_computation_days'] ?? [];
    echo 'days ('.count($days).'):'."\n";
    foreach ((array) $days as $day) {
        if (! is_array($day)) {
            continue;
        }
        $keep = [];
        foreach ($day as $k => $v) {
            if (is_scalar($v) || $v === null) {
                if ($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '') {
                    continue;
                }
                $keep[$k] = $v;
            }
        }
        echo '  '.json_encode($keep)."\n";
    }
}
