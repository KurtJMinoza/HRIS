<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$start = $argv[1] ?? '2026-08-26';
$end = $argv[2] ?? '2026-09-10';

$payslipService = app(PayslipService::class);

$runIds = PayrollBatchRun::query()
    ->whereDate('pay_period_start', $start)
    ->whereDate('pay_period_end', $end)
    ->where('status', PayrollBatchRun::STATUS_FINALIZED)
    ->pluck('id');

$payslips = Payslip::query()
    ->whereIn('payroll_batch_run_id', $runIds)
    ->whereNull('voided_at')
    ->whereIn('status', Payslip::lockingStatuses())
    ->with('employee:id,employee_code,first_name,last_name,middle_name,suffix')
    ->get();

$drifts = [];
$totalDrift = 0.0;

foreach ($payslips as $payslip) {
    $metrics = $payslipService->frozenPayslipLineMetrics($payslip);
    $metricsNet = round((float) $metrics['net_pay'], 2);

    $snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
    if (! is_array($snapshot)) {
        continue;
    }

    $normalized = $payslipService->normalizeSnapshotForPayslipView($snapshot);
    $viewNet = round((float) ($normalized['summary']['display_net_pay'] ?? 0), 2);
    $displayTotals = $payslipService->payslipDisplayTotalsFromSnapshot($snapshot);
    $uiNet = round((float) ($displayTotals['net_pay'] ?? 0), 2);
    $storedNet = round((float) $payslip->net_pay, 2);

    $viewDelta = round($viewNet - $metricsNet, 2);
    $uiDelta = round($uiNet - $metricsNet, 2);

    if (abs($viewDelta) > 0.015 || abs($uiDelta) > 0.015) {
        $employee = $payslip->employee;
        $name = $employee instanceof User ? $employee->display_name : "User {$payslip->user_id}";
        $code = $employee instanceof User ? (string) ($employee->employee_code ?? '') : '';
        $summary = is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [];
        $hasPaidLeaveSplit = false;
        foreach (array_merge(
            $summary['daily_computation_earning_lines'] ?? [],
            $summary['payslip_earning_lines'] ?? []
        ) as $line) {
            if (! is_array($line)) {
                continue;
            }
            if (! empty($line['metadata']['included_in_fixed_semi_monthly_basic'])) {
                $hasPaidLeaveSplit = true;
                break;
            }
        }

        $drifts[] = [
            'payslip_id' => (int) $payslip->id,
            'user_id' => (int) $payslip->user_id,
            'name' => $name,
            'code' => $code,
            'metrics_net' => $metricsNet,
            'view_net' => $viewNet,
            'ui_net' => $uiNet,
            'stored_net' => $storedNet,
            'view_delta' => $viewDelta,
            'ui_delta' => $uiDelta,
            'paid_leave_split' => $hasPaidLeaveSplit,
            'total_deduction' => round((float) ($summary['attendance_pay_breakdown']['total_deduction'] ?? 0), 2),
        ];
        $totalDrift += $viewDelta;
    }
}

usort($drifts, fn ($a, $b) => abs($b['view_delta']) <=> abs($a['view_delta']));

echo "Period {$start} to {$end}\n";
echo 'Finalized payslips checked: '.$payslips->count()."\n";
echo 'Display net drift cases: '.count($drifts)."\n";
echo 'Sum of view deltas: '.round($totalDrift, 2)."\n\n";

foreach ($drifts as $d) {
    echo sprintf(
        "payslip=%d %s (%s) metrics=%.2f view=%.2f ui=%.2f stored=%.2f delta=%.2f paid_leave_split=%s attendance_ded=%.2f\n",
        $d['payslip_id'],
        $d['name'],
        $d['code'],
        $d['metrics_net'],
        $d['view_net'],
        $d['ui_net'],
        $d['stored_net'],
        $d['view_delta'],
        $d['paid_leave_split'] ? 'yes' : 'no',
        $d['total_deduction']
    );
}
