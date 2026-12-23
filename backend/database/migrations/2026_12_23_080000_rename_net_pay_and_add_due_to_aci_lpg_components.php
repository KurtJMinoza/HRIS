<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 1. Rename "EMPLOYEE SALARIES AND WAGES (NET PAY)" to "(BASIC PAY)".
 * 2. Add DUE TO ACI and DUE TO LPG accounting components (from SBU template).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('accounting_components')
            ->where('slug', 'employee_net_pay')
            ->update([
                'slug' => 'employee_basic_pay',
                'label' => 'EMPLOYEE SALARIES AND WAGES (BASIC PAY)',
            ]);

        $maxSort = (int) DB::table('accounting_components')->max('sort_order');
        $now = now();

        foreach ([
            ['slug' => 'due_to_aci', 'label' => 'DUE TO ACI', 'entry_type' => 'credit'],
            ['slug' => 'due_to_lpg', 'label' => 'DUE TO LPG', 'entry_type' => 'credit'],
        ] as $i => $c) {
            if (DB::table('accounting_components')->where('slug', $c['slug'])->exists()) {
                continue;
            }
            DB::table('accounting_components')->insert([
                'sort_order' => $maxSort + $i + 1,
                'slug' => $c['slug'],
                'label' => $c['label'],
                'description' => '',
                'entry_type' => $c['entry_type'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('accounting_components')
            ->where('slug', 'employee_basic_pay')
            ->update([
                'slug' => 'employee_net_pay',
                'label' => 'EMPLOYEE SALARIES AND WAGES (NET PAY)',
            ]);

        DB::table('accounting_components')->whereIn('slug', ['due_to_aci', 'due_to_lpg'])->delete();
    }
};
