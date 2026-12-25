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

        $aci = new Company(['name' => 'Amalgated Capital Inc.']);
        $run = new PayrollBatchRun(['payroll_module' => null]);
        $chart = $chartMethod->invoke($service, $aci, $run);
        $rows = $buildMethod->invoke($service, [], [], $chart);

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

    public function test_sbu_own_charge_deductions_credit_accounts_receivables(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $classify = (new ReflectionClass($service))->getMethod('classifyOtherDeduction');
        $classify->setAccessible(true);

        $companies = collect([
            ['id' => 1, 'name' => 'Eazzy Gas Corp.'],
            ['id' => 2, 'name' => 'MCHISI AWIC'],
            ['id' => 3, 'name' => 'MCHISI LPG'],
            ['id' => 4, 'name' => 'FAMES'],
            ['id' => 5, 'name' => 'Industries Co.'],
            ['id' => 6, 'name' => 'Amalgamated Lending Inc.'],
        ])->map(function (array $row): Company {
            $company = new Company(['name' => $row['name']]);
            $company->id = $row['id'];

            return $company;
        })->all();

        $byId = collect($companies)->keyBy('id');

        $cases = [
            [1, 'EAZZYGAS CHARGES', null],
            [1, 'SALARY LOAN DEDUCTIONS', null],
            [2, 'AWIC CHARGE', null],
            [2, 'SSS LOAN DEDUCTION', null],
            [3, 'LPG CHARGES', null],
            [3, 'LPG CHARGE INTEREST PAY', null],
            [4, 'PAG IBIG LOAN PAYMENT', null],
            [5, 'INDUSTRIES CHARGES', null],
            [6, 'LENDING SALARY DEDUCTION EVERY 15 AND 30', null],
            [4, 'FAMES EVERY 15 AND 30', null],
            [2, 'FAMES SHARED DEDUCTION', 'DUE TO FAMES'],
            [5, 'INDUSTRIES DEDUCTION LOAN', null],
            [3, 'LENDING EMERGENCY LOAN', 'DUE TO ALI'],
            [2, 'AWIC DEDUCTION EVERY 30', null],
        ];

        foreach ($cases as [$companyId, $label, $expectedAccount]) {
            $paying = $byId->get($companyId);
            $expectedAccount ??= $service->sbuAccountsReceivablesCreditLabel($paying);
            [$account] = $classify->invoke($service, $label, $paying, $companies, true);
            $this->assertSame($expectedAccount, $account, $label.' on '.$paying->name);
        }
    }

    public function test_sbu_bank_settlement_puts_home_net_on_payroll_payable_not_hold(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $method = (new ReflectionClass($service))->getMethod('applySbuBankSettlementCredits');
        $method->setAccessible(true);

        $company = new Company(['name' => 'MCHISI FAMES']);
        $company->id = 9;
        $employee = new \App\Models\User(['employee_code' => 'EMP-1', 'company_id' => 9]);
        $employee->id = 100;
        $payslip = new Payslip([
            'user_id' => 100,
            'net_pay' => 1234.56,
            'payroll_module' => 'standard',
        ]);
        $payslip->setRelation('employee', $employee);

        $credits = [];
        $add = static function (array &$target, string $label, int $amountCents, string $remark = '') use (&$add): void {
            if ($amountCents === 0) {
                return;
            }
            $target[$label]['amount'] = ($target[$label]['amount'] ?? 0) + $amountCents;
            if ($remark !== '') {
                $target[$label]['remarks'][$remark] = true;
            }
        };
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);

        $method->invokeArgs($service, [
            &$credits,
            $add,
            collect([$payslip]),
            [['employee_id' => 'EMP-1', 'net_pay' => 1234.56]],
            $company,
            $cents,
        ]);

        $this->assertSame(123456, $credits['Payroll net pay payable']['amount'] ?? 0);
        $this->assertArrayNotHasKey('SALARIES PAYABLE HOLD (UNDER CLEARANCE)', $credits);
    }

    public function test_sbu_consultant_take_home_uses_frozen_payslip_net_not_report_gross(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $reflection = new ReflectionClass($service);
        $takeHome = $reflection->getMethod('takeHomeNetPayCents');
        $takeHome->setAccessible(true);
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);

        $payslip = new Payslip([
            'status' => Payslip::STATUS_FINALIZED,
            'net_pay' => 14817.22,
            'gross_pay' => 18669.88,
            'payroll_module' => Payslip::MODULE_CONSULTANT,
        ]);
        $row = ['gross_earnings' => 18669.88, 'net_pay' => 18669.88];

        $this->assertSame(1481722, $takeHome->invoke($service, $payslip, $row, $cents));
    }

    public function test_consultant_attendance_driven_net_split_flag(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $method = (new ReflectionClass($service))->getMethod('consultantUsesAttendanceDrivenNetSplit');
        $method->setAccessible(true);

        $fixed = new Payslip([
            'payroll_module' => Payslip::MODULE_CONSULTANT,
            'snapshot' => ['summary' => ['consultant_fixed_payroll' => true]],
        ]);
        $attendance = new Payslip([
            'payroll_module' => Payslip::MODULE_CONSULTANT,
            'snapshot' => ['summary' => ['consultant_no_work_no_pay' => true]],
        ]);

        $this->assertFalse($method->invoke($service, $fixed));
        $this->assertTrue($method->invoke($service, $attendance));
    }

    public function test_sbu_chart_lists_consultant_net_pay_row(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $chartMethod = (new ReflectionClass($service))->getMethod('payrollEntryAccountChart');
        $chartMethod->setAccessible(true);

        $apmc = new Company(['name' => 'APMC']);
        $run = new PayrollBatchRun(['payroll_module' => null]);
        $labels = array_column($chartMethod->invoke($service, $apmc, $run), 'label');

        $this->assertContains('CONSULTANT SALARIES AND WAGES (GROSS PAY)', $labels);
        $this->assertContains('SSS employer\'s share', $labels);
        $this->assertNotContains('SSS employee and employer\'s share', $labels);
        $this->assertNotContains('CONSULTANT SALARIES AND WAGES (NET PAY)', $labels);
    }

    public function test_sbu_consultant_gross_line_uses_frozen_payslip_gross(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $grossMethod = (new ReflectionClass($service))->getMethod('reportGrossPayCents');
        $grossMethod->setAccessible(true);
        $cents = static fn (mixed $amount): int => (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);

        $payslip = new Payslip([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 14999.96,
            'net_pay' => 10916.63,
            'payroll_module' => Payslip::MODULE_CONSULTANT,
        ]);
        $row = ['gross_earnings' => 9999.99, 'net_pay' => 9999.99];

        $this->assertSame(1499996, $grossMethod->invoke($service, $payslip, $row, $cents));
    }

    public function test_aci_company_payroll_export_uses_sbu_operating_chart(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $reflection = new ReflectionClass($service);
        $usesSbu = $reflection->getMethod('usesSbuOperatingLayout');
        $usesSbu->setAccessible(true);
        $chartMethod = $reflection->getMethod('payrollEntryAccountChart');
        $chartMethod->setAccessible(true);

        $aci = new Company(['name' => 'Amalgated Capital Inc.']);
        $run = new PayrollBatchRun(['payroll_module' => null]);

        $this->assertTrue($usesSbu->invoke($service, $aci, $run));
        $labels = array_column($chartMethod->invoke($service, $aci, $run), 'label');
        $this->assertContains('CONSULTANT SALARIES AND WAGES (GROSS PAY)', $labels);
        $this->assertContains('EMPLOYEE Salaries and wages (NET PAY)', $labels);
        $this->assertContains('Payroll net pay payable', $labels);
        $this->assertNotContains('SALARIES AND WAGES', $labels);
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

    public function test_sbu_generic_salary_loan_deduction_credits_accounts_receivables(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $lpg = new Company(['name' => 'MCHISI LPG']);
        $method = (new ReflectionClass($service))->getMethod('classifyOtherDeduction');
        $method->setAccessible(true);

        [$label] = $method->invoke($service, 'SALARY LOAN DEDUCTIONS', $lpg, [$lpg], true);

        $this->assertSame($service->sbuAccountsReceivablesCreditLabel($lpg), $label);
    }

    public function test_other_underpayment_on_refund_basic_pay_line_counts_as_basic_connected(): void
    {
        $service = app(PayrollAccountingEntryService::class);
        $payslipService = app(\App\Services\PayslipService::class);
        $method = (new ReflectionClass($service))->getMethod('isBasicPayConnectedRefundLine');
        $method->setAccessible(true);

        $line = [
            'key' => 'refund_basic_pay',
            'metadata' => ['reason' => 'other'],
            'amount' => 200,
        ];

        $this->assertTrue($method->invoke($service, $payslipService, $line));
    }
}