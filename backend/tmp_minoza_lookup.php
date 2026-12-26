<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$year = 2026;

$rows = DB::select("
    SELECT
        ads.employee_id,
        COALESCE(MAX(ads.employee_name), u.name) AS employee_name,
        COALESCE(MAX(ads.employee_code), u.employee_code) AS employee_code,
        COALESCE(MAX(ads.company_name), '') AS company_name,
        SUM(CASE WHEN LOWER(ads.status) = 'absent' THEN 1 ELSE 0 END) AS absent_days,
        SUM(CASE WHEN LOWER(ads.status) = 'late' THEN 1 ELSE 0 END) AS late_days,
        COALESCE(SUM(ads.late_minutes), 0) AS late_minutes,
        SUM(CASE WHEN LOWER(ads.status) IN ('present','late','undertime','halfday') THEN 1 ELSE 0 END) AS present_like_days,
        SUM(CASE WHEN LOWER(ads.status) = 'present' THEN 1 ELSE 0 END) AS present_days,
        COUNT(*) AS summary_days,
        MIN(ads.date) AS first_date,
        MAX(ads.date) AS last_date
    FROM attendance_daily_summaries ads
    LEFT JOIN users u ON u.id = ads.employee_id
    WHERE YEAR(ads.date) = ?
      AND (
        u.name LIKE ?
        OR ads.employee_name LIKE ?
        OR u.employee_code LIKE ?
        OR ads.employee_code LIKE ?
      )
    GROUP BY ads.employee_id, u.name, u.employee_code
", [$year, '%Minoza%', '%Minoza%', '%1806%', '%1806%']);

if (!$rows) {
    echo "No match for Minoza\n";
    exit(0);
}

foreach ($rows as $r) {
    echo json_encode($r, JSON_PRETTY_PRINT) . PHP_EOL;
}

$id = (int) $rows[0]->employee_id;

$all = DB::select("
    SELECT
        employee_id,
        absent_days,
        present_like_days,
        late_minutes
    FROM (
        SELECT
            employee_id,
            SUM(CASE WHEN LOWER(status) = 'absent' THEN 1 ELSE 0 END) AS absent_days,
            SUM(CASE WHEN LOWER(status) IN ('present','late','undertime','halfday') THEN 1 ELSE 0 END) AS present_like_days,
            COALESCE(SUM(late_minutes), 0) AS late_minutes
        FROM attendance_daily_summaries
        WHERE YEAR(date) = ?
        GROUP BY employee_id
    ) x
    ORDER BY absent_days ASC, present_like_days DESC, late_minutes ASC
", [$year]);

$rank = 0;
$zeroAbsCount = 0;
foreach ($all as $i => $rr) {
    if ((int) $rr->absent_days === 0) {
        $zeroAbsCount++;
    }
    if ((int) $rr->employee_id === $id) {
        $rank = $i + 1;
        echo "\nRank #{$rank} of " . count($all) . "\n";
        echo "absent={$rr->absent_days} present*={$rr->present_like_days} late_min={$rr->late_minutes}\n";
        echo "Employees with 0 absences ahead of him: {$zeroAbsCount} total with 0 abs; he has {$rr->absent_days} absent day(s)\n";
        break;
    }
}

$absents = DB::table('attendance_daily_summaries')
    ->where('employee_id', $id)
    ->whereYear('date', $year)
    ->whereRaw('LOWER(status) = ?', ['absent'])
    ->orderBy('date')
    ->get(['date', 'status', 'late_minutes', 'presence_label', 'time_in', 'time_out']);

echo "\nAbsent DAS rows:\n";
foreach ($absents as $a) {
    echo "  {$a->date} status={$a->status} in={$a->time_in} out={$a->time_out} label={$a->presence_label}\n";
}

$statusBreakdown = DB::table('attendance_daily_summaries')
    ->select('status', DB::raw('COUNT(*) as c'))
    ->where('employee_id', $id)
    ->whereYear('date', $year)
    ->groupBy('status')
    ->orderByDesc('c')
    ->get();

echo "\nStatus breakdown:\n";
foreach ($statusBreakdown as $s) {
    echo "  {$s->status}: {$s->c}\n";
}
