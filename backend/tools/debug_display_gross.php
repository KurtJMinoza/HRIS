<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\PayslipService;

$snapshot = [
    'daily_rate' => 582.69,
    'daily_rate_divisor_days' => 26,
    'summary' => [
        'daily_rate' => 582.69,
        'daily_rate_divisor_days' => 26,
        'monthly_basic_salary' => 15150,
        'semi_monthly_basic_salary' => 7575,
        'daily_computation_earning_lines' => [[
            'key' => 'daily:regular_pay',
            'label' => 'Regular pay',
            'amount' => 7429.30,
        ]],
    ],
    'daily_computation_days' => array_fill(0, 13, [
        'date' => '2026-07-26',
        'status' => 'worked',
        'is_rest_day' => false,
        'regular_day_minutes' => 450,
        'regular_night_minutes' => 0,
        'required_minutes' => 480,
        'undertime_deduction_minutes' => 30,
        'breakdown' => [[
            'component' => 'regular_pay',
            'minutes' => 450,
            'rate' => 72.83625,
            'amount' => 546.27,
        ]],
    ]),
];

$normalized = app(PayslipService::class)->normalizeSnapshotForPayslipView($snapshot);
$s = $normalized['summary'];
echo 'display_gross='.($s['display_gross_pay'] ?? '?')."\n";
echo 'display_net='.($s['display_net_pay'] ?? '?')."\n";
echo 'after_red='.($s['attendance_pay_breakdown']['regular_pay_after_reductions'] ?? '?')."\n";
echo 'total_ded='.($s['attendance_pay_breakdown']['total_deduction'] ?? '?')."\n";
$line = $s['daily_computation_earning_lines'][0] ?? [];
echo 'line display='.($line['display_amount'] ?? '?').' amount='.($line['amount'] ?? '?')."\n";
