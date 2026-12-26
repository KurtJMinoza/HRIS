<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Company;
use App\Models\EmployeeBankAccount;
use App\Models\PayrollBatchRun;
use App\Models\User;
use App\Services\PayrollReportService;

$target = isset($argv[1]) ? (int) round((float) $argv[1] * 100) : 7799423;
$detailRun = isset($argv[2]) ? (int) $argv[2] : null;
$detailCompany = $argv[3] ?? null;
$service = app(PayrollReportService::class);
$ref = new ReflectionClass($service);
$getPayslips = $ref->getMethod('finalizedPayslipsForRunCompany');
$getPayslips->setAccessible(true);
$build = $ref->getMethod('buildReportPayloadFromPayslips');
$build->setAccessible(true);
$actor = User::query()->orderBy('id')->first();
$cents = static fn ($v): int => (int) round((float) $v * 100, 0, PHP_ROUND_HALF_UP);

$runs = PayrollBatchRun::query()
    ->where('status', PayrollBatchRun::STATUS_FINALIZED)
    ->when($detailRun, fn ($q) => $q->whereKey($detailRun))
    ->orderByDesc('pay_period_end')
    ->limit(200)
    ->get();

foreach ($runs as $run) {
    foreach (Company::query()->orderBy('id')->get() as $company) {
        if ($detailCompany !== null && strcasecmp($company->name, $detailCompany) !== 0) {
            continue;
        }
        $payslips = $getPayslips->invoke($service, $run, $company);
        if ($payslips->isEmpty()) {
            continue;
        }
        $payload = $build->invoke($service, $run, $company, $actor, $payslips);
        $banks = EmployeeBankAccount::query()
            ->whereIn('user_id', $payslips->pluck('user_id')->filter()->unique()->values())
            ->get(['user_id', 'bank_code', 'bank_name'])
            ->keyBy('user_id');
        $byCode = [];
        foreach ($payslips as $p) {
            $code = trim((string) ($p->employee->employee_code ?? ''));
            if ($code !== '') {
                $byCode[$code] = $banks->get((int) $p->user_id);
            }
        }
        $groups = ['AUB' => 0, 'EWB' => 0, 'HOLD' => 0];
        $lines = [];
        foreach ($payload['rows'] as $row) {
            $code = trim((string) ($row['employee_id'] ?? ''));
            $bank = $byCode[$code] ?? null;
            $bankCode = strtoupper(trim((string) ($bank->bank_code ?? '')));
            $net = $cents($row['net_pay'] ?? 0);
            $group = in_array($bankCode, ['AUB', 'EWB'], true) ? $bankCode : 'HOLD';
            if ($net > 0) {
                $groups[$group] += $net;
            }
            $lines[] = [$group, $code, (string) ($row['employee_name'] ?? $row['name'] ?? ''), $bankCode === '' ? '(none)' : $bankCode, $net / 100];
        }
        $candidates = [
            'NET' => array_sum($groups),
            'AUB' => $groups['AUB'],
            'EWB' => $groups['EWB'],
            'HOLD' => $groups['HOLD'],
            'AUB+HOLD' => $groups['AUB'] + $groups['HOLD'],
            'EWB+HOLD' => $groups['EWB'] + $groups['HOLD'],
            'AUB+EWB' => $groups['AUB'] + $groups['EWB'],
        ];
        $hit = false;
        foreach ($candidates as $name => $value) {
            if (abs($value - $target) <= 50000) {
                $hit = $name.'('.number_format($value / 100, 2).')';
            }
        }
        if ($hit === false && $detailRun === null) {
            continue;
        }
        printf("run #%d %s..%s | %s | match=%s | AUB %s EWB %s HOLD %s NET %s\n", $run->id, $run->pay_period_start?->toDateString(), $run->pay_period_end?->toDateString(), $company->name, $hit ?: '-', number_format($groups['AUB'] / 100, 2), number_format($groups['EWB'] / 100, 2), number_format($groups['HOLD'] / 100, 2), number_format(array_sum($groups) / 100, 2));
        if ($detailRun !== null) {
            usort($lines, fn ($a, $b) => [$a[0], $a[2]] <=> [$b[0], $b[2]]);
            foreach ($lines as $l) {
                printf("%s\t%s\t%s\t%s\t%s\n", $l[0], $l[1], $l[2], $l[3], number_format($l[4], 2));
            }
        }
    }
}
