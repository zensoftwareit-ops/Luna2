<?php
use Luna\Core\Csrf;
use Luna\Core\View;
use Luna\Service\FleetService;
use Luna\Service\VehicleOcr;
$url = '/operations/vehicles/' . (int) $vehicle['id'];
$token = View::e(Csrf::token());
$canOperate = $canWrite && !$vehicle['archived'];
$today = date('Y-m-d');
?>
<div class="fleet-view">
<section class="page-intro compact">
    <div><a href="/operations/vehicles">← Anagrafica veicoli</a><h1><?= View::e($vehicle['plate']) ?> · <?= View::e($vehicle['make'] . ' ' . $vehicle['model']) ?></h1>
    <p><?= $vehicle['archived'] ? 'Archiviato' : 'Attivo' ?> · Telaio <?= View::e($vehicle['vin'] ?? '—') ?> · <?= View::e($vehicle['odometer_km'] ?? '—') ?> km · Immatricolazione <?= View::date($vehicle['registration_date']) ?></p></div>
</section>
<?php if ($canWrite): ?>
<details class="card fleet-disclosure">
    <summary><strong>Modifica anagrafica</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <input type="hidden" name="revision" value="<?= (int) $vehicle['revision'] ?>">
        <?php $item = $vehicle; require __DIR__ . '/vehicle-fields.php'; ?>
        <label><input type="checkbox" name="archived" value="1" <?= $vehicle['archived'] ? 'checked' : '' ?>> Archiviato (mantieni storico e documenti)</label>
        <div class="form-actions"><button class="button primary">Salva scheda</button></div>
    </form>
</details>
<?php endif; ?>
<?php require __DIR__.'/fleet-vehicle-panel.php'; ?>

<section class="card data-card">
    <div class="card-header"><div><h2>Documenti</h2><p>PDF, JPEG e PNG, fino a 5 MB per file e 25 documenti per veicolo.</p></div></div>
    <?php if (!$documents): ?><p class="empty-state">Nessun documento archiviato.</p><?php endif; ?>
    <?php if ($documents): ?><div class="table-wrap"><table><thead><tr><th>Documento</th><th>Caricato il</th><th>Azioni</th></tr></thead><tbody>
    <?php foreach ($documents as $doc): ?><tr><td><?= View::e($doc['title']) ?></td><td><?= View::date($doc['created_at']) ?></td>
        <td><?php if ($canExport): ?><a href="<?= $url ?>/documents/<?= (int) $doc['id'] ?>/download">Scarica</a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <?php if ($canOperate): ?><form class="modern-form setup-form" method="post" enctype="multipart/form-data" action="<?= $url ?>/documents">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid"><label class="field"><span>Titolo</span><input name="title" maxlength="120" required></label>
        <label class="field"><span>File</span><input name="document" type="file" accept="application/pdf,image/jpeg,image/png" required></label></div>
        <div class="form-actions"><button class="button primary">Carica documento</button></div>
    </form><?php endif; ?>
</section>

