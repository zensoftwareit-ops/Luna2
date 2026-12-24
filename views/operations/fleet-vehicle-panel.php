<?php
use Luna\Core\View;
use Luna\Service\FleetService;
$registry=$profile['registry'];
$reminderFlags=['DUE'=>'Da gestire','REMIND'=>'Promemoria','LATER'=>'Pianificata','DONE'=>'Chiusa'];
?>
<section class="card data-card">
    <div class="card-header"><div><h2>Profilo del veicolo</h2><p><?= View::e(FleetService::TENURES[$profile['tenure']]) ?> · dati tecnici e storico.</p></div>
        <a class="button ghost" href="/operations/vehicles/calendar?vehicle=<?= (int)$vehicle['id'] ?>">Disponibilità e assegnazioni</a>
    </div>
    <dl class="fleet-facts"><?php foreach(FleetService::REGISTRY as $key=>$name): if(!empty($registry[$key])): ?>
        <div><dt><?= View::e($name) ?></dt><dd><?= View::e($registry[$key]) ?></dd></div>
    <?php endif; endforeach; ?></dl>
    <?php if($canOperate): ?>
    <details class="fleet-disclosure"><summary><strong>Modifica profilo tecnico e titolo di disponibilità</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>/profile"><input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid"><label class="field"><span>Titolo di disponibilità</span><select name="tenure">
            <?php foreach(FleetService::TENURES as $key=>$name): ?><option value="<?= $key ?>" <?= $profile['tenure']===$key?'selected':'' ?>><?= $name ?></option><?php endforeach; ?>
        </select></label>
        <?php foreach(FleetService::REGISTRY as $key=>$name): ?><label class="field"><span><?= View::e($name) ?></span>
            <input name="<?= $key ?>" value="<?= View::e($registry[$key]??'') ?>" maxlength="120"></label><?php endforeach; ?>
        </div><button class="button primary">Salva profilo</button>
    </form></details>
    <details class="fleet-disclosure"><summary><strong>Registra lettura chilometrica</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $url ?>/odometer"><input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid"><label class="field"><span>Km</span><input name="km" inputmode="numeric" required></label>
        <label class="field"><span>Nota</span><input name="notes" maxlength="500"></label></div>
        <button class="button primary">Registra lettura</button>
    </form></details>
    <?php endif; ?>
    <?php if($fleetHistory): ?>
        <details class="fleet-disclosure"><summary><strong>Storico profilo e letture</strong></summary><ul>
        <?php foreach($fleetHistory as $event): $entry=FleetService::decode($event['payload_json']); ?>
            <li><?= View::e($event['created_at']) ?> · <?php if($event['action']==='ODOMETER'): ?><?= (int)$entry['km'] ?> km · <?= View::e($entry['notes']??'') ?>
                <?php elseif($event['action']==='REGISTRY'): ?>Anagrafica aggiornata<?= ($entry['source']??'')==='OCR_REVIEW'?' da revisione OCR':'' ?>
                    <?php if(isset($entry['after']['odometer_km'])): ?> · <?= (int)($entry['before']['odometer_km']??0) ?> → <?= (int)$entry['after']['odometer_km'] ?> km<?php endif; ?>
                <?php else: ?>Profilo aggiornato<?php endif; ?></li>
        <?php endforeach; ?></ul></details>
    <?php endif; ?>
</section>

<section class="card data-card" id="scadenze-flotta">
    <div class="card-header"><div><h2>Scadenziario veicolo</h2><p>Imposta le date e gli anticipi validi per questo veicolo. Non vengono calcolate scadenze di legge.</p></div></div>
    <?php foreach($fleetDeadlines as $entry): ?>
        <details class="fleet-disclosure"><summary><strong><?= View::e($entry['label']) ?></strong> · <?= FleetService::CATEGORIES[$entry['category']] ?> · <?= $reminderFlags[$entry['flag']] ?></summary>
            <p>Data <?= View::date($entry['due_on']) ?><?= $entry['due_km']!==null?' · '.(int)$entry['due_km'].' km':'' ?> · Anticipo <?= (int)$entry['remind_days'] ?> giorni / <?= (int)$entry['remind_km'] ?> km<?= $entry['previous_id']?' · Rinnovo della voce #'.(int)$entry['previous_id']:'' ?>.</p>
            <?php if($entry['closed_on']): ?><p>Chiusura <?= View::date($entry['closed_on']) ?> · Costo <?= $entry['expense']===null?'—':View::money($entry['expense']) ?> · <?= View::e($entry['outcome']) ?></p>
            <?php elseif($canOperate): ?>
                <form class="modern-form setup-form" method="post" action="<?= $url ?>/deadlines/<?= (int)$entry['id'] ?>">
                    <input type="hidden" name="_token" value="<?= $token ?>">
                    <div class="form-grid">
                        <label class="field"><span>Data di completamento</span><input type="date" name="closed_on" value="<?= $today ?>" max="<?= $today ?>" required></label>
                        <label class="field"><span>Costo operativo (€)</span><input name="cost" inputmode="decimal"></label>
                        <label class="field"><span>Prossima scadenza, per rinnovo</span><input type="date" name="next_date"></label>
                        <label class="field"><span>Prossima soglia km (se applicabile)</span><input name="next_km" inputmode="numeric"></label>
                        <label class="field full-width"><span>Esito / intervento</span><input name="outcome" maxlength="1000"></label>
                    </div><button class="button primary">Chiudi e salva l’eventuale rinnovo</button>
                </form>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
    <?php if($canOperate): ?>
    <details class="fleet-disclosure"><summary><strong>Nuova scadenza o manutenzione periodica</strong></summary>
        <form class="modern-form setup-form" method="post" action="<?= $url ?>/deadlines"><input type="hidden" name="_token" value="<?= $token ?>">
            <div class="form-grid">
                <label class="field"><span>Tipo</span><select name="category"><?php foreach(FleetService::CATEGORIES as $key=>$name): ?><option value="<?= $key ?>"><?= $name ?></option><?php endforeach; ?></select></label>
                <label class="field"><span>Titolo</span><input name="label" maxlength="120" required></label>
                <label class="field"><span>Data (oppure soglia km per manutenzione)</span><input type="date" name="due_on"></label>
                <label class="field"><span>Soglia km (facoltativa)</span><input name="due_km" inputmode="numeric"></label>
                <label class="field"><span>Anticipo giorni</span><input type="number" name="remind_days" min="0" max="365" value="30"></label>
                <label class="field"><span>Anticipo km</span><input name="remind_km" inputmode="numeric"></label>
            </div><button class="button primary">Salva scadenza</button>
        </form>
    </details>
    <?php endif; ?>
</section>
