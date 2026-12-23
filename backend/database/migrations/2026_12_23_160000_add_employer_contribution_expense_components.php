<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Standard payroll entry: employee shares are withholdings payable (CR); employer shares post as
 * expense (DR) + payable (CR) from the same snapshot variables.
 */
return new class extends Migration
{
    private const EMPLOYEE_SHARES = ['sss_employee_share', 'pagibig_employee_share', 'philhealth_employee_share'];

    private const LOANS = ['sss_loan', 'sss_calamity_loan', 'pagibig_loan'];

    private const EXPENSES = [
        'sss_employer_expense' => ['SSS EMPLOYER CONTRIBUTION EXPENSE', ['snapshot.sss_employer_amount', 'snapshot.sss_ec_amount']],
        'pagibig_employer_expense' => ['PAG-IBIG EMPLOYER CONTRIBUTION EXPENSE', ['snapshot.pagibig_employer_amount']],
        'philhealth_employer_expense' => ['PHILHEALTH EMPLOYER CONTRIBUTION EXPENSE', ['snapshot.philhealth_employer_amount']],
    ];

    public function up(): void
    {
        DB::table('accounting_components')->whereIn('slug', self::EMPLOYEE_SHARES)
            ->update(['entry_type' => 'credit', 'updated_at' => now()]);

        foreach (self::EXPENSES as $slug => [$label, $variables]) {
            $id = DB::table('accounting_components')->where('slug', $slug)->value('id')
                ?? DB::table('accounting_components')->insertGetId([
                    'sort_order' => 0,
                    'slug' => $slug,
                    'label' => $label,
                    'description' => '',
                    'entry_type' => 'debit',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            if (DB::table('payroll_variable_mappings')->where('accounting_component_id', $id)->exists()) {
                continue;
            }
            foreach ($variables as $code) {
                DB::table('payroll_variable_mappings')->insert([
                    'accounting_component_id' => $id,
                    'variable_code' => $code,
                    'aggregation_method' => 'sum',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // DR lines first (expenses right after ADJUSTMENT (REFUND)), then the withholding payables before employer payables.
        $moved = array_merge(array_keys(self::EXPENSES), self::EMPLOYEE_SHARES, self::LOANS);
        $slugs = array_values(array_diff(
            DB::table('accounting_components')->orderBy('sort_order')->orderBy('id')->pluck('slug')->all(),
            $moved
        ));
        $this->insertAfter($slugs, 'adjustment_refund', array_keys(self::EXPENSES));
        $this->insertAfter($slugs, 'adjustment_deduction', array_merge(self::EMPLOYEE_SHARES, self::LOANS));
        foreach ($slugs as $i => $slug) {
            DB::table('accounting_components')->where('slug', $slug)->update(['sort_order' => $i + 1]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('accounting_components')->whereIn('slug', array_keys(self::EXPENSES))->pluck('id');
        DB::table('payroll_variable_mappings')->whereIn('accounting_component_id', $ids)->delete();
        DB::table('accounting_components')->whereIn('id', $ids)->delete();
        DB::table('accounting_components')->whereIn('slug', self::EMPLOYEE_SHARES)
            ->update(['entry_type' => 'debit', 'updated_at' => now()]);
    }

    /** @param  list<string>  $slugs */
    private function insertAfter(array &$slugs, string $anchor, array $insert): void
    {
        $at = array_search($anchor, $slugs, true);
        array_splice($slugs, $at === false ? count($slugs) : $at + 1, 0, $insert);
    }
};
