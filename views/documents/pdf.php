<?php

use Luna\Service\CommercialPdf;

$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$money = static fn (mixed $value): string => number_format((float) $value, 2, ',', '.') . ' €';
$date = static fn (mixed $value): string => $value ? date('d/m/Y', strtotime((string) $value)) : '';
$join = static fn (array $values, string $separator = ' · '): string =>
    implode($separator, array_filter(array_map(static fn ($value) => trim((string) $value), $values), static fn ($value) => $value !== ''));
$field = static fn (array $row, string $key, string $label): string =>
    trim((string) ($row[$key] ?? '')) === '' ? '' : $label . ' ' . trim((string) $row[$key]);
$address = static function (array $party) use ($join, $e): string {
    $city = $join([$party['postal_code'] ?? '', $party['city'] ?? '', empty($party['province']) ? '' : '(' . $party['province'] . ')'], ' ');
    return nl2br($e($join([$party['address'] ?? '', $join([$city, $party['country_code'] ?? ''])], "\n")));
};
$type = (string) $document['document_type'];
$credit = $type === 'CREDIT_NOTE' || in_array(strtoupper((string) ($document['fatturapa_type'] ?? '')), ['TD04','TD08'], true);
$invoice = !$credit && in_array($type, ['SALES_INVOICE', 'PURCHASE_INVOICE'], true);
$supplier = ($document['counterparty_type'] ?? '') === 'SUPPLIER';
$outboundInvoice = $invoice && !$supplier;
$title = $credit ? 'Nota di credito' : $definition['singular'];
$documentMeta = $join([$date($document['document_date']), $document['currency'] ?: 'EUR']);
$totalCaption = $credit ? 'Totale nota di credito' : match ($type) {
    'QUOTE' => 'Totale preventivo', 'SALES_ORDER', 'PURCHASE_ORDER' => 'Totale ordine', 'DDT' => 'Totale DDT',
    'PROFORMA' => 'Totale proforma', 'SALES_INVOICE', 'PURCHASE_INVOICE' => 'Totale fattura',
    default => 'Totale documento',
};
$terms = trim((string) ($document['payment_terms_label'] ?? ''));
$paymentCode = strtoupper(trim((string) ($document['payment_method_code'] ?? '')));
$paymentMethod = CommercialPdf::paymentLabel($paymentCode);
$due = $invoice ? $date($document['due_date'] ?? null) : '';
$bank = $invoice && !$outboundInvoice
    ? $join([$document['bank_name'] ?? '', $field($document, 'bank_abi', 'ABI'), $field($document, 'bank_cab', 'CAB')]) : '';
$iban = $invoice ? trim((string) ($outboundInvoice ? (
    ($paymentCode === 'MP05' || $paymentCode === '') && ($document['status'] ?? '') !== 'HISTORICAL'
        ? ($organization['iban'] ?? '') : '') : ($document['bank_iban'] ?? ''))) : '';
