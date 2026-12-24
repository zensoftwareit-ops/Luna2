<?php

declare(strict_types=1);

namespace Luna\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TabularExportService
{
    public function __construct(private readonly array $company = []) {}

    /** @param array<string,mixed> $statement @param array<string,mixed> $options */
    public function streamTrialBalancePdf(array $statement, string $from, string $to, array $options = []): never
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (mixed $value): string => number_format((float) $value, 2, ',', '.');
        $dateValue = static fn (string $value): string => ($time = strtotime($value)) ? date('d/m/Y', $time) : $value;
        $includeParties = !empty($options['include_parties']);
        $includeClosing = !empty($options['include_closing']);
        $sections = (array) ($statement['sections'] ?? []);
        $totals = (array) ($statement['totals'] ?? []);
        foreach ($sections as $type => $rows) {
            $sections[$type] = array_values(array_filter(
                (array) $rows,
                static fn (array $row): bool => (string) ($row['code'] ?? '') !== 'APERTURA'
            ));
        }

        $renderRows = static function (array $rows) use ($escape, $money): string {
            if ($rows === []) return '<tr><td colspan="3" class="empty">Nessun saldo nella sezione</td></tr>';
            $html = '';
            foreach ($rows as $row) {
                $level = max(0, (int) ($row['level'] ?? 0));
                $classes = !empty($row['is_party']) ? 'party' : (empty($row['is_postable']) ? 'group' : 'account');
                if (!empty($row['is_unassigned'])) $classes .= ' unassigned';
                $type = (string) ($row['party_type'] ?? '');
                $partyLabel = $type === 'SUPPLIER' ? 'fornitore' : ($type === 'CUSTOMER' ? 'cliente' : '');
                $html .= '<tr class="' . $classes . '"><td class="code">' . $escape($row['code'] ?? '') . '</td>'
                    . '<td class="description">' . $escape($row['name'] ?? '')
                    . ($partyLabel !== '' ? '<small>' . $partyLabel . '</small>' : '')
                    . '</td><td class="num">' . $money($row['amount'] ?? 0) . '</td></tr>';
            }
            return $html;
        };

        $chunkRows = static function (array $rows, int $budget = 42): array {
            if ($rows === []) return [[]];
            $chunks = $current = [];
            $used = 0;
            foreach ($rows as $row) {
                $length = mb_strlen((string) ($row['name'] ?? '')) + max(0, (int) ($row['level'] ?? 0)) * 3;
                $weight = 1 + ($length > 38 ? 1 : 0) + ($length > 78 ? 1 : 0);
                if ($current !== [] && $used + $weight > $budget) {
                    $chunks[] = $current;
                    $current = [];
                    $used = 0;
                }
                $current[] = $row;
                $used += $weight;
            }
            if ($current !== []) $chunks[] = $current;
            return $chunks;
        };

        $profit = (float) ($totals['profit_loss'] ?? 0);
        $openingDifference = -(float) ($statement['opening']['adjustment'] ?? 0);
        $liabilitySubtotal = (float) ($totals['liabilities'] ?? 0) - $openingDifference;
        $assetsFooter = [['TOTALE ATTIVITA\'', (float) ($totals['assets'] ?? 0), false]];
        if ($profit < 0) $assetsFooter[] = ['PERDITA D\'ESERCIZIO', abs($profit), false];
        $assetsFooter[] = ['TOTALE A PAREGGIO', (float) ($totals['balance_assets'] ?? 0), true];
        $liabilityFooter = [['TOTALE PASSIVITA\' E PATRIMONIO NETTO', $liabilitySubtotal, false]];
        if (abs($openingDifference) >= .005) $liabilityFooter[] = ['DIFFERENZA DA ESERCIZI PRECEDENTI', $openingDifference, false];
        if ($profit >= 0) $liabilityFooter[] = ['UTILE D\'ESERCIZIO', $profit, false];
        $liabilityFooter[] = ['TOTALE A PAREGGIO', (float) ($totals['balance_liabilities'] ?? 0), true];
        $economicBalance = max((float) ($totals['expenses'] ?? 0), (float) ($totals['revenues'] ?? 0));
        $expenseFooter = [['TOTALE COSTI', (float) ($totals['expenses'] ?? 0), false]];
        if ($profit >= 0) $expenseFooter[] = ['UTILE D\'ESERCIZIO', $profit, false];
        $expenseFooter[] = ['TOTALE A PAREGGIO', $economicBalance, true];
        $revenueFooter = [['TOTALE RICAVI', (float) ($totals['revenues'] ?? 0), false]];
        if ($profit < 0) $revenueFooter[] = ['PERDITA D\'ESERCIZIO', abs($profit), false];
        $revenueFooter[] = ['TOTALE A PAREGGIO', $economicBalance, true];

        $companyName = (string) ($this->company['business_name'] ?? 'Luna2');
        $companyIdentity = implode(' - ', array_filter([
            !empty($this->company['vat_number']) ? 'P.IVA ' . $this->company['vat_number'] : '',
            !empty($this->company['tax_code']) ? 'C.F. ' . $this->company['tax_code'] : '',
        ]));
        $openingLabel = !empty($statement['opening']['posted']) ? 'Apertura contabilizzata'
            : (!empty($statement['opening']['carried']) ? 'Ripresa saldo' : 'Solo movimenti del periodo');
        $parameters = [$openingLabel, $includeClosing ? 'Includi movimenti di chiusura' : 'Escludi movimenti di chiusura', 'Solo conti movimentabili'];
        $parameters[] = $includeParties ? 'Con saldi clienti e fornitori' : 'Senza saldi clienti e fornitori';
        if (trim((string) ($options['search'] ?? '')) !== '') $parameters[] = 'Ricerca: ' . trim((string) $options['search']);
        if (trim((string) ($options['account_type'] ?? '')) !== '') $parameters[] = 'Tipo conto: ' . trim((string) $options['account_type']);

