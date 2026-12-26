<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Services\PayrollComputationService;
use Carbon\Carbon;

$user = User::query()->where('id', 1827)->first();

if (! $user) {
    echo "Employee not found\n";
    exit(1);
}

echo json_encode($user->only(['id', 'employee_code', 'first_name', 'last_name', 'employment_status', 'employment_type']), JSON_PRETTY_PRINT)."\n";

$from = Carbon::parse('2026-08-26');
$to = Carbon::parse('2026-09-10');

$result = app(PayrollComputationService::class)->computeEmployeePayroll($user, $from, $to, null, [
    'pay_period_start' => $from->toDateString(),
    'pay_period_end' => $to->toDateString(),
    'selected_pay_date' => '2026-09-15',
]);

$s = $result['summary'] ?? [];
echo "\n=== SUMMARY ===\n";
foreach ([
    'regular_fixed_semi_monthly_payroll',
    'basic_pay_this_period',
    'net_pay',
    'gross_pay_this_period',
    'attendance_deduction',
    'regular_pay_present_day_units',
    'regular_pay_worked_day_units',
    'actual_days_worked',
    'semi_monthly_basic_salary',
] as $k) {
    echo "$k=".json_encode($s[$k] ?? null)."\n";
}

echo "\n=== DAYS ===\n";
foreach ($result['days'] ?? [] as $day) {
    if (! is_array($day)) {
        continue;
    }
    echo ($day['date'] ?? '?').' status='.($day['status'] ?? '?').' worked='.json_encode($day['regular_day_minutes'] ?? null)."\n";
}

echo "\n=== EARNING LINES ===\n";
foreach ((array) ($s['daily_computation_earning_lines'] ?? []) as $line) {
    if (! is_array($line)) {
        continue;
    }
    echo ($line['key'] ?? '?').' amt='.($line['amount'] ?? '?').' units='.($line['units'] ?? '-')."\n";
}

$bd = $s['attendance_pay_breakdown'] ?? [];
echo "\nattendance total_deduction=".json_encode($bd['total_deduction'] ?? null)."\n";
echo "rows:\n";
foreach ((array) ($bd['rows'] ?? []) as $row) {
    if (is_array($row)) {
        echo '  '.($row['key'] ?? '?').' amt='.($row['amount'] ?? $row['deduction_amount'] ?? '?')."\n";
    }
}
