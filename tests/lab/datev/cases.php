<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function b0Assert(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
    echo 'PASS ' . $test . PHP_EOL;
}
function makeBook(string $path, array $sheets): void
{
    $book = new Spreadsheet();
    $book->getProperties()->setCreator('Luna B0 Synthetic')->setCreated(1924992000)->setModified(1924992000);
    $i = 0;
    foreach ($sheets as $name => $rows) {
        $sheet = $i++ === 0 ? $book->getActiveSheet() : $book->createSheet();
        $sheet->setTitle($name)->fromArray($rows, null, 'A1', true);
    }
    $writer = str_ends_with($path, '.xls') ? new Xls($book) : new Xlsx($book);
    $writer->save($path);
    $book->disconnectWorksheets();
}
function fixtureBooks(string $dir): void
{
    makeBook($dir . '/testate.xls', [
        'Testate' => [['IDPrimanota','DataRegistrazione','Periodo'], ['B0-T','2031-02-01','2031']],
    ]);
    makeBook($dir . '/originali-cespiti.xlsx', [
        'Master' => [
            ['IDCespite','Descrizione','DataDocAcq','DataInizioUtilizzo','ValoreAcq','PercAmmOrdinario','PercAmmOrdinarioFiscale'],
            ['B0-X','Cespite originale sintetico','2031-01-15','2031-01-15',1000,10,20],
        ],
        'Progressivi' => [
            ['IDCespite','DataFinale','FondoAmmOrdinario','IDGruppo','IDSpecie','ValoreAcq','ValoreAttuale','ResiduoAmmortizzabile'],
            ['B0-X','2031-12-31',200,'G','S',1000,800,800],
        ],
        'Movimenti' => [
            ['IDMovimento','IDCespite','DataDocumento','IDCausaleTestata'],
            ['B0-M','B0-X','2031-01-15','ACQ'],
        ],
    ]);
}
