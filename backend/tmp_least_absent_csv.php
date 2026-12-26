<?php

$d = json_decode(file_get_contents(__DIR__ . '/tmp_least_absent.json'), true);
$fp = fopen(__DIR__ . '/tmp_least_absent_full.csv', 'w');
fputcsv($fp, [
    'rank',
    'employee_code',
    'employee_name',
    'company',
    'present_like_days',
    'absent_days',
    'attendance_rate_pct',
    'late_days',
    'late_minutes',
    'first_date',
    'last_date',
]);
foreach ($d['rows'] as $i => $r) {
    fputcsv($fp, [
        $i + 1,
        $r['employee_code'],
        $r['employee_name'],
        $r['company_name'],
        $r['present_like_days'],
        $r['absent_days'],
        $r['attendance_rate_pct'],
        $r['late_days'],
        $r['late_minutes'],
        $r['first_date'],
        $r['last_date'],
    ]);
}
fclose($fp);
echo 'csv rows=' . count($d['rows']) . PHP_EOL;
