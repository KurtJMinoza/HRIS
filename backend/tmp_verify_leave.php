<?php

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\LeaveCreditService;
use Illuminate\Support\Facades\DB;

$ids = [568, 596];
$lcs = app(LeaveCreditService::class);

foreach ($ids as $id) {
    $lr = LeaveRequest::find($id);
    $u = User::find($lr->user_id);
    $date = $lr->start_date->toDateString();
  echo "Leave #{$id} {$u->name}\n";
    echo "  charged={$lr->leave_credits_charged} unpaid={$lr->leave_unpaid_credit_days} billable=" . $lcs->billableCreditDays($lr) . "\n";
    echo '  pay=' . $lcs->leavePayStatusForDate($u, $lr, $date) . " user_credits={$u->fresh()->leave_credits}\n";
    $ads = DB::table('attendance_daily_summaries')->where('employee_id', $u->id)->where('date', $date)->first();
    if ($ads) {
        $extra = json_decode($ads->extra ?? '{}', true);
        echo "  DAS status={$ads->status} leave_pay=" . ($extra['leave_pay_status'] ?? 'n/a') . "\n";
    } else {
        echo "  DAS: (no row yet)\n";
    }
    echo "\n";
}