<section class="card data-card">
    <div class="card-header"><div><h2>Revisione carta di circolazione</h2><p>L’OCR propone i campi: confrontali con l’originale. Le letture mancanti o incerte non vengono applicate automaticamente.</p></div></div>
    <?php if ($canOperate && $documents && $canLocalOcr): ?>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>/ocr-local">
            <input type="hidden" name="_token" value="<?= $token ?>">
            <label class="field"><span>Documento per OCR locale</span><select name="document_id" required>
                <?php foreach($documents as $doc): ?><option value="<?= (int)$doc['id'] ?>"><?= View::e($doc['title']) ?></option><?php endforeach; ?>
            </select></label><button class="button primary">Analizza in locale</button>
        </form>
    <?php elseif(!$canLocalOcr): ?><p>OCR locale non configurato. Puoi inserire i dati a mano o incollare il testo estratto esternamente.</p><?php endif; ?>
    <?php if ($canOperate && $documents): ?><details class="fleet-disclosure"><summary><strong>Importa testo OCR</strong></summary>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>/ocr">
            <input type="hidden" name="_token" value="<?= $token ?>">
            <label class="field"><span>Documento di riferimento</span><select name="document_id" required>
                <?php foreach ($documents as $doc): ?><option value="<?= (int) $doc['id'] ?>"><?= View::e($doc['title']) ?></option><?php endforeach; ?>
            </select></label>
            <label class="field"><span>Testo OCR esterno. Una riga per campo, anche con codici standard (A), (B), (D.1), (D.3), (E), (P.1), (P.2), (P.3), (S.1).</span>
            <textarea name="ocr_text" maxlength="16000" rows="5" required placeholder="TARGA: AB123CD"></textarea></label>
            <div class="form-actions"><button class="button ghost">Crea proposta OCR</button></div>
        </form></details>
    <?php endif; ?>
    <?php foreach ($reviews as $review): ?>
        <?php
        $pending = $review['status'] === 'PENDING';
        $status = ['PENDING' => 'Da verificare', 'APPLIED' => 'Applicata', 'DISCARDED' => 'Scartata'][$review['status']] ?? 'Sconosciuto';
        $stale = (int) $vehicle['revision'] !== (int) $review['base_revision'];
        ?>
        <details class="fleet-disclosure">
            <summary><strong><?= View::e($status . ' · ' . $review['document_title']) ?></strong> · <?= View::date($review['created_at']) ?></summary>
            <?php $snapshot = FleetService::decode($review['proposed_json']); $proposed = array_intersect_key($snapshot,VehicleOcr::FIELDS); ?>
            <p>Estratto: <?= View::e(implode(' · ', array_map(static fn ($field, $value) => VehicleOcr::FIELDS[$field] . ': ' . $value, array_keys($proposed), $proposed))) ?></p>
            <?php if(!empty($snapshot['_warnings']) && $pending): ?>
                <ul class="alert alert-warning"><?php foreach($snapshot['_warnings'] as $key=>$warning): ?><li><?= View::e((VehicleOcr::FIELDS[$key]??$key).': '.$warning) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($review['reviewed_at']): ?><p>Revisione registrata il <?= View::date($review['reviewed_at']) ?>.</p><?php endif; ?>
            <?php if ($pending && $canWrite): ?>
                <?php if ($stale): ?><p>La scheda è cambiata: scarta questa proposta e creane una nuova.</p><?php endif; ?>
                <form class="modern-form setup-form" method="post" action="<?= $url ?>/ocr/<?= (int) $review['id'] ?>">
                    <input type="hidden" name="_token" value="<?= $token ?>">
                    <?php if ($canOperate && !$stale): ?>
                        <?php $item = $proposed + $vehicle; $ocrFields = true; require __DIR__ . '/vehicle-fields.php'; unset($ocrFields); ?>
                        <div class="form-grid"><?php foreach(array_intersect_key(FleetService::REGISTRY,VehicleOcr::FIELDS) as $key=>$name): ?>
                            <label class="field"><span><?= View::e($name) ?></span>
                            <input name="registry[<?= $key ?>]" value="<?= View::e($proposed[$key]??$profile['registry'][$key]??'') ?>" maxlength="120"></label>
                        <?php endforeach; ?></div>
                        <button class="button primary" name="decision" value="apply">Applica dati corretti</button>
                    <?php endif; ?>
                    <button class="button ghost" name="decision" value="discard" formnovalidate>Scarta</button>
                </form>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>

