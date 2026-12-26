<?php

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$rows = DB::table('accounting_components as ac')
    ->leftJoin('payroll_variable_mappings as m', 'm.accounting_component_id', '=', 'ac.id')
    ->where('ac.is_active', 1)
    ->orderBy('ac.sort_order')
    ->orderBy('ac.id')
    ->select('ac.label', 'ac.slug', 'ac.entry_type', DB::raw('count(m.id) as cnt'))
    ->groupBy('ac.id', 'ac.label', 'ac.slug', 'ac.entry_type', 'ac.sort_order')
    ->get();

$bySlug = [];
foreach (DB::table('payroll_variable_mappings as m')
    ->join('accounting_components as ac', 'ac.id', '=', 'm.accounting_component_id')
    ->orderBy('ac.sort_order')
    ->orderBy('m.variable_code')
    ->get(['ac.slug', 'ac.label', 'm.variable_code']) as $m) {
    $bySlug[$m->slug][] = $m->variable_code;
}

$n = 0;
foreach ($rows as $r) {
  $codes = $bySlug[$r->slug] ?? [];
    if ($codes === []) {
        continue;
    }
    $n++;
    echo $n.'. '.$r->label.' ['.$r->entry_type.'] — '.count($codes)." vars\n";
    foreach ($codes as $code) {
        echo '   '.$code."\n";
    }
    echo "\n";
}