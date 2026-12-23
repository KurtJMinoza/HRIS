<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add entry_type (debit/credit) to accounting_components.
 * Default sides match the hardcoded SBU operating template in PayrollAccountingEntryService.
 */
return new class extends Migration
{
    /** slug => entry_type from the SBU operating chart of accounts. */
    private const SIDES = [
        'employee_net_pay' => 'debit',  // ponytail: renamed to employee_basic_pay by later migration; this still runs on the old slug
        'employee_basic_pay' => 'debit',
        'consultant_gross_pay' => 'debit',
        'supplemental_income' => 'debit',
        'allowances' => 'debit',
        '13th_month_pay' => 'debit',
        'sss_employee_share' => 'debit',
        'pagibig_employee_share' => 'debit',
        'philhealth_employee_share' => 'debit',
        'sss_loan' => 'debit',
        'sss_calamity_loan' => 'debit',
        'pagibig_loan' => 'debit',
        'adjustment_refund' => 'debit',
        'adjustment_deduction' => 'credit',
        'sss_employer_share' => 'credit',
        'pagibig_employer_share' => 'credit',
        'philhealth_employer_share' => 'credit',
        'withholding_tax' => 'credit',
        'eyeglass_deductions' => 'credit',
        'advances_to_employees' => 'credit',
        'cash_bond' => 'credit',
        'accounts_receivables' => 'credit',
        'due_to_awic' => 'credit',
        'due_to_ali' => 'credit',
        'due_to_fames' => 'credit',
        'accrued_13th_month' => 'credit',
        'salaries_payable_hold' => 'credit',
        'cash_no_atm' => 'credit',
        'payroll_net_pay_payable' => 'credit',
    ];

    public function up(): void
    {
        Schema::table('accounting_components', function (Blueprint $table) {
            $table->string('entry_type', 10)->default('debit')->after('description');
        });

        foreach (self::SIDES as $slug => $type) {
            DB::table('accounting_components')
                ->where('slug', $slug)
                ->update(['entry_type' => $type]);
        }
    }

    public function down(): void
    {
        Schema::table('accounting_components', function (Blueprint $table) {
            $table->dropColumn('entry_type');
        });
    }
};
