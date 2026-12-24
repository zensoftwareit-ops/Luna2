<?php

declare(strict_types=1);

use Luna\Service\VehicleOcr;
require dirname(__DIR__,2).'/vendor/autoload.php';

if (PHP_SAPI!=='cli' || $argc<2 || !is_dir($argv[1])) { exit(2); }
$document=new Dompdf\Dompdf(['isRemoteEnabled'=>false]);
$document->loadHtml(<<<'HTML'
<!doctype html><meta charset="utf-8"><style>body{font-family:DejaVu Sans;font-size:19pt;line-height:1.55}.next{page-break-before:always}</style>
<h1>Campione sintetico OCR</h1><p>Non è un documento di circolazione.</p>
<div>(A) ZZ123XY</div><div>(B) 22/06/2022</div><div>(D.1) FORMA</div>
<div>(D.3) CAMPIONE</div><div>(E) VF7TEST0000000000</div>
<section class="next"><h1>Campione sintetico - dati tecnici</h1><div>(P.1) 1498</div><div>(P.2) 85</div>
<div>(P.3) BENZINA</div><div>(S.1) 5</div></section>
HTML);
$document->setPaper('A4');
$document->render();
$bytes=$document->output();
file_put_contents($argv[1].'/campione-ocr.pdf',$bytes);
if ($argc>=4) {
    $text=VehicleOcr::local(['file_bytes'=>$bytes,'mime_type'=>'application/pdf'],$argv[2],$argv[3],$argv[4]??'ita');
    $result=VehicleOcr::proposal($text);
    if (($result['fields']['plate']??'')!=='ZZ123XY' || ($result['fields']['registration_date']??'')!=='2022-06-22'
        || ($result['fields']['seats']??'')!=='5') {
        throw new RuntimeException('Controllare le letture del campione; usare la revisione manuale.');
    }
    echo "PASS: OCR PDF locale su due pagine, carta sintetica.\n";
}
