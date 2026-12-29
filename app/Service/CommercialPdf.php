<?php

declare(strict_types=1);

namespace Luna\Service;

use Dompdf\Dompdf;

final class CommercialPdf
{
    public static function render(array $document, array $lines, array $organization, array $counterparty,
        array $definition, ?array $companyLogo = null): Dompdf
    {
        $vatSummary = [];
        foreach ($lines as $line) {
            $code = trim((string) ($line['vat_code'] ?? ''));
            $nature = trim((string) ($line['vat_nature'] ?? ''));
            $rate = round((float) ($line['vat_rate'] ?? 0), 2);
            $description = trim((string) ($line['vat_description'] ?? ''));
            $legalReference = trim((string) ($line['vat_legal_reference'] ?? ''));
            $key = implode('|', [$code, $nature, number_format($rate, 2, '.', ''), $description, $legalReference]);
            $vatSummary[$key] ??= ['code'=>$code, 'nature'=>$nature, 'rate'=>$rate, 'description'=>$description,
                'legal_reference'=>$legalReference, 'taxable'=>0.0, 'vat'=>0.0];
            $vatSummary[$key]['taxable'] += (float) ($line['taxable_amount'] ?? 0);
            $vatSummary[$key]['vat'] += (float) ($line['vat_amount'] ?? 0);
        }
        ob_start();
        try {
            require dirname(__DIR__, 2) . '/views/documents/pdf.php';
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $pdf = new Dompdf(['isRemoteEnabled'=>false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 79, $canvas->get_height() - 37, 'Pagina {PAGE_NUM} / {PAGE_COUNT}',
            $font, 7, [0.28, 0.33, 0.41]);
        return $pdf;
    }

    public static function paymentLabel(string $code): string
    {
        return [
            'MP01'=>'Contanti', 'MP02'=>'Assegno', 'MP03'=>'Assegno circolare', 'MP04'=>'Contanti in tesoreria',
            'MP05'=>'Bonifico', 'MP06'=>'Vaglia cambiario', 'MP07'=>'Bollettino bancario', 'MP08'=>'Carta di pagamento',
            'MP09'=>'RID', 'MP10'=>'RID utenze', 'MP11'=>'RID veloce', 'MP12'=>'Ri.Ba.', 'MP13'=>'MAV',
            'MP14'=>'Quietanza erariale', 'MP15'=>'Giroconto su conti speciali', 'MP16'=>'Domiciliazione bancaria',
            'MP17'=>'Domiciliazione postale', 'MP18'=>'Bollettino postale', 'MP19'=>'Addebito diretto SEPA',
            'MP20'=>'Addebito diretto SEPA Core', 'MP21'=>'Addebito diretto SEPA B2B', 'MP22'=>'Ritenuta su somme riscosse',
            'MP23'=>'pagoPA',
        ][strtoupper(trim($code))] ?? '';
    }

    /** Dompdf does not split a single table row across pages. */
    public static function descriptionParts(string $value): array
    {
        $lines = preg_split('/\R/u', $value) ?: [$value];
        $wrapped = [];
        foreach ($lines as $line) {
            if ($line === '') {
                $wrapped[] = '';
            } else {
                preg_match_all('/.{1,64}(?:\s+|$)|.{1,64}/u', $line, $matches);
                array_push($wrapped, ...$matches[0]);
            }
        }
        return array_map(static fn (array $part): string => implode("\n", $part), array_chunk($wrapped, 11)) ?: [''];
    }
}
