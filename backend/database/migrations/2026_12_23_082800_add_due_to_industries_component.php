<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('accounting_components')->where('slug', 'due_to_industries')->exists()) {
            return;
        }

        $maxSort = (int) DB::table('accounting_components')->max('sort_order');

        DB::table('accounting_components')->insert([
            'sort_order' => $maxSort + 1,
            'slug' => 'due_to_industries',
            'label' => 'DUE TO INDUSTRIES',
            'description' => '',
            'entry_type' => 'credit',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('accounting_components')->where('slug', 'due_to_industries')->delete();
    }
};
