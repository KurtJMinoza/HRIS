<?php

namespace Tests\Feature;

use App\Models\AttendanceLog;
use App\Models\GeofenceGlobalSetting;
use App\Models\LeaveRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class PendingLeaveBlocksAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_leave_blocks_clock_until_deleted_for_each_employment_type(): void
    {
        $this->freezeClockAndDisableGeofence();

        try {
            foreach ([
                ['regular', 'regular'],
                ['probationary', 'probationary'],
                ['consultant', 'probationary'],
                ['consultant', 'regular'],
            ] as [$employmentType, $employmentStatus]) {
                $employee = $this->employee($employmentType, $employmentStatus);
                $leave = $this->pendingLeave($employee, 'vacation');

                $this->postJson('/api/attendance/kiosk', [
                    'type' => 'clock_in',
                    'login' => $employee->email,
                ])->assertStatus(422)->assertJsonFragment([
                    'Attendance not allowed. You have a pending leave for this date. Delete the pending leave to time in or time out.',
                ]);

                $this->postJson('/api/attendance/kiosk', [
                    'type' => 'clock_out',
                    'login' => $employee->email,
                ])->assertStatus(422)->assertJsonFragment([
                    'Attendance not allowed. You have a pending leave for this date. Delete the pending leave to time in or time out.',
                ]);

                $leave->delete();

                $this->assertPunchNotBlockedByPendingLeave($employee);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_pending_leave_on_another_date_and_pending_undertime_do_not_block(): void
    {
        $this->freezeClockAndDisableGeofence();

        try {
            $otherDay = $this->employee('regular', 'regular');
            $this->pendingLeave($otherDay, 'sick', '2026-08-06', '2026-08-06');
            $this->assertPunchNotBlockedByPendingLeave($otherDay);

            $undertime = $this->employee('probationary', 'probationary');
            $this->pendingLeave($undertime, 'undertime');
            $this->assertPunchNotBlockedByPendingLeave($undertime);

            $halfDay = $this->employee('consultant', 'regular');
            $leave = $this->pendingLeave($halfDay, 'half_day');
            $leave->half_type = 'am';
            $leave->save();
            $this->assertPunchNotBlockedByPendingLeave($halfDay);
            $this->postJson('/api/attendance/kiosk', [
                'type' => 'clock_out',
                'login' => $halfDay->email,
            ])->assertCreated();
        } finally {
            Carbon::setTestNow();
        }
    }

    private function assertPunchNotBlockedByPendingLeave(User $employee): void
    {
        $this->postJson('/api/attendance/kiosk', [
            'type' => 'clock_in',
            'login' => $employee->email,
        ])->assertCreated();

        $this->assertTrue(
            AttendanceLog::query()->where('user_id', $employee->id)->where('type', AttendanceLog::TYPE_CLOCK_IN)->exists(),
        );
    }

    private function freezeClockAndDisableGeofence(): void
    {
        Config::set('attendance.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2026-08-05 09:00:00', 'Asia/Manila'));
        GeofenceGlobalSetting::query()->updateOrCreate(
            ['id' => 1],
            ['geofence_module_enabled' => false],
        );
        Cache::flush();
    }

    private function employee(string $employmentType, string $employmentStatus): User
    {
        return User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'is_active' => true,
            'employment_type' => $employmentType,
            'employment_status' => $employmentStatus,
        ]);
    }

    private function pendingLeave(User $employee, string $type, string $start = '2026-08-05', string $end = '2026-08-05'): LeaveRequest
    {
        return LeaveRequest::query()->create([
            'user_id' => $employee->id,
            'type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'status' => LeaveRequest::STATUS_PENDING,
            'pending_approval' => true,
            'filed_by' => $employee->id,
            'filed_at' => now(),
        ]);
    }
}
