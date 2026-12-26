<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceLog;
use App\Models\User;
use Illuminate\Support\Carbon;

$tz = config('attendance.timezone', 'Asia/Manila');
$from = Carbon::now($tz)->subDays(7)->startOfDay();

$logs = AttendanceLog::query()
    ->with('user:id,first_name,last_name')
    ->where('created_at', '>=', $from->copy()->timezone('UTC'))
    ->orderByDesc('id')
    ->limit(500)
    ->get(['id', 'user_id', 'type', 'verified_at', 'created_at']);

$mismatch = [];
foreach ($logs as $log) {
    $instant = AttendanceLog::punchInstant($log);
    if ($instant === null) {
        continue;
    }
    $punchDate = $instant->copy()->timezone($tz)->toDateString();
    if ($log->verified_at === null) {
        $mismatch[] = ['log' => $log, 'reason' => 'null verified_at', 'punch_date' => $punchDate];
        continue;
    }
    $verifiedDate = $log->verified_at->copy()->timezone($tz)->toDateString();
    $createdDate = $log->created_at->copy()->timezone($tz)->toDateString();
    if ($verifiedDate !== $createdDate) {
        // not necessarily wrong
    }
    // Would verified_at-only query miss this on punch_date?
    $dayStartUtc = Carbon::parse($punchDate, $tz)->startOfDay()->timezone('UTC');
    $dayEndUtc = Carbon::parse($punchDate, $tz)->endOfDay()->timezone('UTC');
    $inEffective = AttendanceLog::query()->whereKey($log->id)->whereEffectiveStampBetween($dayStartUtc, $dayEndUtc)->exists();
    $inVerifiedOnly = AttendanceLog::query()->whereKey($log->id)
        ->whereBetween('verified_at', [$dayStartUtc, $dayEndUtc])->exists();
    if ($inEffective && ! $inVerifiedOnly) {
        $mismatch[] = ['log' => $log, 'reason' => 'effective yes, verified_at window no', 'punch_date' => $punchDate];
    }
}

echo 'Checked '.$logs->count()." recent logs\n";
echo 'Mismatches: '.count($mismatch)."\n";
foreach (array_slice($mismatch, 0, 20) as $item) {
    $log = $item['log'];
    echo sprintf(
        "#%d %s %s punch_date=%s verified=%s created=%s reason=%s\n",
        $log->id,
        $log->user?->display_name ?? $log->user_id,
        $log->type,
        $item['punch_date'],
        $log->verified_at?->toDateTimeString(),
        $log->created_at?->toDateTimeString(),
        $item['reason'],
    );
}
