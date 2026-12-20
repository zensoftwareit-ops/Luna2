<?php
use Luna\Core\Csrf;
use Luna\Core\View;
?>
<section class="page-intro compact">
    <div><span class="eyebrow">Area operativa</span><h1>Importazioni e fatture passive</h1><p>Scegli se caricare un file o ricevere le fatture dal canale collegato.</p></div>
    <a class="button ghost" href="/help/guide#importazioni"><?= View::icon('help') ?> Guida alle importazioni</a>
</section>
<div class="luna-workflow">
    <div class="luna-import-methods">
        <section class="card form-card" aria-labelledby="file-import-title">
            <span class="luna-step">Da file</span><h2 id="file-import-title">Carica e controlla i dati</h2>
            <p class="luna-note">Prima carichi il file, poi verifichi il lotto. I dati operativi non cambiano fino alla conferma.</p>
            <form method="post" action="/imports/upload" enctype="multipart/form-data" class="form-grid" data-busy-label="Analisi del file in corso. Attendi l’anteprima.">
                <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                <label class="field"><span>Tipo dati *</span><select name="import_type" required>
                    <option value="datev_koinos">Originali DATEV Koinos — acquisizione guidata</option>
                    <option value="customers">Clienti</option><option value="suppliers">Fornitori</option>
                    <option value="chart_of_accounts">Piano dei conti</option><option value="vat_codes">Articoli IVA — catalogo DATEV XLS/XLSX</option>
                    <option value="journal_entries">Prima nota / movimenti</option><option value="open_items">Partite aperte / scadenzario</option>
                    <option value="payments">Pagamenti e incassi storici</option><option value="vat_movements">Registri IVA storici — CSV analitico DATEV</option>
                    <option value="fixed_assets">Cespiti</option><option value="bank_transactions">Movimenti bancari</option><option value="fatturapa">Fatture XML FatturaPA</option>
                </select></label>
                <label class="field"><span>File *</span><input type="file" name="import_file" accept=".csv,.txt,.xls,.xlsx,.xml,.p7m,.zip,.pdf" required aria-describedby="formats-import"><small id="formats-import">CSV, TXT, XLS, XLSX, XML, P7M, ZIP o PDF, secondo il tipo di dati.</small></label>
                <div><button class="button primary" type="submit">Carica e analizza</button><span class="luna-form-status" role="status" data-form-status></span></div>
            </form>
            <details class="luna-import-help"><summary>Quale opzione usare per DATEV?</summary><p class="luna-note">«Articoli IVA» conserva ambito, regime, territorialità, reverse charge, split payment e natura FE; la percentuale indetraibile viene convertita in detraibilità. «Originali DATEV Koinos» acquisisce stampe e archivi a fini probatori. Esegui prima un backup e un collaudo su una copia.</p></details>
        </section>
        <section class="card form-card" aria-labelledby="sdi-import-title">
            <span class="luna-step">Canale collegato</span><h2 id="sdi-import-title">Fatture passive da SdI</h2>
            <p class="luna-note">Luna interroga il servizio collegato. Per un file scaricato dal tuo fornitore usa invece «Fatture XML FatturaPA» nella scheda da file.</p>
            <form method="post" action="/imports/einvoice/pull" data-busy-label="Verifica delle nuove fatture in corso.">
                <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
                <button class="button ghost" type="submit">Ricevi nuove fatture</button><span class="luna-form-status" role="status" data-form-status></span>
            </form>
        </section>
    </div>
    <section aria-labelledby="luna-import-batches">
        <header class="luna-table-title"><h2 id="luna-import-batches">Lotti recenti</h2><p class="luna-note">Apri un lotto per controllare i dati, le righe importate e gli errori.</p></header>
        <div class="card table-wrap luna-table-region" tabindex="0" role="region" aria-labelledby="luna-import-batches">
            <table><thead><tr><?php foreach (['Lotto','Data','File','Tipo','Stato','Righe','Importate','Errori'] as $label): ?><th scope="col"><?= View::e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody><?php foreach ($batches as $batch): ?>
                    <tr><td><a href="/imports/<?= (int) $batch['id'] ?>" aria-label="Apri lotto <?= (int) $batch['id'] ?>">#<?= (int) $batch['id'] ?></a></td><td><?= View::date($batch['created_at']) ?></td>
                        <td><?= View::e($batch['original_filename']) ?></td><td><?= View::e($batch['import_type'] === 'datev_koinos' ? 'Originali Koinos' : View::label($batch['import_type'])) ?></td>
                        <td><span class="badge status-<?= View::e(strtolower((string) $batch['status'])) ?>"><?= View::e(View::label($batch['status'])) ?></span></td>
                        <td><?= (int) $batch['total_rows'] ?></td><td><?= (int) $batch['imported_rows'] ?></td><td><?= (int) $batch['error_rows'] ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$batches): ?><tr><td colspan="8"><div class="table-empty"><strong>Nessun lotto da mostrare</strong><small>Carica un file per preparare la prima anteprima.</small></div></td></tr><?php endif; ?></tbody>
            </table>
        </div>
    </section>
</div>
