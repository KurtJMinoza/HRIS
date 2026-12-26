<?php

/**
 * Rebuild approval chains for Jhowel Pabilando's pending attendance corrections
 * so step 1 is Nouie Siason (not Brylle Flores).
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceCorrection;
use App\Models\AttendanceCorrectionApproval;
use App\Models\OrgApprovalRecord;
use App\Models\User;
use App\Services\AttendanceCorrectionApprovalService;
use App\Services\OrgApprovalWorkflowService;
use Illuminate\Support\Facades\DB;

$jhowelId = (int) ($argv[1] ?? 1856);
$siasonId = (int) ($argv[2] ?? 1778);
$hrId = 1648;
$module = OrgApprovalWorkflowService::MODULE_ATTENDANCE_CORRECTION;

$jhowel = User::query()->withoutGlobalScopes()->findOrFail($jhowelId);
$workflow = app(OrgApprovalWorkflowService::class);

$corrections = AttendanceCorrection::query()
    ->where('user_id', $jhowelId)
    ->where('pending_approval', true)
    ->where('approved', false)
    ->whereNull('rejected_at')
    ->orderBy('id')
    ->get();

if ($corrections->isEmpty()) {
    echo "No pending corrections for user {$jhowelId}\n";
    exit(0);
}

DB::transaction(function () use ($corrections, $workflow, $jhowel, $module, $siasonId, $hrId): void {
    foreach ($corrections as $correction) {
        $requestId = (int) $correction->id;

        OrgApprovalRecord::query()
            ->where('module_type', $module)
            ->where('request_id', $requestId)
            ->delete();

        AttendanceCorrectionApproval::query()
            ->where('attendance_correction_id', $requestId)
            ->where('status', '!=', 'submitted')
            ->delete();

        $correction->forceFill([
            'first_approver_id' => $siasonId,
            'second_approver_id' => $hrId,
            'approval_stage' => AttendanceCorrectionApprovalService::STAGE_PENDING_FIRST,
            'first_approved_at' => null,
            'first_approver_signature' => null,
            'second_approved_at' => null,
            'second_approver_signature' => null,
        ])->save();

        $workflow->ensureRecordsForRequest(
            $correction->fresh(),
            $module,
            $jhowel,
            $jhowel,
        );
    }
});

echo "Rebuilt chains for {$corrections->count()} correction(s):\n";
foreach ($corrections as $correction) {
    $id = (int) $correction->id;
    $c = AttendanceCorrection::find($id);
  foreach (OrgApprovalRecord::query()
        ->where('module_type', $module)
        ->where('request_id', $id)
        ->orderBy('sequence_order')
        ->get() as $row) {
        $name = User::find($row->approver_id)?->name ?? '?';
        echo "  AC #{$id} seq={$row->sequence_order} {$row->approval_label} {$name} ({$row->approval_status})\n";
    }
    echo "    legacy first_approver_id={$c->first_approver_id} stage={$c->approval_stage}\n";
}