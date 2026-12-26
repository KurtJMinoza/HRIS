<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\EmployeeBankAccount;
use App\Models\Payslip;
use App\Services\BankPayrollExportService;

$start = $argv[1] ?? '2026-08-11';
$end = $argv[2] ?? '2026-08-25';

$consultantPayslips = Payslip::query()
    ->with('employee:id,employee_code,first_name,last_name,name')
    ->where('payroll_module', 'consultant')
    ->whereDate('pay_period_start', $start)
    ->whereDate('pay_period_end', $end)
    ->whereIn('status', Payslip::lockingStatuses())
    ->whereNull('voided_at')
    ->get();

echo "Consultant payslips for {$start} to {$end}: ".$consultantPayslips->count().PHP_EOL;

foreach ($consultantPayslips as $payslip) {
    $employee = $payslip->employee;
    $bank = EmployeeBankAccount::query()->where('user_id', $payslip->user_id)->first();
    echo sprintf(
        "- %s (%s) net=%.2f bank=%s acct=%s eligible=%s\n",
        $employee?->name ?? '?',
        $employee?->employee_code ?? '?',
        (float) $payslip->net_pay,
        $bank?->bank_code ?? '-',
        $bank?->account_number ?? '-',
        app(BankPayrollExportService::class)->isEligibleBankAccount($bank, 'AUB') ? 'yes' : 'no'
    );
}

try {
    $payload = app(BankPayrollExportService::class)->buildExportPayloadForCutoffDates($start, $end, 'AUB');
    $names = array_column($payload['rows'], 'name');
    echo PHP_EOL.'Export eligible: '.$payload['eligible_count'].PHP_EOL;
    echo 'Consultants in export:'.PHP_EOL;
    foreach ($consultantPayslips as $payslip) {
        $formatted = BankPayrollExportService::formatAubEmployeeName($payslip->employee);
        $included = in_array($formatted, $names, true) ? 'YES' : 'NO';
        echo "  {$formatted}: {$included}".PHP_EOL;
    }
} catch (Throwable $e) {
    echo PHP_EOL.'Export error: '.$e->getMessage().PHP_EOL;
}
