<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Company;
use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$start = $argv[1] ?? '2026-08-26';
$end = $argv[2] ?? '2026-09-10';
$format = $argv[3] ?? 'json';

$payslipService = app(PayslipService::class);

$runs = PayrollBatchRun::query()
    ->whereDate('pay_period_start', $start)
    ->whereDate('pay_period_end', $end)
    ->where('status', PayrollBatchRun::STATUS_FINALIZED)
    ->whereIn('payroll_module', [PayrollBatchRun::MODULE_STANDARD, PayrollBatchRun::MODULE_CONSULTANT])
    ->orderBy('payroll_module')
    ->orderBy('company_id')
    ->get();

/** @var array<string, array{company_name: string, module: string, company_id: int|null, employees: list<array<string, mixed>>, total_net_pay: float}> $groups */
$groups = [];
$grandTotal = 0.0;
$grandCount = 0;

foreach ($runs as $run) {
    $module = (string) $run->payroll_module;
    if ($module === PayrollBatchRun::MODULE_CONSULTANT) {
        $groupKey = 'consultant|Consultant';
        $companyName = 'Consultant';
        $companyId = null;
    } else {
        $companyId = (int) ($run->company_id ?? 0);
        $companyName = $companyId > 0
            ? (Company::query()->find($companyId)?->name ?? "Company {$companyId}")
            : 'Unknown';
        $groupKey = "standard|{$companyId}|{$companyName}";
    }

    if (! isset($groups[$groupKey])) {
        $groups[$groupKey] = [
            'company_name' => $companyName,
            'module' => $module,
            'company_id' => $companyId ?: null,
            'employees' => [],
            'total_net_pay' => 0.0,
        ];
    }

    $payslips = Payslip::query()
        ->where('payroll_batch_run_id', $run->id)
        ->whereNull('voided_at')
        ->whereIn('status', Payslip::lockingStatuses())
        ->with('employee:id,employee_code,first_name,last_name,middle_name,suffix,name')
        ->get();

    foreach ($payslips as $payslip) {
        $snapshotRaw = $payslip->snapshot;
        $snapshot = is_array($snapshotRaw)
            ? $snapshotRaw
            : (is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : []);
        $totals = is_array($snapshot)
            ? $payslipService->payslipDisplayTotalsFromSnapshot($snapshot)
            : ['net_pay' => (float) $payslip->net_pay];
        $netPay = round((float) ($totals['net_pay'] ?? $payslip->net_pay), 2);

        $employee = $payslip->employee;
        $name = $employee instanceof User ? $employee->display_name : "User {$payslip->user_id}";
        $code = $employee instanceof User ? (string) ($employee->employee_code ?? '') : '';

        $groups[$groupKey]['employees'][] = [
            'payslip_id' => (int) $payslip->id,
            'employee_code' => $code,
            'employee_name' => $name,
            'net_pay' => $netPay,
        ];
        $groups[$groupKey]['total_net_pay'] += $netPay;
        $grandTotal += $netPay;
        $grandCount++;
    }
}

$companies = array_values($groups);
usort($companies, function (array $a, array $b): int {
    if ($a['module'] !== $b['module']) {
        return $a['module'] === PayrollBatchRun::MODULE_CONSULTANT ? 1 : -1;
    }

    return strcasecmp($a['company_name'], $b['company_name']);
});

foreach ($companies as &$company) {
    usort($company['employees'], fn (array $a, array $b): int => strcasecmp($a['employee_name'], $b['employee_name']));
    $company['employee_count'] = count($company['employees']);
    $company['total_net_pay'] = round((float) $company['total_net_pay'], 2);
}
unset($company);

$output = [
    'period' => ['start' => $start, 'end' => $end],
    'employee_count' => $grandCount,
    'grand_total_net_pay' => round($grandTotal, 2),
    'companies' => $companies,
];

if ($format === 'md') {
    echo "# Payroll net pay {$start} to {$end}\n\n";
    echo "| Company | Module | Employees | Total net pay |\n";
    echo "|---------|--------|-----------|---------------|\n";
    foreach ($companies as $company) {
        echo sprintf(
            "| %s | %s | %d | %s |\n",
            $company['company_name'],
            $company['module'],
            $company['employee_count'],
            number_format($company['total_net_pay'], 2, '.', ',')
        );
    }
    echo sprintf("\n**Grand total:** %s (%d employees)\n\n", number_format($output['grand_total_net_pay'], 2, '.', ','), $grandCount);

    foreach ($companies as $company) {
        echo "## {$company['company_name']} ({$company['module']}) — ".number_format($company['total_net_pay'], 2, '.', ',')."\n\n";
        echo "| # | Employee | Code | Net pay |\n";
        echo "|---|----------|------|--------|\n";
        $i = 1;
        foreach ($company['employees'] as $emp) {
            echo sprintf(
                "| %d | %s | %s | %s |\n",
                $i++,
                $emp['employee_name'],
                $emp['employee_code'] !== '' ? $emp['employee_code'] : '—',
                number_format($emp['net_pay'], 2, '.', ',')
            );
        }
        echo "\n";
    }
    exit(0);
}

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
