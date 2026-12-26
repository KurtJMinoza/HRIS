<?php

/**
 * Re-apply leave credit deduction for approved requests that only fall on
 * holidays (billable was 0 before leaveCreditDatesForUser fallback).
 *
 * Usage: php tools/repair_holiday_only_leave_credits.php [--dry-run] [--leave-id=628]
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\AttendanceSummarySyncService;
use App\Services\LeaveCreditService;
use Illuminate\Support\Facades\DB;

$dryRun = in_array('--dry-run', $argv, true);
$leaveIdFilter = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--leave-id=')) {
        $leaveIdFilter = (int) substr($arg, strlen('--leave-id='));
    }
}

$lcs = app(LeaveCreditService::class);
$sync = app(AttendanceSummarySyncService::class);
$admin = User::query()->where('is_super_admin', true)->orWhere('role', 'admin')->first()
    ?? User::query()->find(1648);

$query = LeaveRequest::query()
    ->where('status', LeaveRequest::STATUS_APPROVED)
    ->whereIn('type', ['vacation', 'sick', 'emergency', 'other', 'half_day']);

if ($leaveIdFilter) {
    $query->whereKey($leaveIdFilter);
}

$leaves = $query->orderBy('id')->get();
$repaired = 0;

foreach ($leaves as $leave) {
    $billable = $lcs->billableCreditDays($leave);
    if ($billable <= 0) {
        continue;
    }

    $charged = $leave->leave_credits_charged;
    if ($charged !== null && (float) $charged >= $billable) {
        continue;
    }

    $user = User::query()->find($leave->user_id);
    if (! $user) {
        continue;
    }

    echo "Leave #{$leave->id} user={$user->name} billable={$billable} charged=" . ($charged ?? 'null') . "\n";

    if ($dryRun) {
        continue;
    }

    DB::transaction(function () use ($leave, $lcs, $admin, $sync, &$repaired): void {
        $locked = LeaveRequest::query()->whereKey($leave->id)->lockForUpdate()->firstOrFail();
        if ($locked->leave_credits_charged !== null && (float) $locked->leave_credits_charged >= $lcs->billableCreditDays($locked)) {
            return;
        }
        $locked->leave_credits_charged = null;
        $locked->leave_unpaid_credit_days = null;
        $locked->save();

        $lcs->deductForFinalApproval($locked->fresh(), $admin);

        $date = $locked->start_date->toDateString();
        $sync->syncEmployeeDate((int) $locked->user_id, $date);
        $repaired++;
    });
}

echo $dryRun ? "Dry run complete.\n" : "Repaired {$repaired} leave request(s).\n";