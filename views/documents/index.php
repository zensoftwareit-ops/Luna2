<?php
use Luna\Core\View;

$currentQuery = array_filter([
    'q' => $search, 'from' => $from, 'to' => $to, 'counterparty_id' => $counterpartyId,
    'status' => $documentStatus, 'sort' => $sort, 'direction' => $direction, 'per_page' => $perPage,
], static fn ($value): bool => $value !== '' && $value !== 0);
$url = static fn (array $changes = []): string => '/documents/' . rawurlencode($type) . '?' . http_build_query(array_replace($currentQuery, $changes));
$exportQuery = http_build_query(array_diff_key($currentQuery, ['per_page' => true]));
$headers = [
    'number' => 'Documento', 'counterparty_name' => 'Controparte', 'subject' => 'Oggetto',
    'document_date' => 'Data documento',
] + ($definition['code'] === 'PURCHASE_INVOICE' ? ['sdi_received_at' => 'Ricezione SdI'] : []) + [
    'due_date' => 'Scadenza', 'taxable_total' => 'Imponibile',
    'vat_total' => 'IVA', 'total' => 'Totale', 'balance_due' => 'Residuo', 'status' => 'Stato',
];
$lower = static fn (mixed $value): string => function_exists('mb_strtolower')
    ? mb_strtolower((string) $value, 'UTF-8')
    : strtolower((string) $value);
$newArticle = preg_match('/^(fattura|nota)\b/i', $definition['singular']) ? 'Nuova' : 'Nuovo';
$appliedFilters = array_filter([
    'Ricerca' => $search, 'Dal' => $from !== '' ? View::date($from) : '',
    'Al' => $to !== '' ? View::date($to) : '', 'Stato' => $documentStatus !== '' ? View::label($documentStatus) : '',
]);
foreach ($counterparties as $party) {
    if ($counterpartyId === (int) $party['id']) { $appliedFilters['Controparte'] = $party['business_name']; break; }
}
?>
<section class="page-intro compact">
    <div><span class="eyebrow">Documenti</span><h1><?= View::e($definition['title']) ?></h1><p><?= number_format($total, 0, ',', '.') ?> documenti corrispondenti ai filtri</p></div>
    <a class="button primary" href="/documents/<?= View::e($type) ?>/create"><?= View::icon('plus') ?> <?= $newArticle ?> <?= View::e($lower($definition['singular'])) ?></a>
</section>

<section class="filter-toolbar-card">
    <div class="filter-toolbar-head">
        <div><span class="section-kicker">Ricerca avanzata</span><strong>Filtra <?= View::e($lower($definition['title'])) ?></strong></div>
        <details class="luna-export"><summary class="button ghost"><?= View::icon('download') ?> Esporta risultati</summary><nav aria-label="Formati di esportazione"><a class="button ghost" href="/documents/<?= View::e($type) ?>/export/pdf?<?= View::e($exportQuery) ?>">PDF</a><a class="button ghost" href="/documents/<?= View::e($type) ?>/export/xlsx?<?= View::e($exportQuery) ?>">XLSX</a><a class="button ghost" href="/documents/<?= View::e($type) ?>/export/csv?<?= View::e($exportQuery) ?>">CSV</a></nav></details>
    </div>
    <form method="get" class="document-filter-grid">
        <label class="field filter-search-field"><span>Testo</span><span class="search-control"><?= View::icon('search') ?><input type="search" name="q" value="<?= View::e($search) ?>" placeholder="Numero, controparte o oggetto…" autocomplete="off"></span></label>
        <label class="field"><span>Dal</span><input type="date" name="from" value="<?= View::e($from) ?>"></label>
        <label class="field"><span>Al</span><input type="date" name="to" value="<?= View::e($to) ?>"></label>
        <label class="field"><span><?= $definition['counterparty'] === 'customer' ? 'Cliente' : 'Fornitore' ?></span><select name="counterparty_id"><option value="">Tutti</option><?php foreach ($counterparties as $party): ?><option value="<?= (int) $party['id'] ?>" <?= $counterpartyId === (int) $party['id'] ? 'selected' : '' ?>><?= View::e(trim((string) $party['code'] . ' · ' . (string) $party['business_name'], ' ·')) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Stato</span><select name="status"><option value="">Tutti</option><?php foreach (['DRAFT','SENT','ACCEPTED','REJECTED','CONFIRMED','IN_PROGRESS','FULFILLED','ISSUED','RECEIVED','PARTIALLY_PAID','PAID','OVERDUE','CANCELLED','HISTORICAL'] as $value): ?><option value="<?= $value ?>" <?= $documentStatus === $value ? 'selected' : '' ?>><?= View::e(View::label($value)) ?></option><?php endforeach; ?></select></label>
        <div class="filter-submit-actions"><button class="button primary">Applica filtri</button><a class="button ghost" href="/documents/<?= View::e($type) ?>">Azzera</a></div>
    </form>
    <div class="luna-filter-summary"><strong><?= $appliedFilters ? 'Filtri applicati' : 'Nessun filtro applicato' ?></strong>
        <?php foreach ($appliedFilters as $label => $value): ?><span class="luna-step"><?= View::e($label . ': ' . $value) ?></span><?php endforeach; ?>
        <span class="luna-note">L’esportazione include i risultati di tutte le pagine.</span>
    </div>
