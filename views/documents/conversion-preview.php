<?php
use Luna\Core\Csrf;
use Luna\Core\View;
?>
<section class="page-intro compact">
    <div><span class="eyebrow">Documenti · Anteprima</span><h1>Rivedi conversione</h1>
    <p>Origine <?= View::e($plan['document']['number']) ?> · Destinazione <?= View::e($targetDefinition['singular']) ?> · <?= View::date($plan['date']) ?></p></div>
    <a class="button ghost" href="<?= View::e($path) ?>">Torna al documento</a>
</section>
<section class="card form-card luna-release">
    <h2>Cosa verrà creato</h2>
    <p class="luna-note">Cliccando Conferma crei una bozza collegata. L’anteprima non consuma un numero, non registra movimenti e non invia nulla allo SdI.</p>
    <p class="luna-note"><strong>Magazzino:</strong> <?= $plan['warehouse'] ? View::e($plan['warehouse']['code'] . ' · ' . $plan['warehouse']['name']) : 'Mantieni quello di origine' ?></p>
</section>
<div class="card table-wrap luna-table-region" tabindex="0" role="region" aria-label="Riepilogo righe selezionate">
    <table><thead><tr><th scope="col">Riga</th><th scope="col">Descrizione</th><th scope="col">Unità</th><th scope="col" class="numeric">Quantità scelta</th></tr></thead>
    <tbody><?php foreach ($plan['lines'] as $line): ?><tr>
        <td><?= (int) $line['line_number'] ?></td><td><?= View::e($line['description']) ?></td><td><?= View::e($line['unit']) ?></td>
        <td class="numeric"><?= View::e(number_format($line['target_quantity'], 4, ',', '.')) ?></td>
    </tr><?php endforeach; ?></tbody></table>
</div>
<form class="card form-card luna-release" method="post" action="<?= View::e($path . '/convert-confirm') ?>" data-busy-label="Creazione della bozza in corso.">
    <input type="hidden" name="_token" value="<?= View::e(Csrf::token()) ?>">
    <input type="hidden" name="request_key" value="<?= View::e($requestKey) ?>">
    <div class="inline-actions"><a class="button ghost" href="<?= View::e($path) ?>">Annulla</a><button type="submit" class="button primary">Conferma e crea bozza</button></div>
    <span class="luna-form-status" role="status" data-form-status></span>
</form>
