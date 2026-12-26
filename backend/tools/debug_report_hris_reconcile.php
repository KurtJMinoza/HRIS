<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Company;
use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Services\PayrollReportService;
use App\Services\PayslipService;

$periodStart = $argv[1] ?? '2026-08-26';
$periodEnd = $argv[2] ?? '2026-09-10';

$payslipService = app(PayslipService::class);
$reportService = app(PayrollReportService::class);
$rowMethod = new ReflectionMethod($reportService, 'rowForPayslip');
$rowMethod->setAccessible(true);

$runs = PayrollBatchRun::query()
    ->whereDate('pay_period_start', $periodStart)
    ->whereDate('pay_period_end', $periodEnd)
    ->where('payroll_module', PayrollBatchRun::MODULE_STANDARD)
    ->where('status', '!=', PayrollBatchRun::STATUS_VOIDED)
    ->get();

echo "Period {$periodStart} to {$periodEnd}, runs: {$runs->count()}\n\n";

$grandHris = 0.0;
$grandReport = 0.0;

foreach ($runs as $run) {
    $companyId = (int) ($run->company_id ?? 0);
    $companyName = $companyId > 0 ? (Company::query()->find($companyId)?->name ?? "Company {$companyId}") : 'Unknown';

    $payslips = Payslip::query()
        ->where('payroll_batch_run_id', $run->id)
        ->whereNull('voided_at')
        ->whereIn('status', Payslip::lockingStatuses())
        ->get();

    if ($payslips->isEmpty()) {
        continue;
    }

    $hrisNet = 0.0;
    $reportNet = 0.0;
    $deltas = [];

    foreach ($payslips as $payslip) {
        $snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
        $displayTotals = is_array($snapshot)
            ? $payslipService->payslipDisplayTotalsFromSnapshot($snapshot)
            : ['net_pay' => (float) $payslip->net_pay];
        $row = $rowMethod->invoke($reportService, $payslip);
        $hNet = round((float) ($displayTotals['net_pay'] ?? $payslip->net_pay), 2);
        $rNet = round((float) $row['net_pay'], 2);
        $hrisNet += $hNet;
        $reportNet += $rNet;
        $delta = round($rNet - $hNet, 2);
        if (abs($delta) > 0.01) {
            $employee = $payslip->employee;
            $name = $employee?->display_name ?? "User {$payslip->user_id}";
            $deltas[] = ['name' => $name, 'hNet' => $hNet, 'rNet' => $rNet, 'delta' => $delta];
        }
    }

    $hrisNet = round($hrisNet, 2);
    $reportNet = round($reportNet, 2);
    $diff = round($reportNet - $hrisNet, 2);
    $grandHris += $hrisNet;
    $grandReport += $reportNet;

    if (abs($diff) > 0.01 || count($deltas) > 0) {
        echo "{$companyName}: report={$reportNet} hris={$hrisNet} diff={$diff} ({$payslips->count()} payslips)\n";
        usort($deltas, fn ($a, $b) => abs($b['delta']) <=> abs($a['delta']));
        foreach (array_slice($deltas, 0, 8) as $d) {
            echo "  {$d['name']}: report={$d['rNet']} hris={$d['hNet']} delta={$d['delta']}\n";
        }
        if (count($deltas) > 8) {
            echo '  ... '.(count($deltas) - 8)." more\n";
        }
        echo "\n";
    }
}

echo 'GRAND TOTAL report='.round($grandReport, 2).' hris='.round($grandHris, 2).' diff='.round($grandReport - $grandHris, 2)."\n";
