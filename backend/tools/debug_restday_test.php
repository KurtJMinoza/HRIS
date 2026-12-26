<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Services\PayslipService;

$snapshot = [
    'daily_rate' => 695.0,
    'summary' => [
        'daily_rate' => 695.0,
        'attendance_pay_breakdown' => [
            'available' => true,
            'regular_pay_after_reductions' => 4865.0,
            'total_deduction' => 0.0,
        ],
        'daily_computation_earning_lines' => [
            [
                'key' => 'daily:regular_pay',
                'label' => 'Regular pay',
                'amount' => 4170.0,
                'display_amount' => 4865.0,
                'units' => '7 days',
            ],
            [
                'key' => 'daily:rest_day_worked_pay',
                'label' => 'Rest day premium',
                'amount' => 208.5,
            ],
        ],
    ],
];

$ps = app(PayslipService::class);
$norm = $ps->normalizeSnapshotForPayslipView($snapshot);
echo 'display_net='.($norm['summary']['display_net_pay'] ?? '?')."\n";
foreach ($norm['summary']['daily_computation_earning_lines'] ?? [] as $line) {
    echo json_encode($line)."\n";
}
$payslip = new Payslip(['snapshot' => $snapshot, 'status' => Payslip::STATUS_FINALIZED]);
print_r($ps->frozenPayslipLineMetrics($payslip));