<section class="card data-card">
    <div class="card-header"><div><h2>Attività registrate con la scheda precedente</h2><p>Le scadenze esistenti restano consultabili e completabili. Per nuovi rinnovi usa lo scadenziario veicolo.</p></div></div>
    <?php if (!$tasks): ?><p class="empty-state">Nessuna attività pianificata.</p><?php endif; ?>
    <?php foreach ($tasks as $task): ?>
        <?php
        $due = $task['due_date'] <= $today || ($task['due_km'] !== null && $vehicle['odometer_km'] !== null && (int) $task['due_km'] <= (int) $vehicle['odometer_km']);
        $state = $task['completed_date'] ? 'Completata' : ($due ? 'In scadenza' : 'Pianificata');
        ?>
        <details class="fleet-disclosure"><summary><strong><?= View::e($task['title']) ?></strong> · <?= $task['kind'] === 'MAINTENANCE' ? 'Manutenzione' : 'Scadenza' ?> · <?= View::e($state) ?></summary>
            <p>Entro <?= View::date($task['due_date']) ?><?= $task['due_km'] !== null ? ' · ' . (int) $task['due_km'] . ' km' : '' ?>. <?= View::e($task['notes'] ?? '') ?></p>
            <?php if ($task['completed_date']): ?><p>Completata il <?= View::date($task['completed_date']) ?>. <?= View::e($task['completion_notes'] ?? '') ?></p>
            <?php elseif ($canOperate): ?>
                <form class="modern-form setup-form" method="post" action="<?= $url ?>/tasks/<?= (int) $task['id'] ?>/complete">
                    <input type="hidden" name="_token" value="<?= $token ?>">
                    <div class="form-grid"><label class="field"><span>Data di completamento</span><input name="completed_date" type="date" value="<?= $today ?>" max="<?= $today ?>" required></label>
                    <label class="field"><span>Esito / intervento eseguito</span><input name="completion_notes" maxlength="1000"></label></div>
                    <button class="button ghost">Registra completamento</button>
                </form>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
    <?php if ($canOperate): ?><details class="fleet-disclosure"><summary><strong>Pianifica attività</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>/tasks">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid">
            <label class="field"><span>Tipo</span><select name="kind"><option value="DEADLINE">Scadenza</option><option value="MAINTENANCE">Manutenzione</option></select></label>
            <label class="field"><span>Titolo</span><input name="title" maxlength="120" required></label>
            <label class="field"><span>Scadenza</span><input type="date" name="due_date" required></label>
            <label class="field"><span>Soglia chilometrica (facoltativa)</span><input name="due_km" inputmode="numeric" maxlength="8"></label>
            <label class="field full-width"><span>Note</span><textarea name="notes" maxlength="1000"></textarea></label>
        </div><button class="button primary">Pianifica</button>
    </form></details><?php endif; ?>
</section>

<?php if ($rentals !== null): ?>
<section class="card data-card">
    <div class="card-header"><div><h2>Noleggio</h2><p>Collega esplicitamente un contratto esistente. Nessun dato del contratto viene riscritto.</p></div><a class="button ghost" href="/operations/rental">Apri Noleggio e ticket</a></div>
    <?php if (!$rentals['linked']): ?><p class="empty-state">Nessun contratto collegato.</p><?php endif; ?>
    <ul><?php foreach ($rentals['linked'] as $entry): ?><li><?= View::e($entry['contract_number']) ?> · Targa contrattuale <?= View::e($entry['vehicle_plate'] ?? '—') ?> · <?= View::e(View::label($entry['status'])) ?></li><?php endforeach; ?></ul>
    <?php if ($canOperate && $canLinkRental): ?>
        <form class="list-toolbar search-form" method="get" action="<?= $url ?>"><label>Filtra contratti da collegare <input name="contract" value="<?= View::e($contract) ?>"></label><button class="button ghost">Filtra</button></form>
        <?php if ($rentals['available']): ?>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>/rental-links" data-confirm="Collegare il contratto selezionato a questo veicolo?">
            <input type="hidden" name="_token" value="<?= $token ?>">
            <label class="field"><span>Contratto (fino a 50 risultati)</span><select name="contract_id" required><option value="">Seleziona un contratto</option>
                <?php foreach ($rentals['available'] as $entry): ?><option value="<?= (int) $entry['id'] ?>"><?= View::e($entry['contract_number'] . ' · ' . ($entry['vehicle_plate'] ?? 'senza targa')) ?></option><?php endforeach; ?>
            </select></label><button class="button primary">Collega contratto</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
