<?php

require __DIR__.'/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

$path = $argv[1] ?? '';
if ($path === '' || ! is_file($path)) {
    fwrite(STDERR, "Usage: php inspect_payroll_xls.php <path>\n");
    exit(1);
}

$spreadsheet = IOFactory::load($path);
$sheet = $spreadsheet->getSheet(0);
$maxColIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());
$maxRow = min(20, (int) $sheet->getHighestRow());

for ($r = 1; $r <= $maxRow; $r++) {
    $cells = [];
    for ($c = 1; $c <= min(25, $maxColIndex); $c++) {
        $value = trim((string) $sheet->getCellByColumnAndRow($c, $r)->getFormattedValue());
        if ($value !== '') {
            $cells[] = Coordinate::stringFromColumnIndex($c).":{$value}";
        }
    }
    echo "Row {$r}: ".implode(' | ', $cells).PHP_EOL;
}

echo PHP_EOL.'Total rows: '.(int) $sheet->getHighestRow().PHP_EOL;
echo 'Total cols: '.$maxColIndex.PHP_EOL;
