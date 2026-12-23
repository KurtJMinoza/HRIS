<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll Accounting Variable Mapping module.
 *
 * Independent of payroll computation — stores accountant-configured mappings
 * from the 28 predefined accounting components to existing HRIS payroll variables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_components', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('slug', 80)->unique();
            $table->string('label', 120);
            $table->string('description', 255)->default('');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('payroll_variable_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_component_id')->constrained('accounting_components')->cascadeOnDelete();
            $table->string('variable_code', 100);
            $table->string('aggregation_method', 20)->default('sum');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['accounting_component_id', 'variable_code'], 'acct_comp_var_unique');
        });

        Schema::create('payroll_variable_mapping_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_component_id')->constrained('accounting_components')->cascadeOnDelete();
            $table->string('action', 32);
            $table->json('previous_variables')->nullable();
            $table->json('new_variables')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at')->useCurrent();
        });

        $this->seedComponents();
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_variable_mapping_history');
        Schema::dropIfExists('payroll_variable_mappings');
        Schema::dropIfExists('accounting_components');
    }

    private function seedComponents(): void
    {
        $components = [
            ['slug' => 'employee_net_pay', 'label' => 'EMPLOYEE SALARIES AND WAGES (NET PAY)'],
            ['slug' => 'consultant_gross_pay', 'label' => 'CONSULTANT SALARIES AND WAGES (GROSS PAY)'],
            ['slug' => 'supplemental_income', 'label' => 'SUPPLEMENTAL INCOME (OT, RD, ND, HP)'],
            ['slug' => 'allowances', 'label' => 'ALLOWANCES'],
            ['slug' => '13th_month_pay', 'label' => '13 MONTH PAY'],
            ['slug' => 'sss_employee_share', 'label' => 'SSS EMPLOYEE SHARE'],
            ['slug' => 'pagibig_employee_share', 'label' => 'PAG-IBIG EMPLOYEE SHARE'],
            ['slug' => 'philhealth_employee_share', 'label' => 'PHILHEALTH EMPLOYEE SHARE'],
            ['slug' => 'sss_loan', 'label' => 'SSS LOAN'],
            ['slug' => 'sss_calamity_loan', 'label' => 'SSS CALAMITY LOAN'],
            ['slug' => 'pagibig_loan', 'label' => 'PAG-IBIG LOAN'],
            ['slug' => 'adjustment_refund', 'label' => 'ADJUSTMENT (REFUND)'],
            ['slug' => 'adjustment_deduction', 'label' => 'ADJUSTMENT (DEDUCTION)'],
            ['slug' => 'sss_employer_share', 'label' => "SSS EMPLOYER'S SHARE"],
            ['slug' => 'pagibig_employer_share', 'label' => 'PAG-IBIG EMPLOYER SHARE PAYABLE'],
            ['slug' => 'philhealth_employer_share', 'label' => 'PHILHEALTH EMPLOYER SHARE'],
            ['slug' => 'withholding_tax', 'label' => 'WITHHOLDING TAX COMPENSATION'],
            ['slug' => 'eyeglass_deductions', 'label' => 'EYEGLASS DEDUCTIONS'],
            ['slug' => 'advances_to_employees', 'label' => 'ADVANCES TO EMPLOYEES'],
            ['slug' => 'cash_bond', 'label' => 'CASH BOND'],
            ['slug' => 'accounts_receivables', 'label' => 'ACCOUNTS RECEIVABLES'],
            ['slug' => 'due_to_awic', 'label' => 'DUE TO AWIC'],
            ['slug' => 'due_to_ali', 'label' => 'DUE TO ALI'],
            ['slug' => 'due_to_fames', 'label' => 'DUE TO FAMES'],
            ['slug' => 'accrued_13th_month', 'label' => 'ACCRUED 13TH MONTH'],
            ['slug' => 'salaries_payable_hold', 'label' => 'SALARIES PAYABLE HOLD (UNDER CLEARANCE)'],
            ['slug' => 'cash_no_atm', 'label' => 'CASH (NO ATM)'],
            ['slug' => 'payroll_net_pay_payable', 'label' => 'PAYROLL NET PAY PAYABLE'],
        ];

        $now = now();
        foreach ($components as $i => $c) {
            \Illuminate\Support\Facades\DB::table('accounting_components')->insert([
                'sort_order' => $i + 1,
                'slug' => $c['slug'],
                'label' => $c['label'],
                'description' => '',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
