<?php
use Luna\Core\View;
use Luna\Service\ReleaseNotes;
?>
<section class="page-intro compact">
    <div><span class="eyebrow">Aiuto · Aggiornamenti</span><h1>Novità di Luna</h1><p>Le novità pertinenti al tuo profilo, dalla versione più recente.</p></div>
    <a class="button ghost" href="/help/guide">Guida rapida</a>
</section>
<?php if ($versions): ?>
    <form class="card form-card luna-release-filters" method="get" action="/help/whats-new">
        <label class="field"><span>Versione</span><select name="release"><option value="">Tutte</option><?php foreach ($versions as $id => $version): ?><option value="<?= View::e($id) ?>" <?= $id === $filter ? 'selected' : '' ?>><?= View::e($version) ?></option><?php endforeach; ?></select></label>
        <label class="field"><span>Categoria</span><select name="category"><option value="">Tutte</option><?php foreach (ReleaseNotes::CATEGORIES as $key => $label): ?><option value="<?= View::e($key) ?>" <?= $key === $category ? 'selected' : '' ?>><?= View::e($label) ?></option><?php endforeach; ?></select></label>
        <button type="submit" class="button primary">Applica filtri</button><a class="button ghost" href="/help/whats-new">Azzera</a>
    </form>
<?php endif; ?>
<?php if (!$releases): ?>
    <div class="card form-card luna-archive-empty"><p><?= $catalogUnavailable ? 'L’archivio non è disponibile in questo momento. Puoi continuare a usare Luna normalmente.' : 'Nessuna novità da mostrare con i filtri o il profilo attuali.' ?></p></div>
<?php endif; ?>
<?php foreach ($releases as $release): ?>
    <section class="card form-card luna-release">
        <header><span class="section-kicker"><?= View::date($release['published_on']) ?></span><h2>Versione <?= View::e($release['display_version']) ?></h2></header>
        <ul class="luna-release-entries">
            <?php foreach ($release['entries'] as $entry): ?>
                <li>
                    <span class="luna-release-category" data-category="<?= View::e($entry['category']) ?>"><?= View::e($entry['category_label']) ?></span>
                    <h3><?= View::e($entry['title']) ?></h3><p><?= View::e($entry['summary']) ?></p>
                    <?php foreach ($entry['links'] as $link): ?><a href="<?= View::e($link['url']) ?>"><?= View::e($link['label']) ?></a><?php endforeach; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
