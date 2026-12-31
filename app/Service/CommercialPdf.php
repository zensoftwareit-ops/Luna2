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
        $pdf->getCanvas()->page_script(static function ($page, $count, $canvas, $fonts): void {
            $label = "Pagina {$page} / {$count}";
            $font = $fonts->getFont('DejaVu Sans');
            $rightMargin = 16 * 72 / 25.4; // Same A4 print margin as the template.
            $canvas->text($canvas->get_width() - $rightMargin - $fonts->getTextWidth($label, $font, 7),
                $canvas->get_height() - 37, $label, $font, 7, [0.28, 0.33, 0.41]);
        });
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
        $parts = [];
        $block = [];
        $characters = 0;
        foreach ($lines as $line) {
            preg_match_all('/.{1,400}(?:\s+|$)|.{1,400}/u', $line, $matches);
            foreach ($matches[0] ?: [''] as $segment) {
                $length = mb_strlen($segment);
                if ($block && (count($block) >= 8 || $characters + $length > 400)) {
                    $parts[] = implode("\n", $block);
                    $block = [];
                    $characters = 0;
                }
                $block[] = $segment;
                $characters += $length;
            }
        }
        if ($block) $parts[] = implode("\n", $block);
        return $parts ?: [''];
    }
}
