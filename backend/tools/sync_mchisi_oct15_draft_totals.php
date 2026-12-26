<?php

/**
 * Refresh stored gross/net for draft payslips in MCHISI LPG run 931 (2026-09-26..2026-10-10)
 * after the near-full fixed semi-monthly Regular pay display fix. Pass --apply to save.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Services\PayslipService;

$apply = in_array('--apply', $argv, true);
$svc = app(PayslipService::class);

$payslips = Payslip::query()
    ->where('payroll_batch_run_id', 931)
    ->where('status', 'draft')
    ->whereNull('voided_at')
    ->with('employee:id,name,employee_code')
    ->get();

echo ($apply ? 'APPLY' : 'DRY RUN').': '.$payslips->count()." draft payslips\n";
foreach ($payslips as $p) {
    $beforeGross = round((float) $p->gross_pay, 2);
    $beforeNet = round((float) $p->net_pay, 2);
    $result = $svc->syncPayslipSummaryFromLines($p, false);
    if (abs($result['gross_pay'] - $beforeGross) < 0.009 && abs($result['net_pay'] - $beforeNet) < 0.009) {
        continue;
    }
    echo sprintf("  payslip %d %s: gross %.2f -> %.2f, net %.2f -> %.2f\n",
        $p->id, $p->employee?->name, $beforeGross, $result['gross_pay'], $beforeNet, $result['net_pay']);
    if ($apply) {
        $p->save();
    }
}
echo "Done.\n";
