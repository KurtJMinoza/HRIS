<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * DUE TO EAZZYGAS (CR) right after DUE TO INDUSTRIES; EAZZYGAS deduction pay components move off ACCOUNTS RECEIVABLES.
 */
return new class extends Migration
{
    private const VARIABLES = ['pay_component.EAZZYGAS_CHARGES', 'pay_component.EAZZY_GAS_OTHER_DEDUCTIONS'];

    public function up(): void
    {
        $id = DB::table('accounting_components')->where('slug', 'due_to_eazzygas')->value('id')
            ?? DB::table('accounting_components')->insertGetId([
                'sort_order' => 0,
                'slug' => 'due_to_eazzygas',
                'label' => 'DUE TO EAZZYGAS',
                'description' => '',
                'entry_type' => 'credit',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('payroll_variable_mappings')
            ->whereIn('variable_code', self::VARIABLES)
            ->update(['accounting_component_id' => $id, 'updated_at' => now()]);

        $slugs = DB::table('accounting_components')->where('slug', '!=', 'due_to_eazzygas')
            ->orderBy('sort_order')->orderBy('id')->pluck('slug')->all();
        $at = array_search('due_to_industries', $slugs, true);
        array_splice($slugs, $at === false ? count($slugs) : $at + 1, 0, ['due_to_eazzygas']);
        foreach ($slugs as $i => $slug) {
            DB::table('accounting_components')->where('slug', $slug)->update(['sort_order' => $i + 1]);
        }
    }

    public function down(): void
    {
        $ar = DB::table('accounting_components')->where('slug', 'accounts_receivables')->value('id');
        $id = DB::table('accounting_components')->where('slug', 'due_to_eazzygas')->value('id');
        if ($id !== null && $ar !== null) {
            DB::table('payroll_variable_mappings')->where('accounting_component_id', $id)->update(['accounting_component_id' => $ar]);
        }
        DB::table('accounting_components')->where('slug', 'due_to_eazzygas')->delete();
    }
};
