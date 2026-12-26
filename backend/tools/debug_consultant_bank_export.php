<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\BankPayrollExportService;
use App\Services\PayslipService;

$start = '2026-08-11';
$end = '2026-08-25';

$runs = PayrollBatchRun::query()
    ->where('status', PayrollBatchRun::STATUS_FINALIZED)
    ->whereIn('payroll_module', [PayrollBatchRun::MODULE_STANDARD, PayrollBatchRun::MODULE_CONSULTANT])
    ->whereDate('pay_period_start', $start)
    ->whereDate('pay_period_end', $end)
    ->get(['id', 'company_id', 'payroll_module', 'status']);

echo 'Finalized runs: '.$runs->count().PHP_EOL;
foreach ($runs as $run) {
    echo " run {$run->id} module={$run->payroll_module} company={$run->company_id}".PHP_EOL;
}

$geneblazo = User::query()->where('employee_code', 'like', '%1707%')->first();
if ($geneblazo) {
    $payslip = Payslip::query()
        ->where('user_id', $geneblazo->id)
        ->whereDate('pay_period_start', $start)
        ->whereDate('pay_period_end', $end)
        ->orderByDesc('id')
        ->first();
    if ($payslip) {
        echo PHP_EOL."Geneblazo payslip id={$payslip->id} run={$payslip->payroll_batch_run_id} module={$payslip->payroll_module} status={$payslip->status} slot={$payslip->period_slot} voided=".json_encode($payslip->voided_at).PHP_EOL;
        echo "stored net={$payslip->net_pay} snapshot=".($payslip->snapshot ? 'yes' : 'no').PHP_EOL;
        $snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
        if (is_array($snapshot)) {
            $totals = app(PayslipService::class)->payslipDisplayTotalsFromSnapshot($snapshot);
            echo 'display net='.json_encode($totals['net_pay'] ?? null).PHP_EOL;
            $method = new ReflectionMethod(BankPayrollExportService::class, 'exportNetPay');
            $method->setAccessible(true);
            echo 'export net='.$method->invoke(app(BankPayrollExportService::class), $payslip).PHP_EOL;
        }
    }
}

$service = app(BankPayrollExportService::class);
$methodRuns = new ReflectionMethod($service, 'finalizedRunsForBankExportCutoff');
$methodRuns->setAccessible(true);
$exportRuns = $methodRuns->invoke($service, $start, $end);
echo PHP_EOL.'Export runs: '.$exportRuns->count().PHP_EOL;
foreach ($exportRuns as $run) {
    echo " export run {$run->id} module={$run->payroll_module} company={$run->company_id}".PHP_EOL;
}

$methodPayslips = new ReflectionMethod($service, 'finalizedPayslipsForRuns');
$methodPayslips->setAccessible(true);
$payslips = $methodPayslips->invoke($service, $exportRuns);
echo PHP_EOL.'Export payslips: '.$payslips->count().PHP_EOL;
$consultantCount = $payslips->where('payroll_module', PayrollBatchRun::MODULE_CONSULTANT)->count();
echo "Consultant payslips in export query: {$consultantCount}".PHP_EOL;

if ($geneblazo) {
    $match = $payslips->firstWhere('user_id', $geneblazo->id);
    echo 'Geneblazo in payslip query: '.($match ? 'yes id='.$match->id : 'no').PHP_EOL;

    $allForUser = Payslip::query()
        ->where('user_id', $geneblazo->id)
        ->whereDate('pay_period_start', $start)
        ->whereDate('pay_period_end', $end)
        ->orderByDesc('id')
        ->get(['id', 'payroll_module', 'status', 'net_pay', 'payroll_batch_run_id', 'user_id']);
    echo 'All Geneblazo payslips this cutoff:'.PHP_EOL;
    foreach ($allForUser as $row) {
        echo '  '.json_encode($row->only(['id', 'payroll_module', 'status', 'net_pay'])).PHP_EOL;
    }
}

$bankService = app(BankPayrollExportService::class);
$payload = $bankService->buildExportPayloadForCutoffDates($start, $end, 'AUB');
$geneblazoName = $geneblazo ? BankPayrollExportService::formatAubEmployeeName($geneblazo) : '';
$found = false;
foreach ($payload['rows'] as $row) {
    if ($row['name'] === $geneblazoName || str_contains($row['name'], 'GENEBLAZO')) {
        $found = true;
        echo PHP_EOL.'Geneblazo export row: '.json_encode($row).PHP_EOL;
    }
}
echo PHP_EOL.'Geneblazo in final rows: '.($found ? 'yes' : 'no').PHP_EOL;
echo 'Excluded: '.json_encode($payload['excluded']).PHP_EOL;

// Trace Geneblazo payslip through eligibility checks
if ($geneblazo && isset($match)) {
    $bankAccounts = \App\Models\EmployeeBankAccount::query()
        ->where('user_id', $geneblazo->id)
        ->get();
    echo PHP_EOL.'Bank accounts for Geneblazo: '.$bankAccounts->count().PHP_EOL;
    foreach ($bankAccounts as $acct) {
        echo '  '.json_encode($acct->only(['bank_code', 'account_number'])).' eligible='.
            ($bankService->isEligibleBankAccount($acct, 'AUB') ? 'yes' : 'no').PHP_EOL;
    }
    $employee = $match->employee;
    echo 'Employee relation loaded: '.($employee instanceof User ? 'yes' : 'no').PHP_EOL;
}
