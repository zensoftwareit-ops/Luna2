<?php
use Luna\Core\Auth;
use Luna\Core\View;
use Luna\Service\FleetService;
?>
<div class="fleet-view">
<section class="page-intro"><div><a href="/operations/rental/planning/<?= (int)$slot['id'] ?>">← Pratica noleggio</a><h1>Scheda contrattuale n. <?= (int)$slot['id'] ?></h1>
    <p><?= View::e(Auth::organizationName()) ?> · <?= View::e(FleetService::STATES[$slot['status']]) ?></p></div></section>
<section class="card data-card"><div class="card-header"><h2>Condizioni registrate</h2></div>
    <dl class="fleet-facts">
        <div><dt>Cliente</dt><dd><?= View::e($slot['customer_name']??'—') ?></dd></div>
        <div><dt>Veicolo</dt><dd><?= View::e($slot['plate']) ?></dd></div>
        <div><dt>Periodo previsto</dt><dd><?= View::e($slot['starts_at'].' / '.$slot['ends_at']) ?></dd></div>
        <div><dt>Tariffa</dt><dd><?= View::money($terms['rate_cents']/100) ?> / <?= FleetService::UNITS[$terms['unit']] ?></dd></div>
        <div><dt>Corrispettivo previsto, prima delle imposte</dt><dd><?= View::money($terms['subtotal_cents']/100) ?></dd></div>
        <div><dt>Cauzione</dt><dd><?= View::money($terms['deposit_cents']/100) ?></dd></div>
        <div><dt>Km inclusi</dt><dd><?= $terms['included_km']===null?'Senza limite':(int)$terms['included_km'] ?></dd></div>
        <div><dt>Costo km extra</dt><dd><?= View::money($terms['extra_km_cents']/100) ?></dd></div>
        <div><dt>Fatturazione</dt><dd><?= $terms['billing']==='SINGLE'?'Singola':'Periodica' ?></dd></div>
    </dl>
    <p><?= nl2br(View::e($terms['conditions'])) ?></p><p>Prospetto operativo stampabile dal browser; non è un contratto firmato né un documento fiscale.</p>
</section>
</div>
