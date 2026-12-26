<?php

/**
 * List employees with Invalid Shift attendance in a date range.
 *
 * Usage: php tools/list_invalid_shift_attendance.php [--start=YYYY-MM-DD] [--end=YYYY-MM-DD]
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceDailySummary;

$start = '2026-09-11';
$end = '2026-09-25';

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--start=')) {
        $start = substr($arg, 8);
    } elseif (str_starts_with($arg, '--end=')) {
        $end = substr($arg, 6);
    }
}

$rows = AttendanceDailySummary::query()
    ->whereBetween('date', [$start, $end])
    ->where(function ($q) {
        $q->where('status', 'invalid')
            ->orWhere('presence_label', 'Invalid Shift')
            ->orWhere('presence_issue', 'invalid_pair');
    })
    ->orderBy('date')
    ->orderBy('employee_name')
    ->get([
        'employee_id', 'employee_code', 'employee_name', 'company_name', 'branch_name', 'department_name',
        'date', 'day_name', 'time_in', 'time_out', 'time_out_next_day', 'total_hours', 'status',
        'presence_label', 'presence_issue', 'schedule_in', 'schedule_out',
    ]);

echo "Invalid Shift scan: {$start} to {$end}\n";
echo 'Total rows: '.$rows->count()."\n";

$byEmployee = [];
foreach ($rows as $row) {
    $key = (int) $row->employee_id;
    if (! isset($byEmployee[$key])) {
        $byEmployee[$key] = [
            'name' => $row->employee_name,
            'code' => $row->employee_code,
            'company' => $row->company_name,
            'branch' => $row->branch_name,
            'department' => $row->department_name,
            'dates' => [],
        ];
    }
    $byEmployee[$key]['dates'][] = $row;
}

echo 'Employees affected: '.count($byEmployee)."\n";
echo str_repeat('=', 100)."\n";

foreach ($byEmployee as $emp) {
    echo "\n{$emp['name']} ({$emp['code']})\n";
    echo '  Company: '.($emp['company'] ?? '-')."\n";
    if ($emp['branch']) {
        echo '  Branch: '.$emp['branch']."\n";
    }
    if ($emp['department']) {
        echo '  Department: '.$emp['department']."\n";
    }
    foreach ($emp['dates'] as $d) {
        $date = $d->date->format('Y-m-d');
        $sched = trim(($d->schedule_in ?? '').'-'.($d->schedule_out ?? ''), '-');
        $punch = trim(($d->time_in ?? '--').' to '.($d->time_out ?? '--').($d->time_out_next_day ? ' (+1 day)' : ''));
        $hours = $d->total_hours !== null ? number_format((float) $d->total_hours, 2) : '-';
        echo "  {$date} ({$d->day_name}) | In/Out: {$punch} | Hours: {$hours}";
        if ($sched !== '') {
            echo " | Sched: {$sched}";
        }
        echo "\n";
    }
}

echo "\n".str_repeat('=', 100)."\n";
echo sprintf("%-12s %-14s %-30s %-10s %-10s %7s %-10s %s\n",
    'Date', 'Code', 'Employee', 'Time In', 'Time Out', 'Hours', 'Status', 'Company');

foreach ($rows as $r) {
    echo sprintf("%-12s %-14s %-30s %-10s %-10s %7.2f %-10s %s\n",
        $r->date->format('Y-m-d'),
        $r->employee_code ?? '',
        mb_substr($r->employee_name ?? '', 0, 30),
        $r->time_in ?? '-',
        $r->time_out ?? '-',
        (float) ($r->total_hours ?? 0),
        $r->status ?? '',
        mb_substr($r->company_name ?? '', 0, 24)
    );
}

$jsonPath = __DIR__.'/invalid_shift_'.$start.'_'.$end.'.json';
file_put_contents($jsonPath, json_encode([
    'start' => $start,
    'end' => $end,
    'total_rows' => $rows->count(),
    'employee_count' => count($byEmployee),
    'rows' => $rows->map(fn ($r) => [
        'employee_id' => $r->employee_id,
        'employee_code' => $r->employee_code,
        'employee_name' => $r->employee_name,
        'company_name' => $r->company_name,
        'branch_name' => $r->branch_name,
        'department_name' => $r->department_name,
        'date' => $r->date->toDateString(),
        'day_name' => $r->day_name,
        'time_in' => $r->time_in,
        'time_out' => $r->time_out,
        'time_out_next_day' => (bool) $r->time_out_next_day,
        'total_hours' => $r->total_hours,
        'schedule_in' => $r->schedule_in,
        'schedule_out' => $r->schedule_out,
        'status' => $r->status,
        'presence_label' => $r->presence_label,
        'presence_issue' => $r->presence_issue,
    ])->values()->all(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

echo "\nJSON export: {$jsonPath}\n";
