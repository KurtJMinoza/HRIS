<?php

require __DIR__.'/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

$path = $argv[1] ?? '';
$spreadsheet = IOFactory::load($path);
$sheet = $spreadsheet->getSheet(0);
$maxRow = (int) $sheet->getHighestRow();

$withEmpNo = 0;
$withBankCode = 0;
$rows = [];
for ($r = 4; $r <= $maxRow; $r++) {
    $empNo = trim((string) $sheet->getCell('A'.$r)->getFormattedValue());
    $name = trim((string) $sheet->getCell('B'.$r)->getFormattedValue());
    $account = preg_replace('/\D+/', '', (string) $sheet->getCell('C'.$r)->getFormattedValue()) ?? '';
    $bankCode = trim((string) $sheet->getCell('D'.$r)->getFormattedValue());
    if ($name === '' && $account === '') {
        continue;
    }
    if ($empNo !== '') {
        $withEmpNo++;
    }
    if ($bankCode !== '') {
        $withBankCode++;
    }
    $rows[] = compact('r', 'empNo', 'name', 'account', 'bankCode');
}

echo 'Data rows: '.count($rows).PHP_EOL;
echo 'With employee no: '.$withEmpNo.PHP_EOL;
echo 'With bank code: '.$withBankCode.PHP_EOL;
echo 'Sample with emp no:'.PHP_EOL;
foreach (array_slice(array_filter($rows, fn ($x) => $x['empNo'] !== ''), 0, 10) as $row) {
    echo json_encode($row).PHP_EOL;
}
echo 'Invalid account lengths:'.PHP_EOL;
foreach ($rows as $row) {
    if ($row['account'] !== '' && strlen($row['account']) !== 12) {
        echo json_encode($row).PHP_EOL;
    }
}
