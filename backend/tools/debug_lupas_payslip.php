<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Services\PayslipService;

$payslip = Payslip::query()->find($argv[1] ?? 18660);
if (! $payslip) {
    echo "Not found\n";
    exit(1);
}

echo "id={$payslip->id} gross_col={$payslip->gross_pay} net_col={$payslip->net_pay}\n";

$snapshot = is_array($payslip->snapshot) ? $payslip->snapshot : json_decode((string) $payslip->snapshot, true);
$s = $snapshot['summary'] ?? [];

echo 'snapshot display_gross='.json_encode($s['display_gross_pay'] ?? null)."\n";
echo 'snapshot display_net='.json_encode($s['display_net_pay'] ?? null)."\n";

foreach ((array) ($s['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo 'line:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}

$bd = $s['attendance_pay_breakdown'] ?? [];
echo 'after_red='.json_encode($bd['regular_pay_after_reductions'] ?? null)."\n";
echo 'total_ded='.json_encode($bd['total_deduction'] ?? null)."\n";

$service = app(PayslipService::class);
$view = $service->normalizeSnapshotForPayslipView($snapshot);
$vs = $view['summary'] ?? [];
echo "\nNORMALIZED display_gross=".json_encode($vs['display_gross_pay'] ?? null)."\n";
echo 'NORMALIZED display_net='.json_encode($vs['display_net_pay'] ?? null)."\n";
$totals = $service->payslipDisplayTotalsFromSnapshot($view);
echo 'totals gross='.json_encode($totals['gross_pay'] ?? null).' net='.json_encode($totals['net_pay'] ?? null)."\n";

echo "\nNormalized earning lines:\n";
foreach ((array) ($vs['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  '.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
foreach ((array) ($vs['payslip_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  payslip:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
foreach ((array) ($totals['earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo '  total_line:'.($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' disp='.($line['display_amount'] ?? '-')."\n";
}
