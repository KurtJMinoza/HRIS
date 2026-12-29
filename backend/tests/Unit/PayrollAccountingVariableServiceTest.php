<?php

namespace Tests\Unit;

use App\Models\AccountingComponent;
use App\Models\Company;
use App\Models\DeductionType;
use App\Models\PayComponent;
use App\Models\PayrollVariableMapping;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PayrollAccountingVariableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PayrollAccountingVariableServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pay_component_loans_are_discovered_and_resolved_from_payslip_lines(): void
    {
        $loan = PayComponent::query()->create([
            'name' => 'SSS LOAN',
            'code' => 'SSS_LOAN',
            'type' => PayComponent::TYPE_DEDUCTION,
            'calculation_type' => PayComponent::CALC_FIXED,
            'component_type' => PayComponent::COMPONENT_USER,
            'is_active' => true,
        ]);
        $service = app(PayrollAccountingVariableService::class);

        $var = collect($service->discoverVariablesUnique())->firstWhere('code', 'pay_component.SSS_LOAN');
        $this->assertNotNull($var);
        $this->assertSame('Pay Components — Loans', $var['category']);

        $payslip = new Payslip(['snapshot' => ['summary' => [
            'payslip_custom_deduction_lines' => [
                ['key' => 'pay_component:'.$loan->id, 'component_code' => 'SSS_LOAN', 'amount' => 1200.5],
                ['key' => 'pay_component:999', 'component_code' => 'CASH_BOND', 'amount' => 300],
            ],
            'payslip_deduction_lines' => [['key' => 'government:SSS', 'amount' => 500]],
        ]]]);

        $this->assertSame(1200.5, $service->resolveVariableValue($payslip, 'pay_component.SSS_LOAN'));
    }

    public function test_company_scoped_loan_pay_component_suggests_accounts_receivables_company_label(): void
    {
        $company = Company::query()->create(['name' => 'MCHISI - LPG Test', 'code' => 'LPGT']);
        $loan = PayComponent::query()->create([
            'name' => 'LPG SALARY LOAN',
            'code' => 'LPG_SALARY_LOAN_TEST',
            'type' => PayComponent::TYPE_DEDUCTION,
            'calculation_type' => PayComponent::CALC_FIXED,
            'component_type' => PayComponent::COMPONENT_USER,
            'is_loan' => true,
            'is_active' => true,
        ]);
        DeductionType::query()->create([
            'company_id' => $company->id,
            'name' => $loan->name,
            'slug' => 'lpg-salary-loan-test',
            'type' => DeductionType::TYPE_LOAN,
            'pay_component_id' => $loan->id,
            'is_active' => true,
        ]);

        $var = collect(app(PayrollAccountingVariableService::class)->discoverVariablesUnique())
            ->firstWhere('code', 'pay_component.LPG_SALARY_LOAN_TEST');

        $this->assertNotNull($var);
        $this->assertSame('accounts_receivables', $var['suggested_accounting_component_slug']);
        $this->assertSame('ACCOUNTS RECEIVABLES (LPG)', $var['suggested_accounting_component_label']);
    }

    public function test_salary_loan_deduction_name_suggests_accounts_receivables_company_without_company_id(): void
    {
        PayComponent::query()->create([
            'name' => 'SALARY LOAN DEDUCTIONS',
            'code' => 'SALARY_LOAN_DEDUCTIONS_UI',
            'type' => PayComponent::TYPE_DEDUCTION,
            'calculation_type' => PayComponent::CALC_FIXED,
            'component_type' => PayComponent::COMPONENT_USER,
            'is_loan' => true,
            'is_active' => true,
        ]);

        $var = collect(app(PayrollAccountingVariableService::class)->discoverVariablesUnique())
            ->firstWhere('code', 'pay_component.SALARY_LOAN_DEDUCTIONS_UI');

        $this->assertNotNull($var);
        $this->assertSame('accounts_receivables', $var['suggested_accounting_component_slug']);
        $this->assertSame('ACCOUNTS RECEIVABLES (own SBU)', $var['suggested_accounting_component_label']);
    }

    public function test_variable_already_mapped_to_another_component_is_rejected(): void
    {
        [$first, $second] = AccountingComponent::query()->orderBy('sort_order')->limit(2)->get()->all();
        PayrollVariableMapping::query()->create([
            'accounting_component_id' => $first->id,
            'variable_code' => 'payslip.net_pay',
        ]);

        try {
            app(PayrollAccountingVariableService::class)->saveMapping(
                $second,
                [['variable_code' => 'payslip.net_pay']],
                new User(['id' => 1]),
            );
            $this->fail('Expected duplicate variable mapping to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($first->label, implode(' ', $e->errors()['variables']));
        }

        $this->assertSame(0, $second->variableMappings()->count());
    }

    public function test_thirteenth_month_variable_can_be_mapped_to_multiple_components(): void
    {
        [$first, $second] = AccountingComponent::query()->orderBy('sort_order')->limit(2)->get()->all();
        PayrollVariableMapping::query()->create([
            'accounting_component_id' => $first->id,
            'variable_code' => 'snapshot.thirteenth_month_pay_this_period',
        ]);

        app(PayrollAccountingVariableService::class)->saveMapping(
            $second,
            [['variable_code' => 'snapshot.thirteenth_month_pay_this_period']],
            new User(['id' => 1]),
        );

        $this->assertSame(1, $second->variableMappings()->count());
    }

    public function test_rest_day_holiday_and_overtime_line_variables_resolve(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $payslip = new Payslip(['snapshot' => ['summary' => [
            'daily_computation_earning_lines' => [
                ['key' => 'daily:rest_day_worked_base', 'amount' => 600],
                ['key' => 'daily:rest_day_worked_pay', 'amount' => 180],
                ['key' => 'daily:ot_pay', 'amount' => 250.5],
                ['key' => 'holiday:2026-11-30:111:REGULAR_HOLIDAY_WORKED_PAY', 'component_code' => 'REGULAR_HOLIDAY_WORKED_PAY', 'amount' => 1200],
                ['key' => 'holiday:2026-12-08:151:SPECIAL_HOLIDAY_WORKED_PAY', 'component_code' => 'SPECIAL_HOLIDAY_WORKED_PAY', 'amount' => 180],
                ['key' => 'holiday:2026-12-25:151:RESTDAY_REGULAR_HOLIDAY_PAY', 'component_code' => 'RESTDAY_REGULAR_HOLIDAY_PAY', 'amount' => 894.4],
            ],
        ]]]);

        $this->assertSame(600.0, $service->resolveVariableValue($payslip, 'line.rest_day_worked_base'));
        $this->assertSame(780.0, $service->resolveVariableValue($payslip, 'line.rest_day_pay_total'));
        $this->assertSame(250.5, $service->resolveVariableValue($payslip, 'line.overtime_pay'));
        $this->assertSame(1200.0, $service->resolveVariableValue($payslip, 'line.regular_holiday_worked'));
        $this->assertSame(894.4, $service->resolveVariableValue($payslip, 'line.regular_holiday_rest_day_worked'));
        $this->assertSame(180.0, $service->resolveVariableValue($payslip, 'line.special_holiday_worked'));
        $this->assertFalse($service->variableExists('metrics.overtime_pay'));
    }

    public function test_discover_variables_returns_non_empty_list(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $vars = $service->discoverVariablesUnique();

        $this->assertNotEmpty($vars);
        $this->assertArrayHasKey('code', $vars[0]);
        $this->assertArrayHasKey('label', $vars[0]);
        $this->assertArrayHasKey('source', $vars[0]);
        $this->assertArrayHasKey('category', $vars[0]);
    }

    public function test_discover_variables_has_no_duplicate_codes(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $vars = $service->discoverVariablesUnique();
        $codes = array_column($vars, 'code');

        $this->assertSame(count($codes), count(array_unique($codes)));
    }

    public function test_resolve_payslip_model_variables(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $payslip = new Payslip([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 18669.88,
            'total_deductions' => 3852.66,
            'net_pay' => 14817.22,
            'snapshot' => ['summary' => []],
        ]);

        $this->assertSame(18669.88, $service->resolveVariableValue($payslip, 'payslip.gross_pay'));
        $this->assertSame(3852.66, $service->resolveVariableValue($payslip, 'payslip.total_deductions'));
        $this->assertSame(14817.22, $service->resolveVariableValue($payslip, 'payslip.net_pay'));
    }

    public function test_resolve_snapshot_statutory_variables(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $payslip = new Payslip([
            'status' => Payslip::STATUS_FINALIZED,
            'gross_pay' => 15000,
            'net_pay' => 12000,
            'snapshot' => [
                'summary' => [
                    'statutory_breakdown' => [
                        'sss' => ['employer_amount' => 1125.0, 'ec_amount' => 30.0],
                        'pagibig' => ['employer_amount' => 100.0],
                        'philhealth' => ['employer_amount' => 225.0],
                    ],
                    'thirteenth_month_pay_this_period' => 1250.0,
                    'deduction_schedule' => ['government' => [
                        'period' => 'second',
                        'lines' => [
                            ['key' => 'government:SSS', 'schedule_type' => '30th'],
                            ['key' => 'government:PAGIBIG', 'schedule_type' => '30th'],
                            ['key' => 'government:PHILHEALTH', 'schedule_type' => 'both'],
                        ],
                    ]],
                ],
            ],
        ]);

        $this->assertSame(1125.0, $service->resolveVariableValue($payslip, 'snapshot.sss_employer_amount'));
        $this->assertSame(30.0, $service->resolveVariableValue($payslip, 'snapshot.sss_ec_amount'));
        $this->assertSame(100.0, $service->resolveVariableValue($payslip, 'snapshot.pagibig_employer_amount'));
        $this->assertSame(112.5, $service->resolveVariableValue($payslip, 'snapshot.philhealth_employer_amount'));
        $this->assertSame(1250.0, $service->resolveVariableValue($payslip, 'snapshot.thirteenth_month_pay_this_period'));
        $this->assertNull($service->resolveVariableValue($payslip, 'derived.sss_employer_total'));

        $snapshot = $payslip->snapshot;
        $snapshot['summary']['deduction_schedule']['government']['period'] = 'first';
        $firstHalf = new Payslip(['snapshot' => $snapshot]);
        $this->assertSame(0.0, $service->resolveVariableValue($firstHalf, 'snapshot.sss_employer_amount'));
        $this->assertSame(0.0, $service->resolveVariableValue($firstHalf, 'snapshot.pagibig_employer_amount'));
        $this->assertSame(112.5, $service->resolveVariableValue($firstHalf, 'snapshot.philhealth_employer_amount'));
    }

    public function test_resolve_report_row_variables(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $payslip = new Payslip(['snapshot' => ['summary' => []]]);
        $row = [
            'regular_basic_pay' => 12000.0,
            'overtime_pay' => 1500.0,
            'night_differential' => 200.0,
            'gross_earnings' => 15000.0,
            'net_pay' => 12000.0,
            'sss' => 581.3,
            'withholding_tax' => 0,
        ];

        $this->assertSame(12000.0, $service->resolveVariableValue($payslip, 'report.regular_basic_pay', $row));
        $this->assertSame(1500.0, $service->resolveVariableValue($payslip, 'report.overtime_pay', $row));
        $this->assertSame(581.3, $service->resolveVariableValue($payslip, 'report.sss', $row));
        $this->assertNull($service->resolveVariableValue($payslip, 'report.regular_basic_pay'));
    }

    public function test_unknown_variable_returns_null(): void
    {
        $service = app(PayrollAccountingVariableService::class);
        $payslip = new Payslip(['snapshot' => ['summary' => []]]);

        $this->assertNull($service->resolveVariableValue($payslip, 'nonexistent.var'));
    }

    public function test_variable_exists_check(): void
    {
        $service = app(PayrollAccountingVariableService::class);

        $this->assertTrue($service->variableExists('payslip.net_pay'));
        $this->assertTrue($service->variableExists('report.sss'));
        $this->assertFalse($service->variableExists('nonexistent.var'));
    }

    public function test_employer_share_variables_post_to_expense_and_payable(): void
    {
        $expense = AccountingComponent::query()->where('slug', 'sss_employer_expense')->firstOrFail();
        $payable = AccountingComponent::query()->where('slug', 'sss_employer_share')->firstOrFail();
        $vars = [['variable_code' => 'snapshot.sss_employer_amount'], ['variable_code' => 'snapshot.sss_ec_amount']];
        $service = app(PayrollAccountingVariableService::class);

        $service->saveMapping($expense, $vars, new User(['id' => 1]));
        $service->saveMapping($payable, $vars, new User(['id' => 1]));

        $this->assertSame('debit', $expense->fresh()->entry_type);
        $this->assertSame('credit', $payable->fresh()->entry_type);
        $this->assertSame(2, $payable->variableMappings()->count());
        $this->assertSame('credit', AccountingComponent::query()->where('slug', 'sss_employee_share')->value('entry_type'));
    }
}
