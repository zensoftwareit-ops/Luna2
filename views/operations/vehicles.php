<?php
use Luna\Core\Csrf;
use Luna\Core\View;
$url = '/operations/vehicles';
$pager = static fn (int $number): string => $url . '?' . http_build_query(['q' => $q, 'archived' => (int) $archived, 'page' => $number]);
?>
<div class="fleet-view">
<section class="page-intro compact">
    <div><span class="eyebrow">Veicoli</span><h1>Anagrafica veicoli</h1><p>Consulta documenti, scadenze e manutenzioni dalla scheda di ciascun veicolo.</p></div>
    <div class="inline-actions"><a class="button primary" href="/operations/vehicles/calendar">Agenda e scadenze</a>
    <?php if ($rental): ?><a class="button ghost" href="/operations/rental/planning">Prenotazioni</a><a class="button ghost" href="/operations/rental">Noleggio e ticket</a><?php endif; ?></div>
</section>
<?php if ($canWrite): ?>
<details class="card fleet-disclosure">
    <summary><strong>Nuovo veicolo</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>">
        <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
        <?php $item = []; require __DIR__ . '/vehicle-fields.php'; ?>
        <div class="form-actions"><button class="button primary">Crea veicolo</button></div>
    </form>
</details>
<?php endif; ?>
<section class="card data-card">
    <form class="list-toolbar search-form" method="get" action="<?= $url ?>">
        <label>Targa, marca, modello o telaio <input name="q" value="<?= View::e($q) ?>"></label>
        <label>Stato <select name="archived"><option value="0">Attivi</option><option value="1" <?= $archived ? 'selected' : '' ?>>Archiviati</option></select></label>
        <button class="button ghost">Cerca</button>
    </form>
    <?php if (!$vehicles): ?><p class="empty-state">Nessun veicolo per i filtri selezionati.</p><?php endif; ?>
    <div class="table-wrap">
        <table><thead><tr><th>Targa</th><th>Marca e modello</th><th>Telaio</th><th>Chilometraggio</th><th>Attività in scadenza</th></tr></thead><tbody>
        <?php foreach ($vehicles as $vehicle): ?>
            <tr>
                <td><a href="<?= $url ?>/<?= (int) $vehicle['id'] ?>"><?= View::e($vehicle['plate']) ?></a></td>
                <td><?= View::e($vehicle['make'] . ' ' . $vehicle['model']) ?></td>
                <td><?= View::e($vehicle['vin'] ?? '—') ?></td>
                <td><?= View::e($vehicle['odometer_km'] ?? '—') ?></td>
                <td><?= (int) $vehicle['due_count'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="list-toolbar">
        <?php if ($page > 1): ?><a class="button ghost" href="<?= View::e($pager($page - 1)) ?>">Precedente</a><?php endif; ?>
        <span>Pagina <?= $page ?></span>
        <?php if ($hasNext): ?><a class="button ghost" href="<?= View::e($pager($page + 1)) ?>">Successiva</a><?php endif; ?>
    </div>
</section>
</div>
