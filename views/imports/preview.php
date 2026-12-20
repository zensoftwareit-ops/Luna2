<?php use Luna\Core\Csrf; use Luna\Core\View; ?>
<section class="page-intro compact"><div><span class="eyebrow">Importazioni · Lotto #<?= (int) $batch['id'] ?></span><h1>Controlla il lotto</h1><p><?= View::e($batch['original_filename']) ?> · <?= View::e(View::label($batch['status'])) ?></p></div></section>
<div class="page-actions">
    <a class="button" href="/imports">← Importazioni</a>
    <div>
        <?php if (in_array($batch['status'], ['READY','ERROR'], true)): ?>
            <form method="post" action="/imports/<?= (int) $batch['id'] ?>/commit" class="inline-form import-commit-form" data-busy-label="Importazione in corso. Attendi il risultato." data-confirm="Confermare l’importazione di questo lotto nel database operativo? Controlla prima le segnalazioni e la data di registrazione, se richiesta.">
                <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                <?php if ($batch['import_type'] === 'fatturapa'): ?>
                    <label class="import-registration-field">
                        <span>Data registrazione *</span>
                        <input type="date" name="registration_date" value="<?= View::e($proposedRegistrationDate) ?>" required>
                        <small>Determina prima nota, protocollo e periodo IVA.</small>
                    </label>
                <?php endif; ?>
                <button class="button primary">Conferma importazione</button>
                <span class="luna-form-status" role="status" data-form-status></span>
            </form>
        <?php elseif (in_array($batch['status'], ['COMPLETED','COMPLETED_WITH_ERRORS'], true)): ?>
            <?php if ($batch['import_type'] === 'fatturapa'): ?>
                <form method="post" action="/imports/<?= (int) $batch['id'] ?>/registration-date" class="inline-form import-commit-form" data-confirm="Applicare la nuova data a tutte le fatture del lotto e riallineare prima nota e IVA?">
                    <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                    <label class="import-registration-field">
                        <span>Nuova data dell’intero lotto *</span>
                        <input type="date" name="registration_date" value="<?= View::e($proposedRegistrationDate) ?>" required>
                        <small>Per date diverse, modifica le singole fatture.</small>
                    </label>
                    <button class="button primary">Correggi date lotto</button>
                </form>
                <?php if (str_ends_with(mb_strtolower((string) $batch['original_filename']), '.zip')): ?><form method="post" action="/imports/<?= (int) $batch['id'] ?>/sdi-metadata" class="inline-form" data-confirm="Recuperare ID e data di ricezione SdI dal report presente nel pacchetto originale? La contabilità non verrà modificata.">
                    <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                    <button class="button">Recupera dati SdI</button>
                </form><?php endif; ?>
            <?php endif; ?>
            <form method="post" action="/imports/<?= (int) $batch['id'] ?>/rollback" class="inline-form" data-confirm="<?= ($batch['import_type'] ?? '') === 'fatturapa' ? 'Eliminare tutte le fatture create dal lotto, incluse prima nota, IVA, scadenze e partite? L’operazione è atomica e non può essere annullata.' : 'Annullare tutti i record riconducibili a questo lotto?' ?>">
                <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                <button class="button danger">Annulla importazione</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<section class="metric-grid compact"><article class="metric"><span>Stato</span><strong class="small-text"><?= View::e(View::label($batch['status'])) ?></strong></article><article class="metric"><span>Tipo</span><strong class="small-text"><?= View::e(View::label($batch['import_type'])) ?></strong></article><article class="metric"><span>Righe</span><strong><?= (int) $batch['total_rows'] ?></strong></article><article class="metric"><span>Importate</span><strong><?= (int) $batch['imported_rows'] ?></strong></article><article class="metric <?= (int) $batch['error_rows'] > 0 ? 'danger' : '' ?>"><span>Errori</span><strong><?= (int) $batch['error_rows'] ?></strong></article></section>
<?php if ($batch['import_type'] === 'fatturapa'): ?><div class="alert alert-info"><strong>Data documento e data registrazione restano distinte.</strong> La data del documento è letta dall’XML; la data scelta sopra stabilisce il mese della prima nota e del registro IVA. Luna impedisce la registrazione in un periodo contabile o IVA già chiuso.</div><?php endif; ?>
<?php if ($batch['error_message']): ?><div class="alert alert-error"><?= View::e($batch['error_message']) ?></div><?php endif; ?>
<?php $fieldLabels = [
    'name' => 'Denominazione', 'business_name' => 'Ragione sociale', 'code' => 'Codice',
    'vat_number' => 'Partita IVA', 'tax_code' => 'Codice fiscale', 'email' => 'E-mail',
    'phone' => 'Telefono', 'address' => 'Indirizzo', 'city' => 'Comune',
    'postal_code' => 'CAP', 'province' => 'Provincia', 'country' => 'Paese',
    'description' => 'Descrizione', 'date' => 'Data', 'amount' => 'Importo',
    'account_code' => 'Codice conto', 'debit' => 'Dare', 'credit' => 'Avere',
    'document_number' => 'Numero documento', 'document_date' => 'Data documento',
    'sdi_id' => 'Identificativo SdI', 'sdi_received_at' => 'Data e ora ricezione SdI',
    'due_date' => 'Scadenza', 'taxable_amount' => 'Imponibile', 'vat_amount' => 'IVA',
    'payment_schedule_total' => 'Totale scadenze XML', 'payment_schedule_expected' => 'Netto da pagare/incassare',
    'payment_schedule_recalculated' => 'Ricalcolo scadenze necessario', 'payment_schedules' => 'Rate XML',
]; ?>
<section class="card table-wrap luna-table-region" tabindex="0" role="region" aria-label="Anteprima delle righe"><table>
    <thead><tr><th>Riga</th><th>Dati da importare</th><th>Stato</th><th>Segnalazioni</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td><?= (int) $row['source_row_number'] ?></td>
            <td class="import-preview-cell">
                <?php if (!empty($row['data']['payment_schedule_recalculated'])): ?>
                    <div class="alert alert-warning"><strong>Scadenze da riallineare.</strong> Le rate XML sono assenti o non quadrano con il netto del documento: alla conferma Luna2 creerà una scadenza coerente con totale e ritenuta.</div>
                <?php endif; ?>
                <dl class="import-field-list">
                <?php foreach ((array) $row['data'] as $key => $value): ?>
                    <div><dt><?= View::e($fieldLabels[$key] ?? ucfirst(str_replace('_', ' ', (string) $key))) ?></dt>
                        <dd><?php if (is_array($value) || is_object($value)): ?>
                            <details class="technical-details"><summary>Visualizza dettaglio</summary><pre class="json-preview"><?= View::e(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details>
                        <?php else: ?><?= View::e(is_bool($value) ? ($value ? 'Sì' : 'No') : ($value === null || $value === '' ? '—' : $value)) ?><?php endif; ?></dd>
                    </div>
                <?php endforeach; ?>
                </dl>
            </td>
            <td><span class="badge"><?= View::e(View::label($row['status'])) ?></span></td>
            <td class="<?= $row['status'] === 'ERROR' ? 'danger-text' : '' ?>"><?= View::e($row['error_message']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="4"><div class="table-empty"><strong>Nessuna riga disponibile</strong><small>Verifica il contenuto e il formato del file importato.</small></div></td></tr><?php endif; ?>
    </tbody>
</table></section>
