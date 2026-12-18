<?php

namespace Tests\Unit;

use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Services\PayrollReportService;
use ReflectionClass;
use Tests\TestCase;

class PayrollReportServiceTest extends TestCase
{
    public function test_report_basic_pay_uses_regular_pay_after_reductions(): void
    {
        $snapshot = [
            'daily_rate' => 582.69,
            'daily_rate_divisor_days' => 26,
            'summary' => [
                'daily_rate' => 582.69,
                'daily_rate_divisor_days' => 26,
                'monthly_basic_salary' => 15150,
                'semi_monthly_basic_salary' => 7575,
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 7429.30,
                ]],
            ],
            'daily_computation_days' => array_fill(0, 13, [
                'date' => '2026-07-26',
                'status' => 'worked',
                'is_rest_day' => false,
                'regular_day_minutes' => 450,
                'regular_night_minutes' => 0,
                'required_minutes' => 480,
                'undertime_deduction_minutes' => 30,
                'breakdown' => [[
                    'component' => 'regular_pay',
                    'minutes' => 450,
                    'rate' => 72.83625,
                    'amount' => 546.27,
                ]],
            ]),
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_DRAFT,
            'gross_pay' => 7101.53,
            'total_deductions' => 0,
            'net_pay' => 7101.53,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(7101.53, (float) $row['regular_basic_pay'], 0.02);
    }

    public function test_consultant_no_work_no_pay_report_basic_pay_uses_attendance_regular_pay(): void
    {
        $dailyRate = 1153.85;
        $regularAfterLate = round((12 * $dailyRate) - 288.46, 2);
        $minuteBasedRegular = round((11 * $dailyRate) - 288.46, 2);

        $snapshot = [
            'daily_rate' => $dailyRate,
            'summary' => [
                'employment_status' => 'consultant_probationary',
                'employment_type' => 'full_time',
                'consultant_no_work_no_pay' => true,
                'basic_pay_this_period' => $minuteBasedRegular,
                'daily_rate' => $dailyRate,
                'display_gross_pay' => $regularAfterLate,
                'display_net_pay' => $regularAfterLate,
                'attendance_pay_breakdown' => [
                    'available' => true,
                    'regular_pay_after_reductions' => $regularAfterLate,
                    'total_deduction' => 288.46,
                ],
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => $minuteBasedRegular,
                    'display_amount' => round(12 * $dailyRate, 2),
                    'units' => '12 days',
                ]],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_DRAFT,
            'payroll_module' => PayrollBatchRun::MODULE_CONSULTANT,
            'gross_pay' => $regularAfterLate,
            'total_deductions' => 0,
            'net_pay' => $regularAfterLate,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertSame('12 days', $row['total_attendance']);
        $this->assertEqualsWithDelta($regularAfterLate, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta($regularAfterLate, (float) $row['gross_earnings'], 0.02);
        $this->assertNotEqualsWithDelta($minuteBasedRegular, (float) $row['regular_basic_pay'], 0.02);
    }

    public function test_report_basic_pay_includes_refund_basic_pay_lines(): void
    {
        $snapshot = [
            'daily_rate' => 961.54,
            'summary' => [
                'payroll_report_v2' => true,
                'daily_rate' => 961.54,
                'display_gross_pay' => 16276.46,
                'display_net_pay' => 16276.46,
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 10276.46,
                    'display_amount' => 10576.92,
                ]],
                'payslip_earning_lines' => [[
                    'key' => 'refund_basic_pay',
                    'label' => 'Attendance Refund — Missing Attendance',
                    'amount' => 6000,
                    'category' => 'basic_pay',
                    'source' => 'basic_pay',
                    'component_code' => 'refund_basic_pay',
                    'metadata' => [
                        'refund_request_id' => 52,
                        'reason' => 'missing_attendance',
                    ],
                ]],
            ],
            'daily_computation_days' => array_fill(0, 11, [
                'date' => '2026-08-12',
                'status' => 'worked',
                'is_rest_day' => false,
                'regular_day_minutes' => 480,
                'regular_night_minutes' => 0,
                'required_minutes' => 480,
                'breakdown' => [[
                    'component' => 'regular_pay',
                    'minutes' => 480,
                    'rate' => 120.1925,
                    'amount' => 961.54,
                ]],
            ]),
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 16276.46,
            'total_deductions' => 0,
            'net_pay' => 16276.46,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(0.0, (float) $row['other_earnings'], 0.02);
        $this->assertGreaterThanOrEqual(16276.46, (float) $row['regular_basic_pay']);
        $this->assertEqualsWithDelta(16276.46, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta(16276.46, (float) $row['net_pay'], 0.02);
    }

    public function test_report_gross_and_net_include_missing_attendance_refund(): void
    {
        $lateDeduction = 240.4;
        $paidLeave = 1538.46;
        $refund = 1538.46;
        $regularAfterLate = 8221.14;
        $staleGrossWithoutRefund = round($regularAfterLate + $paidLeave, 2);
        $expectedGross = round($regularAfterLate + $paidLeave + $refund, 2);

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => $expectedGross,
            'total_deductions' => 0,
            'net_pay' => $expectedGross,
            'snapshot' => [
                'daily_rate' => 769.23,
                'summary' => [
                    'regular_fixed_semi_monthly_payroll' => true,
                    'display_gross_pay' => $staleGrossWithoutRefund,
                    'display_net_pay' => $staleGrossWithoutRefund,
                    'daily_rate' => 769.23,
                    'attendance_pay_breakdown' => [
                        'available' => true,
                        'regular_pay_after_reductions' => $regularAfterLate,
                        'total_deduction' => $lateDeduction,
                    ],
                    'daily_computation_earning_lines' => [
                        [
                            'key' => 'daily:regular_pay',
                            'label' => 'Regular pay',
                            'amount' => $regularAfterLate,
                            'display_amount' => 8461.54,
                        ],
                        [
                            'key' => 'daily:paid_leave',
                            'label' => 'Leave adjustments',
                            'amount' => $paidLeave,
                            'display_amount' => $paidLeave,
                            'metadata' => [
                                'included_in_fixed_semi_monthly_basic' => true,
                                'leave_day_units' => 2.0,
                            ],
                        ],
                    ],
                    'payslip_earning_lines' => [[
                        'key' => 'refund_basic_pay',
                        'label' => 'Attendance Refund — Missing Attendance',
                        'amount' => $refund,
                        'component_code' => 'refund_basic_pay',
                        'metadata' => [
                            'refund_request_id' => 99,
                            'reason' => 'missing_attendance',
                        ],
                    ]],
                    'payslip_deduction_lines' => [],
                    'payslip_custom_deduction_lines' => [],
                ],
            ],
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta($expectedGross, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta($expectedGross, (float) $row['net_pay'], 0.02);
        $this->assertEqualsWithDelta($refund, (float) $row['attendance_refund'], 0.02);
        $this->assertEqualsWithDelta($paidLeave, (float) $row['leave_with_pay'], 0.02);
        $this->assertEqualsWithDelta($regularAfterLate, (float) $row['regular_basic_pay'], 0.02);
    }

    public function test_report_gross_and_net_use_frozen_columns_when_finalized(): void
    {
        $expectedGross = 9759.60;
        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => $expectedGross,
            'total_deductions' => 0,
            'net_pay' => $expectedGross,
            'snapshot' => [
                'summary' => [
                    'display_gross_pay' => $expectedGross,
                    'display_net_pay' => $expectedGross,
                    'daily_computation_earning_lines' => [[
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 8221.14,
                    ]],
                    'payslip_earning_lines' => [[
                        'key' => 'refund_basic_pay',
                        'label' => 'Attendance Refund — Missing Attendance',
                        'amount' => 1538.46,
                        'component_code' => 'refund_basic_pay',
                    ]],
                    'payslip_deduction_lines' => [],
                    'payslip_custom_deduction_lines' => [],
                ],
            ],
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta($expectedGross, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta($expectedGross, (float) $row['net_pay'], 0.02);
    }

    public function test_report_gross_uses_after_reductions_when_stored_frozen_gross_is_stale_high(): void
    {
        $lateDeduction = 35.66;
        $regularAfterLate = 6810.80;
        $paidLeave = 570.54;
        $holidayPay = 570.54;
        $expectedGross = round($regularAfterLate + $paidLeave + $holidayPay, 2);
        $staleStoredGross = round(6846.46 + $paidLeave + $holidayPay, 2);

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => $staleStoredGross,
            'total_deductions' => 416.67,
            'net_pay' => round($staleStoredGross - 416.67, 2),
            'snapshot' => [
                'summary' => [
                    'payroll_report_v2' => true,
                    'regular_fixed_semi_monthly_payroll' => true,
                    'display_gross_pay' => $staleStoredGross,
                    'display_net_pay' => round($staleStoredGross - 416.67, 2),
                    'daily_rate' => 570.54,
                    'attendance_pay_breakdown' => [
                        'available' => true,
                        'regular_pay_after_reductions' => $regularAfterLate,
                        'total_deduction' => $lateDeduction,
                    ],
                    'daily_computation_earning_lines' => [
                        [
                            'key' => 'daily:regular_pay',
                            'label' => 'Regular pay',
                            'amount' => $regularAfterLate,
                            'display_amount' => 6846.46,
                        ],
                        [
                            'key' => 'daily:paid_leave',
                            'label' => 'Leave adjustments',
                            'amount' => $paidLeave,
                            'display_amount' => $paidLeave,
                            'metadata' => ['included_in_fixed_semi_monthly_basic' => true],
                        ],
                        [
                            'key' => 'holiday:2026-08-31:REGULAR_HOLIDAY_WORKED_PAY',
                            'label' => 'Regular Holiday — Worked Pay: NATIONAL HEROES DAY',
                            'amount' => $holidayPay,
                            'component_code' => 'REGULAR_HOLIDAY_WORKED_PAY',
                        ],
                    ],
                    'payslip_earning_lines' => [],
                    'payslip_deduction_lines' => [],
                    'payslip_custom_deduction_lines' => [],
                ],
            ],
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta($staleStoredGross, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta(round($regularAfterLate + $paidLeave, 2), (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta($paidLeave, (float) $row['leave_with_pay'], 0.02);
        $this->assertEqualsWithDelta($holidayPay, (float) $row['other_earnings'], 0.02);
    }

    public function test_report_gross_and_net_match_frozen_payslip_net_after_display_repair(): void
    {
        $expectedNet = 10018.25;
        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => $expectedNet,
            'total_deductions' => 0,
            'net_pay' => $expectedNet,
            'snapshot' => [
                'summary' => [
                    'display_gross_pay' => 9478.25,
                    'display_net_pay' => 9478.25,
                    'daily_computation_earning_lines' => [
                        [
                            'key' => 'daily:regular_pay',
                            'label' => 'Regular pay',
                            'amount' => 7560.0,
                            'display_amount' => 8100.0,
                        ],
                        [
                            'key' => 'daily:rest_day_worked',
                            'label' => 'Rest Day Worked Pay (30% Additional)',
                            'amount' => 162.0,
                        ],
                        [
                            'key' => 'holiday:2026-08-31:REGULAR_HOLIDAY_WORKED_PAY',
                            'label' => 'Regular Holiday — Worked Pay: NATIONAL HEROES DAY',
                            'amount' => 540.0,
                            'component_code' => 'REGULAR_HOLIDAY_WORKED_PAY',
                        ],
                    ],
                    'payslip_earning_lines' => [[
                        'key' => 'refund_basic_pay',
                        'label' => 'Refund — Other',
                        'amount' => 1216.25,
                        'component_code' => 'refund_basic_pay',
                    ]],
                    'payslip_deduction_lines' => [],
                    'payslip_custom_deduction_lines' => [],
                ],
            ],
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $exportMethod = new \ReflectionMethod(\App\Services\BankPayrollExportService::class, 'exportNetPay');
        $exportMethod->setAccessible(true);
        $exportNet = $exportMethod->invoke(app(\App\Services\BankPayrollExportService::class), $payslip);

        $this->assertEqualsWithDelta($expectedNet, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta($expectedNet, (float) $row['net_pay'], 0.02);
        $this->assertEqualsWithDelta($expectedNet, $exportNet, 0.02);
    }

    public function test_repair_finalized_payslip_display_totals_updates_stale_frozen_net(): void
    {
        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 9478.25,
            'total_deductions' => 0,
            'net_pay' => 9478.25,
            'snapshot' => [
                'summary' => [
                    'display_gross_pay' => 9478.25,
                    'display_net_pay' => 9478.25,
                    'daily_computation_earning_lines' => [[
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 7560.0,
                        'display_amount' => 8100.0,
                    ]],
                    'payslip_earning_lines' => [[
                        'key' => 'refund_basic_pay',
                        'label' => 'Refund — Other',
                        'amount' => 1216.25,
                        'component_code' => 'refund_basic_pay',
                    ]],
                    'payslip_deduction_lines' => [],
                    'payslip_custom_deduction_lines' => [],
                ],
            ],
        ]);

        $result = app(\App\Services\PayslipService::class)->repairFinalizedPayslipDisplayTotals($payslip, save: false);

        $this->assertTrue($result['changed']);
        $this->assertEqualsWithDelta(9316.25, $result['net_pay'], 0.02);
        $this->assertEqualsWithDelta(9316.25, $result['gross_pay'], 0.02);
    }

    public function test_report_other_column_does_not_duplicate_holiday_pay(): void
    {
        $snapshot = [
            'daily_rate' => 961.54,
            'summary' => [
                'daily_rate' => 961.54,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 5000,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 961.54,
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                    ],
                    [
                        'key' => 'holiday:2026-08-22:244:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: NINOY EXCHANGE',
                        'amount' => 961.54,
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                    ],
                ],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 6923.08,
            'total_deductions' => 0,
            'net_pay' => 6923.08,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(6923.08, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $row['holiday_pay'], 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $row['other_earnings'], 0.02);
    }

    public function test_report_holiday_column_includes_only_worked_holiday_pay(): void
    {
        $snapshot = [
            'daily_rate' => 961.54,
            'summary' => [
                'daily_rate' => 961.54,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 5000,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 961.54,
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false, 'unworked' => true],
                    ],
                    [
                        'key' => 'holiday:2026-08-20:240:SPECIAL_HOLIDAY_WORKED_PAY',
                        'label' => 'Special Holiday — Worked Pay: EXAMPLE',
                        'amount' => 1250,
                        'component_code' => 'SPECIAL_HOLIDAY_WORKED_PAY',
                        'metadata' => ['worked' => true, 'unworked' => false, 'multiplier' => 1.30],
                    ],
                ],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 7211.54,
            'total_deductions' => 0,
            'net_pay' => 7211.54,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(6923.08, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $row['holiday_pay'], 0.02);
        $this->assertEqualsWithDelta(288.46, (float) $row['other_earnings'], 0.02);
    }

    public function test_report_consultant_basic_pay_uses_semi_monthly_not_monthly(): void
    {
        $snapshot = [
            'summary' => [
                'consultant_fixed_payroll' => true,
                'employment_status' => 'consultant',
                'consultant_fixed_salary' => 46316,
                'monthly_basic_salary' => 46316,
                'basic_pay' => 46316,
                'basic_pay_this_period' => 23158,
                'payslip_earning_lines' => [
                    ['key' => 'consultant_basic_pay', 'label' => 'Basic Pay', 'amount' => 23158, 'component_code' => 'BASIC_SALARY'],
                    ['key' => 'pay_component:allowance', 'label' => 'ALLOWANCE', 'component_code' => 'ALLOWANCE', 'amount' => 5000],
                ],
                'daily_computation_earning_lines' => [
                    ['key' => 'daily:regular_pay', 'label' => 'Regular pay', 'amount' => 46316],
                ],
                'payslip_deduction_lines' => [],
                'payslip_custom_deduction_lines' => [],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'payroll_module' => PayrollBatchRun::MODULE_CONSULTANT,
            'gross_pay' => 28158,
            'total_deductions' => 0,
            'net_pay' => 28158,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(23158.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(5000.0, (float) $row['allowance'], 0.02);
        $this->assertSame('—', $row['total_attendance']);
    }

    public function test_report_consultant_basic_pay_falls_back_to_half_of_monthly_when_period_field_missing(): void
    {
        $snapshot = [
            'summary' => [
                'consultant_fixed_payroll' => true,
                'employment_status' => 'consultant',
                'consultant_fixed_salary' => 46316,
                'basic_pay' => 46316,
                'payslip_earning_lines' => [],
                'daily_computation_earning_lines' => [],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'payroll_module' => PayrollBatchRun::MODULE_CONSULTANT,
            'gross_pay' => 23158,
            'total_deductions' => 0,
            'net_pay' => 23158,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(23158.0, (float) $row['regular_basic_pay'], 0.02);
    }

    public function test_late_deduction_does_not_include_unworked_holiday_when_line_missing_from_snapshot(): void
    {
        $snapshot = json_decode(file_get_contents(__DIR__.'/Fixtures/lupas_15488_snapshot.json'), true);
        if (! is_array($snapshot)) {
            $this->markTestSkipped('Lupas fixture snapshot unavailable.');
        }

        $normalized = app(\App\Services\PayslipService::class)->normalizeSnapshotForPayslipView($snapshot);
        $breakdown = $normalized['summary']['attendance_pay_breakdown'] ?? [];
        $lateRow = collect($breakdown['rows'] ?? [])->firstWhere('key', 'late');

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_DRAFT,
            'gross_pay' => 5240.38,
            'total_deductions' => 0,
            'net_pay' => 5240.38,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(4471.15, (float) ($breakdown['regular_pay_after_reductions'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(144.23, (float) ($lateRow['deduction_amount'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(1538.46, (float) $row['leave_with_pay'], 0.02);
        $this->assertEqualsWithDelta(6009.61, (float) $row['regular_basic_pay'], 0.02);
    }

    public function test_report_splits_special_holiday_worked_pay_into_regular_base_and_holiday_premium(): void
    {
        $snapshot = [
            'daily_rate' => 692.31,
            'summary' => [
                'daily_rate' => 692.31,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 4000,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_WORKED_PAY',
                        'label' => 'Special Holiday — Worked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 900,
                        'minutes_worked' => 480,
                        'hourly_rate' => 112.5,
                        'component_code' => 'SPECIAL_HOLIDAY_WORKED_PAY',
                        'metadata' => ['worked' => true, 'holiday_type' => 'special', 'multiplier' => 1.30],
                    ],
                ],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 4900,
            'total_deductions' => 0,
            'net_pay' => 4900,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(4692.31, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $row['holiday_pay'], 0.02);
        $this->assertEqualsWithDelta(207.69, (float) $row['other_earnings'], 0.02);
    }

    public function test_payslip_hides_unworked_holiday_lines_from_display(): void
    {
        $lines = [
            ['key' => 'daily:regular_pay', 'label' => 'Regular pay', 'amount' => 1000],
            ['key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY', 'label' => 'Unworked holiday', 'amount' => 200, 'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY', 'metadata' => ['worked' => false]],
            ['key' => 'holiday:2026-08-20:240:SPECIAL_HOLIDAY_WORKED_PAY', 'label' => 'Worked holiday', 'amount' => 100, 'component_code' => 'SPECIAL_HOLIDAY_WORKED_PAY', 'metadata' => ['worked' => true]],
        ];

        $service = app(\App\Services\PayslipService::class);
        $method = (new ReflectionClass($service))->getMethod('hideUnworkedHolidayLinesFromPayslipDisplay');
        $method->setAccessible(true);
        $visible = $method->invoke($service, $lines);

        $this->assertSame(
            ['daily:regular_pay', 'holiday:2026-08-20:240:SPECIAL_HOLIDAY_WORKED_PAY'],
            array_column($visible, 'key'),
        );
    }

    public function test_regular_pay_after_reductions_includes_unworked_holiday_without_inflating_late(): void
    {
        $dailyDays = array_fill(0, 11, [
            'date' => '2026-08-12',
            'status' => 'worked',
            'is_rest_day' => false,
            'regular_day_minutes' => 450,
            'regular_night_minutes' => 0,
            'required_minutes' => 480,
            'late_deduction_minutes' => 30,
            'tardiness_status' => 'late',
            'tardiness_label' => '30 minutes late',
            'breakdown' => [[
                'component' => 'regular_pay',
                'minutes' => 450,
                'rate' => 120.1925,
                'amount' => 901.44,
            ]],
        ]);

        $snapshot = [
            'daily_rate' => 961.54,
            'daily_rate_divisor_days' => 26,
            'summary' => [
                'daily_rate' => 961.54,
                'daily_rate_divisor_days' => 26,
                'monthly_basic_salary' => 25000,
                'semi_monthly_basic_salary' => 12500,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 10276.46,
                        'minutes_worked' => 5130,
                        'hourly_rate' => 120.1925,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 961.54,
                        'units' => '1 day',
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false],
                    ],
                    [
                        'key' => 'holiday:2026-08-22:244:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: NINOY EXCHANGE',
                        'amount' => 961.54,
                        'units' => '1 day',
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false],
                    ],
                ],
            ],
            'daily_computation_days' => $dailyDays,
        ];

        $normalized = app(\App\Services\PayslipService::class)->normalizeSnapshotForPayslipView($snapshot);
        $breakdown = $normalized['summary']['attendance_pay_breakdown'] ?? [];
        $lateRow = collect($breakdown['rows'] ?? [])->firstWhere('key', 'late');
        $visibleKeys = array_column($normalized['summary']['daily_computation_earning_lines'] ?? [], 'key');

        $this->assertNotContains('holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY', $visibleKeys);
        $this->assertGreaterThan(11000.0, (float) ($breakdown['regular_pay_after_reductions'] ?? 0));
        $this->assertLessThan(1500.0, (float) ($lateRow['deduction_amount'] ?? 0));
    }

    public function test_report_basic_pay_does_not_double_count_unworked_holiday_when_breakdown_present(): void
    {
        $dailyDays = array_fill(0, 11, [
            'date' => '2026-08-12',
            'status' => 'worked',
            'is_rest_day' => false,
            'regular_day_minutes' => 450,
            'regular_night_minutes' => 0,
            'required_minutes' => 480,
            'late_deduction_minutes' => 30,
            'tardiness_status' => 'late',
            'tardiness_label' => '30 minutes late',
            'breakdown' => [[
                'component' => 'regular_pay',
                'minutes' => 450,
                'rate' => 120.1925,
                'amount' => 901.44,
            ]],
        ]);

        $snapshot = [
            'daily_rate' => 961.54,
            'daily_rate_divisor_days' => 26,
            'summary' => [
                'daily_rate' => 961.54,
                'daily_rate_divisor_days' => 26,
                'monthly_basic_salary' => 25000,
                'semi_monthly_basic_salary' => 12500,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 10276.46,
                        'minutes_worked' => 5130,
                        'hourly_rate' => 120.1925,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 961.54,
                        'units' => '1 day',
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false],
                    ],
                    [
                        'key' => 'holiday:2026-08-22:244:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: NINOY EXCHANGE',
                        'amount' => 961.54,
                        'units' => '1 day',
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false],
                    ],
                ],
                'payslip_earning_lines' => [[
                    'key' => 'refund_basic_pay',
                    'label' => 'Refund — Other',
                    'amount' => 6000,
                    'category' => 'basic_pay',
                    'component_code' => 'refund_basic_pay',
                    'metadata' => ['reason' => 'other'],
                ]],
            ],
            'daily_computation_days' => $dailyDays,
        ];

        $view = app(\App\Services\PayslipService::class)->frozenSnapshotForPayslipView($snapshot);
        $expectedBasicPay = (float) ($view['summary']['attendance_pay_breakdown']['regular_pay_after_reductions'] ?? 0);

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => round($expectedBasicPay + 6000, 2),
            'total_deductions' => 0,
            'net_pay' => round($expectedBasicPay + 6000, 2),
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertGreaterThan(11000.0, $expectedBasicPay);
        $this->assertEqualsWithDelta(12199.54, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(6000.0, (float) $row['other_earnings'], 0.02);
        $this->assertSame('11 days', $row['total_attendance']);
    }

    public function test_consultant_report_gross_matches_payslip_without_double_counting_daily_basic(): void
    {
        $snapshot = [
            'summary' => [
                'employment_status' => 'consultant',
                'consultant_fixed_payroll' => true,
                'basic_pay_this_period' => 20000.0,
                'display_gross_pay' => 22500.0,
                'display_net_pay' => 22500.0,
                'payslip_earning_lines' => [
                    [
                        'key' => 'consultant_basic_pay',
                        'label' => 'Basic Pay',
                        'amount' => 20000.0,
                    ],
                    [
                        'key' => 'pay_component:21',
                        'label' => 'Allowance',
                        'amount' => 2500.0,
                    ],
                ],
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:consultant:basic_pay',
                    'label' => 'Basic Pay',
                    'amount' => 19999.98,
                    'display_amount' => 29090.91,
                ]],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'payroll_module' => PayrollBatchRun::MODULE_CONSULTANT,
            'gross_pay' => 22500.0,
            'total_deductions' => 0,
            'net_pay' => 22500.0,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(20000.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(2500.0, (float) $row['allowance'], 0.02);
        $this->assertEqualsWithDelta(22500.0, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta(22500.0, (float) $row['net_pay'], 0.02);
    }

    public function test_report_missing_holiday_pay_refund_routes_to_holiday_column(): void
    {
        $snapshot = [
            'summary' => [
                'display_gross_pay' => 8101.25,
                'display_net_pay' => 8101.25,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 7020,
                    ],
                    [
                        'key' => 'holiday:2026-08-31:REGULAR_HOLIDAY_WORKED_PAY',
                        'label' => 'Regular Holiday — Worked Pay: NATIONAL HEROES DAY',
                        'amount' => 540,
                        'component_code' => 'REGULAR_HOLIDAY_WORKED_PAY',
                    ],
                ],
                'payslip_earning_lines' => [
                    [
                        'key' => 'refund_basic_pay',
                        'label' => 'Attendance Refund — Missing Holiday Pay',
                        'amount' => 157.5,
                        'category' => 'basic_pay',
                        'component_code' => 'refund_basic_pay',
                        'metadata' => ['reason' => 'missing_holiday_pay', 'refund_request_id' => 4],
                    ],
                    [
                        'key' => 'refund_basic_pay',
                        'label' => 'Refund — Other',
                        'amount' => 541.25,
                        'category' => 'basic_pay',
                        'component_code' => 'refund_basic_pay',
                        'metadata' => ['reason' => 'other', 'refund_request_id' => 68],
                    ],
                ],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 8101.25,
            'total_deductions' => 0,
            'net_pay' => 8101.25,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(7020.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(1081.25, (float) $row['other_earnings'], 0.02);
        $this->assertEqualsWithDelta(8101.25, (float) $row['gross_earnings'], 0.02);
    }

    public function test_fixed_semi_monthly_missing_holiday_refund_does_not_inflate_gross(): void
    {
        $payslipService = app(\App\Services\PayslipService::class);
        $summary = [
            'regular_fixed_semi_monthly_payroll' => true,
            'attendance_pay_breakdown' => [
                'available' => true,
                'regular_pay_after_reductions' => 8264.45,
                'total_deduction' => 43.27,
            ],
            'daily_computation_earning_lines' => [[
                'key' => 'daily:regular_pay',
                'label' => 'Regular pay',
                'amount' => 8307.72,
                'display_amount' => 8307.72,
            ]],
            'payslip_earning_lines' => [[
                'key' => 'refund_basic_pay',
                'label' => 'Attendance Refund — Missing Holiday Pay',
                'amount' => 692.3,
                'category' => 'basic_pay',
                'component_code' => 'refund_basic_pay',
                'metadata' => ['reason' => 'missing_holiday_pay', 'refund_request_id' => 58],
            ]],
        ];

        $refundLine = $summary['payslip_earning_lines'][0];
        $this->assertFalse($payslipService->refundLineCountsTowardDisplayGross($refundLine, $summary));

        $stripped = $payslipService->stripRefundsExcludedFromDisplayGross($summary);
        $this->assertSame([], $stripped['payslip_earning_lines']);

        $refresh = (new ReflectionClass($payslipService))->getMethod('refreshRegularPayDisplayTotals');
        $refresh->setAccessible(true);
        $displaySummary = $refresh->invoke($payslipService, $stripped);

        $this->assertEqualsWithDelta(8264.45, (float) ($displaySummary['display_gross_pay'] ?? 0), 0.02);
    }

    public function test_report_other_reason_refund_basic_pay_routes_to_other_column(): void
    {
        $snapshot = [
            'summary' => [
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 5000,
                ]],
                'payslip_earning_lines' => [[
                    'key' => 'refund_basic_pay',
                    'label' => 'Refund — Other',
                    'amount' => 1500,
                    'category' => 'basic_pay',
                    'component_code' => 'refund_basic_pay',
                    'metadata' => ['reason' => 'other'],
                ]],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 6500,
            'total_deductions' => 0,
            'net_pay' => 6500,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(5000.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(1500.0, (float) $row['other_earnings'], 0.02);
    }

    public function test_report_missing_rest_day_refund_routes_to_holiday_pay_not_basic_pay(): void
    {
        $snapshot = [
            'summary' => [
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 5000,
                ]],
                'payslip_earning_lines' => [[
                    'key' => 'refund_rest_day_pay',
                    'label' => 'Refund — Missing Rest-Day Pay',
                    'amount' => 800,
                    'category' => 'rest_day_worked_pay',
                    'component_code' => 'refund_rest_day_pay',
                    'metadata' => ['reason' => 'missing_rest_day_pay'],
                ]],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 5800,
            'total_deductions' => 0,
            'net_pay' => 5800,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(5000.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(800.0, (float) $row['other_earnings'], 0.02);
    }

    public function test_report_missing_overtime_refund_routes_to_overtime_column(): void
    {
        $snapshot = [
            'summary' => [
                'daily_computation_earning_lines' => [[
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 5000,
                ]],
                'payslip_earning_lines' => [[
                    'key' => 'refund_overtime',
                    'label' => 'Refund — Missing Overtime',
                    'amount' => 750,
                    'category' => 'overtime_pay',
                    'component_code' => 'refund_overtime',
                    'metadata' => ['reason' => 'missing_overtime'],
                ]],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 5750,
            'total_deductions' => 0,
            'net_pay' => 5750,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(5000.0, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(750.0, (float) $row['overtime_pay'], 0.02);
        $this->assertEqualsWithDelta(0.0, (float) $row['other_earnings'], 0.02);
    }

    public function test_regular_pay_attendance_label_includes_unworked_holiday_days(): void
    {
        $dailyDays = array_fill(0, 11, [
            'date' => '2026-08-12',
            'status' => 'worked',
            'is_rest_day' => false,
            'regular_day_minutes' => 480,
            'regular_night_minutes' => 0,
            'required_minutes' => 480,
            'breakdown' => [[
                'component' => 'regular_pay',
                'minutes' => 480,
                'rate' => 120.1925,
                'amount' => 961.54,
            ]],
        ]);

        $summary = [
            'daily_computation_days' => $dailyDays,
            'daily_computation_earning_lines' => [
                [
                    'key' => 'daily:regular_pay',
                    'label' => 'Regular pay',
                    'amount' => 10276.46,
                    'units' => '11 days',
                ],
                [
                    'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                    'amount' => 961.54,
                    'units' => '1 day',
                    'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'metadata' => ['worked' => false],
                ],
                [
                    'key' => 'holiday:2026-08-22:244:SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'label' => 'Special Holiday — Unworked Pay: NINOY EXCHANGE',
                    'amount' => 961.54,
                    'units' => '1 day',
                    'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'metadata' => ['worked' => false],
                ],
            ],
        ];

        $label = app(\App\Services\PayslipService::class)->regularPayAttendanceLabel($summary);

        $this->assertSame('13 days', $label);
    }

    public function test_fixed_semi_monthly_attendance_label_does_not_double_count_unworked_holiday(): void
    {
        // 13 worked days + Nov 2 unworked holiday = 14 present units (holiday already included).
        $summary = [
            'regular_fixed_semi_monthly_payroll' => true,
            'regular_pay_present_day_units' => 14,
            'regular_pay_headline_day_units' => 14,
            'unworked_holiday_present_day_units' => 1,
            'daily_computation_earning_lines' => [[
                'key' => 'daily:regular_pay',
                'label' => 'Regular pay',
                'amount' => 7852.07,
                'display_amount' => 7890,
                'units' => '14 days',
                'metadata' => ['regular_fixed_semi_monthly_payroll' => true],
            ]],
        ];

        $this->assertSame('14 days', app(\App\Services\PayslipService::class)->regularPayAttendanceLabel($summary));
    }

    public function test_double_normalization_preserves_unworked_holiday_regular_pay(): void
    {
        $snapshot = [
            'daily_rate' => 769.23,
            'daily_rate_divisor_days' => 26,
            'summary' => [
                'daily_rate' => 769.23,
                'daily_computation_earning_lines' => [[
                    'key' => 'holiday:2026-11-02:177:SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'label' => "Special Holiday — Unworked Pay: All Souls' Day",
                    'amount' => 769.23,
                    'units' => '1 day',
                    'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                    'metadata' => ['worked' => false, 'unworked' => true],
                ]],
                'holiday_premium_breakdown' => [[
                    'date' => '2026-11-02',
                    'holiday_name' => "All Souls' Day",
                    'amount' => 769.23,
                    'worked' => false,
                    'eligible' => true,
                    'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                ]],
            ],
            'daily_computation_days' => [[
                'date' => '2026-11-02',
                'status' => 'holiday',
                'is_rest_day' => false,
                'required_minutes' => 480,
                'holiday_premium_pay' => 769.23,
                'regular_day_minutes' => 0,
                'regular_night_minutes' => 0,
                'worked_minutes' => 0,
                'holiday' => ['id' => 177, 'name' => "All Souls' Day"],
            ]],
        ];

        $service = app(\App\Services\PayslipService::class);
        $once = $service->normalizeSnapshotForPayslipView($snapshot);
        $twice = $service->normalizeSnapshotForPayslipView($once);

        $this->assertEqualsWithDelta(
            769.23,
            (float) ($twice['summary']['attendance_pay_breakdown']['regular_pay_after_reductions'] ?? 0),
            0.02,
        );
        $this->assertEqualsWithDelta(769.23, (float) ($twice['summary']['display_gross_pay'] ?? 0), 0.02);
        $this->assertNotEmpty($twice['summary']['daily_computation_earning_lines'] ?? []);
        $this->assertSame('daily:regular_pay', ($twice['summary']['daily_computation_earning_lines'][0]['key'] ?? null));
    }

    public function test_regular_pay_after_reductions_matches_headline_when_attendance_deduction_is_zero(): void
    {
        $dailyDays = [];
        foreach (['2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14', '2026-08-16', '2026-08-18', '2026-08-19', '2026-08-20', '2026-08-23', '2026-08-25'] as $date) {
            $dailyDays[] = [
                'date' => $date,
                'status' => 'worked',
                'is_rest_day' => false,
                'required_minutes' => 480,
                'regular_day_minutes' => 480,
                'regular_night_minutes' => 0,
                'worked_minutes' => 480,
                'breakdown' => [[
                    'component' => 'regular_pay',
                    'minutes' => 480,
                    'rate' => 96.15375,
                    'amount' => 769.23,
                ]],
            ];
        }
        $dailyDays[] = [
            'date' => '2026-08-15',
            'status' => 'holiday',
            'is_rest_day' => false,
            'required_minutes' => 480,
            'holiday_premium_pay' => 769.23,
            'regular_day_minutes' => 0,
            'regular_night_minutes' => 0,
            'worked_minutes' => 0,
            'holiday' => ['id' => 236, 'name' => 'KADAWAYAN EXCHANCE'],
        ];
        foreach (['2026-08-21', '2026-08-22'] as $date) {
            $dailyDays[] = [
                'date' => $date,
                'status' => 'absent',
                'is_rest_day' => false,
                'required_minutes' => 480,
                'regular_day_minutes' => 0,
                'regular_night_minutes' => 0,
                'worked_minutes' => 0,
            ];
        }

        $snapshot = [
            'daily_rate' => 769.23,
            'daily_rate_divisor_days' => 26,
            'summary' => [
                'daily_rate' => 769.23,
                'daily_computation_earning_lines' => [
                    [
                        'key' => 'daily:regular_pay',
                        'label' => 'Regular pay',
                        'amount' => 7692.30,
                        'minutes_worked' => 4800,
                        'hourly_rate' => 96.15375,
                    ],
                    [
                        'key' => 'holiday:2026-08-15:236:SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'label' => 'Special Holiday — Unworked Pay: KADAWAYAN EXCHANCE',
                        'amount' => 769.23,
                        'component_code' => 'SPECIAL_HOLIDAY_UNWORKED_PAY',
                        'metadata' => ['worked' => false],
                    ],
                ],
            ],
            'daily_computation_days' => $dailyDays,
        ];

        $normalized = app(\App\Services\PayslipService::class)->normalizeSnapshotForPayslipView($snapshot);
        $breakdown = $normalized['summary']['attendance_pay_breakdown'] ?? [];
        $regularLine = collect($normalized['summary']['daily_computation_earning_lines'] ?? [])
            ->first(fn ($line) => is_array($line) && ($line['key'] ?? '') === 'daily:regular_pay');

        $this->assertEqualsWithDelta(8461.53, (float) ($breakdown['regular_pay_after_reductions'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(8461.53, (float) ($regularLine['display_amount'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(0.0, (float) ($breakdown['total_deduction'] ?? 0), 0.02);
    }

    public function test_bertoso_regular_pay_after_reductions_matches_headline_when_attendance_deduction_is_zero(): void
    {
        $snapshot = json_decode(file_get_contents(__DIR__.'/Fixtures/bertoso_15510_snapshot.json'), true);
        if (! is_array($snapshot)) {
            $this->markTestSkipped('Bertoso fixture snapshot unavailable.');
        }

        $normalized = app(\App\Services\PayslipService::class)->normalizeSnapshotForPayslipView($snapshot);
        $breakdown = $normalized['summary']['attendance_pay_breakdown'] ?? [];
        $regularLine = collect($normalized['summary']['daily_computation_earning_lines'] ?? [])
            ->first(fn ($line) => is_array($line) && ($line['key'] ?? '') === 'daily:regular_pay');
        $absenceRow = collect($breakdown['rows'] ?? [])->firstWhere('key', 'absence');

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_DRAFT,
            'gross_pay' => 4442.34,
            'total_deductions' => 416.67,
            'net_pay' => 4025.67,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(5076.92, (float) ($breakdown['regular_pay_after_reductions'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(5076.92, (float) ($regularLine['display_amount'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(0.0, (float) ($breakdown['total_deduction'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(0.0, (float) ($absenceRow['deduction_amount'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(5076.92, (float) $row['regular_basic_pay'], 0.02);
        $this->assertEqualsWithDelta(5076.92, (float) $row['gross_earnings'], 0.02);
        $this->assertEqualsWithDelta(416.67, (float) $row['total_deductions'], 0.02);
        $this->assertEqualsWithDelta(4660.25, (float) $row['net_pay'], 0.02);
    }

    public function test_payroll_register_keeps_loan_deductions_out_of_government_sss_column(): void
    {
        $snapshot = [
            'summary' => [
                'display_gross_pay' => 10000.0,
                'display_net_pay' => 8625.0,
                'payslip_deduction_lines' => [
                    [
                        'key' => 'government:SSS',
                        'label' => 'SSS (employee)',
                        'amount' => 875.0,
                    ],
                ],
                'payslip_custom_deduction_lines' => [
                    [
                        'key' => 'pay_component:42',
                        'label' => 'SSS Loan',
                        'amount' => 500.0,
                        'category' => 'loan',
                    ],
                ],
            ],
        ];

        $payslip = new Payslip;
        $payslip->forceFill([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 10000.0,
            'total_deductions' => 1375.0,
            'net_pay' => 8625.0,
            'snapshot' => $snapshot,
        ]);

        $service = app(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('rowForPayslip');
        $method->setAccessible(true);
        $row = $method->invoke($service, $payslip);

        $this->assertEqualsWithDelta(875.0, (float) $row['sss'], 0.02);
        $this->assertEqualsWithDelta(500.0, (float) $row['other_deductions'], 0.02);
        $this->assertEqualsWithDelta(1375.0, (float) $row['total_deductions'], 0.02);
        $this->assertEqualsWithDelta(8625.0, (float) $row['net_pay'], 0.02);
    }

    public function test_legacy_finalized_report_omits_included_in_basic_pay_column_subtitle(): void
    {
        $service = app(PayrollReportService::class);
        $ref = new ReflectionClass($service);
        $reportColumns = $ref->getMethod('reportColumns');
        $reportColumns->setAccessible(true);
        $excelHeading = $ref->getMethod('excelColumnHeading');
        $excelHeading->setAccessible(true);

        $legacyColumns = $reportColumns->invoke($service, [], false, false);
        $refundColumn = collect($legacyColumns)->firstWhere('key', 'attendance_refund');
        $leaveColumn = collect($legacyColumns)->firstWhere('key', 'leave_with_pay');
        $attendanceColumn = collect($legacyColumns)->firstWhere('key', 'total_attendance');

        $this->assertNotNull($attendanceColumn);
        $this->assertSame('Total Attendance', $attendanceColumn['label'] ?? null);
        $this->assertSame('text', $attendanceColumn['format'] ?? null);
        $this->assertSame('', $refundColumn['subtitle'] ?? null);
        $this->assertSame('', $leaveColumn['subtitle'] ?? null);
        $this->assertSame('Attendance Refund', $excelHeading->invoke($service, $refundColumn));

        $v2Columns = $reportColumns->invoke($service, [], false, true);
        $v2Refund = collect($v2Columns)->firstWhere('key', 'attendance_refund');
        $this->assertSame('Included in Basic Pay', $v2Refund['subtitle'] ?? null);
        $this->assertSame(
            'Attendance Refund (Included in Basic Pay)',
            $excelHeading->invoke($service, $v2Refund),
        );
    }

    public function test_accounting_cash_credits_keep_aub_and_ewb_separate_from_unbanked_net(): void
    {
        $service = $this->app->make(PayrollReportService::class);
        $method = (new ReflectionClass($service))->getMethod('accountingBankSettlementCents');
        $method->setAccessible(true);

        $accounts = $method->invoke($service, [
            'AUB' => 40045776,
            'EWB' => 3840424,
            '' => 555772,
        ]);

        $this->assertSame([
            'CIB AUB' => 40045776,
            'CIB EWB' => 3840424,
            'Salaries payable hold (under clearance)' => 555772,
        ], $accounts);
        $this->assertSame(44441972, array_sum($accounts));
    }
}
