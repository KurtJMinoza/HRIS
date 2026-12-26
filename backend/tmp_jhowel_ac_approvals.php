<?php

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceCorrection;
use App\Models\AttendanceCorrectionApproval;
use App\Models\User;
use App\Services\HrApprovalChainResolver;
use App\Services\FlexibleImmediateApproverResolver;

$ids = [4251, 4173, 4120];
$resolver = app(FlexibleImmediateApproverResolver::class);
$chain = app(HrApprovalChainResolver::class);
$jhowel = User::find(1856);

echo "Expected chain for Jhowel leave/attendance:\n";
foreach (['attendance_correction', 'leave'] as $type) {
    $imm = $resolver->resolveImmediateApprover($jhowel, $type, $jhowel);
    echo "  {$type} immediate: ".($imm['approver_name'] ?? '?').' ('.($imm['approver_id'] ?? '?').") rule=".($imm['routing_rule'] ?? '')."\n";
    $steps = $chain->resolveApprovalChain($jhowel, $type, $jhowel);
    foreach ($steps as $s) {
        echo "    step {$s['sequence_order']} {$s['approval_label']} approver_id={$s['approver_id']} {$s['approver_name']}\n";
    }
}

foreach ($ids as $id) {
    $c = AttendanceCorrection::find($id);
    if (! $c) {
        continue;
    }
    echo "\nAC #{$id} date={$c->date} stage={$c->approval_stage} pending={$c->pending_approval}\n";
    echo "  first_approver_id={$c->first_approver_id} second_approver_id={$c->second_approver_id}\n";
    foreach (AttendanceCorrectionApproval::where('attendance_correction_id', $id)->orderBy('id')->get() as $a) {
        $u = User::find($a->approver_id);
        echo "  approval row: status={$a->status} role={$a->approver_role} id={$a->approver_id} ".($u->name ?? '')." acted=".($a->acted_at ?? 'pending')."\n";
    }
}