<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Services\PayslipService;

$p = Payslip::find(18790);
$ps = app(PayslipService::class);
$snap = is_array($p->snapshot) ? $p->snapshot : json_decode((string) $p->snapshot, true);
$norm = $ps->normalizeSnapshotForPayslipView($snap);
echo 'display_net='.($norm['summary']['display_net_pay'] ?? '?')."\n";
echo 'stored net='.$p->net_pay."\n";
$display = $ps->payslipDisplayTotalsFromSnapshot($snap);
echo 'ui net='.$display['net_pay']."\n";
