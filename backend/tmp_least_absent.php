<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$year = (int) ($argv[1] ?? 2026);
$limit = (int) ($argv[2] ?? 40);

$activeSql = "
    u.is_active = 1
    AND (
        u.employment_status IS NULL
        OR LOWER(REPLACE(REPLACE(u.employment_status, '-', '_'), ' ', '_'))
            NOT IN ('separated', 'inactive', 'resigned', 'terminated')
    )
";

// Primary: most present-like days. Then least absent, then least late minutes.
$rows = DB::select("
    SELECT
        ads.employee_id,
        COALESCE(MAX(ads.employee_name), u.name) AS employee_name,
        COALESCE(MAX(ads.employee_code), u.employee_code) AS employee_code,
        COALESCE(MAX(ads.company_name), '') AS company_name,
        COALESCE(MAX(ads.branch_name), '') AS branch_name,
        u.employment_status,
        u.is_active,
        SUM(CASE WHEN LOWER(ads.status) = 'absent' THEN 1 ELSE 0 END) AS absent_days,
        SUM(CASE WHEN LOWER(ads.status) = 'late' THEN 1 ELSE 0 END) AS late_days,
        COALESCE(SUM(ads.late_minutes), 0) AS late_minutes,
        SUM(CASE WHEN LOWER(ads.status) IN ('present','late','undertime','halfday') THEN 1 ELSE 0 END) AS present_like_days,
        SUM(CASE WHEN LOWER(ads.status) = 'present' THEN 1 ELSE 0 END) AS present_days,
        COUNT(*) AS summary_days,
        ROUND(
            SUM(CASE WHEN LOWER(ads.status) IN ('present','late','undertime','halfday') THEN 1 ELSE 0 END)
            / NULLIF(
                SUM(CASE WHEN LOWER(ads.status) IN ('present','late','undertime','halfday','absent') THEN 1 ELSE 0 END),
                0
            ) * 100,
            1
        ) AS attendance_rate_pct,
        MIN(ads.date) AS first_date,
        MAX(ads.date) AS last_date
    FROM attendance_daily_summaries ads
    INNER JOIN users u ON u.id = ads.employee_id
    WHERE YEAR(ads.date) = ?
      AND {$activeSql}
    GROUP BY ads.employee_id, u.name, u.employee_code, u.employment_status, u.is_active
    ORDER BY present_like_days DESC, absent_days ASC, late_minutes ASC, employee_name ASC
    LIMIT ?
", [$year, $limit]);

$coverage = DB::table('attendance_daily_summaries')
    ->whereYear('date', $year)
    ->selectRaw('MIN(date) as from_date, MAX(date) as to_date')
    ->first();

$totals = DB::selectOne("
    SELECT
        COUNT(*) AS employees,
        SUM(CASE WHEN absent_days = 0 THEN 1 ELSE 0 END) AS zero_absence,
        ROUND(AVG(absent_days), 2) AS avg_absent,
        MAX(absent_days) AS max_absent,
        ROUND(AVG(late_minutes), 1) AS avg_late_minutes,
        MAX(late_minutes) AS max_late_minutes,
        MAX(present_like_days) AS max_present_like
    FROM (
        SELECT
            ads.employee_id,
            SUM(CASE WHEN LOWER(ads.status) = 'absent' THEN 1 ELSE 0 END) AS absent_days,
            COALESCE(SUM(ads.late_minutes), 0) AS late_minutes,
            SUM(CASE WHEN LOWER(ads.status) IN ('present','late','undertime','halfday') THEN 1 ELSE 0 END) AS present_like_days
        FROM attendance_daily_summaries ads
        INNER JOIN users u ON u.id = ads.employee_id
        WHERE YEAR(ads.date) = ?
          AND {$activeSql}
        GROUP BY ads.employee_id
    ) x
", [$year]);

$excluded = DB::selectOne("
    SELECT COUNT(DISTINCT ads.employee_id) AS c
    FROM attendance_daily_summaries ads
    INNER JOIN users u ON u.id = ads.employee_id
    WHERE YEAR(ads.date) = ?
      AND NOT ({$activeSql})
", [$year]);

$payload = [
    'year' => $year,
    'filter' => 'active only (User::scopeActive equivalent)',
    'sort' => 'present_like_days DESC, absent_days ASC, late_minutes ASC',
    'coverage' => $coverage,
    'totals' => $totals,
    'excluded_inactive_count' => (int) ($excluded->c ?? 0),
    'rows' => $rows,
];

file_put_contents(__DIR__ . '/tmp_least_absent.json', json_encode($payload, JSON_PRETTY_PRINT));

echo "Year {$year} | {$coverage->from_date} → {$coverage->to_date}\n";
echo "Sort: MOST present first, then least absent, then least late minutes\n";
echo "Active={$totals->employees} excluded={$excluded->c} max_present={$totals->max_present_like}\n\n";

echo str_pad('#', 4)
    . str_pad('Present*', 10)
    . str_pad('Abs', 6)
    . str_pad('Rate%', 8)
    . str_pad('LateMin', 10)
    . str_pad('Code', 14)
    . str_pad('Name', 34)
    . "Company\n";
echo str_repeat('-', 130) . "\n";

$i = 1;
foreach ($rows as $r) {
    echo str_pad((string) $i, 4)
        . str_pad((string) $r->present_like_days, 10)
        . str_pad((string) $r->absent_days, 6)
        . str_pad((string) ($r->attendance_rate_pct ?? ''), 8)
        . str_pad((string) $r->late_minutes, 10)
        . str_pad((string) ($r->employee_code ?? ''), 14)
        . str_pad(mb_substr((string) $r->employee_name, 0, 32), 34)
        . mb_substr((string) $r->company_name, 0, 24)
        . "\n";
    $i++;
}
