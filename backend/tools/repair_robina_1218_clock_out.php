<?php

/**
 * Robina, Mark (EMP-1671 / user 1671) – Fri 2026-12-18 (Manila).
 * Add admin-manual clock_out at 5:20 PM.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\SyncAttendanceDailySummaryJob;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceLog;
use App\Models\User;
use App\Services\AdminAttendanceCacheService;
use App\Services\OvertimeService;
use App\Services\PayrollDailyRecordSyncService;
use App\Services\PayrollPeriodMutationGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

$userId = 1671;
$dateKey = '2026-12-18';
$tz = 'Asia/Manila';
$timeOutUtc = Carbon::parse("{$dateKey} 17:20:00", $tz)->utc();

$employee = User::query()->withoutGlobalScopes()->findOrFail($userId);
$admin = User::query()->findOrFail(1648);

$windowStart = Carbon::parse($dateKey, $tz)->startOfDay()->utc();
$windowEnd = Carbon::parse($dateKey, $tz)->endOfDay()->utc();
$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereBetween('verified_at', [$windowStart, $windowEnd])
    ->orderBy('verified_at')
    ->get();

echo "Before ({$dateKey} Manila):\n";
foreach ($logs as $row) {
    echo "  id={$row->id} type={$row->type} manila=".$row->verified_at->timezone($tz)->format('Y-m-d h:i:s A')." auth={$row->authentication_method}\n";
}

$hasIn = $logs->contains(fn ($l) => $l->type === AttendanceLog::TYPE_CLOCK_IN);
$hasOut = $logs->contains(fn ($l) => $l->type === AttendanceLog::TYPE_CLOCK_OUT);
if (! $hasIn) {
    fwrite(STDERR, "No clock_in on {$dateKey}. Aborting.\n");
    exit(1);
}
if ($hasOut) {
    fwrite(STDERR, "Clock_out already exists on {$dateKey}. Aborting.\n");
    exit(1);
}

try {
    app(PayrollPeriodMutationGuard::class)->assertMutableForUserWindow(
        $userId,
        Carbon::parse($dateKey, $tz)->startOfDay(),
        Carbon::parse($dateKey, $tz)->startOfDay(),
    );
} catch (\Throwable $e) {
    fwrite(STDERR, 'Payroll lock: '.$e->getMessage()."\n");
    exit(1);
}

DB::transaction(function () use ($userId, $timeOutUtc): void {
    AttendanceLog::query()->create([
        'user_id' => $userId,
        'type' => AttendanceLog::TYPE_CLOCK_OUT,
        'verified_at' => $timeOutUtc,
        'time_out_clicked_at' => $timeOutUtc,
        'server_received_at' => now(),
        'validation_completed_at' => now(),
        'processing_delay_seconds' => 0,
        'authentication_method' => AttendanceLog::AUTH_METHOD_ADMIN_MANUAL,
    ]);
});

app(OvertimeService::class)->syncActualClockOutToFiledOvertime($employee, $dateKey, $timeOutUtc, $admin);
SyncAttendanceDailySummaryJob::dispatchSync($userId, $dateKey);
app(PayrollDailyRecordSyncService::class)->syncDayForUser($employee, $dateKey);
app(\App\Services\PayslipService::class)->refreshDraftPayslipsCoveringDates($employee, [$dateKey]);
AdminAttendanceCacheService::invalidateAffected($userId, $dateKey, (int) ($employee->company_id ?? 0) ?: null, (int) ($employee->branch_id ?? 0) ?: null);

echo "After:\n";
foreach (AttendanceLog::query()->where('user_id', $userId)->whereBetween('verified_at', [$windowStart, $windowEnd])->orderBy('verified_at')->get() as $row) {
    echo "  id={$row->id} type={$row->type} manila=".$row->verified_at->timezone($tz)->format('Y-m-d h:i:s A')." auth={$row->authentication_method}\n";
}
$summary = AttendanceDailySummary::query()->where('employee_id', $userId)->whereDate('date', $dateKey)->first();
echo 'Summary: '.json_encode($summary?->only(['time_in', 'time_out', 'status', 'total_hours']), JSON_PRETTY_PRINT)."\n";
echo "Done.\n";