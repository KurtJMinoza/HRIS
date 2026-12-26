<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Payslip;
use App\Models\User;
use App\Services\PayslipService;

$user = User::query()->where('employee_code', 'EMP-1700')->first();
if (! $user) {
    echo "EMP-1700 not found\n";
    exit(1);
}

$payslip = Payslip::query()
    ->where('user_id', $user->id)
    ->where('status', 'draft')
    ->orderByDesc('id')
    ->first();

if (! $payslip) {
    echo "No draft payslip for EMP-1700\n";
    exit(1);
}

$result = app(PayslipService::class)->syncPayslipSummaryFromLines($payslip, true);
$payslip->refresh();

echo "Payslip id={$payslip->id}\n";
echo 'gross_pay='.$payslip->gross_pay."\n";
echo 'net_pay='.$payslip->net_pay."\n";
echo 'total_deductions='.$payslip->total_deductions."\n";
echo json_encode($result)."\n";
