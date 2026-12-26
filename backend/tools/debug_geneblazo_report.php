<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollReportService;
use App\Services\PayslipService;

$user = User::query()->where('employee_code', 'like', '%1707%')->first();
if (! $user) {
    echo "User not found\n";
    exit(1);
}

$payslip = Payslip::query()
    ->where('user_id', $user->id)
    ->orderByDesc('id')
    ->first();

if (! $payslip) {
    echo "Payslip not found\n";
    exit(1);
}

echo "Payslip {$payslip->id} gross={$payslip->gross_pay} net={$payslip->net_pay} module={$payslip->payroll_module}\n";

$snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
$payslipService = app(PayslipService::class);
$view = $payslipService->normalizeSnapshotForPayslipView($snapshot);
$frozen = $payslipService->frozenSnapshotForPayslipView($snapshot);
$vs = $view['summary'] ?? [];
$fs = $frozen['summary'] ?? [];
echo 'normalized display_gross='.json_encode($vs['display_gross_pay'] ?? null)."\n";
echo 'normalized display_net='.json_encode($vs['display_net_pay'] ?? null)."\n";
echo 'frozen display_gross='.json_encode($fs['display_gross_pay'] ?? null)."\n";
echo 'frozen display_net='.json_encode($fs['display_net_pay'] ?? null)."\n";
echo 'snapshot display_gross='.json_encode(($snapshot['summary']['display_gross_pay'] ?? null))."\n";
$metrics = $payslipService->frozenPayslipLineMetrics($payslip);
echo 'frozen metrics gross='.json_encode($metrics['gross_pay'] ?? null).' net='.json_encode($metrics['net_pay'] ?? null)."\n";

echo "\nSnapshot earning lines:\n";
foreach ((array) ($snapshot['summary']['payslip_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  '.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
foreach ((array) ($snapshot['summary']['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  daily:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
echo "\nFrozen earning lines:\n";
foreach ((array) ($fs['payslip_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  '.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
foreach ((array) ($fs['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  daily:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}

$service = app(PayrollReportService::class);
$method = new ReflectionMethod($service, 'rowForPayslip');
$method->setAccessible(true);
$row = $method->invoke($service, $payslip);
echo "\nReport row:\n".json_encode($row, JSON_PRETTY_PRINT)."\n";
