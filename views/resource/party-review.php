<?php
use Luna\Core\View;
use Luna\Service\PartyReviewService;
$path = '/r/' . rawurlencode($slug);
$pageUrl = static fn (int $number): string => $path . '/review-duplicates?' . http_build_query(['field'=>$field,'page'=>$number]);
?>
<section class="page-intro compact">
    <div><span class="eyebrow">Anagrafiche · <?= View::e($module['title']) ?></span><h1>Verifica duplicati</h1>
    <p>Identificativi coincidenti da controllare. Nessuna scheda viene unita, eliminata o disattivata.</p></div>
    <a class="button ghost" href="<?= View::e($path) ?>">Torna all’elenco</a>
</section>
<form class="card form-card luna-release-filters" method="get" action="<?= View::e($path . '/review-duplicates') ?>">
    <label class="field"><span>Confronta per</span><select name="field">
        <?php foreach (PartyReviewService::IDENTIFIERS as $id => $label): ?>
            <option value="<?= View::e($id) ?>" <?= $id === $field ? 'selected' : '' ?>><?= View::e($label) ?></option>
        <?php endforeach; ?>
    </select></label>
    <button class="button primary" type="submit">Verifica</button>
    <p class="luna-note">Confronto esatto dopo aver ignorato maiuscole, spazi, punti e trattini. Sono incluse anche le schede inattive.</p>
</form>
<?php if (!$report['groups']): ?><section class="card"><div class="table-empty"><strong>Nessuna corrispondenza in questa pagina</strong><small>Prova l’altro identificativo o torna alla prima pagina.</small></div></section><?php endif; ?>
<?php foreach ($report['groups'] as $group): ?>
    <section class="card form-card luna-release">
        <h2><?= View::e(PartyReviewService::IDENTIFIERS[$field]) ?>: <?= View::e($group['identifier']) ?></h2>
        <p class="luna-note"><?= count($group['records']) ?> di <?= (int) $group['total'] ?> schede mostrate. Verifica gli identificativi e i documenti collegati prima di un’eventuale correzione manuale.</p>
        <div class="table-wrap luna-table-region" tabindex="0" role="region" aria-label="Schede del gruppo <?= View::e($group['identifier']) ?>">
            <table><thead><tr><th scope="col">Codice</th><th scope="col">Ragione sociale</th><th scope="col">Paese</th><th scope="col">Stato</th><?php if ($canEdit): ?><th scope="col">Scheda</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($group['records'] as $row): ?>
                <tr><td><?= View::e($row['code'] ?: '—') ?></td><td><?= View::e($row['business_name']) ?></td><td><?= View::e($row['country_code']) ?></td><td><?= $row['active'] ? 'Attiva' : 'Inattiva' ?></td>
                <?php if ($canEdit): ?><td><a href="<?= View::e($path) ?>/<?= (int) $row['id'] ?>/edit">Apri scheda</a></td><?php endif; ?></tr>
            <?php endforeach; ?></tbody></table>
        </div>
    </section>
<?php endforeach; ?>
<?php if ($page > 1 || $report['more']): ?>
    <nav class="pagination" aria-label="Pagine del controllo anagrafiche"><span>Pagina <?= (int) $page ?></span><div>
        <?php if ($page > 1): ?><a class="button ghost" href="<?= View::e($pageUrl($page - 1)) ?>">Precedente</a><?php endif; ?>
        <?php if ($report['more'] && $page < 500): ?><a class="button ghost" href="<?= View::e($pageUrl($page + 1)) ?>">Successiva</a><?php endif; ?>
    </div><?php if ($report['more'] && $page === 500): ?><p class="luna-note">Raggiunto il limite del controllo. Le altre corrispondenze non sono mostrate.</p><?php endif; ?></nav>
<?php endif; ?>
