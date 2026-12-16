<?php

namespace Tests\Unit;

use App\Models\AttendanceLog;
use App\Models\LeaveRequest;
use App\Services\AttendancePresenceDisplayService;
use App\Services\AttendanceStatusResolver;
use Carbon\Carbon;
use Tests\TestCase;

class AttendanceStatusResolverTest extends TestCase
{
    private AttendanceStatusResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'attendance.timezone' => 'Asia/Manila',
            'attendance.half_day_start_hour' => 12,
            'attendance.half_day_end_hour' => 13,
            'attendance.overtime_buffer_minutes' => 15,
        ]);
        $this->resolver = new AttendanceStatusResolver(new AttendancePresenceDisplayService);
    }

    public function test_post_shift_overtime_is_present_with_ot_not_undertime(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-06-01';
        $nowTz = Carbon::parse('2026-06-01 21:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-06-01 07:06:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-06-01 20:10:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['mon' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
            overtimeContext: [
                'approved_ot_hours' => 4.05,
                'payable_ot_hours' => 4.05,
            ],
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_PRESENT_WITH_OT, $result['status']);
        $this->assertSame(0, $result['undertime_minutes']);
        $this->assertGreaterThan(0, $result['overtime_minutes']);
    }

    public function test_early_clock_out_is_undertime(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-06-02';
        $nowTz = Carbon::parse('2026-06-02 18:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-06-02 08:00:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-06-02 16:30:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['tue' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_UNDERTIME, $result['status']);
        $this->assertGreaterThan(0, $result['undertime_minutes']);
        $this->assertSame(0, $result['overtime_minutes']);
        $this->assertSame('Undertime', $result['late_label']);
    }

    public function test_exact_half_day_clock_pair_is_half_day_not_undertime(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-15';
        $nowTz = Carbon::parse('2026-08-15 18:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'grace_minutes' => 5,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-08-15 08:00:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-15 12:00:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['sat' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_HALFDAY, $result['status']);
        $this->assertSame(240, $result['effective_worked_minutes']);
        // The missing half is carried as the half-day unit itself — never overlapping
        // undertime minutes.
        $this->assertSame(0, $result['undertime_minutes']);
        $this->assertSame('Half Day', $result['late_label']);
    }

    public function test_early_arrival_completed_half_day_is_half_day_not_undertime(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-22';
        $nowTz = Carbon::parse('2026-08-22 18:00:00', $tz);

        // 08:00–17:00 shift with a 12:00–13:00 lunch: arrives 30 minutes early,
        // clocks out 6 minutes past the half-day boundary. Still a Half Day.
        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'grace_minutes' => 15,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-08-22 07:30:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-22 12:06:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['sat' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_HALFDAY, $result['status']);
        $this->assertSame(0, $result['undertime_minutes']);
    }

    public function test_short_completed_pair_is_undertime_not_half_day(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-11';
        $nowTz = Carbon::parse('2026-08-11 18:00:00', $tz);
        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'grace_minutes' => 5,
        ];
        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-08-11 08:00:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-11 08:10:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['tue' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_UNDERTIME, $result['status']);
        $this->assertSame(10, $result['effective_worked_minutes']);
        $this->assertSame(470, $result['undertime_minutes']);
    }

    public function test_short_completed_pair_uses_its_matched_flexible_option_and_is_undertime(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-10';
        $nowTz = Carbon::parse('2026-08-10 22:00:00', $tz);
        $daySchedule = [
            'shift_type' => 'flexible',
            'schedule_type' => 'flexible',
            'in' => '08:00',
            'out' => '17:00',
            'break_start' => '12:00',
            'break_end' => '13:00',
            'grace_minutes' => 5,
            'flexible_shift_options' => [
                [
                    'matched_schedule_option_id' => 101,
                    'matched_schedule_option_name' => 'Morning',
                    'in' => '08:00',
                    'out' => '17:00',
                    'break_start' => '12:00',
                    'break_end' => '13:00',
                    'expected_paid_minutes' => 480,
                    'is_default' => true,
                    'sequence' => 1,
                ],
                [
                    'matched_schedule_option_id' => 102,
                    'matched_schedule_option_name' => 'Afternoon',
                    'in' => '12:00',
                    'out' => '21:00',
                    'break_start' => '17:00',
                    'break_end' => '18:00',
                    'expected_paid_minutes' => 480,
                    'is_default' => false,
                    'sequence' => 2,
                ],
            ],
        ];
        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-08-10 12:00:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-10 12:10:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['mon' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_UNDERTIME, $result['status']);
        $this->assertSame(10, $result['effective_worked_minutes']);
        $this->assertSame(470, $result['undertime_minutes']);
        $this->assertSame(0, $result['late_minutes']);
    }

    public function test_raw_overtime_without_approval_stays_undertime_when_early_out(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-06-01';
        $nowTz = Carbon::parse('2026-06-01 18:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-06-01 07:49:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-06-01 16:00:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['mon' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
            overtimeContext: [
                'approved_ot_hours' => 0,
                'payable_ot_hours' => 0,
            ],
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_UNDERTIME, $result['status']);
        $this->assertGreaterThan(0, $result['undertime_minutes']);
        $this->assertGreaterThan(0, $result['overtime_minutes']);
        $this->assertNotSame(AttendanceStatusResolver::STATUS_PRESENT_WITH_OT, $result['status']);
    }

    public function test_raw_overtime_without_approval_is_not_present_with_ot(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-06-03';
        $nowTz = Carbon::parse('2026-06-03 21:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-06-03 07:06:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-06-03 20:10:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['tue' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
            overtimeContext: [
                'approved_ot_hours' => 0,
                'payable_ot_hours' => 0,
            ],
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_PRESENT, $result['status']);
        $this->assertGreaterThan(0, $result['overtime_minutes']);
    }

    public function test_day_shift_out_before_in_is_invalid_records_not_late(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-04';
        $nowTz = Carbon::parse('2026-08-04 18:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        // Explicit inverted correction pair (not log order) still flags Invalid Shift.
        $correction = new \App\Models\AttendanceCorrection([
            'time_in' => Carbon::parse('2026-08-04 08:44:00', $tz),
            'time_out' => Carbon::parse('2026-08-04 08:43:00', $tz),
            'approved' => true,
            'pending_approval' => false,
        ]);

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['tue' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: [],
            correction: $correction,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_INVALID, $result['status']);
        $this->assertSame('invalid_pair', $result['presence_issue']);
        $this->assertSame('Invalid Shift', $result['presence_label']);
        $this->assertNull($result['late_label']);
        $this->assertSame(0, $result['late_minutes']);
    }

    public function test_orphan_next_morning_out_before_today_in_is_not_invalid(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-08-05';
        $nowTz = Carbon::parse('2026-08-05 18:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        // Previous day closed next morning, then today's shift starts — must not invert into Invalid Shift.
        $dayLogs = [
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-05 01:10:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_IN, 'verified_at' => '2026-08-05 08:05:00'],
            ['type' => AttendanceLog::TYPE_CLOCK_OUT, 'verified_at' => '2026-08-05 17:02:00'],
        ];

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['wed' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: $dayLogs,
            correction: null,
            holiday: null,
            leave: null,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertNotSame(AttendanceStatusResolver::STATUS_INVALID, $result['status']);
        $this->assertNotSame('invalid_pair', $result['presence_issue']);
        $this->assertSame('08:05', $result['effective_time_in']?->format('H:i'));
        $this->assertSame('17:02', $result['effective_time_out']?->format('H:i'));
    }

    public function test_approved_leave_status_wins_on_regular_holiday(): void
    {
        $tz = config('attendance.timezone', 'Asia/Manila');
        $dateKey = '2026-11-30';
        $nowTz = Carbon::parse('2026-11-30 12:00:00', $tz);

        $daySchedule = [
            'in' => '08:00',
            'out' => '17:00',
            'break_minutes' => 60,
            'grace_minutes' => 5,
        ];

        $leave = new LeaveRequest;
        $leave->status = LeaveRequest::STATUS_APPROVED;

        $result = $this->resolver->resolve(
            dateKey: $dateKey,
            todayDate: $dateKey,
            nowTz: $nowTz,
            effectiveSchedule: ['mon' => $daySchedule],
            daySchedule: $daySchedule,
            dayLogs: null,
            correction: null,
            holiday: ['name' => 'Bonifacio Day', 'type' => 'regular'],
            leave: $leave,
            isRestDay: false,
            isFuture: false,
        );

        $this->assertSame(AttendanceStatusResolver::STATUS_LEAVE, $result['status']);
    }

}