        $renderFooter = static function (array $lines) use ($escape, $money): string {
            if ($lines === []) return '';
            $html = '<tfoot>';
            foreach ($lines as [$label, $value, $grand]) {
                $html .= '<tr class="' . ($grand ? 'grand' : '') . '"><th colspan="2">' . $escape($label) . '</th><th class="num">' . $money($value) . '</th></tr>';
            }
            return $html . '</tfoot>';
        };
        $renderColumn = static function (string $title, array $rows, array $footer, bool $continued) use ($escape, $renderRows, $renderFooter): string {
            return '<td class="report-column"><table class="section"><thead><tr><th colspan="3">' . $escape($title)
                . ($continued ? ' <small>- segue</small>' : '') . '</th></tr></thead><tbody>'
                . $renderRows($rows) . '</tbody>' . $renderFooter($footer) . '</table></td>';
        };
        $pageHeader = static function (string $reportTitle) use ($escape, $dateValue, $companyName, $companyIdentity, $from, $to, $parameters): string {
            return '<header><div class="print-head"><span>LUNA2 - Contabilita generale</span><span>' . date('d/m/Y') . '</span></div>'
                . '<div class="company">' . $escape($companyName) . ($companyIdentity !== '' ? '<small>' . $escape($companyIdentity) . '</small>' : '') . '</div>'
                . '<h1>SITUAZIONE CONTABILE A SEZIONI PER COMPETENZA</h1><div class="period">dal ' . $escape($dateValue($from)) . ' al ' . $escape($dateValue($to)) . '</div>'
                . '<div class="parameters"><b>Altri parametri:</b> ' . $escape(implode('; ', $parameters)) . '</div><h2>' . $escape($reportTitle) . '</h2></header>';
        };
        $pages = [];
        $appendPages = static function (string $reportTitle, string $leftTitle, array $leftRows, array $leftFooter,
            string $rightTitle, array $rightRows, array $rightFooter) use (&$pages, $chunkRows, $pageHeader, $renderColumn): void {
            $leftChunks = $chunkRows($leftRows);
            $rightChunks = $chunkRows($rightRows);
            $pageCount = max(count($leftChunks), count($rightChunks));
            for ($index = 0; $index < $pageCount; $index++) {
                $leftChunk = $leftChunks[$index] ?? [];
                $rightChunk = $rightChunks[$index] ?? [];
                $pages[] = '<div class="report-page">' . $pageHeader($reportTitle) . '<table class="opposed"><tr>'
                    . $renderColumn($leftTitle, $leftChunk, $index === $pageCount - 1 ? $leftFooter : [], $index > 0)
                    . $renderColumn($rightTitle, $rightChunk, $index === $pageCount - 1 ? $rightFooter : [], $index > 0)
                    . '</tr></table></div>';
            }
        };
        $appendPages('STATO PATRIMONIALE', 'ATTIVITA\'', (array) ($sections['ASSET'] ?? []), $assetsFooter,
            'PASSIVITA\' E PATRIMONIO NETTO', array_merge((array) ($sections['EQUITY'] ?? []), (array) ($sections['LIABILITY'] ?? [])), $liabilityFooter);
        $appendPages('CONTO ECONOMICO', 'COSTI', (array) ($sections['EXPENSE'] ?? []), $expenseFooter,
            'RICAVI', (array) ($sections['REVENUE'] ?? []), $revenueFooter);
        $difference = abs((float) ($totals['debit'] ?? 0) - (float) ($totals['credit'] ?? 0));
        $lastPage = array_key_last($pages);
        $pages[$lastPage] = substr($pages[$lastPage], 0, -6) . '<div class="balance-check">CONTROLLO SALDI - Dare '
            . $money($totals['debit'] ?? 0) . ' - Avere ' . $money($totals['credit'] ?? 0)
            . ' - Differenza ' . $money($difference) . '</div></div>';

        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>
            @page{margin:8mm 10mm 11mm}body{font-family:DejaVu Sans,sans-serif;color:#111;font-size:7px;margin:0}.report-page{width:100%}.page-break{page-break-after:always}.print-head{display:table;width:100%;font-size:6.5px}.print-head span{display:table-cell}.print-head span:last-child{text-align:right}.company{margin-top:2px;font-size:7px}.company small{display:block;font-size:6px}h1{margin:8px 0 1px;text-align:center;font-size:12px;font-weight:500}.period{text-align:center;font-size:10px}.parameters{margin-top:8px;font-size:6.5px}.parameters b{margin-right:8px}header h2{margin:9px 0 5px;padding-bottom:4px;border-bottom:.8px solid #111;text-align:center;font-size:9px}.opposed{width:100%;border-collapse:collapse;table-layout:fixed;page-break-inside:avoid}.report-column{width:50%;padding:0 4px;vertical-align:top}.report-column:first-child{padding-left:2px;border-right:.65px solid #111}.report-column:last-child{padding-right:2px}.section{width:100%;border-collapse:collapse;table-layout:fixed}.section thead th{padding:2px;border-top:.65px solid #111;border-bottom:.65px solid #111;text-align:center;font-size:7px}.section thead small{font-size:5.7px;font-weight:400}.section td{padding:.65px 2px;line-height:1.15;vertical-align:top}.section .code{width:23%;white-space:nowrap}.section .description{width:57%;white-space:normal;overflow-wrap:anywhere}.section .num{width:20%;text-align:right;white-space:nowrap}.section .group td{padding-top:2.2px;font-weight:bold}.section .party td{font-size:6.2px}.section .party small{display:block;font-size:5.3px;font-style:italic}.section .unassigned td{font-style:italic}.section .empty{padding:7px;text-align:center}.section tfoot th{padding:2px;border-top:.65px solid #111;text-align:left;font-size:6.6px}.section tfoot th.num{text-align:right}.section tfoot tr+tr th{border-top:0}.section tfoot .grand th{padding-top:5px;border-top:1.2px solid #111;border-bottom:1.8px double #111}.balance-check{margin-top:7px;padding-top:3px;border-top:.65px solid #111;font-size:6px;text-align:right}
            </style></head><body>' . implode('<div class="page-break"></div>', $pages) . '</body></html>';

        $pdfOptions = new Options();
        $pdfOptions->set('isRemoteEnabled', false);
        $pdfOptions->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($pdfOptions);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(28, $canvas->get_height() - 20, 'Luna2', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6, [0, 0, 0]);
        $canvas->page_text($canvas->get_width() - 74, $canvas->get_height() - 20, 'Pagina {PAGE_NUM} / {PAGE_COUNT}',
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6, [0, 0, 0]);
        $pdf->stream($this->filename('situazione-contabile-' . ($includeParties ? 'con-clienti-fornitori' : 'sintetica')) . '.pdf', ['Attachment' => true]);
        exit;
    }

