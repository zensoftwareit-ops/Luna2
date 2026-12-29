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
    return nl2br($e($join([$party['address'] ?? '', $city, $party['country_code'] ?? ''], "\n")));
};
$type = (string) $document['document_type'];
$credit = $type === 'CREDIT_NOTE' || in_array(strtoupper((string) ($document['fatturapa_type'] ?? '')), ['TD04','TD08'], true);
$invoice = !$credit && in_array($type, ['SALES_INVOICE', 'PURCHASE_INVOICE'], true);
$supplier = ($document['counterparty_type'] ?? '') === 'SUPPLIER';
$outboundInvoice = $invoice && !$supplier;
$title = $credit ? 'Nota di credito' : $definition['singular'];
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
$issuerContact = $join([$field($organization, 'sdi_code', 'SdI'), $organization['pec'] ?? $organization['email'] ?? '', $field($organization, 'phone', 'Tel.')]);
$partyIds = $join([$field($counterparty, 'vat_number', 'P. IVA'), $field($counterparty, 'tax_code', 'C.F.'),
    $field($counterparty, 'sdi_code', 'SdI'), $field($counterparty, 'pec', 'PEC')], "\n");
$vatTaxable = 0.0;
$vatExcluded = 0.0;
foreach ($vatSummary as $vatRow) {
    if ((float) $vatRow['rate'] > 0 && empty($vatRow['nature'])) $vatTaxable += (float) $vatRow['taxable'];
    else $vatExcluded += (float) $vatRow['taxable'];
}
?>
<!doctype html>
<html lang="it"><head><meta charset="utf-8"><style>
@page { margin: 15mm 13mm 19mm; }
body { margin:0; color:#172033; font-family:"DejaVu Sans",sans-serif; font-size:8.5pt; line-height:1.35; }
h1 { font-size:17pt; margin:0 0 5px; color:#0f2447; }
h2 { font-size:8pt; text-transform:uppercase; letter-spacing:.06em; color:#31527c; margin:0 0 5px; }
.muted { color:#52637b; }
.top,.party,.lines,.vat-breakdown,.summary,.totals { width:100%; border-collapse:collapse; }
.top td { vertical-align:top; padding-bottom:12px; }
.top .issuer { width:41%; padding-left:13px; text-align:right; }
.top .logo { margin-bottom:5px; }
.doc-meta { border-top:2px solid #193c67; padding-top:6px; }
.party { margin:3px 0 12px; border:1px solid #ced8e5; }
.party td { vertical-align:top; padding:8px 9px; }
.party td + td { border-left:1px solid #ced8e5; width:45%; }
.subject { margin:0 0 10px; }
.lines,.vat-breakdown { table-layout:fixed; margin-top:10px; font-size:7.6pt; }
.lines thead,.vat-breakdown thead { display:table-header-group; }
.lines th,.vat-breakdown th { background:#193c67; color:#fff; font-size:7pt; text-align:left; }
.lines td,.lines th,.vat-breakdown td,.vat-breakdown th { border-bottom:1px solid #d7e0ea; padding:5px 4px; vertical-align:top; }
.lines tr,.vat-breakdown tr { page-break-inside:avoid; }
.right { text-align:right!important; }
.nowrap { white-space:nowrap; }
.summary { margin-top:13px; page-break-inside:avoid; }
.summary td { vertical-align:top; }
.terms { width:43%; padding:2px 12px 0 0; }
.totals td { padding:4px 5px; border-bottom:1px solid #d7e0ea; }
.totals .grand td { font-size:10pt; font-weight:bold; color:#0f2447; border-top:2px solid #193c67; }
.notes { margin-top:13px; padding-top:8px; border-top:1px solid #d7e0ea; overflow-wrap:break-word; }
.footer { position:fixed; bottom:-9mm; height:10pt; left:0; right:0; border-top:1px solid #ced8e5; padding-top:4px; font-size:7pt; color:#52637b; }
.footer .identity { width:76%; overflow:hidden; white-space:nowrap; }
</style></head><body>
<div class="footer"><div class="identity"><?= $e($join([mb_strimwidth((string) ($organization['business_name'] ?? ''), 0, 62, '…'), $field($organization, 'vat_number', 'P. IVA')])) ?></div></div>
<table class="top"><tr>
    <td>
        <h1><?= $e($title) ?> <span class="nowrap"><?= $e($document['number']) ?></span></h1>
        <div class="doc-meta"><strong>Data:</strong> <?= $date($document['document_date']) ?> · <strong>Valuta:</strong> <?= $e($document['currency'] ?: 'EUR') ?></div>
    </td>
    <td class="issuer">
        <?php if ($companyLogo):
            $scale = min(150 / $companyLogo['width'], 49 / $companyLogo['height']);
        ?><div class="logo"><img src="<?= $e($companyLogo['src']) ?>" alt="Logo aziendale" style="width:<?= round($companyLogo['width'] * $scale, 2) ?>pt;height:<?= round($companyLogo['height'] * $scale, 2) ?>pt"></div><?php endif; ?>
        <strong><?= $e($organization['business_name'] ?? '') ?></strong>
        <?php if ($address($organization) !== ''): ?><div><?= $address($organization) ?></div><?php endif; ?>
        <?php if ($issuerIds !== ''): ?><div><?= $e($issuerIds) ?></div><?php endif; ?>
        <?php if ($issuerContact !== ''): ?><div><?= $e($issuerContact) ?></div><?php endif; ?>
    </td>
</tr></table>

<table class="party"><tr>
    <td><h2><?= $supplier ? 'Fornitore' : 'Cliente / destinatario' ?></h2>
        <strong><?= $e($counterparty['business_name'] ?? $document['counterparty_name']) ?></strong>
        <?php if ($address($counterparty) !== ''): ?><div><?= $address($counterparty) ?></div><?php endif; ?>
    </td>
    <?php if ($partyIds !== ''): ?><td><h2>Dati fiscali controparte</h2><?= nl2br($e($partyIds)) ?></td><?php endif; ?>
</tr></table>
<?php if (!empty($document['subject'])): ?><p class="subject"><strong>Oggetto:</strong> <?= $e($document['subject']) ?></p><?php endif; ?>

<table class="lines">
    <thead><tr><th style="width:3%">#</th><th style="width:32%">Codice / descrizione</th><th style="width:7%" class="right">Q.tà</th><th style="width:6%">U.M.</th><th style="width:10%" class="right">Prezzo</th><th style="width:7%" class="right">Sc. %</th><th style="width:13%" class="right">Imponibile</th><th style="width:9%" class="right">IVA</th><th style="width:13%" class="right">Totale</th></tr></thead>
    <tbody><?php foreach ($lines as $line): foreach (CommercialPdf::descriptionParts((string) $line['description']) as $part => $description): ?><tr>
        <?php if ($part === 0): ?>
            <td><?= (int) $line['line_number'] ?></td>
            <td><?php if (!empty($line['product_code'])): ?><strong><?= $e($line['product_code']) ?></strong><br><?php endif; ?><?= nl2br($e($description)) ?><?php if (!empty($line['vat_nature'])): ?><br><span class="muted">Natura <?= $e($line['vat_nature']) ?></span><?php endif; ?></td>
            <td class="right"><?= number_format((float) $line['quantity'], 2, ',', '.') ?></td><td><?= $e($line['unit'] ?: 'NR') ?></td>
            <td class="right nowrap"><?= $money($line['unit_price']) ?></td><td class="right"><?= number_format((float) $line['discount_percent'], 2, ',', '.') ?></td>
            <td class="right nowrap"><?= $money($line['taxable_amount']) ?></td><td class="right nowrap"><?= number_format((float) $line['vat_rate'], 2, ',', '.') ?>%</td><td class="right nowrap"><?= $money($line['total_amount']) ?></td>
        <?php else: ?>
            <td></td><td colspan="8"><span class="muted">Riga <?= (int) $line['line_number'] ?> · continua</span><br><?= nl2br($e($description)) ?></td>
        <?php endif; ?>
    </tr><?php endforeach; endforeach; ?></tbody>
</table>

<?php if ($vatSummary): ?><table class="vat-breakdown">
    <thead><tr><th style="width:15%">Articolo IVA</th><th style="width:37%">Descrizione / riferimento</th><th style="width:12%" class="right">Aliquota</th><th style="width:23%" class="right">Imponibile / operazione</th><th style="width:13%" class="right">Imposta</th></tr></thead>
    <tbody><?php foreach ($vatSummary as $vatRow): ?><tr>
        <td><strong><?= $e($vatRow['code'] ?: ($vatRow['nature'] ?: 'IVA')) ?></strong><?php if ($vatRow['nature'] && $vatRow['nature'] !== $vatRow['code']): ?><br><span class="muted"><?= $e($vatRow['nature']) ?></span><?php endif; ?></td>
        <td><?= $e($vatRow['description'] ?: ($vatRow['nature'] ? '' : 'Operazione soggetta a IVA')) ?><?php if ($vatRow['legal_reference']): ?><div class="muted"><?= $e($vatRow['legal_reference']) ?></div><?php endif; ?></td>
        <td class="right"><?= number_format((float) $vatRow['rate'], 2, ',', '.') ?>%</td><td class="right nowrap"><?= $money($vatRow['taxable']) ?></td><td class="right nowrap"><?= $money($vatRow['vat']) ?></td>
    </tr><?php endforeach; ?></tbody>
</table><?php endif; ?>

<table class="summary"><tr><td class="terms">
    <?php if ($type !== 'DDT' && ($terms !== '' || $paymentMethod !== '' || $due !== '' || $bank !== '' || $iban !== '')): ?>
        <h2><?= $invoice ? 'Pagamento' : 'Condizioni di pagamento' ?></h2>
        <?php if ($terms !== ''): ?><div><strong><?= $e($terms) ?></strong></div><?php endif; ?>
        <?php if ($paymentMethod !== ''): ?><div>Modalità: <?= $e($paymentMethod) ?></div><?php endif; ?>
        <?php if ($due !== ''): ?><div>Scadenza<?= ($document['status'] ?? '') === 'DRAFT' ? ' prevista' : '' ?>: <?= $due ?></div><?php endif; ?>
        <?php if ($bank !== ''): ?><div>Banca: <?= $e($bank) ?></div><?php endif; ?>
        <?php if ($iban !== ''): ?><div>IBAN <?= $e($iban) ?></div><?php endif; ?>
    <?php endif; ?>
</td><td><table class="totals">
    <?php if ($vatSummary && abs($vatExcluded) > .005): ?><tr><td>Imponibile soggetto a IVA</td><td class="right"><?= $money($vatTaxable) ?></td></tr><tr><td>Non imponibile / esente / escluso</td><td class="right"><?= $money($vatExcluded) ?></td></tr><?php endif; ?>
    <tr><td>Totale operazioni</td><td class="right"><?= $money($document['taxable_total']) ?></td></tr>
    <tr><td>IVA</td><td class="right"><?= $money($document['vat_total']) ?></td></tr>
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
