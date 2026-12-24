<?php
use Luna\Core\Csrf;
use Luna\Core\View;
use Luna\Service\FleetService;
$token=View::e(Csrf::token());
$id=(int)$slot['id'];
$url=$path.'/'.$id;
$state=$slot['status'];
$edit=$canWrite && !in_array($state,['CANCELLED','CLOSED'],true);
$money=static fn ($cents)=>View::money(((int)$cents)/100);
$label=['CREATE'=>'Apertura','CONFIRM'=>'Conferma','DELIVER'=>'Consegna','RETURN'=>'Riconsegna','EXTEND'=>'Proroga','CANCEL'=>'Annullamento',
    'FINISH'=>'Completamento','DEPOSIT_RECEIVED'=>'Incasso cauzione','DEPOSIT_REFUNDED'=>'Restituzione cauzione'];
?>
<div class="fleet-view">
<section class="page-intro compact">
    <div><a href="<?= $path ?>">← Agenda</a><h1><?= View::e($slot['label']) ?></h1>
    <p><?= View::e($slot['plate'].' · '.FleetService::KINDS[$slot['kind']].' · '.FleetService::STATES[$state]) ?></p></div>
    <?php if($rental && $state!=='QUOTE'): ?><a class="button ghost" href="<?= $url ?>/contract">Scheda contrattuale</a><?php endif; ?>
</section>
<section class="card data-card">
    <div class="card-header"><h2><?= $rental?'Condizioni del noleggio':'Dati dell’attività' ?></h2></div>
    <dl class="fleet-facts">
        <div><dt>Inizio previsto</dt><dd><?= View::e($slot['starts_at']) ?></dd></div>
        <div><dt>Fine prevista</dt><dd><?= View::e($slot['ends_at']) ?></dd></div>
        <?php if($slot['actual_start']): ?><div><dt>Consegna</dt><dd><?= View::e($slot['actual_start']) ?></dd></div><?php endif; ?>
        <?php if($slot['actual_end']): ?><div><dt>Fine effettiva</dt><dd><?= View::e($slot['actual_end']) ?><?= ($terms['ending_reason']??'')==='EARLY'?' · Anticipata':'' ?></dd></div><?php endif; ?>
        <?php if(!$rental && $slot['assignee_name']): ?><div><dt>Assegnatario</dt><dd><?= View::e($slot['assignee_name']) ?></dd></div><?php endif; ?>
        <?php if($rental): ?>
            <div><dt>Cliente</dt><dd><?= View::e($slot['customer_name']??'—') ?></dd></div>
            <div><dt>Tariffa pattuita</dt><dd><?= $money($terms['rate_cents']) ?> / <?= FleetService::UNITS[$terms['unit']] ?> · <?= (int)$terms['units'] ?> unità</dd></div>
            <div><dt>Canone previsto, prima delle imposte</dt><dd><?= $money($terms['subtotal_cents']) ?></dd></div>
            <div><dt>Cauzione pattuita / residua</dt><dd><?= $money($terms['deposit_cents']) ?> / <?= $money(($terms['deposit_received']??0)-($terms['deposit_refunded']??0)) ?></dd></div>
            <div><dt>Km inclusi / costo extra</dt><dd><?= $terms['included_km']===null?'Senza limite':(int)$terms['included_km'] ?> / <?= $money($terms['extra_km_cents']) ?></dd></div>
            <div><dt>Fatturazione</dt><dd><?= $terms['billing']==='PERIODIC'?'Per periodi espliciti':'Singola' ?></dd></div>
        <?php endif; ?>
    </dl>
    <p><?= nl2br(View::e($terms[$rental?'conditions':'notes']??'')) ?></p>
</section>