    /** @param array<string,mixed> $detail */
    public function streamPartyLedgerPdf(array $detail, string $from, string $to, string $type): never
    {
        $content = $this->partyLedgerPdfContent($detail, $from, $to, $type);
        $partyCode = (string) ($detail['party']['code'] ?? 'sottoconto');
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $this->filename('scheda-contabile-' . $partyCode) . '.pdf"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store, max-age=0');
        echo $content;
        exit;
    }

    /** @param array<string,mixed> $account @param array<int,array<string,mixed>> $rows */
    public function streamLedgerPdf(array $account, array $rows, string $from, string $to): never
    {
        $content = $this->ledgerPdfContent($account, $rows, $from, $to);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $this->filename('mastrino-' . ($account['code'] ?? 'conto')) . '.pdf"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store, max-age=0');
        echo $content;
        exit;
    }

    /**
     * Mastrino nel medesimo formato professionale della scheda cliente/fornitore.
     * @param array<string,mixed> $account
     * @param array<int,array<string,mixed>> $rows
     */
    public function ledgerPdfContent(array $account, array $rows, string $from, string $to): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (mixed $value): string => number_format((float) $value, 2, ',', '.');
        $dateValue = static fn (mixed $value): string => ($time = strtotime((string) $value)) ? date('d/m/Y', $time) : '';
        $body = '';
        foreach ($rows as $row) {
            $cause = trim(implode(' · ', array_filter([$row['cause_code'] ?? '', $row['cause_name'] ?? ''])));
            if ($cause === '') $cause = str_replace('_', ' ', (string) ($row['entry_type'] ?? 'Movimento'));
            $description = trim((string) ($row['entry_description'] ?? ''));
            $lineDescription = trim((string) ($row['description'] ?? ''));
            $body .= '<tr><td>' . $escape($dateValue($row['entry_date'] ?? null)) . '</td>'
                . '<td><b>' . $escape($row['protocol_number'] ?? '') . '</b><small>' . $escape($row['source_protocol'] ?? '') . '</small></td>'
                . '<td>' . $escape($dateValue($row['document_date'] ?? null)) . '</td><td>' . $escape($row['document_number'] ?? '') . '</td>'
                . '<td><b>' . $escape($cause) . '</b><small>' . $escape(trim($description . ($lineDescription !== '' && $lineDescription !== $description ? ' · ' . $lineDescription : ''))) . '</small></td>'
                . '<td>' . $escape($row['counterparty'] ?? '') . '</td><td class="num">' . $money($row['debit'] ?? 0) . '</td>'
                . '<td class="num">' . $money($row['credit'] ?? 0) . '</td><td class="num"><b>' . $money($row['running_balance'] ?? 0) . '</b></td></tr>';
        }
        if ($body === '') $body = '<tr><td colspan="9" class="empty">Nessun movimento nel periodo selezionato.</td></tr>';
        $company = implode(' - ', array_filter([$this->company['business_name'] ?? 'Luna2', !empty($this->company['vat_number']) ? 'P.IVA ' . $this->company['vat_number'] : '']));
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>@page{margin:15mm 9mm 14mm}body{font-family:DejaVu Sans,sans-serif;color:#111827;font-size:7.2px}header{margin-bottom:12px}.company{color:#475569}.generated{float:right}.title{text-align:center;font-size:15px;font-weight:bold;margin:24px 0 18px}.identity{width:100%;border-collapse:collapse;margin-bottom:9px}.identity th{text-align:left;width:10%;padding:2px}.identity td{padding:2px}.movements{width:100%;border-collapse:collapse;table-layout:fixed}.movements th{padding:4px 3px;border-top:1.4px solid #111;border-bottom:1px solid #111;text-align:left;font-size:6.5px}.movements td{padding:4px 3px;border-bottom:.45px solid #64748b;vertical-align:top}.movements thead{display:table-header-group}.movements tr{page-break-inside:avoid}.movements th:nth-child(1){width:7%}.movements th:nth-child(2){width:11%}.movements th:nth-child(3){width:7%}.movements th:nth-child(4){width:9%}.movements th:nth-child(5){width:27%}.movements th:nth-child(6){width:14%}.movements th:nth-child(7),.movements th:nth-child(8),.movements th:nth-child(9){width:8.3%}.num{text-align:right;white-space:nowrap}small{display:block;color:#475569;font-size:6px;margin-top:2px}.progressive td{font-weight:bold;border-top:1px solid #111;border-bottom:1.4px solid #111;background:#f8fafc}.empty{text-align:center;padding:18px!important;color:#64748b}footer{position:fixed;bottom:-8mm;left:0;right:0;border-top:1px solid #334155;padding-top:4px;color:#475569;font-size:6.5px}</style></head><body><header><span class="generated">Generato il ' . date('d/m/Y H:i') . '</span><div class="company">' . $escape($company) . '</div></header><div class="title">SCHEDA CONTABILE - dal ' . $escape($dateValue($from)) . ' al ' . $escape($dateValue($to)) . '</div><table class="identity"><tr><th>Conto:</th><td><b>' . $escape($account['code'] ?? '') . '</b> - ' . $escape($account['name'] ?? '') . '</td><th>Tipo:</th><td>' . $escape($account['account_type'] ?? '') . '</td></tr></table><table class="movements"><thead><tr><th>Data reg.</th><th>N. mov.<br>Protocollo</th><th>Data doc.</th><th>N. documento</th><th>Causale e descrizione</th><th>Controparte</th><th class="num">Dare</th><th class="num">Avere</th><th class="num">Saldo</th></tr></thead><tbody><tr class="progressive"><td colspan="6">Progressivi antecedenti al ' . $escape($dateValue($from)) . '</td><td></td><td></td><td class="num">' . $money($account['opening_balance'] ?? 0) . '</td></tr>' . $body . '<tr class="progressive"><td colspan="6">Progressivi al ' . $escape($dateValue($to)) . '</td><td class="num">' . $money($account['period_debit'] ?? 0) . '</td><td class="num">' . $money($account['period_credit'] ?? 0) . '</td><td class="num">' . $money($account['closing_balance'] ?? 0) . '</td></tr></tbody></table><footer>Luna2 - Scheda contabile</footer></body></html>';
        $options = new Options(); $options->set('isRemoteEnabled', false); $options->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($options); $pdf->loadHtml($html, 'UTF-8'); $pdf->setPaper('A4', 'portrait'); $pdf->render();
        $canvas = $pdf->getCanvas(); $canvas->page_text($canvas->get_width() - 72, $canvas->get_height() - 24, '{PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.28, 0.33, 0.41]);
        return $pdf->output();
    }

    /**
     * Produce la scheda contabile del singolo cliente/fornitore nel formato
     * professionale DATEV: progressivi, documento, protocollo, Dare/Avere e saldo.
     *
     * @param array<string,mixed> $detail
     */
    public function partyLedgerPdfContent(array $detail, string $from, string $to, string $type): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (mixed $value): string => number_format((float) $value, 2, ',', '.');
        $dateValue = static fn (mixed $value): string => ($time = strtotime((string) $value)) ? date('d/m/Y', $time) : '';
        $party = (array) ($detail['party'] ?? []);
        $account = (array) ($detail['collective_account'] ?? []);
        $totals = (array) ($detail['totals'] ?? []);
        $rows = (array) ($detail['rows'] ?? []);
        $isSupplier = strtoupper($type) === 'SUPPLIER';
        $partyLabel = $isSupplier ? 'Fornitore' : 'Cliente';
        $accountType = match ((string) ($account['account_type'] ?? '')) {
            'ASSET' => 'Attivita', 'LIABILITY' => 'Passivita', 'EQUITY' => 'Patrimonio netto',
            'REVENUE' => 'Ricavo', 'EXPENSE' => 'Costo', default => (string) ($account['account_type'] ?? ''),
        };
        $entryLabels = [
            'PURCHASE_INVOICE' => 'Fattura acquisti', 'SALES_INVOICE' => 'Fattura vendite',
            'CREDIT_NOTE' => 'Nota di credito', 'PAYMENT' => 'Pagamento/incasso',
            'PAYMENT_REVERSAL' => 'Storno pagamento', 'OPENING' => 'Apertura contabile',
            'CLOSING' => 'Chiusura contabile', 'MANUAL' => 'Registrazione manuale',
        ];
        $body = '';
        foreach ($rows as $row) {
            $cause = $entryLabels[(string) ($row['entry_type'] ?? '')] ?? str_replace('_', ' ', (string) ($row['entry_type'] ?? 'Movimento'));
            $entryDescription = trim((string) ($row['entry_description'] ?? ''));
            $lineDescription = trim((string) ($row['description'] ?? ''));
            $description = $cause . ($entryDescription !== '' ? ' - ' . $entryDescription : '');
            $body .= '<tr>'
                . '<td>' . $escape($dateValue($row['entry_date'] ?? null)) . '</td>'
                . '<td><b>' . $escape($row['protocol_number'] ?? '') . '</b></td>'
                . '<td>' . $escape($dateValue($row['document_date'] ?? null)) . '<small>' . $escape($row['source_protocol'] ?? '') . '</small></td>'
                . '<td>' . $escape($row['document_number'] ?? '') . '</td>'
                . '<td><b>' . $escape($description) . '</b>' . ($lineDescription !== '' && $lineDescription !== $entryDescription ? '<small>' . $escape($lineDescription) . '</small>' : '') . '</td>'
                . '<td class="num">' . $money($row['debit'] ?? 0) . '</td>'
                . '<td class="num">' . $money($row['credit'] ?? 0) . '</td>'
                . '<td class="num"><b>' . $money($row['accounting_running_balance'] ?? 0) . '</b></td>'
                . '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="8" class="empty">Nessun movimento contabile nel periodo selezionato.</td></tr>';
        }
        $company = implode(' - ', array_filter([
            $this->company['business_name'] ?? 'Luna2',
            !empty($this->company['vat_number']) ? 'P.IVA ' . $this->company['vat_number'] : '',
            !empty($this->company['tax_code']) ? 'C.F. ' . $this->company['tax_code'] : '',
        ]));
        $partyAddress = trim(implode(' ', array_filter([
            $party['address'] ?? '', $party['postal_code'] ?? '', $party['city'] ?? '', $party['province'] ?? '',
        ])));
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>
            @page{margin:15mm 10mm 14mm}body{font-family:DejaVu Sans,sans-serif;color:#111827;font-size:7.4px}
            header{margin-bottom:12px}.company{font-size:7px;color:#475569}.generated{float:right}.title{text-align:center;font-size:15px;font-weight:bold;margin:24px 0 18px}
            .identity{width:100%;border-collapse:collapse;margin-bottom:9px}.identity th{width:11%;text-align:left;padding:2px 4px 2px 0}.identity td{padding:2px 8px 2px 0}
            table.movements{width:100%;border-collapse:collapse;table-layout:fixed}.movements th{padding:4px 3px;border-top:1.4px solid #111;border-bottom:1px solid #111;text-align:left;font-size:6.7px}
            .movements td{padding:4px 3px;border-bottom:.45px solid #64748b;vertical-align:top}.movements thead{display:table-header-group}.movements tr{page-break-inside:avoid}
            .movements th:nth-child(1){width:8%}.movements th:nth-child(2){width:13%}.movements th:nth-child(3){width:9%}.movements th:nth-child(4){width:10%}.movements th:nth-child(5){width:31%}.movements th:nth-child(6),.movements th:nth-child(7),.movements th:nth-child(8){width:9.66%}
            .num{text-align:right;white-space:nowrap}small{display:block;color:#475569;font-size:6.3px;margin-top:2px}.progressive td{font-weight:bold;border-top:1px solid #111;border-bottom:1.4px solid #111;background:#f8fafc}.empty{text-align:center;padding:18px!important;color:#64748b}
            footer{position:fixed;bottom:-8mm;left:0;right:0;border-top:1px solid #334155;padding-top:4px;color:#475569;font-size:6.5px}
            </style></head><body><header><span class="generated">Generata il ' . date('d/m/Y H:i') . '</span><div class="company">' . $escape($company) . '</div></header>'
            . '<div class="title">SCHEDA CONTABILE - dal ' . $escape($dateValue($from)) . ' al ' . $escape($dateValue($to)) . '</div>'
            . '<table class="identity"><tr><th>Conto:</th><td><b>' . $escape($account['code'] ?? '') . '</b> - ' . $escape($account['name'] ?? '') . '</td><th>Tipo:</th><td>' . $escape($accountType) . '</td></tr>'
            . '<tr><th>' . $partyLabel . ':</th><td><b>' . $escape($party['code'] ?? '') . '</b> - ' . $escape($party['business_name'] ?? '') . '</td><th>P.IVA:</th><td>' . $escape($party['vat_number'] ?? '') . '</td></tr>'
            . '<tr><th>Indirizzo:</th><td>' . $escape($partyAddress) . '</td><th>C.F.:</th><td>' . $escape($party['tax_code'] ?? '') . '</td></tr></table>'
            . '<table class="movements"><thead><tr><th>Data reg.</th><th>N. mov.<br>Provv.</th><th>Data doc.<br>N. prot.</th><th>N. documento</th><th>Causale e descrizione movimento<br>Descrizione riga</th><th class="num">Dare</th><th class="num">Avere</th><th class="num">Saldo</th></tr></thead><tbody>'
            . '<tr class="progressive"><td colspan="5">Progressivi antecedenti al ' . $escape($dateValue($from)) . '</td><td class="num">' . $money($totals['opening_debit'] ?? 0) . '</td><td class="num">' . $money($totals['opening_credit'] ?? 0) . '</td><td class="num">' . $money($totals['accounting_opening'] ?? 0) . '</td></tr>'
            . $body
            . '<tr class="progressive"><td colspan="5">Progressivi al ' . $escape($dateValue($to)) . '</td><td class="num">' . $money($totals['progressive_debit'] ?? 0) . '</td><td class="num">' . $money($totals['progressive_credit'] ?? 0) . '</td><td class="num">' . $money($totals['accounting_closing'] ?? 0) . '</td></tr>'
            . '</tbody></table><footer>Luna2 - Scheda contabile ' . strtolower($partyLabel) . '</footer></body></html>';
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 72, $canvas->get_height() - 24, '{PAGE_NUM} / {PAGE_COUNT}',
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.28, 0.33, 0.41]);
        return $pdf->output();
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function vatSettlementPdfContent(array $settlement, array $rows): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (mixed $value): string => number_format((float) $value, 2, ',', '.') . ' €';
        $balance = (float) $settlement['balance'];
        $sourceReview = !empty($settlement['source_review_required']) || ($settlement['source_reconciliation_mode'] ?? 'STANDARD') === 'DATEV_PRIORITY';
        $receiptReview = !empty($settlement['receipt_review_required']);
        $resultLabel = ($sourceReview || $receiptReview) ? 'SALDO DA VERIFICARE' : ($balance > .005 ? 'IVA DA VERSARE' : ($balance < -.005 ? 'CREDITO IVA DA RIPORTARE' : 'LIQUIDAZIONE A ZERO'));
        $company = implode(' · ', array_filter([
            $this->company['business_name'] ?? 'Luna2',
            !empty($this->company['vat_number']) ? 'P.IVA ' . $this->company['vat_number'] : '',
            !empty($this->company['tax_code']) ? 'CF ' . $this->company['tax_code'] : '',
        ]));
        $companyAddress = implode(' ', array_filter([
            $this->company['address'] ?? '',
            $this->company['postal_code'] ?? '',
            $this->company['city'] ?? '',
            $this->company['province'] ?? '',
        ]));
        $labels = ['SALES' => 'REGISTRO VENDITE', 'PURCHASES' => 'REGISTRO ACQUISTI', 'CORRISPETTIVI' => 'REGISTRO CORRISPETTIVI'];
        $grouped = [];
        foreach ($rows as $row) { $grouped[(string) $row['register_type']][] = $row; }
        $tables = '';
        $operationTotals = ['ACTIVE' => ['taxable' => 0.0, 'debit' => 0.0], 'PASSIVE' => ['taxable' => 0.0, 'credit' => 0.0, 'effective' => 0.0, 'non_deductible' => 0.0]];
        foreach ($grouped as $register => $items) {
            $body = '';
            $taxable = $debit = $credit = $effective = $nonDeductible = $suspended = 0.0;
            foreach ($items as $row) {
                $isPurchase = $register === 'PURCHASES';
                $rowDebit = $isPurchase ? (float) $row['vat_due_amount'] : (float) $row['vat_amount'];
                $rowCredit = $isPurchase ? (float) $row['vat_amount'] : 0.0;
                $rowEffective = $isPurchase ? (float) $row['deductible_vat'] : (float) $row['vat_due_amount'];
                $taxable += (float) $row['taxable_amount']; $debit += $rowDebit; $credit += $rowCredit; $effective += $rowEffective;
                $nonDeductible += (float) $row['non_deductible_vat']; $suspended += (float) $row['suspended_vat'];
                $body .= '<tr><td><b>' . $escape($row['vat_code']) . '</b><small>' . $escape($row['vat_description']) . '</small></td><td class="num">' . number_format((float) $row['vat_rate'], 2, ',', '.') . '%</td><td>' . $escape($row['vat_nature'] ?: '—') . '<small>' . $escape($row['vat_legal_reference']) . '</small></td><td class="num">' . $money($row['taxable_amount']) . '</td><td class="num">' . $money($rowDebit) . '</td><td class="num">' . $money($isPurchase ? -$rowCredit : $rowCredit) . '</td><td class="num">' . $money($isPurchase ? -$rowEffective : $rowEffective) . '</td><td class="num">' . $money($row['non_deductible_vat']) . '</td><td class="num">' . $money($row['suspended_vat']) . '</td></tr>';
            }
            if ($register === 'PURCHASES') {
                $operationTotals['PASSIVE']['taxable'] += $taxable; $operationTotals['PASSIVE']['credit'] += $credit;
                $operationTotals['PASSIVE']['effective'] += $effective; $operationTotals['PASSIVE']['non_deductible'] += $nonDeductible;
            } else {
                $operationTotals['ACTIVE']['taxable'] += $taxable; $operationTotals['ACTIVE']['debit'] += $debit;
            }
            $tables .= '<section><h2>' . $escape($labels[$register] ?? $register) . '</h2><table><thead><tr><th>Articolo IVA</th><th>Aliquota</th><th>Natura / riferimento</th><th>Imponibile</th><th>Debito</th><th>IVA acquisti (lordo)</th><th>IVA esigibile / detraibile</th><th>Indetr.</th><th>Sospesa</th></tr></thead><tbody>' . $body . '</tbody><tfoot><tr><th colspan="3">Totale registro</th><th class="num">' . $money($taxable) . '</th><th class="num">' . $money($debit) . '</th><th class="num">' . $money($register === 'PURCHASES' ? -$credit : $credit) . '</th><th class="num">' . $money($register === 'PURCHASES' ? -$effective : $effective) . '</th><th class="num">' . $money($nonDeductible) . '</th><th class="num">' . $money($suspended) . '</th></tr></tfoot></table></section>';
        }
        $tables .= '<section><h2>RIEPILOGO OPERAZIONI</h2><table><thead><tr><th>Operazioni</th><th>Imponibile</th><th>Imposta</th><th>Esigibile / detraibile</th><th>Indetraibile</th></tr></thead><tbody><tr><td><b>TOTALI OPERAZIONI ATTIVE</b></td><td class="num">' . $money($operationTotals['ACTIVE']['taxable']) . '</td><td class="num">' . $money($operationTotals['ACTIVE']['debit']) . '</td><td class="num">' . $money($settlement['vat_debit']) . '</td><td class="num">' . $money(0) . '</td></tr><tr><td><b>TOTALI OPERAZIONI PASSIVE</b></td><td class="num">' . $money($operationTotals['PASSIVE']['taxable']) . '</td><td class="num">' . $money($operationTotals['PASSIVE']['credit']) . '</td><td class="num">' . $money($operationTotals['PASSIVE']['effective']) . '</td><td class="num">' . $money($operationTotals['PASSIVE']['non_deductible']) . '</td></tr></tbody></table></section>';
        $period = ((string) $settlement['period_type'] === 'MONTHLY' ? 'Mese ' : 'Trimestre ') . $settlement['period_number'] . ' / ' . $settlement['period_year'];
        $reconciliation = $sourceReview
            ? '<p class="reconciliation"><b>' . $escape(VatSourceOverlap::WARNING) . '</b> Righe native escluse nel calcolo salvato: ' . (int) ($settlement['excluded_document_rows'] ?? 0) . ' (IVA acquisti lorda ' . $money($settlement['excluded_document_purchase_vat'] ?? 0) . ', IVA detraibile ' . $money($settlement['excluded_document_vat_credit'] ?? 0) . ', IVA a debito ' . $money($settlement['excluded_document_vat_debit'] ?? 0) . ').</p>'
            : '';
        if ($receiptReview) {
            $reconciliation .= '<p class="reconciliation">' . $escape(VatReceiptGuard::WARNING) . '</p>';
        }
        $status = match ((string) ($settlement['status'] ?? '')) {
            'PAID' => 'Pagata', 'SUBMITTED' => 'Definitiva', 'CALCULATED' => 'Calcolata', default => 'Bozza',
        };
        $paymentReference = trim((string) ($settlement['payment_reference'] ?? ''));
        $dueDate = !empty($settlement['payment_due_date']) && strtotime((string) $settlement['payment_due_date'])
            ? date('d/m/Y', strtotime((string) $settlement['payment_due_date'])) : '—';
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>@page{margin:12mm 10mm 13mm}body{font-family:DejaVu Sans,sans-serif;color:#172033;font-size:8px}header{border-bottom:2px solid #17365d;padding-bottom:7px;margin-bottom:9px}header h1{font-size:17px;margin:0 0 4px;color:#17365d}.company{font-size:10px;font-weight:bold}.meta{color:#64748b;margin-top:2px}.document-data{width:100%;margin:8px 0 10px;border-collapse:separate;border-spacing:5px 0}.document-data td{width:25%;border:1px solid #d7dee8;background:#f8fafc;padding:7px}.document-data span{display:block;text-transform:uppercase;font-size:6px;letter-spacing:.4px;color:#64748b;margin-bottom:2px}.document-data b{font-size:8px}.result{margin:8px 0 11px;padding:12px 15px;border:2px solid ' . ($balance > .005 ? '#c43d49' : '#21835e') . ';background:#f8fafc}.result span{font-size:11px;font-weight:bold}.result strong{float:right;font-size:20px;color:' . ($balance > .005 ? '#a92330' : '#087a50') . '}.formula{clear:both;padding-top:8px;color:#475569;font-size:8px}.formula b{color:#172033}.reconciliation{padding:7px 9px;background:#eef6ff;border:1px solid #b9d6f5}section{margin-top:12px;page-break-inside:avoid}h2{font-size:10px;margin:0;padding:6px 7px;background:#17365d;color:#fff}table{width:100%;border-collapse:collapse}th,td{padding:4px;border:1px solid #d7dee8;vertical-align:top}thead{display:table-header-group}thead th{background:#eaf0f7;text-align:left}tfoot th{background:#f2f5f9;border-top:2px solid #8291a5}.num{text-align:right;white-space:nowrap}small{display:block;color:#64748b;margin-top:2px}.legend{color:#475569;font-size:7px;margin:8px 0}footer{position:fixed;bottom:-7mm;left:0;right:0;border-top:1px solid #cbd5e1;padding-top:3px;color:#64748b}</style></head><body><header><h1>LIQUIDAZIONE PERIODICA IVA</h1><div class="company">' . $escape($company) . '</div><div class="meta">' . $escape($companyAddress) . '</div></header><table class="document-data"><tr><td><span>Periodo di riferimento</span><b>' . $escape($period) . '</b></td><td><span>Stato elaborazione</span><b>' . $escape($status) . '</b></td><td><span>Data elaborazione</span><b>' . date('d/m/Y H:i') . '</b></td><td><span>Scadenza versamento</span><b>' . $escape($dueDate) . '</b></td></tr></table><div class="result"><span>' . $resultLabel . '</span><strong>' . $money(abs($balance)) . '</strong><div class="formula"><b>' . $money($settlement['vat_debit']) . '</b> IVA a debito − <b>' . $money($settlement['vat_credit']) . '</b> IVA detraibile − <b>' . $money($settlement['previous_credit']) . '</b> credito precedente + <b>' . $money($settlement['interest_amount']) . '</b> interessi</div></div>' . $reconciliation . '<p class="legend">Le note di credito sono esposte con imponibile e imposta negativi. Nel registro acquisti l’IVA lorda e quella detraibile sono indicate come componenti in sottrazione.</p>' . $tables . '<footer>Luna2 · Prospetto fiscale di liquidazione IVA' . ($paymentReference !== '' ? ' · F24 ' . $escape($paymentReference) : '') . '</footer></body></html>';
        $options = new Options(); $options->set('isRemoteEnabled', false); $options->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($options); $pdf->loadHtml($html, 'UTF-8'); $pdf->setPaper('A4', 'landscape'); $pdf->render();
        $canvas = $pdf->getCanvas(); $canvas->page_text(28, $canvas->get_height() - 20, 'Pagina {PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7);
        return $pdf->output();
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function streamVatSettlementPdf(array $settlement, array $rows, string $filename): never
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $this->filename($filename) . '.pdf"');
        header('Cache-Control: private, no-store, max-age=0');
        echo $this->vatSettlementPdfContent($settlement, $rows);
        exit;
    }

    public function streamLipePdf(array $lipe, array $payload, array $validation): never
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $this->filename('raccordo-lipe-' . $lipe['fiscal_year'] . '-t' . $lipe['quarter_number']) . '.pdf"');
        header('Cache-Control: private, no-store, max-age=0');
        echo $this->lipePdfContent($lipe, $payload, $validation);
        exit;
    }

    public function lipePdfContent(array $lipe, array $payload, array $validation): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $money = static fn (mixed $value): string => $value === null || $value === '' ? '—' : number_format((float) $value, 2, ',', '.') . ' €';
        $date = static fn (mixed $value): string => ($value && ($time = strtotime((string) $value))) ? date('d/m/Y', $time) : '—';
        $months = (array) ($payload['months'] ?? []);
        $settlements = (array) ($payload['settlements'] ?? []);
        $company = $this->organizationLabel();
        $monthRows = '';
        $monthTotals = ['active_operations' => 0.0, 'passive_operations' => 0.0, 'cash_recognized_taxable' => 0.0, 'vat_due' => 0.0, 'vat_credit' => 0.0];
        foreach ($months as $month) {
            foreach (array_keys($monthTotals) as $key) $monthTotals[$key] += (float) ($month[$key] ?? 0);
            $difference = round((float) ($month['vat_due'] ?? 0) - (float) ($month['vat_credit'] ?? 0), 2);
            $monthRows .= '<tr><td>' . str_pad((string) ($month['month'] ?? ''), 2, '0', STR_PAD_LEFT) . '/' . (int) $lipe['fiscal_year'] . '</td>'
                . '<td class="num">' . $money($month['active_operations'] ?? 0) . '</td>'
                . '<td class="num">' . $money($month['passive_operations'] ?? 0) . '</td>'
                . '<td class="num">' . $money($month['cash_recognized_taxable'] ?? 0) . '</td>'
                . '<td class="num">' . $money($month['vat_due'] ?? 0) . '</td>'
                . '<td class="num">' . $money($month['vat_credit'] ?? 0) . '</td>'
                . '<td class="num strong">' . $money($difference) . '</td></tr>';
        }
        if ($monthRows === '') $monthRows = '<tr><td colspan="7" class="empty">Nessun riepilogo mensile disponibile.</td></tr>';
        else {
            $monthRows .= '<tr class="total"><td>Totale dati mensili</td><td class="num">' . $money($monthTotals['active_operations'])
                . '</td><td class="num">' . $money($monthTotals['passive_operations']) . '</td><td class="num">'
                . $money($monthTotals['cash_recognized_taxable']) . '</td><td class="num">' . $money($monthTotals['vat_due'])
                . '</td><td class="num">' . $money($monthTotals['vat_credit']) . '</td><td class="num">'
                . $money($monthTotals['vat_due'] - $monthTotals['vat_credit']) . '</td></tr>';
        }
        $settlementRows = '';
        $reconciliationRows = '';
        foreach ($settlements as $settlement) {
            $type = strtoupper((string) ($settlement['period_type'] ?? ''));
            $number = (int) ($settlement['period_number'] ?? 0);
            $period = $type === 'QUARTERLY' ? 'T' . $number : str_pad((string) $number, 2, '0', STR_PAD_LEFT);
            $notes = implode(' · ', array_filter([
                trim((string) ($settlement['payment_reference'] ?? '')) !== '' ? 'Pagamento: ' . $settlement['payment_reference'] : '',
                trim((string) ($settlement['notes'] ?? '')),
            ]));
            $settlementRows .= '<tr><td>' . $escape($period . '/' . (int) $lipe['fiscal_year']) . '</td><td>'
                . $escape($type === 'QUARTERLY' ? 'Trimestrale' : 'Mensile') . '</td><td class="num">' . $money($settlement['vat_debit'] ?? 0)
                . '</td><td class="num">' . $money($settlement['vat_credit'] ?? 0) . '</td><td class="num">'
                . $money($settlement['previous_credit'] ?? 0) . '</td><td class="num">' . $money($settlement['interest_amount'] ?? 0)
                . '</td><td class="num strong">' . $money($settlement['balance'] ?? 0) . '</td><td>'
                . $escape($this->lipeLabel((string) ($settlement['status'] ?? ''))) . '</td><td>' . $date($settlement['payment_due_date'] ?? null)
                . '</td><td>' . $date($settlement['payment_date'] ?? null) . '</td><td>' . $escape($notes ?: '—') . '</td></tr>';
            $reconciliationRows .= '<tr><td>' . $escape($period . '/' . (int) $lipe['fiscal_year']) . '</td><td>'
                . $escape($this->lipeLabel((string) ($settlement['source_reconciliation_mode'] ?? 'STANDARD'))) . '</td><td class="num">'
                . (int) ($settlement['excluded_document_rows'] ?? 0) . '</td><td class="num">'
                . $money($settlement['excluded_document_vat_debit'] ?? 0) . '</td><td class="num">'
                . $money($settlement['excluded_document_vat_credit'] ?? 0) . '</td><td class="num">'
                . $money($settlement['excluded_document_purchase_vat'] ?? 0) . '</td><td>'
                . $date($settlement['calculated_at'] ?? null) . '</td></tr>';
        }
        if ($settlementRows === '') $settlementRows = '<tr><td colspan="11" class="empty">Nessuna liquidazione collegata.</td></tr>';
        if ($reconciliationRows === '') $reconciliationRows = '<tr><td colspan="7" class="empty">Nessun controllo di riconciliazione disponibile.</td></tr>';
        $errors = array_values(array_filter(array_map('strval', (array) ($validation['errors'] ?? []))));
        $validationText = !empty($validation['valid']) ? 'OK - nessuna anomalia rilevata' : 'Con anomalie: ' . implode(' · ', $errors);
        $generatedAt = $payload['generated_at'] ?? $lipe['updated_at'] ?? null;
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>
            @page{margin:10mm 9mm 12mm}body{font-family:DejaVu Sans,sans-serif;color:#172033;font-size:8px}h1{font-size:18px;margin:0 0 2px;color:#17365d}
            .subtitle{font-size:9px;color:#526174;margin-bottom:10px}.meta{width:100%;border-collapse:separate;border-spacing:0;margin-bottom:9px}.meta td{border:0;padding:2px 7px 2px 0}
            .meta strong{color:#17365d}.notice{border-left:4px solid #d97706;background:#fff7ed;padding:6px 8px;margin:7px 0 11px;color:#7c2d12}
            h2{font-size:11px;color:#17365d;margin:12px 0 5px;border-bottom:1px solid #9eb2cb;padding-bottom:3px}table.data{width:100%;border-collapse:collapse;table-layout:fixed}
            .data th{background:#17365d;color:#fff;text-transform:uppercase;letter-spacing:.02em;font-size:6.7px;padding:5px 4px;border:1px solid #17365d;text-align:left}
            .data td{padding:4px;border-bottom:1px solid #d7dee8;vertical-align:top;word-break:break-word}.data tr:nth-child(even) td{background:#f7f9fc}.num{text-align:right;white-space:nowrap}
            .strong{font-weight:bold}.total td{font-weight:bold;background:#eaf0f7!important;border-top:1px solid #8197b3}.empty{text-align:center;color:#64748b;padding:9px!important}
            .validation{margin-top:10px;padding:6px 8px;background:#f3f6fa;color:#334155}.validation strong{color:#17365d}footer{position:fixed;bottom:-7mm;left:0;right:0;color:#64748b;font-size:6.5px}
            footer .page{float:right}.settlements th:nth-child(11),.settlements td:nth-child(11){width:20%}
            </style></head><body><h1>Raccordo LIPE T' . (int) $lipe['quarter_number'] . ' - ' . (int) $lipe['fiscal_year'] . '</h1>'
            . '<div class="subtitle">Prospetto di controllo delle liquidazioni periodiche IVA</div><table class="meta"><tr><td><strong>Azienda</strong><br>' . $escape($company)
            . '</td><td><strong>Periodicità</strong><br>' . $escape($this->lipeLabel((string) ($payload['periodicity'] ?? ''))) . '</td><td><strong>Schema</strong><br>' . $escape($lipe['schema_version'] ?? '—')
            . '</td><td><strong>Stato</strong><br>' . $escape($this->lipeLabel((string) ($lipe['status'] ?? ''))) . '</td></tr><tr><td><strong>Generato</strong><br>' . $date($generatedAt)
            . '</td><td><strong>Aggiornato</strong><br>' . $date($lipe['updated_at'] ?? null) . '</td><td colspan="2"><strong>Validazione</strong><br>' . $escape($validationText) . '</td></tr></table>'
            . '<div class="notice"><strong>Avvertenza:</strong> prospetto di raccordo interno. Non costituisce il modello LIPE ufficiale né un file telematico trasmissibile.</div>'
            . '<h2>Riepilogo mensile</h2><table class="data"><thead><tr><th>Periodo</th><th>Operazioni attive</th><th>Operazioni passive</th><th>Imponibile per cassa</th><th>IVA esigibile</th><th>IVA detraibile</th><th>Differenza</th></tr></thead><tbody>' . $monthRows . '</tbody></table>'
            . '<h2>Liquidazioni collegate</h2><table class="data settlements"><thead><tr><th>Periodo</th><th>Tipo</th><th>IVA a debito</th><th>IVA a credito</th><th>Credito precedente</th><th>Interessi</th><th>Saldo</th><th>Stato</th><th>Scadenza</th><th>Pagamento</th><th>Riferimenti e note</th></tr></thead><tbody>'
            . $settlementRows . '</tbody></table><h2>Controlli di riconciliazione</h2><table class="data"><thead><tr><th>Periodo</th><th>Fonte prioritaria</th><th>Righe XML escluse</th><th>IVA debito esclusa</th><th>IVA credito esclusa</th><th>IVA acquisti esclusa</th><th>Calcolata il</th></tr></thead><tbody>'
            . $reconciliationRows . '</tbody></table><div class="validation"><strong>Controllo:</strong> ' . $escape($validationText) . '</div>'
            . $this->lipeArticleHtml((array) ($payload['article_details'] ?? []))
            . '<footer>Luna2 · Raccordo LIPE · Generato il ' . date('d/m/Y H:i') . '</footer></body></html>';
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 88, $canvas->get_height() - 18, 'Pagina {PAGE_NUM} / {PAGE_COUNT}',
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.39, 0.45, 0.55]);
        return $pdf->output();
    }

    private function lipeArticleHtml(array $details): string
    {
        if ($details === []) return '';
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<h2>Dettaglio articoli IVA · VP2 / VP3</h2><table class="data"><thead><tr>';
        foreach (LipeArticleSummary::COLUMNS as $label) $html .= '<th>' . $e($label) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($details as $detail) {
            $html .= '<tr>';
            foreach (LipeArticleSummary::COLUMNS as $key => $label) {
                $number = in_array($key, LipeArticleSummary::AMOUNTS, true);
                $html .= ($number ? '<td class="num">' : '<td>') . $e($number
                    ? number_format((float) $detail[$key], 2, ',', '.') : $detail[$key]) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table>';
    }

    public function streamLipeXlsx(array $lipe, array $payload, array $validation): never
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('LIPE T' . (int) $lipe['quarter_number'] . ' ' . (int) $lipe['fiscal_year']);
        $lastColumn = 'M';
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->setCellValue('A1', 'Raccordo LIPE T' . (int) $lipe['quarter_number'] . ' - ' . (int) $lipe['fiscal_year']);
        $sheet->mergeCells("A2:{$lastColumn}2");
        $sheet->setCellValue('A2', $this->organizationLabel());
        $sheet->mergeCells("A3:{$lastColumn}3");
        $sheet->setCellValue('A3', 'Prospetto di raccordo interno - non costituisce il modello LIPE ufficiale né un file telematico trasmissibile.');
        $metadata = [
            ['Esercizio', (int) $lipe['fiscal_year'], 'Trimestre', (int) $lipe['quarter_number'], 'Periodicità', $this->lipeLabel((string) ($payload['periodicity'] ?? '')), 'Schema', (string) ($lipe['schema_version'] ?? '')],
            ['Stato', $this->lipeLabel((string) ($lipe['status'] ?? '')), 'Validazione', !empty($validation['valid']) ? 'OK' : 'CON ANOMALIE', 'Generato', (string) ($payload['generated_at'] ?? ''), 'Aggiornato', (string) ($lipe['updated_at'] ?? '')],
        ];
        $sheet->fromArray($metadata, null, 'A5', true);
        foreach (['F6' => $payload['generated_at'] ?? null, 'H6' => $lipe['updated_at'] ?? null] as $cell => $value) {
            if ($value) {
                $sheet->setCellValue($cell, ExcelDate::PHPToExcel(new \DateTimeImmutable((string) $value)));
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
            }
        }
        $row = 8;
        $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
        $sheet->setCellValue("A{$row}", 'Riepilogo mensile');
        $row++;
        $monthHeaderRow = $row;
        $monthHeaders = ['Periodo','Operazioni attive','Operazioni passive','Imponibile per cassa','IVA esigibile','IVA detraibile','Differenza'];
        $sheet->fromArray($monthHeaders, null, "A{$row}", true);
        $row++;
        $monthTotals = array_fill_keys(['active_operations','passive_operations','cash_recognized_taxable','vat_due','vat_credit'], 0.0);
        foreach ((array) ($payload['months'] ?? []) as $month) {
            foreach (array_keys($monthTotals) as $key) $monthTotals[$key] += (float) ($month[$key] ?? 0);
            $sheet->fromArray([[str_pad((string) ($month['month'] ?? ''), 2, '0', STR_PAD_LEFT) . '/' . (int) $lipe['fiscal_year'],
                (float) ($month['active_operations'] ?? 0), (float) ($month['passive_operations'] ?? 0),
                (float) ($month['cash_recognized_taxable'] ?? 0), (float) ($month['vat_due'] ?? 0),
                (float) ($month['vat_credit'] ?? 0), round((float) ($month['vat_due'] ?? 0) - (float) ($month['vat_credit'] ?? 0), 2)]], null, "A{$row}", true);
            $row++;
        }
        $monthEndRow = max($monthHeaderRow + 1, $row - 1);
        $sheet->fromArray([['Totale dati mensili', round($monthTotals['active_operations'], 2), round($monthTotals['passive_operations'], 2),
            round($monthTotals['cash_recognized_taxable'], 2), round($monthTotals['vat_due'], 2), round($monthTotals['vat_credit'], 2),
            round($monthTotals['vat_due'] - $monthTotals['vat_credit'], 2)]], null, "A{$row}", true);
        $monthTotalRow = $row++;
        $row += 2;
        $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
        $sheet->setCellValue("A{$row}", 'Liquidazioni collegate');
        $row++;
        $settlementHeaderRow = $row;
        $settlementHeaders = ['Periodo','Tipo','IVA a debito','IVA a credito','Credito precedente','Origine credito','Interessi','Saldo','Stato','Scadenza','Data pagamento','Riferimento pagamento','Note'];
        $sheet->fromArray($settlementHeaders, null, "A{$row}", true);
        $row++;
        foreach ((array) ($payload['settlements'] ?? []) as $settlement) {
            $type = strtoupper((string) ($settlement['period_type'] ?? ''));
            $number = (int) ($settlement['period_number'] ?? 0);
            $period = ($type === 'QUARTERLY' ? 'T' . $number : str_pad((string) $number, 2, '0', STR_PAD_LEFT)) . '/' . (int) $lipe['fiscal_year'];
            $sheet->fromArray([[$period, $type === 'QUARTERLY' ? 'Trimestrale' : 'Mensile',
                (float) ($settlement['vat_debit'] ?? 0), (float) ($settlement['vat_credit'] ?? 0),
                (float) ($settlement['previous_credit'] ?? 0), $this->lipeLabel((string) ($settlement['previous_credit_mode'] ?? '')),
                (float) ($settlement['interest_amount'] ?? 0), (float) ($settlement['balance'] ?? 0),
                $this->lipeLabel((string) ($settlement['status'] ?? '')), null, null, (string) ($settlement['payment_reference'] ?? ''),
                (string) ($settlement['notes'] ?? '')]], null, "A{$row}", true);
            foreach (['J' => $settlement['payment_due_date'] ?? null, 'K' => $settlement['payment_date'] ?? null] as $column => $value) {
                if ($value) {
                    $sheet->setCellValue($column . $row, ExcelDate::PHPToExcel(new \DateTimeImmutable((string) $value)));
                    $sheet->getStyle($column . $row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                }
            }
            $row++;
        }
        $settlementEndRow = max($settlementHeaderRow + 1, $row - 1);
        $row += 2;
        $reconciliationSectionRow = $row;
        $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
        $sheet->setCellValue("A{$row}", 'Controlli di riconciliazione');
        $row++;
        $reconciliationHeaderRow = $row;
        $sheet->fromArray(['Periodo','Fonte prioritaria','Righe XML escluse','IVA debito esclusa','IVA credito esclusa','IVA acquisti esclusa','Calcolata il'], null, "A{$row}", true);
        $row++;
        foreach ((array) ($payload['settlements'] ?? []) as $settlement) {
            $type = strtoupper((string) ($settlement['period_type'] ?? ''));
            $number = (int) ($settlement['period_number'] ?? 0);
            $period = ($type === 'QUARTERLY' ? 'T' . $number : str_pad((string) $number, 2, '0', STR_PAD_LEFT)) . '/' . (int) $lipe['fiscal_year'];
            $sheet->fromArray([[$period, $this->lipeLabel((string) ($settlement['source_reconciliation_mode'] ?? 'STANDARD')),
                (int) ($settlement['excluded_document_rows'] ?? 0), (float) ($settlement['excluded_document_vat_debit'] ?? 0),
                (float) ($settlement['excluded_document_vat_credit'] ?? 0), (float) ($settlement['excluded_document_purchase_vat'] ?? 0), null]], null, "A{$row}", true);
            if (!empty($settlement['calculated_at'])) {
                $sheet->setCellValue("G{$row}", ExcelDate::PHPToExcel(new \DateTimeImmutable((string) $settlement['calculated_at'])));
                $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
            }
            $row++;
        }
        $reconciliationEndRow = max($reconciliationHeaderRow + 1, $row - 1);
        $row += 2;
        $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
        $errors = array_values(array_filter(array_map('strval', (array) ($validation['errors'] ?? []))));
        $sheet->setCellValue("A{$row}", !empty($validation['valid']) ? 'Controllo: OK - nessuna anomalia rilevata.' : 'Controllo: ' . implode(' | ', $errors));
        $lastRow = $row;

        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('17365D');
        $sheet->getStyle("A2:{$lastColumn}3")->getFont()->setSize(9)->getColor()->setRGB('526174');
        $sheet->getStyle("A3:{$lastColumn}3")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF7ED');
        foreach ([8, $settlementHeaderRow - 1, $reconciliationSectionRow] as $sectionRow) {
            $sheet->getStyle("A{$sectionRow}:{$lastColumn}{$sectionRow}")->getFont()->setBold(true)->getColor()->setRGB('17365D');
            $sheet->getStyle("A{$sectionRow}:{$lastColumn}{$sectionRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAF0F7');
        }
        foreach ([$monthHeaderRow, $settlementHeaderRow, $reconciliationHeaderRow] as $headerRow) {
            $sheet->getStyle("A{$headerRow}:{$lastColumn}{$headerRow}")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle("A{$headerRow}:{$lastColumn}{$headerRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2563EB');
            $sheet->getStyle("A{$headerRow}:{$lastColumn}{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        }
        $sheet->getStyle("B" . ($monthHeaderRow + 1) . ":G{$monthTotalRow}")->getNumberFormat()->setFormatCode('#,##0.00 [$€-it-IT]');
        $sheet->getStyle("C" . ($settlementHeaderRow + 1) . ":H{$settlementEndRow}")->getNumberFormat()->setFormatCode('#,##0.00 [$€-it-IT]');
        $sheet->getStyle("D" . ($reconciliationHeaderRow + 1) . ":F{$reconciliationEndRow}")->getNumberFormat()->setFormatCode('#,##0.00 [$€-it-IT]');
        $sheet->getStyle("C" . ($reconciliationHeaderRow + 1) . ":C{$reconciliationEndRow}")->getNumberFormat()->setFormatCode('0');
        $sheet->getStyle("A{$monthTotalRow}:G{$monthTotalRow}")->getFont()->setBold(true);
        $sheet->getStyle("A{$monthTotalRow}:G{$monthTotalRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAF0F7');
        $sheet->getStyle("A5:H6")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('D8E0EA');
        $sheet->getStyle("A{$monthHeaderRow}:G{$monthTotalRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('D8E0EA');
        $sheet->getStyle("A{$settlementHeaderRow}:M{$settlementEndRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('D8E0EA');
        $sheet->getStyle("A{$reconciliationHeaderRow}:G{$reconciliationEndRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('D8E0EA');
        $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("L" . ($settlementHeaderRow + 1) . ":M{$settlementEndRow}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        foreach (['A'=>18,'B'=>18,'C'=>17,'D'=>17,'E'=>18,'F'=>16,'G'=>14,'H'=>14,'I'=>14,'J'=>14,'K'=>14,'L'=>24,'M'=>34] as $column => $width) $sheet->getColumnDimension($column)->setWidth($width);
        $sheet->freezePane('A10');
        $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 3);
        $sheet->getPageMargins()->setTop(0.4)->setRight(0.3)->setLeft(0.3)->setBottom(0.5);
        $sheet->getPageSetup()->setPrintArea("A1:{$lastColumn}{$lastRow}");
        $sheet->setShowGridlines(false);
        $book->getProperties()->setCreator('Luna2')->setCompany($this->organizationLabel())->setTitle('Raccordo LIPE');
        if (!empty($payload['article_detail_version'])) {
            $detailSheet = $book->createSheet()->setTitle('Articoli IVA');
            $detailSheet->fromArray(array_values(LipeArticleSummary::COLUMNS), null, 'A1');
            foreach ((array) ($payload['article_details'] ?? []) as $index => $detail) {
                foreach (array_keys(LipeArticleSummary::COLUMNS) as $columnIndex => $key) {
                    $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . ($index + 2);
                    if (in_array($key, LipeArticleSummary::AMOUNTS, true)) {
                        $detailSheet->setCellValue($cell, (float) $detail[$key]);
                    } else {
                        $detailSheet->setCellValueExplicit($cell, (string) $detail[$key], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    }
                }
            }
            $last = max(2, $detailSheet->getHighestRow());
            $detailSheet->getStyle("E2:K{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
            $detailSheet->getStyle('A1:L1')->getFont()->setBold(true);
            foreach (['A'=>9,'B'=>10,'C'=>14,'D'=>32,'E'=>23,'F'=>22,'G'=>22,'H'=>19,'I'=>17,'J'=>17,'K'=>18,'L'=>56] as $col => $width) {
                $detailSheet->getColumnDimension($col)->setWidth($width);
            }
            $detailSheet->setAutoFilter("A1:L{$last}")->freezePane('E2');
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $this->filename('raccordo-lipe-' . $lipe['fiscal_year'] . '-t' . $lipe['quarter_number']) . '.xlsx"');
        header('Cache-Control: private, no-store, max-age=0');
        (new Xlsx($book))->save('php://output');
        $book->disconnectWorksheets();
        exit;
    }
    /**
     * @param array<int,array{key:string,label:string,type?:string}> $columns
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,string> $filters
     */
    public function stream(
        string $format,
        string $title,
        array $columns,
        array $rows,
        array $filters = [],
        string $organization = 'Luna2',
        ?string $filename = null,
    ): never {
        $format = strtolower($format);
        if ($this->company !== []) {
            $organization = implode(' · ', array_filter([
                $this->company['business_name'] ?? $organization,
                'P.IVA ' . ($this->company['vat_number'] ?? 'non indicata'),
                'CF ' . ($this->company['tax_code'] ?? 'non indicato'),
                implode(' ', array_filter([$this->company['address'] ?? '', $this->company['postal_code'] ?? '',
                    $this->company['city'] ?? '', $this->company['province'] ?? ''])),
            ]));
        }
        if (!in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            throw new \InvalidArgumentException('Formato di esportazione non supportato.');
        }
        $base = $this->filename($filename ?: $title);
        match ($format) {
            'pdf' => $this->pdf($base, $title, $columns, $rows, $filters, $organization),
            'xlsx' => $this->xlsx($base, $title, $columns, $rows, $filters, $organization),
            default => $this->csv($base, $columns, $rows),
        };
    }

    private function csv(string $filename, array $columns, array $rows): never
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
        header('Cache-Control: private, no-store, max-age=0');
        $output = fopen('php://output', 'wb');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array_column($columns, 'label'), ';', '"', '', "\r\n");
        foreach ($rows as $row) {
            fputcsv($output, array_map(
                fn (array $column): mixed => $this->plain($row[$column['key']] ?? null, $column['type'] ?? 'text'),
                $columns,
            ), ';', '"', '', "\r\n");
        }
        fclose($output);
        exit;
    }

    private function xlsx(
        string $filename,
        string $title,
        array $columns,
        array $rows,
        array $filters,
        string $organization,
    ): never {
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Luna2')->setCompany($organization)->setTitle($title);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\\/?*\\[\\]:]/', '', $title) ?: 'Esportazione', 0, 31));
        $lastColumn = Coordinate::stringFromColumnIndex(max(1, count($columns)));
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->setCellValue('A1', $title);
        $sheet->mergeCells("A2:{$lastColumn}2");
        $sheet->setCellValue('A2', $organization . ' · Generato il ' . date('d/m/Y H:i'));
        $filterText = $filters === [] ? 'Nessun filtro applicato' : implode(' · ', array_map(
            static fn (string $key, string $value): string => $key . ': ' . $value,
            array_keys($filters),
            array_values($filters),
        ));
        $sheet->mergeCells("A3:{$lastColumn}3");
        $sheet->setCellValue('A3', $filterText);
        foreach ($columns as $index => $column) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($index + 1) . '5', $column['label']);
        }
        foreach ($rows as $rowIndex => $row) {
            foreach ($columns as $columnIndex => $column) {
                $value = $row[$column['key']] ?? null;
                $type = $column['type'] ?? 'text';
                $cell = Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 6);
                $cellValue = $this->spreadsheetValue($value, $type);
                if (is_string($cellValue)) {
                    $sheet->setCellValueExplicit($cell, $cellValue, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($cell, $cellValue);
                }
                if (in_array($type, ['money', 'decimal', 'number'], true)) {
                    $sheet->getStyle($cell)->getNumberFormat()
                        ->setFormatCode($type === 'money' ? '#,##0.00 [$€-it-IT]' : '#,##0.00');
                }
            }
        }
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('17365D');
        $sheet->getStyle("A5:{$lastColumn}5")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A5:{$lastColumn}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2563EB');
        $sheet->getStyle("A5:{$lastColumn}" . max(5, count($rows) + 5))->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_HAIR)->getColor()->setRGB('D8E0EA');
        $sheet->getStyle("A2:{$lastColumn}3")->getFont()->setSize(9)->getColor()->setRGB('64748B');
        $sheet->getStyle("A1:{$lastColumn}" . max(5, count($rows) + 5))->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->freezePane('A6');
        $sheet->setAutoFilter("A5:{$lastColumn}5");
        foreach ($columns as $index => $column) {
            $width = max(12, min(38, mb_strlen($column['label']) + 5));
            foreach (array_slice($rows, 0, 250) as $row) {
                $width = max($width, min(38, mb_strlen((string) ($row[$column['key']] ?? '')) + 3));
            }
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
        header('Cache-Control: private, no-store, max-age=0');
        (new Xlsx($book))->save('php://output');
        $book->disconnectWorksheets();
        exit;
    }

    private function pdf(
        string $filename,
        string $title,
        array $columns,
        array $rows,
        array $filters,
        string $organization,
    ): never {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $head = '';
        foreach ($columns as $column) {
            $head .= '<th>' . $escape($column['label']) . '</th>';
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>';
            foreach ($columns as $column) {
                $type = $column['type'] ?? 'text';
                $class = in_array($type, ['money', 'decimal', 'number'], true) ? ' class="num"' : '';
                $body .= '<td' . $class . '>' . $escape($this->display($row[$column['key']] ?? null, $type)) . '</td>';
            }
            $body .= '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="' . count($columns) . '">Nessun dato corrispondente ai filtri.</td></tr>';
        }
        $filterText = $filters === [] ? 'Nessun filtro applicato' : implode(' · ', array_map(
            static fn (string $key, string $value): string => $key . ': ' . $value,
            array_keys($filters),
            array_values($filters),
        ));
        $html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>
            @page{margin:8mm 7mm}body{font-family:DejaVu Sans,sans-serif;color:#172033;font-size:7px}
            h1{font-size:13px;margin:0 0 2px}.meta{color:#64748b;font-size:6.5px;margin-bottom:7px}
            table{width:100%;border-collapse:collapse;table-layout:auto}th{background:#17365d;color:#fff;text-transform:uppercase;
            letter-spacing:.025em;font-size:6px;padding:4px 3px;border:1px solid #17365d}td{padding:3px;border:1px solid #d7dee8;
            vertical-align:top;word-break:break-word}tr:nth-child(even) td{background:#f7f9fc}.num{text-align:right;white-space:nowrap}
            footer{position:fixed;bottom:-5mm;left:0;right:0;text-align:right;color:#64748b;font-size:6px}
            </style></head><body><h1>' . $escape($title) . '</h1><div class="meta">' . $escape($organization)
            . ' · ' . $escape($filterText) . ' · Generato il ' . date('d/m/Y H:i') . ' · ' . count($rows)
            . ' righe</div><table><thead><tr>' . $head . '</tr></thead><tbody>' . $body
            . '</tbody></table><footer>Luna2 · stampa tecnica</footer></body></html>';
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $canvas->page_text(22, $canvas->get_height() - 18, 'Pagina {PAGE_NUM} / {PAGE_COUNT}',
            $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7);
        $pdf->stream($filename . '.pdf', ['Attachment' => true]);
        exit;
    }

    private function display(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        return match ($type) {
            'money' => number_format((float) $value, 2, ',', '.') . ' €',
            'decimal' => number_format((float) $value, 2, ',', '.'),
            'date' => ($time = strtotime((string) $value)) ? date('d/m/Y', $time) : (string) $value,
            'datetime' => ($time = strtotime((string) $value)) ? date('d/m/Y H:i', $time) : (string) $value,
            'boolean' => $value ? 'Sì' : 'No',
            default => (string) $value,
        };
    }

    private function plain(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return '';
        }
        return in_array($type, ['money', 'decimal', 'number'], true) ? (float) $value : $this->display($value, $type);
    }

    private function spreadsheetValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return '';
        }
        return in_array($type, ['money', 'decimal', 'number'], true) ? (float) $value : $this->display($value, $type);
    }

    private function filename(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/i', '-', $value) ?: 'esportazione';
        return trim($value, '-') . '-' . date('Ymd-His');
    }

    private function organizationLabel(string $fallback = 'Luna2'): string
    {
        if ($this->company === []) return $fallback;
        return implode(' · ', array_filter([
            $this->company['business_name'] ?? $fallback,
            'P.IVA ' . ($this->company['vat_number'] ?? 'non indicata'),
            'CF ' . ($this->company['tax_code'] ?? 'non indicato'),
            implode(' ', array_filter([$this->company['address'] ?? '', $this->company['postal_code'] ?? '',
                $this->company['city'] ?? '', $this->company['province'] ?? ''])),
        ]));
    }

    private function lipeLabel(string $value): string
    {
        return match (strtoupper($value)) {
            'MONTHLY' => 'Mensile', 'QUARTERLY' => 'Trimestrale',
            'DRAFT' => 'Bozza', 'REVIEWED' => 'Revisionato', 'LOCKED' => 'Bloccato', 'EXPORTED' => 'Esportato',
            'CALCULATED' => 'Calcolata', 'SUBMITTED' => 'Presentata', 'PAID' => 'Pagata', 'OVERDUE' => 'Scaduta',
            'AUTO' => 'Automatico', 'MANUAL' => 'Manuale',
            'DATEV_PRIORITY' => 'Precedenza DATEV · fonti da verificare', 'STANDARD' => 'Documenti contabili',
            default => $value === '' ? '—' : $value,
        };
    }
}
