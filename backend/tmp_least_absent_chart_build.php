<?php

$data = json_decode(file_get_contents(__DIR__ . '/tmp_least_absent.json'), true);
$rows = $data['rows'];
$totals = $data['totals'];
$coverage = $data['coverage'];
$year = $data['year'];

function h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmtMin(int $m): string
{
    if ($m <= 0) {
        return '0';
    }
    $h = intdiv($m, 60);
    $r = $m % 60;
    if ($h <= 0) {
        return "{$m}m";
    }
    return $r ? "{$h}h {$r}m" : "{$h}h";
}

$chartRows = array_slice($rows, 0, 20);
$maxPresent = max(1, ...array_map(fn ($r) => (int) $r['present_like_days'], $chartRows));

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>Most present, least absent <?= h($year) ?></title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: var(--font-sans);
      color: var(--foreground);
      padding: 8px 0 16px;
    }
    h1 {
      margin: 0 0 6px;
      font-size: 22px;
      font-weight: 700;
      letter-spacing: -0.02em;
    }
    .sub {
      margin: 0 0 18px;
      color: var(--muted-foreground);
      font-size: 13px;
      line-height: 1.45;
    }
    .stats {
      display: flex;
      gap: 12px;
      flex-wrap: wrap;
      margin-bottom: 18px;
    }
    .stat {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: 12px 16px;
      min-width: 120px;
    }
    .stat .label { font-size: 11px; color: var(--muted-foreground); text-transform: uppercase; letter-spacing: 0.04em; }
    .stat .value { font-size: 22px; font-weight: 700; margin-top: 2px; }
    .panel {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: 16px;
      margin-bottom: 16px;
    }
    .panel h2 {
      margin: 0 0 14px;
      font-size: 15px;
      font-weight: 650;
    }
    .row {
      display: grid;
      grid-template-columns: 28px minmax(110px, 180px) 40px 58px 1fr 52px;
      gap: 8px;
      align-items: center;
      margin-bottom: 8px;
      font-size: 12px;
    }
    .rank { color: var(--muted-foreground); font-variant-numeric: tabular-nums; }
    .name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 600; }
    .abs, .late {
      font-variant-numeric: tabular-nums;
      text-align: right;
      font-weight: 650;
    }
    .abs { color: var(--success); }
    .late { color: var(--chart-3); font-size: 11px; }
    .track {
      height: 14px;
      background: var(--secondary);
      border-radius: 999px;
      overflow: hidden;
    }
    .fill {
      height: 100%;
      background: linear-gradient(90deg, var(--chart-1), var(--chart-2));
      border-radius: 999px;
    }
    .metric { text-align: right; font-variant-numeric: tabular-nums; font-weight: 700; color: var(--chart-1); }
    .note {
      font-size: 12px;
      color: var(--muted-foreground);
      margin-top: 8px;
    }
    .hdr {
      display: grid;
      grid-template-columns: 28px minmax(110px, 180px) 40px 58px 1fr 52px;
      gap: 8px;
      font-size: 10px;
      text-transform: uppercase;
      letter-spacing: 0.03em;
      color: var(--muted-foreground);
      margin-bottom: 8px;
      font-weight: 600;
    }
    .hdr span:nth-child(3),
    .hdr span:nth-child(4),
    .hdr span:nth-child(6) { text-align: right; }
    .table-wrap { overflow-x: auto; }
    table {
      width: 100%;
      border-collapse: collapse;
      font-size: 12px;
    }
    th, td {
      text-align: left;
      padding: 8px 6px;
      border-bottom: 1px solid var(--border);
    }
    th { color: var(--muted-foreground); font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.03em; }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    .badge {
      display: inline-block;
      background: var(--success-surface, color-mix(in srgb, var(--success) 18%, transparent));
      color: var(--success);
      border-radius: 6px;
      padding: 2px 8px;
      font-weight: 700;
      font-size: 11px;
    }
    .badge.warn {
      background: var(--warning-surface, color-mix(in srgb, var(--warning) 18%, transparent));
      color: var(--warning);
    }
    .winner {
      background: color-mix(in srgb, var(--success) 10%, transparent);
    }
  </style>
