<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\BankPayrollExportService;
use App\Services\PayrollReportService;
use App\Services\PayslipService;

$start = $argv[1] ?? '2026-08-26';
$end = $argv[2] ?? '2026-09-10';

$payslipService = app(PayslipService::class);
$bankService = app(BankPayrollExportService::class);
$reportService = app(PayrollReportService::class);
$rowMethod = new ReflectionMethod($reportService, 'rowForPayslip');
$rowMethod->setAccessible(true);
$exportMethod = new ReflectionMethod($bankService, 'exportNetPay');
$exportMethod->setAccessible(true);

$runs = PayrollBatchRun::query()
    ->whereDate('pay_period_start', $start)
    ->whereDate('pay_period_end', $end)
    ->where('status', PayrollBatchRun::STATUS_FINALIZED)
    ->get();

$payslips = Payslip::query()
    ->whereIn('payroll_batch_run_id', $runs->pluck('id'))
    ->whereNull('voided_at')
    ->whereIn('status', Payslip::lockingStatuses())
    ->with('employee:id,employee_code,first_name,last_name,middle_name')
    ->get();

$hris = 0.0;
$report = 0.0;
$bank = 0.0;
$reportGross = 0.0;
$displayGross = 0.0;
$deltas = [];

foreach ($payslips as $payslip) {
    $metrics = $payslipService->frozenPayslipLineMetrics($payslip);
    $row = $rowMethod->invoke($reportService, $payslip);
    $bankNet = $exportMethod->invoke($bankService, $payslip);
    $hNet = round((float) $metrics['net_pay'], 2);
    $rNet = round((float) $row['net_pay'], 2);
    $hris += $hNet;
    $report += $rNet;
    $bank += $bankNet;
    $reportGross += round((float) $row['gross_earnings'], 2);

    $snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
    $view = $payslipService->frozenSnapshotForPayslipView(is_array($snapshot) ? $snapshot : []);
    $displayGross += round((float) ($view['summary']['display_gross_pay'] ?? 0), 2);

    $delta = round($bankNet - $hNet, 2);
    if (abs($delta) > 0.01 || abs($rNet - $hNet) > 0.01) {
        $employee = $payslip->employee;
        $name = $employee instanceof User ? $employee->display_name : "User {$payslip->user_id}";
        $deltas[] = compact('name', 'hNet', 'rNet', 'bankNet', 'delta');
    }
}

echo "Period {$start} to {$end}\n";
echo 'HRIS net: '.round($hris, 2)."\n";
echo 'Report net: '.round($report, 2)."\n";
echo 'Bank export net (all payslips): '.round($bank, 2)."\n";
echo 'Report gross: '.round($reportGross, 2)."\n";
echo 'Display gross sum: '.round($displayGross, 2)."\n";
echo 'Bank - HRIS: '.round($bank - $hris, 2)."\n";
echo 'Display gross - Report gross: '.round($displayGross - $reportGross, 2)."\n\n";

usort($deltas, fn ($a, $b) => abs($b['delta']) <=> abs($a['delta']));
foreach (array_slice($deltas, 0, 20) as $d) {
    echo "{$d['name']}: hris={$d['hNet']} report={$d['rNet']} bank={$d['bankNet']} delta={$d['delta']}\n";
}

$payload = $bankService->buildExportPayloadForCutoffDates($start, $end, BankPayrollExportService::BANK_AUB);
echo "\nBank export eligible total_salary: ".round((float) $payload['total_salary'], 2)."\n";
echo 'Bank export eligible_count: '.(int) $payload['eligible_count']."\n";