<?php if($edit): ?>
<section class="card data-card">
    <div class="card-header"><h2>Azioni operative</h2></div>
    <?php if($state==='QUOTE'): ?>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>"><input type="hidden" name="_token" value="<?= $token ?>">
        <button class="button primary" name="action" value="CONFIRM">Conferma prenotazione</button>
        <button class="button ghost" name="action" value="CANCEL">Annulla preventivo</button></form>
    <?php endif; ?>
    <?php if(in_array($state,['RESERVED','OUT'],true)): ?>
        <details class="fleet-disclosure"><summary><strong>Proroga</strong></summary>
            <form class="modern-form setup-form" method="post" action="<?= $url ?>"><input type="hidden" name="_token" value="<?= $token ?>">
                <label class="field"><span>Nuova fine</span><input type="datetime-local" name="ends_at" required></label>
                <button class="button primary" name="action" value="EXTEND">Verifica e proroga</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if($rental && in_array($state,['RESERVED','OUT'],true)): ?>
        <?php $operation=$state==='RESERVED'?'DELIVER':'RETURN'; ?>
        <details class="fleet-disclosure"><summary><strong><?= $operation==='DELIVER'?'Consegna':'Riconsegna o chiusura anticipata' ?></strong></summary>
            <form class="modern-form setup-form" method="post" action="<?= $url ?>"><input type="hidden" name="_token" value="<?= $token ?>">
            <div class="form-grid">
                <label class="field"><span>Chilometraggio</span><input name="km" inputmode="numeric" value="<?= View::e($slot['odometer_km']??'') ?>" required></label>
                <label class="field"><span>Carburante / batteria (%)</span><input type="number" name="fuel" min="0" max="100" required></label>
                <label class="field"><span>Danni riscontrati</span><textarea name="damage" maxlength="1000"></textarea></label>
                <label class="field"><span>Accessori</span><textarea name="accessories" maxlength="1000"></textarea></label>
                <label class="field"><span>Fotografia di riferimento</span><select name="photo_id"><option value="">Nessuna</option>
                    <?php foreach($photos as $photo): ?><option value="<?= (int)$photo['id'] ?>"><?= View::e($photo['title']) ?></option><?php endforeach; ?>
                </select></label>
            </div><button class="button primary" name="action" value="<?= $operation ?>"><?= $operation==='DELIVER'?'Registra consegna':'Registra riconsegna' ?></button></form>
        </details>
        <details class="fleet-disclosure"><summary><strong>Carica fotografia del verbale</strong></summary>
            <form class="modern-form setup-form" method="post" enctype="multipart/form-data" action="<?= $url ?>/photo"><input type="hidden" name="_token" value="<?= $token ?>">
                <label class="field"><span>Titolo</span><input name="title" maxlength="120" required></label>
                <label class="field"><span>Fotografia JPEG o PNG</span><input type="file" name="document" accept="image/jpeg,image/png" required></label>
                <button class="button ghost">Carica e torna al verbale</button>
            </form>
        </details>
    <?php elseif(!$rental && $state==='RESERVED'): ?>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>"><input type="hidden" name="_token" value="<?= $token ?>">
            <div class="form-grid"><label class="field"><span>Costo operativo (€)</span><input name="cost" inputmode="decimal"></label>
            <label class="field"><span>Esito dell’attività</span><textarea name="notes" maxlength="1000"></textarea></label></div>
            <button class="button primary" name="action" value="FINISH">Chiudi attività</button>
        </form>
    <?php endif; ?>
    <?php if($state==='RESERVED'): ?>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>" data-confirm="Annullare l’occupazione?">
            <input type="hidden" name="_token" value="<?= $token ?>"><button class="button ghost" name="action" value="CANCEL">Annulla</button>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if($rental && $canWrite && $state!=='QUOTE' && !empty($terms['deposit_cents'])): ?>
