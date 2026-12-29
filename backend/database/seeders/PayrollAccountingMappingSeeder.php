<?php

namespace Database\Seeders;

use App\Models\AccountingComponent;
use App\Models\PayrollVariableMapping;
use App\Models\PayrollVariableMappingHistory;
use App\Services\PayrollAccountingVariableService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the Payroll Accounting variable mappings (configuration as of Dec 23, 2026).
 * Replaces every existing mapping and its history. Codes that the HRIS no longer exposes are skipped.
 *
 * Run: php artisan db:seed --class=PayrollAccountingMappingSeeder
 */
class PayrollAccountingMappingSeeder extends Seeder
{
    /** accounting component slug => payroll variable codes. */
    public const MAPPINGS = [
        'employee_basic_pay' => ['report.regular_basic_pay'],
        'consultant_gross_pay' => ['payslip.gross_pay'],
        'supplemental_income' => [
            'report.night_differential',
            'line.overtime_pay',
            'line.regular_holiday_worked',
            'line.regular_holiday_rest_day_worked',
            'line.rest_day_pay_total',
            'line.special_holiday_worked',
        ],
        'allowances' => ['report.allowance'],
        '13th_month_pay' => ['snapshot.thirteenth_month_pay_this_period'],
        'adjustment_refund' => ['report.non_basic_pay_refund_total'],
        'sss_employer_expense' => ['snapshot.sss_ec_amount', 'snapshot.sss_employer_amount'],
        'pagibig_employer_expense' => ['snapshot.pagibig_employer_amount'],
        'philhealth_employer_expense' => ['snapshot.philhealth_employer_amount'],
        'adjustment_deduction' => [
            'pay_component.CREDIT_CARD_DEDUCTIONS',
            'pay_component.MAXICARE_DEDUCTIONS_EVERY_15_AND_30',
            'pay_component.MOTORPLAN_DEDUCTION_15_AND_30',
            'pay_component.MOTORPLAN_DEDUCTION_EVERY_15',
            'pay_component.MOTORPLAN_DEDUCTION_EVERY_30',
            'pay_component.OTHER_DEDUCTIONS_BENEFITS',
            'pay_component.SMART_DEDUCTIONS',
            'pay_component.TAX_DUE_DEDUCTION',
            'pay_component.UNIFORM_50',
            'pay_component.CREDIT_CARD_DEDUCTION_EVERY_30',
        ],
        'sss_employee_share' => ['report.sss'],
        'pagibig_employee_share' => ['report.pagibig'],
        'philhealth_employee_share' => ['report.philhealth'],
        'sss_loan' => ['pay_component.SSS_LOAN'],
        'sss_calamity_loan' => ['pay_component.SSS_CALAMITY_LOAN'],
        'pagibig_loan' => ['pay_component.PAG_IBIG_LOAN', 'pay_component.PAG_IBIG_SAFE_LOAN'],
        'sss_employer_share' => ['snapshot.sss_ec_amount', 'snapshot.sss_employer_amount'],
        'pagibig_employer_share' => ['snapshot.pagibig_employer_amount'],
        'philhealth_employer_share' => ['snapshot.philhealth_employer_amount'],
        'withholding_tax' => ['report.withholding_tax'],
        'eyeglass_deductions' => ['pay_component.EYEGLASS_DEDUCTIONS'],
        'advances_to_employees' => ['pay_component.CASH_ADVANCE'],
        'cash_bond' => ['pay_component.CASH_BOND_EVERY_15_AND_30'],
        'accounts_receivables' => ['pay_component.SALARY_LOAN_DEDUCTIONS'],
        'due_to_awic' => [
            'pay_component.AWIC_CHARGE',
            'pay_component.AWIC_DEDUCTION_EVERY_15',
            'pay_component.AWIC_DEDUCTION_EVERY_15_AND_30',
            'pay_component.AWIC_DEDUCTION_EVERY_30',
        ],
        'due_to_ali' => [
            'pay_component.LENDING_APPLIANCE_LOAN_EVERY_15_AND_30',
            'pay_component.LENDING_EMERGENCY_DEDUCTION_15_AND_30',
            'pay_component.LENDING_EMERGENCY_LOAN',
            'pay_component.LENDING_MOTORPLAN',
            'pay_component.LENDING_OTHER_SALARY_LOAN',
            'pay_component.LENDING_SALARY_DEDUCTION_EVERY_15',
            'pay_component.LENDING_SALARY_DEDUCTION_EVERY_15_AND_30',
            'pay_component.LENDING_SALARY_DEDUCTION_EVERY_30',
        ],
        'due_to_fames' => [
            'pay_component.FAMES_EVERY_15',
            'pay_component.FAMES_EVERY_15_AND_30',
            'pay_component.FAMES_EVERY_30',
        ],
        'due_to_aci' => ['pay_component.ACI_DEDUCTIONS', 'pay_component.ACI_RENT_CAGE'],
        'due_to_lpg' => ['pay_component.LPG_CHARGE_INTEREST_PAY', 'pay_component.LPG_CHARGES'],
        'due_to_industries' => ['pay_component.INDUSTRIES_CHARGES', 'pay_component.INDUSTRIES_DEDUCTION_LOAN'],
        'due_to_eazzygas' => ['pay_component.EAZZY_GAS_OTHER_DEDUCTIONS', 'pay_component.EAZZYGAS_CHARGES'],
        'accrued_13th_month' => ['snapshot.thirteenth_month_pay_this_period'],
        'payroll_net_pay_payable' => ['report.net_pay'],
    ];

    public function run(): void
    {
        $components = AccountingComponent::query()->pluck('id', 'slug');
        $validCodes = collect(app(PayrollAccountingVariableService::class)->discoverVariablesUnique())
            ->pluck('code')->flip();

        DB::transaction(function () use ($components, $validCodes) {
            PayrollVariableMappingHistory::query()->delete();
            PayrollVariableMapping::query()->delete();

            foreach (self::MAPPINGS as $slug => $codes) {
                $componentId = $components[$slug] ?? null;
                if ($componentId === null) {
                    continue;
                }
                foreach ($codes as $code) {
                    if (! isset($validCodes[$code])) {
                        continue;
                    }
                    PayrollVariableMapping::query()->create([
                        'accounting_component_id' => $componentId,
                        'variable_code' => $code,
                        'aggregation_method' => 'sum',
                        'is_active' => true,
                    ]);
                }
                AccountingComponent::query()->whereKey($componentId)->update(['updated_at' => now()]);
            }
        });
    }
}
