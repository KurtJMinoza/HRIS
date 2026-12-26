<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AttendanceLog;
use App\Models\User;
use Carbon\Carbon;

$tz = 'Asia/Manila';
$date = '2026-10-02';

$users = User::query()
    ->where(function ($q) {
        $q->where('last_name', 'like', '%Minoza%')
            ->orWhere('first_name', 'like', '%Kurt%');
    })
    ->get(['id', 'first_name', 'last_name']);

echo "Matching users:\n";
foreach ($users as $u) {
    echo "  id={$u->id} {$u->last_name}, {$u->first_name}\n";
}

$target = $users->first(fn ($u) => stripos($u->last_name, 'Minoza') !== false && stripos($u->first_name, 'Kurt') !== false);
if (! $target) {
    $target = $users->first(fn ($u) => stripos($u->last_name, 'Minoza') !== false);
}
if (! $target) {
    fwrite(STDERR, "Employee not found.\n");
    exit(1);
}

$userId = $target->id;
echo "\nUsing user id={$userId} ({$target->last_name}, {$target->first_name})\n\n";

$start = Carbon::parse($date, $tz)->startOfDay()->utc();
$end = Carbon::parse($date, $tz)->endOfDay()->utc();

$logs = AttendanceLog::query()
    ->where('user_id', $userId)
    ->whereEffectiveStampBetween($start, $end)
    ->orderBy('verified_at')
    ->get();

echo "Logs on {$date}:\n";
foreach ($logs as $log) {
    $manila = AttendanceLog::punchInstant($log)?->timezone($tz);
    echo "  id={$log->id} type={$log->type} manila={$manila?->format('Y-m-d h:i:s A')}\n";
}
