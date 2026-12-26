<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use PhpOffice\PhpSpreadsheet\IOFactory;

function nameTokens(string $name): array
{
    $name = strtoupper(trim($name));
    $name = str_replace([',', '.', '-', "'"], ' ', $name);
    $name = preg_replace('/\s+/', ' ', $name) ?? $name;
    $skip = ['JR', 'SR', 'II', 'III', 'IV', 'V', 'MR', 'MS', 'MRS'];
    $parts = array_values(array_filter(explode(' ', $name), fn ($p) => $p !== '' && strlen($p) >= 2 && ! in_array($p, $skip, true)));
    sort($parts);

    return $parts;
}

function tokenKey(string $name): string
{
    return implode(' ', nameTokens($name));
}

function parseXlsName(string $name): array
{
    $name = trim($name);
    if (str_contains($name, ',')) {
        [$last, $first] = array_map('trim', explode(',', $name, 2));

        return ['last' => strtoupper($last), 'first' => strtoupper(strtok($first, ' '))];
    }
    $parts = preg_split('/\s+/', strtoupper($name)) ?: [];

    return ['last' => $parts[0] ?? '', 'first' => $parts[1] ?? ''];
}

function firstNameScore(string $a, string $b): int
{
    $a = strtoupper(trim($a));
    $b = strtoupper(trim($b));
    if ($a === '' || $b === '') {
        return 0;
    }
    if ($a === $b) {
        return 100;
    }
    if (str_starts_with($a, $b) || str_starts_with($b, $a)) {
        return 80;
    }

    return 100 - levenshtein($a, $b);
}

$path = $argv[1] ?? '';
$sheet = IOFactory::load($path)->getSheet(0);
$rows = [];
for ($r = 4; $r <= (int) $sheet->getHighestRow(); $r++) {
    $name = trim((string) $sheet->getCell('B'.$r)->getFormattedValue());
    $account = preg_replace('/\D+/', '', (string) $sheet->getCell('C'.$r)->getFormattedValue()) ?? '';
    if ($name === '' || $account === '') {
        continue;
    }
    $rows[] = ['name' => $name, 'account' => $account, 'key' => tokenKey($name), 'parsed' => parseXlsName($name)];
}

$users = App\Models\User::query()
    ->whereNotNull('employee_code')
    ->get(['id', 'name', 'first_name', 'last_name', 'employee_code']);

$byTokenKey = [];
foreach ($users as $u) {
    $byTokenKey[tokenKey((string) $u->name)][] = $u;
}

$matched = [];
$unmatched = [];
foreach ($rows as $row) {
    $hits = $byTokenKey[$row['key']] ?? [];
    if (count($hits) === 1) {
        $matched[] = [$row, $hits[0]];

        continue;
    }
    if (count($hits) > 1) {
        $best = null;
        $bestScore = -1;
        foreach ($hits as $u) {
            $score = firstNameScore($row['parsed']['first'], (string) $u->first_name);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $u;
            }
        }
        if ($best && $bestScore >= 70) {
            $matched[] = [$row, $best];

            continue;
        }
    }

    // last name + first name fuzzy
    $candidates = $users->filter(function ($u) use ($row) {
        $last = strtoupper((string) $u->last_name);

        return $last !== '' && ($last === $row['parsed']['last'] || $last === $row['parsed']['first']);
    });
    if ($candidates->count() === 1) {
        $matched[] = [$row, $candidates->first()];

        continue;
    }
    if ($candidates->count() > 1) {
        $best = null;
        $bestScore = -1;
        foreach ($candidates as $u) {
            $score = max(
                firstNameScore($row['parsed']['first'], (string) $u->first_name),
                firstNameScore($row['parsed']['last'], (string) $u->first_name),
            );
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $u;
            }
        }
        if ($best && $bestScore >= 70) {
            $matched[] = [$row, $best];

            continue;
        }
    }

    $unmatched[] = $row;
}

echo 'Matched: '.count($matched).PHP_EOL;
echo 'Unmatched: '.count($unmatched).PHP_EOL;
foreach ($unmatched as $row) {
    echo $row['name'].' | '.$row['account'].PHP_EOL;
}
