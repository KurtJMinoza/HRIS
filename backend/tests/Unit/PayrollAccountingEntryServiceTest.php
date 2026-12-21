<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\PayrollBatchRun;
use App\Models\Payslip;
use App\Models\ThirteenthMonthSetting;
use App\Services\PayrollAccountingEntryService;
use ReflectionClass;
use Tests\TestCase;

class PayrollAccountingEntryServiceTest extends TestCase
{
    public function test_due_to_from_labels_follow_company_chart(): void
    {
        $service = app(PayrollAccountingEntryService::class);

        $aci = new Company(['name' => 'Amalgated Capital Inc.']);
        $lpg = new Company(['name' => 'MCHISI LPG']);
        $fames = new Company(['name' => 'MCHISI FAMES']);

        $this->assertSame('DUE TO/FROM - ACI', $service->dueToFromLabel($aci));
        $this->assertSame('DUE TO/FROM - MCHISI - LPG', $service->dueToFromLabel($lpg));
        $this->assertSame('DUE TO/FROM - MCHISI - FAMES', $service->dueToFromLabel($fames));
    }

    public function test_thirteenth_month_amount_reads_frozen_summary_field(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $method = (new ReflectionClass($service))->getMethod('thirteenthMonthPayAmount');
        $method->setAccessible(true);

        $payslip = new Payslip;
        $payslip->forceFill([
            'snapshot' => [
                'summary' => [
                    'thirteenth_month_pay_this_period' => 12345.67,
                    'thirteenth_month_metadata' => ['basis_total' => 246913.4],
                ],
            ],
        ]);

        $this->assertEqualsWithDelta(12345.67, $method->invoke($service, $payslip), 0.02);
    }

    public function test_account_chart_emits_zero_amount_rows(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $reflection = new ReflectionClass($service);
        $chartMethod = $reflection->getMethod('payrollEntryAccountChart');
        $chartMethod->setAccessible(true);
        $buildMethod = $reflection->getMethod('buildAccountRowsFromChart');
        $buildMethod->setAccessible(true);

        $rows = $buildMethod->invoke($service, [], []);

        $this->assertSame(0.0, $rows[0][1]);
        $this->assertNotContains('DUE TO/FROM - ACI', array_column($rows, 0));
    }

    public function test_company_accounting_export_rejects_consultant_module_runs(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $run = new PayrollBatchRun([
            'status' => PayrollBatchRun::STATUS_FINALIZED,
            'payroll_module' => PayrollBatchRun::MODULE_CONSULTANT,
        ]);
        $company = new Company(['id' => 3, 'name' => 'Amalgated Capital Inc.']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consultant payroll uses the Consultant accounting entry export');

        $service->excelForRunCompany($run, $company, new \App\Models\User);
    }

    public function test_cutoff_accrual_uses_basic_pay_and_lists_every_row(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $reflection = new ReflectionClass($service);
        $figures = $reflection->getMethod('thirteenthEmployeeCutoffFigures');
        $figures->setAccessible(true);

        $setting = new ThirteenthMonthSetting(['basis_type' => ThirteenthMonthSetting::BASIS_BASIC]);
        $run = new \App\Models\PayrollBatchRun(['include_13th_month_pay' => false, 'include_thirteenth_month' => false]);

        $result = $figures->invoke(
            $service,
            ['regular_basic_pay' => 12000.0, 'gross_earnings' => 15000.0],
            null,
            $run,
            $setting,
            false,
        );

        $this->assertSame(12000.0, $result['basis']);
        $this->assertEqualsWithDelta(1000.0, $result['accrued'], 0.02);
        $this->assertSame(0.0, $result['paid']);
    }
}