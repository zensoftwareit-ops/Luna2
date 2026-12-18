<?php
declare(strict_types=1);

use Luna\Service\DatevKoinosReader;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !is_dir($argv[2])) {
    exit(2);
}
require $argv[1] . '/vendor/autoload.php';
require __DIR__ . '/cases.php';
date_default_timezone_set('UTC');
$reader = new DatevKoinosReader();
$accounts = $reader->read(__DIR__ . '/fixtures/piano-koinos.csv', 'piano.csv');
b0Assert(count($accounts) === 4 && $accounts[0]['data']['is_postable'] === false
    && $accounts[1]['data']['parent_code'] === '100' && $accounts[1]['data']['is_postable'] === true
    && $accounts[2]['data']['account_type'] === 'EQUITY' && $accounts[3]['issue'] !== null, 'P01 CSV gerarchia e classificazione');
$vat = $reader->read(__DIR__ . '/fixtures/articoli-koinos.csv', 'articoli.csv');
b0Assert(count($vat) === 2 && (float)$vat[0]['data']['non_deductible_percent'] === 60.0
    && $vat[0]['data']['nature'] === 'N6.1', 'P02 CSV articoli IVA');
fixtureBooks($argv[2]);
$headers = $reader->read($argv[2] . '/testate.xls', 'testate.xls');
b0Assert(count($headers) === 1 && $headers[0]['kind'] === 'journal_headers' && $headers[0]['issue'] !== null, 'P03 XLS sole testate');
$assets = $reader->read($argv[2] . '/originali-cespiti.xlsx', 'cespiti.xlsx');
b0Assert(array_column($assets, 'kind') === ['fixed_asset_master','asset_progressives','asset_movements']
    && (int) $assets[1]['data']['ordinary_fund'] === 200, 'P04 XLSX cespite progressivo e movimento');
$reject = false;
try {
    $reader->read(__DIR__ . '/fixtures/piano-koinos.csv', 'input.log');
} catch (InvalidArgumentException $e) {
    $reject = str_contains($e->getMessage(), 'tracciato DATEV');
}
b0Assert($reject, 'P05 tipo non ammesso');
