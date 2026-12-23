<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Loan amortizations are withheld from pay and remitted, so they post as CR (same as the hardcoded SBU entry).
 */
return new class extends Migration
{
    private const SLUGS = ['sss_loan', 'sss_calamity_loan', 'pagibig_loan'];

    public function up(): void
    {
        DB::table('accounting_components')->whereIn('slug', self::SLUGS)->update(['entry_type' => 'credit', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('accounting_components')->whereIn('slug', self::SLUGS)->update(['entry_type' => 'debit', 'updated_at' => now()]);
    }
};
