<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$activeOnly = ! in_array('--all', $argv, true);

$probationValues = [
    'probationary',
    'probation',
    'probational',
    'consultant_probationary',
    'consultant_probation',
    'probationary_consultant',
];

$q = DB::table('users as u')
    ->leftJoin('companies as c', 'c.id', '=', 'u.company_id')
    ->leftJoin('branches as b', 'b.id', '=', 'u.branch_id')
    ->leftJoin('departments as d', 'd.id', '=', 'u.department_id')
    ->where(function ($query) use ($probationValues) {
        foreach ($probationValues as $v) {
            $query->orWhereRaw(
                "LOWER(REPLACE(REPLACE(u.employment_status, '-', '_'), ' ', '_')) = ?",
                [$v]
            );
        }
    })
    ->where('u.is_hidden', false)
    ->where(function ($query) {
        $query->whereNull('u.is_system_user')->orWhere('u.is_system_user', false);
    })
    ->select([
        'u.id',
        'u.employee_code',
        'u.name',
        'u.email',
        'u.employment_status',
        'u.employment_status_effective_date',
        'u.hire_date',
        'u.is_active',
        'c.name as company_name',
        'b.name as branch_name',
        'd.name as department_name',
    ])
    ->orderBy('c.name')
    ->orderBy('u.name');

if ($activeOnly) {
    $q->where('u.is_active', true)
        ->where(function ($query) {
            $query->whereNull('u.employment_status')
                ->orWhereRaw("LOWER(REPLACE(REPLACE(u.employment_status, '-', '_'), ' ', '_')) NOT IN ('separated', 'inactive', 'resigned', 'terminated')");
        });
}

$rows = $q->get();

$outCsv = __DIR__ . '/tmp_probationary_employees.csv';
$fp = fopen($outCsv, 'w');
fputcsv($fp, [
    'employee_code',
    'name',
    'employment_status',
    'company',
    'branch',
    'department',
    'hire_date',
    'status_effective_date',
    'is_active',
    'email',
]);

foreach ($rows as $r) {
    fputcsv($fp, [
        $r->employee_code,
        $r->name,
        $r->employment_status,
        $r->company_name,
        $r->branch_name,
        $r->department_name,
        $r->hire_date,
        $r->employment_status_effective_date,
        $r->is_active ? 'yes' : 'no',
        $r->email,
    ]);
}
fclose($fp);

echo ($activeOnly ? 'Active ' : 'All ') . 'probationary employees: ' . count($rows) . "\n";
echo "CSV: {$outCsv}\n\n";

$byCompany = [];
foreach ($rows as $r) {
    $co = $r->company_name ?: '—';
    $byCompany[$co] = ($byCompany[$co] ?? 0) + 1;
}
arsort($byCompany);
echo "By company:\n";
foreach ($byCompany as $co => $n) {
    echo "  {$co}: {$n}\n";
}

echo "\n";
foreach ($rows as $i => $r) {
    $n = $i + 1;
    echo "{$n}. {$r->employee_code}\t{$r->name}\t{$r->employment_status}\t" . ($r->company_name ?: '—') . "\n";
}