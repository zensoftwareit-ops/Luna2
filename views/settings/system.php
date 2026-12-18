<?php use Luna\Core\View; ?>
<section class="page-intro compact">
    <div><span class="eyebrow">Diagnostica</span><h1>Stato del sistema</h1><p>Controllo di database, runtime PHP e directory applicative.</p></div>
    <div class="inline-actions"><a class="button ghost" href="/settings/company"><?= View::icon('briefcase') ?> Aziende e utenti</a><a class="button ghost" href="/settings/modules"><?= View::icon('settings') ?> Gestione moduli</a></div>
</section>

<div class="health-summary <?= $migrations['pending'] === [] ? 'healthy' : 'attention' ?>">
    <span><?= View::icon($migrations['pending'] === [] ? 'check' : 'alert') ?></span>
    <div><strong><?= $migrations['pending'] === [] ? 'Sistema aggiornato' : 'Aggiornamento database richiesto' ?></strong><p><?= $migrations['pending'] === [] ? 'Tutte le migrazioni risultano applicate.' : count($migrations['pending']) . ' migrazioni non risultano applicate.' ?></p></div>
</div>

<div class="settings-grid">
    <section class="card settings-card">
        <div class="card-header"><div><span class="section-kicker">Installazione</span><h2>Identità tecnica</h2></div></div>
        <div class="check-list compact-list">
            <div><span>Instance ID</span><small><code><?= View::e($identity['instance_id'] ?? 'Da generare con migrate') ?></code></small></div>
            <div><span>Dominio associato</span><small><?= View::e($identity['canonical_domain'] ?? 'Non configurato') ?></small></div>
            <div><span>Stato</span><small><?= View::e($identity['state'] ?? 'Non disponibile') ?></small></div>
        </div>
        <div class="settings-help"><strong>Diagnostica CLI</strong><p><code>bin/luna instance:status</code> consulta l’identità senza modificarla.</p></div>
    </section>
    <section class="card settings-card"><div class="card-header"><div><span class="section-kicker">Database</span><h2>Migrazioni</h2></div><span class="score"><?= count($migrations['applied']) ?>/<?= count($migrations['available']) ?></span></div><div class="check-list"><?php foreach ($migrations['available'] as $migration): ?><div><span class="check-dot <?= in_array($migration, $migrations['applied'], true) ? 'ok' : 'missing' ?>"><?= View::icon(in_array($migration, $migrations['applied'], true) ? 'check' : 'alert') ?></span><code><?= View::e($migration) ?></code><small><?= in_array($migration, $migrations['applied'], true) ? 'Applicata' : 'Da applicare' ?></small></div><?php endforeach; ?></div><?php if ($migrations['pending'] !== []): ?><div class="settings-help"><strong>Come completare da Plesk</strong><p>Apri l’attività PHP temporanea con script <code>bin/luna</code>, usa l’argomento <code>migrate</code> e premi “Esegui ora”.</p></div><?php endif; ?></section>
    <section class="card settings-card"><div class="card-header"><div><span class="section-kicker">Runtime</span><h2>PHP <?= View::e($runtime['php']) ?></h2></div></div><div class="check-list compact-list"><?php foreach ($runtime['extensions'] as $extension => $loaded): ?><div><span class="check-dot <?= $loaded ? 'ok' : 'missing' ?>"><?= View::icon($loaded ? 'check' : 'alert') ?></span><code><?= View::e($extension) ?></code><small><?= $loaded ? 'Disponibile' : 'Mancante' ?></small></div><?php endforeach; ?></div></section>
    <section class="card settings-card"><div class="card-header"><div><span class="section-kicker">Filesystem</span><h2>Directory scrivibili</h2></div></div><div class="check-list compact-list"><?php foreach ($runtime['directories'] as $directory => $writable): ?><div><span class="check-dot <?= $writable ? 'ok' : 'missing' ?>"><?= View::icon($writable ? 'check' : 'alert') ?></span><code>storage/<?= View::e($directory) ?></code><small><?= $writable ? 'Scrivibile' : 'Permessi da correggere' ?></small></div><?php endforeach; ?></div></section>
    <section class="card settings-card"><div class="card-header"><div><span class="section-kicker">Moduli</span><h2>Tabelle richieste</h2></div></div><div class="check-list compact-list"><?php foreach ($tables as $key => $status): ?><div><span class="check-dot <?= $status['ready'] ? 'ok' : 'missing' ?>"><?= View::icon($status['ready'] ? 'check' : 'alert') ?></span><span><?= View::e($config['features'][$key]['label'] ?? $key) ?></span><small><?= $status['ready'] ? 'Pronto' : count($status['missing']) . ' mancanti' ?></small></div><?php endforeach; ?></div></section>
</div>

<section class="card settings-card system-danger-zone">
    <div class="card-header">
        <div><span class="section-kicker danger-text">Operazione irreversibile</span><h2>Azzeramento dei dati Luna2</h2><p>Elimina i dati operativi, contabili, fiscali, documentali e i file generati. Restano identità installazione, storico delle migrazioni e superuser.</p></div>
        <?= View::icon('alert') ?>
    </div>
    <div class="alert alert-error"><?= View::icon('alert') ?><span>Questo comando non ripristina un backup e non annulla un aggiornamento. Prima di procedere verifica un backup completo del database e della cartella <code>storage</code>. L’azzeramento non può essere annullato.</span></div>
    <form method="post" action="/settings/system/reset" class="form-grid" data-confirm="Confermi l’azzeramento dei dati Luna2? Questa operazione non può essere annullata.">
        <input type="hidden" name="_token" value="<?= View::e(\Luna\Core\Csrf::token()) ?>">
        <label class="field full-width"><span>Gestione aziende e utenti</span><select name="user_policy" required><option value="KEEP">Mantieni <?= (int) $resetCounts['organizations'] ?> aziende e <?= (int) $resetCounts['users'] ?> utenti; elimina tutti gli altri dati</option><option value="DELETE">Elimina aziende e utenti; conserva soltanto il superuser</option></select><small>Con “Mantieni”, restano soltanto le anagrafiche azienda e le credenziali utente; preferenze, moduli e dati operativi vengono azzerati.</small></label>
        <label class="field"><span>Password corrente del superuser</span><input type="password" name="current_password" autocomplete="current-password" required></label>
        <label class="field"><span>Digita esattamente RESET LUNA2</span><input name="confirmation" autocomplete="off" pattern="RESET LUNA2" required></label>
        <label class="field checkbox-field full-width"><input type="checkbox" name="backup_confirmed" value="1" required><span>Confermo di avere un backup recente e verificato del database e della cartella storage.</span></label>
        <div class="form-actions full-width"><button class="button danger" type="submit"><?= View::icon('alert') ?> Azzera i dati Luna2</button></div>
    </form>
</section>
