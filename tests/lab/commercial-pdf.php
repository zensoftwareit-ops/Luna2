<?php

declare(strict_types=1);

use Luna\Service\CommercialPdf;

if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_dir($argv[1])) {
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$sample = imagecreatetruecolor(440, 104);
imagefill($sample, 0, 0, imagecolorallocate($sample, 25, 60, 103));
$white = imagecolorallocate($sample, 255, 255, 255);
$light = imagecolorallocate($sample, 163, 205, 241);
imagefilledrectangle($sample, 22, 24, 76, 80, $light);
imagefilledrectangle($sample, 32, 34, 66, 70, imagecolorallocate($sample, 25, 60, 103));
imagestring($sample, 5, 96, 36, 'OFFICINA DIGITALE', $white);
imagestring($sample, 3, 96, 58, 'MARCHIO DIMOSTRATIVO', $light);
ob_start();
imagepng($sample);
$logo = ['src'=>'data:image/png;base64,' . base64_encode((string) ob_get_clean()), 'width'=>440, 'height'=>104];
$issuer = ['business_name'=>'Officina Digitale Demo S.r.l.', 'address'=>'Via dei Progetti 14', 'postal_code'=>'20100',
    'city'=>'Milano', 'province'=>'MI', 'country_code'=>'IT', 'vat_number'=>'00000000000', 'fiscal_regime'=>'RF01',
    'email'=>'ufficio@example.invalid', 'iban'=>'IT00X0000000000000000000000'];
$party = ['business_name'=>'Studio Esempio S.r.l.', 'address'=>'Via delle Idee 28', 'postal_code'=>'10100', 'city'=>'Torino',
    'province'=>'TO', 'country_code'=>'IT', 'vat_number'=>'00000000002', 'tax_code'=>'00000000002',
    'sdi_code'=>'0000000', 'pec'=>'studio@example.invalid'];
$assert = static function (bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS: $test\n";
};
$assert(CommercialPdf::paymentLabel('MP05') === 'Bonifico' && CommercialPdf::paymentLabel('MP16') === 'Domiciliazione bancaria'
    && CommercialPdf::paymentLabel('MP99') === '', 'human-readable payment method without fallback code');
foreach ([
    ['QUOTE', 'Preventivo', 'PREV-SINT-0001', 'preventivo', 2],
    ['SALES_ORDER', 'Ordine', 'ORD-SINT-0001', 'ordine', 3],
    ['DDT', 'DDT', 'DDT-SINT-0001', 'ddt', 2],
    ['SALES_INVOICE', 'Fattura', 'FT-SINT-0001', 'fattura-multipagina', 29],
] as [$type, $title, $number, $file, $count]) {
    $document = ['document_type'=>$type, 'counterparty_type'=>'CUSTOMER', 'counterparty_name'=>$party['business_name'],
        'number'=>$number, 'status'=>$type === 'SALES_INVOICE' ? 'ISSUED' : 'DRAFT', 'document_date'=>'2026-12-29',
        'due_date'=>'2027-01-28', 'currency'=>'EUR', 'fatturapa_type'=>'TD01', 'subject'=>'Servizi digitali per il progetto dimostrativo',
        'payment_method_code'=>'MP05', 'payment_terms_label'=>'30 giorni dalla data fattura', 'taxable_total'=>$count * 120,
        'vat_total'=>$count * 26.4, 'total'=>$count * 146.4, 'balance_due'=>$count * 146.4,
        'notes'=>'Campione sintetico. Nessun dato aziendale reale.'];
    if ($type === 'DDT') {
        $document['subject'] = 'Consegna della dotazione per la postazione dimostrativa';
        $document += ['transport_reason'=>'Consegna merce', 'destination_address'=>'Via delle Idee 28, Torino',
            'carrier'=>'Trasporti Esempio', 'packages_count'=>2];
    }
    $lines = [];
    for ($i=1; $i<=$count; ++$i) {
        $description = match ($i) {
            1 => 'Analisi e impostazione del sito web. Revisione dei contenuti, test di navigazione e consegna della guida operativa.',
            2 => "Assistenza tecnica e supporto al rilascio.\nComprende una sessione di verifica a distanza.",
            3 => 'Progettazione della pagina di contatto, inclusi campi accessibili e verifica della versione mobile.',
            12 => str_repeat("Verifica estesa dei contenuti, controllo dei percorsi e registrazione dei risultati.\n", 36) . 'Fine della descrizione estesa.',
            default => 'Servizio operativo ' . $i . ': verifica dei contenuti e report riepilogativo.',
        };
        $lines[] = ['line_number'=>$i, 'product_code'=>sprintf('SRV-%03d', $i), 'description'=>$description,
            'quantity'=>1, 'unit'=>'NR', 'unit_price'=>120, 'discount_percent'=>0, 'taxable_amount'=>120,
            'vat_rate'=>22, 'vat_code'=>'22', 'vat_description'=>'IVA ordinaria', 'vat_amount'=>26.4, 'total_amount'=>146.4];
    }
    foreach (['senza-logo'=>null, 'con-logo'=>$logo] as $variant => $brand) {
        $pdf = CommercialPdf::render($document, $lines, $issuer, $party, ['singular'=>$title], $brand);
        $bytes = $pdf->output();
        $pages = $pdf->getCanvas()->get_page_count();
        $assert(str_starts_with($bytes, '%PDF') && (str_contains($bytes, '/Subtype /Image') === ($brand !== null))
            && ($count > 10 ? $pages > 1 : $pages === 1), "$file $variant: PDF valido, logo atteso, $pages pagine");
        file_put_contents($argv[1] . '/' . $file . '-' . $variant . '.pdf', $bytes);
    }
    if ($type === 'QUOTE') {
        $lines[1] = array_replace($lines[1], ['vat_rate'=>0, 'vat_code'=>'300', 'vat_nature'=>'N4',
            'vat_description'=>'Operazione esente', 'vat_legal_reference'=>'Art. 10 DPR 633/72', 'vat_amount'=>0, 'total_amount'=>120]);
        $document = array_replace($document, ['vat_total'=>26.4, 'total'=>266.4, 'balance_due'=>266.4]);
        $pdf = CommercialPdf::render($document, $lines, $issuer, $party, ['singular'=>$title], $logo);
        file_put_contents($argv[1] . '/preventivo-iva-mista.pdf', $pdf->output());
        $assert($pdf->getCanvas()->get_page_count() === 1, 'preventivo con trattamento IVA misto su una pagina');
    }
}
