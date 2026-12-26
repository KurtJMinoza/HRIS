<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\LeaveCreditService;
use Illuminate\Support\Facades\DB;

$lcs = app(LeaveCreditService::class);
$year = 2026;

$billableWorkingDatesOld = function (User $user, string $start, string $end) use ($lcs): array {
    $reflection = new ReflectionClass($lcs);
    $method = $reflection->getMethod('billableWorkingDatesForUser');
    $method->setAccessible(true);

    return $method->invoke($lcs, $user, $start, $end);
};

$leaves = LeaveRequest::query()
    ->where('status', LeaveRequest::STATUS_APPROVED)
    ->whereIn('type', ['vacation', 'sick', 'emergency', 'other', 'half_day'])
    ->whereYear('start_date', '<=', $year)
    ->whereYear('end_date', '>=', $year)
    ->orderBy('start_date')
    ->get();

$rows = [];
foreach ($leaves as $leave) {
    $user = User::query()->find($leave->user_id);
    if (! $user) {
        continue;
    }
    $start = $leave->start_date->toDateString();
    $end = $leave->end_date->toDateString();
    if ($billableWorkingDatesOld($user, $start, $end) !== []) {
        continue;
    }
    $billable = $lcs->billableCreditDays($leave);
    if ($billable <= 0) {
        continue;
    }
    $charged = $leave->leave_credits_charged;
    $chargedNum = ($charged === null || $charged === '') ? null : (float) $charged;
    if ($chargedNum !== null && $chargedNum >= $billable) {
        continue;
    }

    $holiday = DB::table('holidays')->where('date', $start)->first();
    $company = $user->company_id
        ? DB::table('companies')->where('id', $user->company_id)->value('name')
        : null;

    $rows[] = [
        'leave_id' => $leave->id,
        'code' => $user->employee_code,
        'name' => $user->name,
        'company' => $company ?? 'MCHISI LPG',
        'type' => $leave->type,
        'start' => $start,
        'end' => $end,
        'days_label' => $start === $end ? '1 day' : (($leave->days ?: '') . ' or range'),
        'reason' => trim((string) ($leave->reason ?? '')) ?: '—',
        'holiday' => $holiday ? ($holiday->name . ' (' . $holiday->type . ')') : '—',
        'charged' => $chargedNum ?? 'not set',
        'billable' => $billable,
        'approved_at' => $leave->reviewed_at ?? $leave->updated_at,
    ];
}

echo "MCHISI LPG — 8 leaves needing credit repair (holiday-only filings, 2026)\n\n";
printf("%-6s %-12s %-34s %-10s %-12s %-12s\n", 'Leave#', 'Code', 'Name', 'Type', 'Filed', 'Holiday');
echo str_repeat('-', 100) . "\n";

foreach ($rows as $r) {
    $filed = $r['start'] === $r['end']
        ? date('D, M j, Y', strtotime($r['start']))
        : date('M j', strtotime($r['start'])) . ' – ' . date('M j, Y', strtotime($r['end']));
    printf(
        "#%-5s %-12s %-34s %-10s %-12s\n",
        $r['leave_id'],
        $r['code'],
        mb_substr($r['name'], 0, 32),
        $r['type'],
        $filed
    );
    echo "       Reason: {$r['reason']}\n";
    echo "       Holiday on date: {$r['holiday']} | Credits: charged={$r['charged']}, should bill={$r['billable']}\n\n";
}