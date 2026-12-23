<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Place DUE TO ACI / LPG / INDUSTRIES directly after DUE TO FAMES; custom components keep their order at the end.
 */
return new class extends Migration
{
    private const ORDER = [
        'employee_basic_pay', 'consultant_gross_pay', 'supplemental_income', 'allowances', '13th_month_pay',
        'sss_employee_share', 'pagibig_employee_share', 'philhealth_employee_share', 'sss_loan', 'sss_calamity_loan',
        'pagibig_loan', 'adjustment_refund', 'adjustment_deduction', 'sss_employer_share', 'pagibig_employer_share',
        'philhealth_employer_share', 'withholding_tax', 'eyeglass_deductions', 'advances_to_employees', 'cash_bond',
        'accounts_receivables', 'due_to_awic', 'due_to_ali', 'due_to_fames', 'due_to_aci', 'due_to_lpg',
        'due_to_industries', 'accrued_13th_month', 'salaries_payable_hold', 'cash_no_atm', 'payroll_net_pay_payable',
    ];

    public function up(): void
    {
        $rank = array_flip(self::ORDER);
        $rows = DB::table('accounting_components')->orderBy('sort_order')->orderBy('id')->get(['id', 'slug']);
        $sorted = $rows->sortBy(fn ($r) => [isset($rank[$r->slug]) ? 0 : 1, $rank[$r->slug] ?? 0])->values();

        foreach ($sorted as $i => $row) {
            DB::table('accounting_components')->where('id', $row->id)->update(['sort_order' => $i + 1]);
        }
    }

    public function down(): void
    {
        // Ordering only; nothing to undo.
    }
};
