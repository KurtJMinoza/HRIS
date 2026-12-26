<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$user = App\Models\User::query()->where('employee_code', 'EMP-001840')->first();
if (! $user) {
    echo "User not found\n";
    exit(1);
}

echo "User id={$user->id} monthly_salary={$user->monthly_salary} monthly_rate={$user->monthly_rate}\n\n";

$rows = App\Models\EmployeeCompensationComponent::query()
    ->where('user_id', $user->id)
    ->orderByDesc('id')
    ->get();

foreach ($rows as $row) {
    echo "id={$row->id} code={$row->code} name={$row->name} value={$row->value} active=".($row->is_active ? '1' : '0')." pay_component_id={$row->pay_component_id}\n";
    echo '  metadata='.json_encode($row->metadata)."\n";
}

$summary = app(App\Services\PayrollCalculatorService::class)->buildEmployeeCompensationSummary($user->fresh(), ['cache' => false]);
echo "\nSummary basic_salary={$summary['basic_salary']} gross={$summary['totals']['gross_earnings']}\n";
foreach ($summary['earnings'] as $e) {
    echo '  earning id='.($e['id'] ?? 'null')." code={$e['code']} amount={$e['computed_amount']}\n";
}