$issuerIds = $join([$field($organization, 'vat_number', 'P. IVA'), $field($organization, 'tax_code', 'C.F.')]);
$issuerContact = $join([$field($organization, 'sdi_code', 'SdI'), ($organization['pec'] ?? '') ?: ($organization['email'] ?? ''), $field($organization, 'phone', 'Tel.')]);
$partyIds = $join([$field($counterparty, 'vat_number', 'P. IVA'), $field($counterparty, 'tax_code', 'C.F.')]);
$partyDelivery = $join([$field($counterparty, 'sdi_code', 'SdI'), $field($counterparty, 'pec', 'PEC')]);
$transport = $type === 'DDT' ? array_filter([
    $field($document, 'transport_reason', 'Causale:'),
    $field($document, 'destination_address', 'Destinazione:'),
    $field($document, 'carrier', 'Vettore:'),
    !empty($document['packages_count']) ? $field($document, 'packages_count', 'Colli:') : '',
]) : [];
$inlineVat = $vatSummary && count($vatSummary) <= 4;
$inlineVatTotal = count($vatSummary) > 1 || abs(array_sum(array_column($vatSummary, 'vat')) - (float) $document['vat_total']) >= .005;
foreach ($vatSummary as $vatRow) {
    if (mb_strlen($vatRow['description'] . $vatRow['legal_reference']) > 150) $inlineVat = false;
}
$vatTaxable = 0.0;
$vatExcluded = 0.0;
foreach ($vatSummary as $vatRow) {
    if ((float) $vatRow['rate'] > 0 && empty($vatRow['nature'])) $vatTaxable += (float) $vatRow['taxable'];
    else $vatExcluded += (float) $vatRow['taxable'];
}
?>
<!doctype html>
<html lang="it"><head><meta charset="utf-8"><style>
@page { margin: 16mm 16mm 19mm; }
body { margin:0; color:#182331; font-family:"DejaVu Sans",sans-serif; font-size:9pt; line-height:1.36; }
h1 { font-size:26pt; line-height:1.13; margin:0 0 4pt; color:#14283e; }
h2 { font-size:7.3pt; text-transform:uppercase; letter-spacing:.09em; color:#465b71; margin:0 0 4pt; }
.muted { color:#526477; }
.masthead,.lines,.vat-breakdown,.summary,.totals { width:100%; border-collapse:collapse; }
.masthead { table-layout:fixed; }
.masthead td { vertical-align:middle; padding:0; }
.masthead .logo { width:37%; }
.masthead .issuer { padding-left:12pt; text-align:right; font-size:8pt; color:#36495d; overflow-wrap:break-word; }
.issuer-name { font-size:10pt; font-weight:bold; color:#14283e; margin-bottom:2pt; }
.separator { border-top:.6pt solid #b9c5d0; margin:12pt 0 14pt; }
.identity,.party,.subject { page-break-inside:avoid; }
.identity { margin-bottom:15pt; }
.doc-meta { color:#36495d; }
.doc-meta strong { color:#14283e; }
.party { margin:0 0 13pt; overflow-wrap:break-word; }
.party-name { font-size:10pt; }
.party-id { font-size:8pt; color:#44566a; }
.subject { margin:0 0 11pt; overflow-wrap:break-word; }
.subject h2 { margin-bottom:3pt; }
.lines,.vat-breakdown { table-layout:fixed; font-size:7.7pt; }
.vat-breakdown { margin-top:8pt; font-size:7.4pt; }
.lines thead,.vat-breakdown thead { display:table-header-group; }
.lines th,.vat-breakdown th { background:#edf2f6; color:#21384e; font-size:7pt; text-align:left; }
.lines td,.lines th,.vat-breakdown td,.vat-breakdown th { border-bottom:.55pt solid #dae2ea; padding:5pt 3pt; vertical-align:top; overflow-wrap:break-word; }
.lines thead th { border-top:.7pt solid #9aabbb; }
.lines tr,.vat-breakdown tr { page-break-inside:avoid; }
.line-code { font-size:7.1pt; font-weight:bold; color:#465b71; }
.right { text-align:right!important; }
.nowrap { white-space:nowrap; }
.summary { margin-top:13pt; page-break-inside:avoid; table-layout:fixed; }
.summary td { vertical-align:top; }
.terms { width:43%; padding:2pt 15pt 0 0; overflow-wrap:break-word; }
.totals td { padding:3pt 5pt; }
.totals .value { width:30%; }
.totals .tax-detail { font-size:7.3pt; color:#526477; }
.totals .grand td { font-size:10.5pt; font-weight:bold; color:#14283e; border-top:.8pt solid #8296a9; border-bottom:.6pt solid #abb9c7; padding-top:6pt; padding-bottom:6pt; }
.notes { margin-top:11pt; padding-top:6pt; border-top:.5pt solid #dae2ea; overflow-wrap:break-word; }
.footer { position:fixed; bottom:-9mm; height:10pt; left:0; right:0; border-top:.5pt solid #ced8e5; padding-top:3pt; font-size:7pt; color:#526477; }
.footer .identity { width:76%; overflow:hidden; white-space:nowrap; }
</style></head><body>
<div class="footer"><div class="identity"><?= $e($join([mb_strimwidth((string) ($organization['business_name'] ?? ''), 0, 62, '…'), $field($organization, 'vat_number', 'P. IVA')])) ?></div></div>
<table class="masthead"><tr>
    <td class="logo">
        <?php if ($companyLogo):
            $scale = min(160 / $companyLogo['width'], 57 / $companyLogo['height']);
        ?><img src="<?= $e($companyLogo['src']) ?>" alt="Logo aziendale" style="width:<?= round($companyLogo['width'] * $scale, 2) ?>pt;height:<?= round($companyLogo['height'] * $scale, 2) ?>pt"><?php endif; ?>
    </td>
    <td class="issuer">
        <div class="issuer-name"><?= $e($organization['business_name'] ?? '') ?></div>
        <?php if ($address($organization) !== ''): ?><div><?= $address($organization) ?></div><?php endif; ?>
        <?php if ($issuerIds !== ''): ?><div><?= $e($issuerIds) ?></div><?php endif; ?>
        <?php if ($issuerContact !== ''): ?><div><?= $e($issuerContact) ?></div><?php endif; ?>
    </td>
</tr></table>
<div class="separator"></div>
<div class="identity">
    <h1><?= $e($title) ?></h1>
    <div class="doc-meta"><strong>N. <?= $e($document['number']) ?></strong><?= $e($documentMeta !== '' ? ' · ' . $documentMeta : '') ?></div>
</div>

<div class="party"><h2><?= $supplier ? 'Fornitore' : 'Cliente / destinatario' ?></h2>
    <div class="party-name"><strong><?= $e($counterparty['business_name'] ?? $document['counterparty_name']) ?></strong></div>
    <?php if ($address($counterparty) !== ''): ?><div><?= $address($counterparty) ?></div><?php endif; ?>
    <?php if ($partyIds !== ''): ?><div class="party-id"><?= $e($partyIds) ?></div><?php endif; ?>
    <?php if ($partyDelivery !== ''): ?><div class="party-id"><?= $e($partyDelivery) ?></div><?php endif; ?>
</div>
<?php if (!empty($document['subject'])): ?><div class="subject"><h2>Oggetto</h2><?= $e($document['subject']) ?></div><?php endif; ?>

<table class="lines">
    <thead><tr><th style="width:4%">#</th><th style="width:33%">Descrizione</th><th style="width:6%" class="right">Q.tà</th><th style="width:5%">U.M.</th><th style="width:11%" class="right">Prezzo</th><th style="width:6%" class="right">Sc. %</th><th style="width:14%" class="right">Imponibile</th><th style="width:7%" class="right">IVA</th><th style="width:14%" class="right">Totale</th></tr></thead>
    <tbody><?php foreach ($lines as $line): foreach (CommercialPdf::descriptionParts((string) $line['description']) as $part => $description): ?><tr>
        <?php if ($part === 0): ?>
            <td><?= (int) $line['line_number'] ?></td>
            <td><?php if (!empty($line['product_code'])): ?><span class="line-code"><?= $e($line['product_code']) ?></span><br><?php endif; ?><?= nl2br($e($description)) ?><?php if (!empty($line['vat_nature'])): ?><br><span class="muted">Natura <?= $e($line['vat_nature']) ?></span><?php endif; ?></td>
            <td class="right"><?= number_format((float) $line['quantity'], 2, ',', '.') ?></td><td><?= $e($line['unit'] ?: 'NR') ?></td>
            <td class="right nowrap"><?= $money($line['unit_price']) ?></td><td class="right"><?= number_format((float) $line['discount_percent'], 2, ',', '.') ?></td>
            <td class="right nowrap"><?= $money($line['taxable_amount']) ?></td><td class="right nowrap"><?= number_format((float) $line['vat_rate'], 2, ',', '.') ?>%</td><td class="right nowrap"><?= $money($line['total_amount']) ?></td>
        <?php else: ?>
            <td></td><td colspan="8"><span class="muted">Riga <?= (int) $line['line_number'] ?> · continua</span><br><?= nl2br($e($description)) ?></td>
        <?php endif; ?>
    </tr><?php endforeach; endforeach; ?></tbody>
</table>

<?php if ($vatSummary && !$inlineVat): ?><table class="vat-breakdown">
    <thead><tr><th style="width:15%">Articolo IVA</th><th style="width:37%">Descrizione / riferimento</th><th style="width:12%" class="right">Aliquota</th><th style="width:23%" class="right">Imponibile / operazione</th><th style="width:13%" class="right">Imposta</th></tr></thead>
    <tbody><?php foreach ($vatSummary as $vatRow): ?><tr>
        <td><strong><?= $e($vatRow['code'] ?: ($vatRow['nature'] ?: 'IVA')) ?></strong><?php if ($vatRow['nature'] && $vatRow['nature'] !== $vatRow['code']): ?><br><span class="muted"><?= $e($vatRow['nature']) ?></span><?php endif; ?></td>
        <td><?= $e($vatRow['description'] ?: ($vatRow['nature'] ? '' : 'Operazione soggetta a IVA')) ?><?php if ($vatRow['legal_reference']): ?><div class="muted"><?= $e($vatRow['legal_reference']) ?></div><?php endif; ?></td>
        <td class="right"><?= number_format((float) $vatRow['rate'], 2, ',', '.') ?>%</td><td class="right nowrap"><?= $money($vatRow['taxable']) ?></td><td class="right nowrap"><?= $money($vatRow['vat']) ?></td>
    </tr><?php endforeach; ?></tbody>
</table><?php endif; ?>

<table class="summary"><tr><td class="terms">
    <?php if ($transport): ?>
        <h2>Trasporto</h2>
        <?php foreach ($transport as $detail): ?><div><?= $e($detail) ?></div><?php endforeach; ?>
    <?php endif; ?>
    <?php if ($type !== 'DDT' && ($terms !== '' || $paymentMethod !== '' || $due !== '' || $bank !== '' || $iban !== '')): ?>
        <h2><?= $invoice ? 'Pagamento' : 'Condizioni di pagamento' ?></h2>
        <?php if ($terms !== ''): ?><div><strong><?= $e($terms) ?></strong></div><?php endif; ?>
        <?php if ($paymentMethod !== ''): ?><div>Modalità: <?= $e($paymentMethod) ?></div><?php endif; ?>
        <?php if ($due !== ''): ?><div>Scadenza<?= ($document['status'] ?? '') === 'DRAFT' ? ' prevista' : '' ?>: <?= $due ?></div><?php endif; ?>
        <?php if ($bank !== ''): ?><div>Banca: <?= $e($bank) ?></div><?php endif; ?>
        <?php if ($iban !== ''): ?><div>IBAN <?= $e($iban) ?></div><?php endif; ?>
    <?php endif; ?>
</td><td><table class="totals">
    <?php if ($vatSummary && !$inlineVat && abs($vatExcluded) > .005): ?><tr><td>Imponibile soggetto a IVA</td><td class="right"><?= $money($vatTaxable) ?></td></tr><tr><td>Non imponibile / esente / escluso</td><td class="right"><?= $money($vatExcluded) ?></td></tr><?php endif; ?>
    <tr><td><?= $inlineVat && abs($vatExcluded) <= .005 ? 'Imponibile' : 'Totale operazioni' ?></td><td class="value right nowrap"><?= $money($document['taxable_total']) ?></td></tr>
    <?php if ($inlineVat): foreach ($vatSummary as $vatRow):
        $rate = rtrim(rtrim(number_format((float) $vatRow['rate'], 2, ',', '.'), '0'), ',');
        $taxInformation = $join([$field($vatRow, 'code', 'Art.'), $field($vatRow, 'nature', 'Natura'), $vatRow['description'],
            $vatRow['legal_reference'], count($vatSummary) > 1 ? 'Base ' . $money($vatRow['taxable']) : '']);
    ?><tr><td>IVA <?= $e($rate) ?>%<?php if ($taxInformation !== ''): ?><div class="tax-detail"><?= $e($taxInformation) ?></div><?php endif; ?></td><td class="right nowrap"><?= $money($vatRow['vat']) ?></td></tr><?php endforeach; endif; ?>
    <?php if (!$inlineVat || $inlineVatTotal): ?><tr><td><?= $inlineVat ? 'IVA totale' : 'IVA' ?></td><td class="right nowrap"><?= $money($document['vat_total']) ?></td></tr><?php endif; ?>
    <?php if ((float) ($document['stamp_duty_total'] ?? 0) > 0): ?><tr><td>Bollo</td><td class="right"><?= $money($document['stamp_duty_total']) ?></td></tr><?php endif; ?>
    <?php if ((float) ($document['withholding_total'] ?? 0) > 0): ?><tr><td>Ritenuta <?= number_format((float) $document['withholding_rate'], 2, ',', '.') ?>%</td><td class="right">− <?= $money($document['withholding_total']) ?></td></tr><?php endif; ?>
    <tr class="grand"><td><?= $e($totalCaption) ?></td><td class="right nowrap"><?= $money($document['total']) ?></td></tr>
    <?php if ($invoice): ?><tr><td><strong><?= ($document['status'] ?? '') === 'DRAFT' ? 'Netto previsto' : 'Netto da pagare' ?></strong></td><td class="right"><strong><?= $money($document['balance_due']) ?></strong></td></tr><?php endif; ?>
</table></td></tr></table>
<?php if ((float) ($document['withholding_total'] ?? 0) > 0): ?>
    <div class="notes"><strong>Ritenuta d’acconto:</strong> <?= $e($join([
        $field($document, 'withholding_type', 'Tipo'), 'Imponibile ' . number_format((float) $document['withholding_taxable_percent'], 2, ',', '.') . '%',
        $field($document, 'withholding_cause', 'Causale'),
    ])) ?></div>
<?php endif; ?>
<?php if (!empty($document['notes'])): ?><div class="notes"><h2>Note</h2><?= nl2br($e($document['notes'])) ?></div><?php endif; ?>
</body></html>
