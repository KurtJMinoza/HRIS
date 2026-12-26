<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Company;
use App\Models\PayrollBatchRun;
use App\Models\User;
use App\Services\PayrollReportService;

$service = app(PayrollReportService::class);
$ref = new ReflectionClass($service);
$getPayslips = $ref->getMethod('finalizedPayslipsForRunCompany');
$getPayslips->setAccessible(true);
$build = $ref->getMethod('buildReportPayloadFromPayslips');
$build->setAccessible(true);
$actor = User::query()->orderBy('id')->first();
$run = PayrollBatchRun::findOrFail((int) ($argv[1] ?? 1101));

$fields = ['basic_pay', 'regular_pay', 'overtime', 'gross_earnings', 'allowance', 'thirteenth_month', 'other_deductions', 'total_deductions', 'net_pay'];
foreach (Company::query()->orderBy('id')->get() as $company) {
    $payslips = $getPayslips->invoke($service, $run, $company);
    if ($payslips->isEmpty()) {
        continue;
    }
    $payload = $build->invoke($service, $run, $company, $actor, $payslips);
    echo "== {$company->name}\n";
    if (! empty($argv[2])) {
        print_r(array_keys($payload['rows'][0]));
        print_r($payload['totals']);
    }
    foreach ($payload['rows'] as $row) {
        $out = [$row['employee_id'] ?? '', $row['employee_name'] ?? $row['name'] ?? ''];
        foreach ($payload['rows'][0] as $k => $v) {
            if (is_numeric($row[$k] ?? null) && (float) $row[$k] != 0.0 && ! in_array($k, ['employee_id'], true)) {
                $out[] = $k.'='.$row[$k];
            }
        }
        foreach ($row['other_deduction_details'] ?? [] as $k => $amt) {
            $out[] = 'OD['.($row['other_deduction_detail_labels'][$k] ?? $k).']='.$amt;
        }
        echo implode(' | ', $out), "\n";
    }
}
