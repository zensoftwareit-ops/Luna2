<?php use Luna\Core\Csrf;use Luna\Core\View;$token=View::e(Csrf::token());?>
<div class="page-intro"><div><span class="eyebrow">Comunicazioni</span><h1>Comunicazioni e-mail</h1><p>Invia documenti via e-mail e consulta lo stato degli invii, le aperture e i clic rilevati.</p></div><form method="post" action="/operations/communications/process"><input type="hidden" name="_token" value="<?= $token ?>"><button class="button">Elabora coda ora</button></form></div>
<div class="two-columns"><section class="card form-card"><div class="card-header"><h2>Invio documento</h2></div><form method="post" action="/operations/communications/queue" class="form-grid"><input type="hidden" name="_token" value="<?= $token ?>"><label class="field">Documento<select name="document_id"><option value="">Nessuno</option><?php foreach($documents as $d):?><option value="<?= (int)$d['id'] ?>"><?= View::e($d['number'].' · '.$d['counterparty_name']) ?></option><?php endforeach;?></select></label><label class="field">Destinatario<input type="email" name="recipient" required></label><label class="field">Oggetto<input name="subject" required></label><label class="field full-width">Messaggio HTML<textarea name="html_body" rows="7" required></textarea></label><div class="form-actions full-width"><button class="button primary">Programma invio</button></div></form></section>
<?php if ($canManageSmtp): ?>
<section class="card form-card">
    <div class="card-header"><div><h2>Configurazione e-mail</h2><p>Le impostazioni valgono per l’azienda selezionata.</p></div></div>
    <form method="post" action="/operations/communications/settings" class="form-grid">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <label class="field">Trasporto<select name="transport">
            <?php foreach (['DISABLED' => 'Disattivato', 'SMTP' => 'Server SMTP', 'SENDMAIL' => 'Sendmail'] as $value => $label): ?>
                <option value="<?= $value ?>" <?= ($settings['transport'] ?? 'DISABLED') === $value ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select></label>
        <label class="field">Host SMTP<input name="host" value="<?= View::e($settings['host'] ?? '') ?>" placeholder="smtp.example.com"></label>
        <label class="field">Porta<input type="number" name="port" min="1" max="65535" value="<?= (int) ($settings['port'] ?? 587) ?>" required></label>
        <label class="field">Cifratura<select name="encryption">
            <?php foreach (['SMTPS' => 'SSL/TLS implicito (SMTPS, normalmente 465)', 'TLS' => 'STARTTLS (normalmente 587)', 'NONE' => 'Nessuna cifratura (normalmente 25)'] as $value => $label): ?>
                <option value="<?= $value ?>" <?= ($settings['encryption'] ?? 'TLS') === $value ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach; ?>
        </select><small>Imposta anche la porta indicata dal provider. Senza cifratura, usa solo server o reti fidati.</small></label>
        <label class="field">Username<input name="username" value="<?= View::e($settings['username'] ?? '') ?>"></label>
        <?php $reference = (string) ($settings['secret_reference'] ?? ''); ?>
        <label class="field">Riferimento password
            <input name="secret_reference" value="<?= View::e(preg_match('/\AENV:[A-Z][A-Z0-9_]{1,100}\z/', $reference) ? $reference : '') ?>" placeholder="ENV:LUNA_SMTP_PASSWORD">
            <small>Inserisci solo il riferimento alla variabile; la password resta nel file .env o nell’ambiente PHP.</small>
        </label>
        <label class="field">Mittente<input type="email" name="from_email" value="<?= View::e($settings['from_email'] ?? '') ?>"></label>
        <label class="field">Nome mittente<input name="from_name" value="<?= View::e($settings['from_name'] ?? '') ?>"></label>
        <label class="field">Indirizzo per le risposte<input type="email" name="reply_to" value="<?= View::e($settings['reply_to'] ?? '') ?>"></label>
        <label class="field">Base tracking HTTPS<input type="url" name="tracking_base_url" value="<?= View::e($settings['tracking_base_url'] ?? '') ?>"></label>
        <label class="checkbox-field"><input type="checkbox" name="tracking_enabled" value="1" <?= !empty($settings['tracking_enabled']) ? 'checked' : '' ?>><span>Tracking attivo</span></label>
        <input type="hidden" name="max_attempts" value="<?= (int) ($settings['max_attempts'] ?? 5) ?>">
        <div class="form-actions full-width"><button class="button primary">Salva configurazione</button></div>
    </form>
    <?php if (($settings['transport'] ?? '') === 'SMTP'): ?>
    <form method="post" action="/operations/communications/smtp-test" class="form-grid" data-busy-label="Invio di prova in corso…">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <div class="full-width"><h3>Prova connessione SMTP</h3><p>Usa la configurazione già salvata. Il messaggio viene inviato subito, senza allegati, tracciamento o cron.</p></div>
        <label class="field">Destinatario della prova<input type="email" name="recipient" required></label>
        <div class="form-actions"><button class="button" type="submit">Invia e-mail di prova</button></div>
        <span class="luna-form-status" role="status" data-form-status></span>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>
</div>
<section class="card"><div class="card-header"><h2>Storico invii</h2></div><div class="table-wrap"><table><thead><tr><th>Data</th><th>Documento</th><th>Destinatario</th><th>Oggetto</th><th>Stato</th><th>Tentativi</th><th>Aperture</th><th>Click</th><th>Errore</th></tr></thead><tbody><?php foreach($messages as $m):?><tr><td><?= View::date($m['created_at']) ?></td><td><?= View::e($m['document_number']??'—') ?></td><td><?= View::e($m['recipient']) ?></td><td class="primary-cell"><?= View::e($m['subject']) ?></td><td><span class="badge status-<?= strtolower($m['status']) ?>"><?= View::e(View::label($m['status'])) ?></span></td><td><?= (int)$m['attempts'] ?></td><td><?= (int)$m['opens'] ?></td><td><?= (int)$m['clicks'] ?></td><td title="<?= View::e($m['error_message']??'') ?>"><?= View::e(mb_substr((string)($m['error_message']??''),0,60)) ?></td></tr><?php endforeach;?><?php if (!$messages): ?><tr><td colspan="9"><div class="table-empty"><strong>Nessun elemento da visualizzare</strong><small>I dati saranno disponibili dopo la prima registrazione o sincronizzazione.</small></div></td></tr><?php endif; ?></tbody></table></div></section>