<section class="card data-card">
    <div class="card-header"><div><h2>Cauzione</h2><p>Registrazione operativa; non genera movimenti finanziari o contabili.</p></div></div>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <input type="hidden" name="event_key" value="<?= bin2hex(random_bytes(16)) ?>">
        <label class="field"><span>Importo in euro</span><input name="deposit_amount" inputmode="decimal" required></label>
        <?php if(in_array($state,['RESERVED','OUT'],true)): ?><button class="button primary" name="action" value="DEPOSIT_RECEIVED">Registra incasso</button><?php endif; ?>
        <button class="button ghost" name="action" value="DEPOSIT_REFUNDED">Registra restituzione</button>
    </form>
</section>
<?php endif; ?>

<?php if($rental && ($canCreateSales || $docs)): ?>
<section class="card data-card">
    <div class="card-header"><div><h2>Documenti commerciali</h2><p>Si apre l’editor di Luna2: verifica l’articolo IVA, gli importi e le condizioni prima di salvare la bozza.</p></div></div>
    <?php foreach($docs as $doc): ?><p><a href="/documents/<?= $doc['kind']==='QUOTE'?'quotes':'invoices' ?>/<?= (int)$doc['id'] ?>"><?= View::e($doc['number']) ?></a> · <?= View::e(View::label($doc['status'])) ?>
        · <?= View::e($doc['period_start'].' / '.$doc['period_end']) ?> · <?= View::money($doc['total']) ?></p><?php endforeach; ?>
    <?php if($canCreateSales && $state!=='CANCELLED'): ?>
        <?php if(!in_array('QUOTE',array_column($docs,'kind'),true)): ?><a class="button ghost" href="/documents/quotes/create?fleet_slot=<?= $id ?>">Apri editor preventivo</a><?php endif; ?>
        <?php if($state!=='QUOTE'): ?>
            <form class="modern-form setup-form" method="get" action="/documents/invoices/create">
                <input type="hidden" name="fleet_slot" value="<?= $id ?>">
                <?php if($terms['billing']==='PERIODIC'): ?><div class="form-grid">
                    <label class="field"><span>Dal</span><input type="datetime-local" name="starts_at" required></label>
                    <label class="field"><span>Al (fine esclusa)</span><input type="datetime-local" name="ends_at" required></label></div>
                <?php endif; ?>
                <button class="button primary">Apri editor fattura</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="card data-card">
    <div class="card-header"><h2>Storico</h2></div>
    <?php foreach($history as $event): $value=FleetService::decode($event['payload_json']); ?>
        <details class="fleet-disclosure"><summary><strong><?= View::e($label[$event['action']]??$event['action']) ?></strong> · <?= View::e($event['created_at']) ?></summary>
            <?php if(isset($value['km'])): ?><p><?= (int)$value['km'] ?> km · carburante/batteria <?= (int)$value['fuel'] ?>%.</p>
            <p>Danni: <?= View::e($value['damage']?:'—') ?> · Accessori: <?= View::e($value['accessories']?:'—') ?>.</p><?php endif; ?>
            <?php if(!empty($value['photo_id'])): ?><p><a href="<?= $url ?>/photo/<?= (int)$value['photo_id'] ?>/download">Scarica fotografia</a></p><?php endif; ?>
            <?php if(isset($value['driven_km'])): ?><p>Percorsi <?= (int)$value['driven_km'] ?> km; extra <?= (int)$value['extra_km'] ?> km (stima <?= $money($value['estimated_extra_cents']) ?>).</p><?php endif; ?>
            <?php if(isset($value['new_end'])): ?><p><?= View::e($value['old_end'].' → '.$value['new_end']) ?></p><?php endif; ?>
            <?php if(isset($value['cost_cents'])): ?><p>Costo operativo <?= $money($value['cost_cents']) ?>.</p><?php endif; ?>
            <?php if(isset($value['amount_cents'])): ?><p>Importo <?= $money($value['amount_cents']) ?>.</p><?php endif; ?>
            <?php if(!empty($value['outcome'])): ?><p><?= View::e($value['outcome']) ?></p><?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>
</div>