</head>
<body>
  <h1>Most present (then least absent) — <?= h($year) ?></h1>
  <p class="sub">
    <strong>Active employees only</strong>. Ranked by <strong>present-like days ↓</strong> first,
    then <strong>absent days ↑</strong>, then late minutes ↑ — so high-present staff stay on top even with some absences,
    and short-tenure zero-absence rows do not outrank them.
    Present-like = present / late / undertime / halfday. Absent = DAS status absent.
    Coverage: <strong><?= h($coverage['from_date']) ?> → <?= h($coverage['to_date']) ?></strong>.
    Excluded inactive: <strong><?= h($data['excluded_inactive_count'] ?? 0) ?></strong>.
  </p>

  <div class="stats">
    <div class="stat"><div class="label">Active emps</div><div class="value"><?= h($totals['employees']) ?></div></div>
    <div class="stat"><div class="label">Zero absences</div><div class="value"><?= h($totals['zero_absence']) ?></div></div>
    <div class="stat"><div class="label">Best present*</div><div class="value"><?= h($totals['max_present_like']) ?></div></div>
    <div class="stat"><div class="label">Excluded</div><div class="value"><?= h($data['excluded_inactive_count'] ?? 0) ?></div></div>
  </div>

  <div class="panel">
    <h2>Top 20 (bar = present-like days)</h2>
    <div class="hdr">
      <span>#</span><span>Name</span><span>Abs</span><span>Late m</span><span>Present days</span><span>Present</span>
    </div>
<?php foreach ($chartRows as $i => $r):
    $present = (int) $r['present_like_days'];
    $pct = min(100, round(($present / $maxPresent) * 100));
?>
    <div class="row">
      <div class="rank"><?= $i + 1 ?></div>
      <div class="name" title="<?= h($r['employee_name']) ?>"><?= h($r['employee_name']) ?></div>
      <div class="abs"><?= h($r['absent_days']) ?></div>
      <div class="late"><?= h($r['late_minutes']) ?></div>
      <div class="track"><div class="fill" style="width:<?= $pct ?>%"></div></div>
      <div class="metric"><?= h($present) ?></div>
    </div>
<?php endforeach; ?>
    <p class="note">#1 = highest present-like days among active employees.</p>
  </div>

  <div class="panel">
    <h2>All <?= count($rows) ?> active employees</h2>
    <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>#</th>
          <th>Code</th>
          <th>Name</th>
          <th>Company</th>
          <th class="num">Present*</th>
          <th class="num">Absent days</th>
          <th class="num">Attend %</th>
          <th class="num">Late days</th>
          <th class="num">Late minutes</th>
        </tr>
      </thead>
      <tbody>
<?php foreach ($rows as $i => $r):
    $abs = (int) $r['absent_days'];
    $late = (int) $r['late_minutes'];
    $badgeClass = $abs === 0 ? 'badge' : 'badge warn';
    $rowClass = $i === 0 ? 'winner' : '';
?>
        <tr class="<?= $rowClass ?>">
          <td><?= $i + 1 ?></td>
          <td><?= h($r['employee_code']) ?></td>
          <td><?= h($r['employee_name']) ?></td>
          <td><?= h($r['company_name']) ?></td>
          <td class="num"><strong><?= h($r['present_like_days']) ?></strong></td>
          <td class="num"><span class="<?= $badgeClass ?>"><?= h($abs) ?></span></td>
          <td class="num"><?= h($r['attendance_rate_pct'] ?? '') ?>%</td>
          <td class="num"><?= h($r['late_days']) ?></td>
          <td class="num"><?= h($late) ?> <span style="color:var(--muted-foreground)">(<?= h(fmtMin($late)) ?>)</span></td>
        </tr>
<?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</body>
</html>
<?php
$html = ob_get_clean();
file_put_contents(__DIR__ . '/tmp_least_absent_chart.html', $html);
echo "Wrote chart\n";