</section>

<section class="card data-card">
    <div class="table-wrap luna-table-region" tabindex="0" role="region" aria-label="Elenco <?= View::e($lower($definition['title'])) ?>"><table class="server-table"><thead><tr>
        <?php foreach ($headers as $column => $label): $nextDirection = $sort === $column && $direction === 'ASC' ? 'DESC' : 'ASC'; ?>
            <th scope="col" <?= $sort === $column ? 'aria-sort="' . ($direction === 'ASC' ? 'ascending' : 'descending') . '"' : '' ?> class="<?= in_array($column, ['taxable_total','vat_total','total','balance_due'], true) ? 'numeric' : '' ?>"><a class="sort-link<?= $sort === $column ? ' active' : '' ?>" href="<?= View::e($url(['sort' => $column, 'direction' => $nextDirection, 'page' => 1])) ?>"><?= View::e($label) ?><?php if ($sort === $column): ?><span aria-hidden="true"><?= $direction === 'ASC' ? '↑' : '↓' ?></span><?php endif; ?></a></th>
        <?php endforeach; ?>
        <?php if ($showSdi): ?><th scope="col">Trasmissione SdI</th><?php endif; ?>
    </tr></thead><tbody>
    <?php $showInvoiceKind = in_array($definition['code'], ['SALES_INVOICE','PURCHASE_INVOICE','CREDIT_NOTE'], true); ?>
    <?php foreach ($documents as $document): $creditNote = (string) $document['document_type'] === 'CREDIT_NOTE' || in_array(strtoupper((string) ($document['fatturapa_type'] ?? '')), ['TD04','TD08'], true); ?><tr class="clickable-row" data-href="/documents/<?= View::e($type) ?>/<?= (int) $document['id'] ?>"><td class="primary-cell"><a href="/documents/<?= View::e($type) ?>/<?= (int) $document['id'] ?>"><?= View::e($document['number']) ?></a><?php if ($showInvoiceKind): ?><small><span class="badge <?= $creditNote ? 'status-reversed' : '' ?>"><?= $creditNote ? 'Nota di credito' : 'Fattura' ?></span></small><?php endif; ?></td><td><?= View::e($document['counterparty_name']) ?></td><td><?= View::e($document['subject'] ?: '—') ?></td><td><?= View::date($document['document_date']) ?></td><?php if ($definition['code'] === 'PURCHASE_INVOICE'): ?><td><?= View::date($document['sdi_received_at'] ?? null) ?></td><?php endif; ?><td><?= View::date($document['due_date']) ?></td><td class="numeric"><?= View::money($document['taxable_total']) ?></td><td class="numeric"><?= View::money($document['vat_total']) ?></td><td class="numeric"><strong><?= View::money($document['total']) ?></strong></td><td class="numeric"><?= View::money($document['balance_due']) ?></td><td><span class="badge status-<?= View::e(strtolower($document['status'])) ?>"><?= View::e(View::label($document['status'])) ?></span></td>
        <?php if ($showSdi): ?>
            <?php $transmission = $sdiTransmissions[(int) $document['id']] ?? null; ?>
            <td class="sdi-list-cell"><?php require __DIR__ . '/sdi-list-action.php'; ?></td>
        <?php endif; ?>
    </tr><?php endforeach; ?>
    <?php if (!$documents): ?><tr><td colspan="<?= count($headers) + (int) $showSdi ?>"><div class="table-empty"><span><?= View::icon('receipt') ?></span><strong>Nessun documento</strong><small>Modifica i filtri o crea il primo documento.</small></div></td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<?php if ($pages > 1 || $total > 25): ?>
<nav class="pagination" aria-label="Paginazione documenti">
    <span>Pagina <?= $page ?> di <?= $pages ?> · <?= number_format($total, 0, ',', '.') ?> record</span>
    <div><a class="button ghost compact-button<?= $page <= 1 ? ' disabled' : '' ?>" <?= $page > 1 ? 'href="' . View::e($url(['page' => $page - 1])) . '"' : 'aria-disabled="true"' ?>>Precedente</a><a class="button ghost compact-button<?= $page >= $pages ? ' disabled' : '' ?>" <?= $page < $pages ? 'href="' . View::e($url(['page' => $page + 1])) . '"' : 'aria-disabled="true"' ?>>Successiva</a></div>
    <form method="get" class="luna-pagination-form"><?php foreach ($currentQuery as $key => $value): if ($key === 'per_page') continue; ?><input type="hidden" name="<?= View::e($key) ?>" value="<?= View::e($value) ?>"><?php endforeach; ?><label>Righe per pagina <select name="per_page"><?php foreach ([25,50,100,250] as $size): ?><option value="<?= $size ?>" <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option><?php endforeach; ?></select></label><button class="button ghost compact-button" type="submit">Aggiorna</button></form>
</nav>
<?php endif; ?>
