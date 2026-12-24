<?php
use Luna\Core\Csrf;
use Luna\Core\View;
use Luna\Service\FleetService;
$token=View::e(Csrf::token());
$query=http_build_query(compact('from','to','vehicle'));
$base=(new DateTimeImmutable($from))->modify('first day of this month');
$previous=$base->modify('-1 month');
$next=$base->modify('+1 month');
$jump=static fn (DateTimeImmutable $day): string => $path.'?'.http_build_query(['from'=>$day->format('Y-m-d'),'to'=>$day->modify('last day of this month')->format('Y-m-d'),'vehicle'=>$vehicle]);
$markers=[];
foreach($legacy as $item) {
    $calendarLegacy[]=['id'=>$item['id'],'kind'=>'RENTAL','status'=>'RESERVED','label'=>'Storico · '.$item['contract_number'],
        'plate'=>$item['vehicle_plate']?:'Veicolo da identificare','starts_at'=>$item['start_date'].' 00:00:00',
        'ends_at'=>(new DateTimeImmutable($item['end_date']))->modify('+1 day')->format('Y-m-d 00:00:00'),'legacy'=>true];
}
$reminderByDate=[];
foreach($deadlines as $item) {
    if ($item['due_on'] && $item['due_on']>=$from && $item['due_on']<=$to) { $reminderByDate[$item['due_on']][]=$item; }
}
foreach (array_merge($events,$calendarLegacy??[]) as $entry) {
    if (in_array($entry['status'],['CANCELLED','CLOSED'],true)) { continue; }
    $start=max($from,substr($entry['starts_at'],0,10));
    $end=$entry['status']==='OUT' && $entry['ends_at']<=date('Y-m-d H:i:s') ? $to :
        min($to,(new DateTimeImmutable($entry['ends_at']))->modify('-1 second')->format('Y-m-d'));
    for ($day=new DateTimeImmutable($start);$day->format('Y-m-d')<=$end;$day=$day->modify('+1 day')) {
        $markers[$day->format('Y-m-d')][]=$entry;
    }
}
$detailsUrl=static function (array $entry) use ($rental): ?string {
    if (!empty($entry['restricted'])) { return null; }
    if (!empty($entry['legacy'])) { return '/operations/rental'; }
    return ($entry['kind']==='RENTAL'?'/operations/rental/planning':'/operations/vehicles/calendar').'/'.(int)$entry['id'];
};
?>
<div class="fleet-view">
<section class="page-intro compact">
    <div><span class="eyebrow"><?= $rental?'Veicoli / Noleggio':'Veicoli' ?></span><h1><?= $rental?'Prenotazioni e contratti':'Agenda e scadenze veicoli' ?></h1>
    <p><?= $rental?'Consulta le disponibilità, poi registra il preventivo o impegna il veicolo.':'Pianifica assegnazioni, periodi di fermo e manutenzioni. I promemoria sono visibili qui, senza invii esterni.' ?></p></div>
    <div class="inline-actions"><a class="button ghost" href="<?= $rental?'/operations/rental':'/operations/vehicles' ?>"><?= $rental?'Noleggio storico e ticket':'Anagrafica veicoli' ?></a>
    <?php if (!$rental && $showRentals): ?><a class="button ghost" href="/operations/rental/planning">Prenotazioni</a><?php endif; ?></div>
</section>
<section class="card data-card">
    <div class="card-header"><div><h2>Calendario disponibilità</h2><p>Il preventivo non impegna il veicolo. La data e ora di fine sono escluse dall’occupazione.</p></div>
        <div class="inline-actions"><a class="button ghost" href="<?= View::e($jump($previous)) ?>">Mese precedente</a><a class="button ghost" href="<?= View::e($jump($next)) ?>">Mese successivo</a></div>
    </div>
    <form class="modern-form setup-form" action="<?= $path ?>" method="get">
        <div class="form-grid">
            <label class="field"><span>Da</span><input type="date" name="from" value="<?= $from ?>" required></label>
            <label class="field"><span>A</span><input type="date" name="to" value="<?= $to ?>" required></label>
            <label class="field"><span>Veicolo</span><select name="vehicle"><option value="0">Tutti</option>
                <?php foreach($vehicles as $choice): ?><option value="<?= (int)$choice['id'] ?>" <?= $vehicle===(int)$choice['id']?'selected':'' ?>><?= View::e($choice['plate'].' · '.$choice['make'].' '.$choice['model']) ?></option><?php endforeach; ?>
            </select></label>
            <?php if ($rental && $canWrite): ?><label class="field"><span>Cerca cliente per nuovo noleggio</span><input name="party" value="<?= View::e($search) ?>"></label><?php endif; ?>
        </div><button class="button primary">Applica filtri</button>
        <?php if ($canExport): foreach(['csv','xlsx','pdf'] as $format): ?><a class="button ghost" href="<?= $path ?>/export/<?= $format ?>?<?= View::e($query) ?>"><?= strtoupper($format) ?></a><?php endforeach; endif; ?>
    </form>
    <?php if ($overflow): ?><p class="alert alert-warning">Mostrate le prime 500 attività. Restringi i filtri per vedere le altre.</p><?php endif; ?>
    <div class="fleet-calendar" aria-label="Calendario del periodo">
        <?php for ($current=new DateTimeImmutable($from);$current->format('Y-m-d')<=$to;$current=$current->modify('+1 day')): ?>
        <?php $day=$current->format('Y-m-d'); $entries=$markers[$day]??[]; $days=['Lun','Mar','Mer','Gio','Ven','Sab','Dom']; ?>
        <div class="fleet-day"><strong><?= $days[(int)$current->format('N')-1] ?> <?= View::date($day) ?></strong>
            <?php foreach(array_slice($entries,0,4) as $entry): $target=$detailsUrl($entry); ?>
                <?php if ($target): ?><a class="fleet-event" href="<?= $target ?>"><?= View::e($entry['plate'].' · '.$entry['label']) ?></a>
                <?php else: ?><span class="fleet-event"><?= View::e($entry['plate'].' · '.$entry['label']) ?></span><?php endif; ?>
            <?php endforeach; ?>
            <?php if (count($entries)>4): ?><a href="#agenda-elenco">+<?= count($entries)-4 ?> nell’elenco</a><?php endif; ?>
            <?php if(!empty($reminderByDate[$day])): ?><a class="fleet-reminder" href="#scadenze"><?= count($reminderByDate[$day]) ?> scadenze</a><?php endif; ?>
        </div>
        <?php endfor; ?>
    </div>
</section>

<?php if($canWrite): ?>
    <?php if($rental): ?>
    <details class="card fleet-disclosure"><summary><strong>Aggiungi veicolo al parco noleggio</strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $path ?>/vehicle">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <?php $item=[]; require __DIR__.'/vehicle-fields.php'; ?>
        <button class="button primary">Aggiungi veicolo</button>
    </form></details>
    <?php endif; ?>
    <?php if($vehicles): ?>
    <details class="card fleet-disclosure"><summary><strong><?= $rental?'Nuovo noleggio':'Nuova occupazione / intervento' ?></strong></summary>
    <form class="modern-form setup-form" method="post" action="<?= $path ?>">
        <input type="hidden" name="_token" value="<?= $token ?>">
        <div class="form-grid">
            <label class="field"><span>Veicolo</span><select name="vehicle_id" required><option value="">Seleziona</option>
                <?php foreach($vehicles as $choice): ?><option value="<?= (int)$choice['id'] ?>" <?= $vehicle===(int)$choice['id']?'selected':'' ?>><?= View::e($choice['plate'].' · '.$choice['make'].' '.$choice['model']) ?></option><?php endforeach; ?>
            </select></label>
            <label class="field"><span>Oggetto</span><input name="label" maxlength="120" required></label>
            <label class="field"><span>Inizio</span><input type="datetime-local" name="starts_at" required></label>
            <label class="field"><span>Fine</span><input type="datetime-local" name="ends_at" required></label>
            <?php if($rental): ?>
                <label class="field"><span>Cliente</span><select name="customer_id" required><option value="">Seleziona (usa il filtro clienti se necessario)</option>
                    <?php foreach($parties as $choice): ?><option value="<?= (int)$choice['id'] ?>"><?= View::e($choice['name']) ?></option><?php endforeach; ?>
                </select></label>
                <label class="field"><span>Stato iniziale</span><select name="mode"><option value="QUOTE">Preventivo</option><option value="RESERVE">Prenota</option></select></label>
                <label class="field"><span>Unità tariffaria</span><select name="unit"><?php foreach(FleetService::UNITS as $key=>$name): ?><option value="<?= $key ?>"><?= $name ?></option><?php endforeach; ?></select></label>
                <label class="field"><span>Prezzo per unità (€)</span><input name="rate" inputmode="decimal" required></label>
                <label class="field"><span>Cauzione (€)</span><input name="deposit" inputmode="decimal"></label>
                <label class="field"><span>Km inclusi (vuoto = senza limite)</span><input name="included_km" inputmode="numeric"></label>
                <label class="field"><span>Prezzo km extra (€)</span><input name="extra_km" inputmode="decimal"></label>
                <label class="field"><span>Fatturazione</span><select name="billing"><option value="SINGLE">Singola</option><option value="PERIODIC">Per periodi</option></select></label>
            <?php else: ?>
                <label class="field"><span>Tipo</span><select name="kind"><?php foreach(array_diff_key(FleetService::KINDS,['RENTAL'=>true]) as $key=>$name): ?><option value="<?= $key ?>"><?= $name ?></option><?php endforeach; ?></select></label>
                <label class="field"><span>Assegnatario (per assegnazione interna)</span><select name="assignee_id"><option value="">Nessuno</option>
                    <?php foreach($parties as $choice): ?><option value="<?= (int)$choice['id'] ?>"><?= View::e($choice['name']) ?></option><?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <label class="field full-width"><span>Condizioni / note</span><textarea name="notes" maxlength="<?= $rental?2000:1000 ?>"></textarea></label>
        </div><button class="button primary">Registra</button>
    </form></details>
    <?php endif; ?>
<?php endif; ?>

<section class="card data-card" id="agenda-elenco" data-no-table-tools>
    <div class="card-header"><h2>Elenco attività nel periodo</h2></div>
    <?php if(!$events): ?><p class="empty-state">Nessuna attività nel periodo selezionato.</p><?php endif; ?>
    <div class="table-wrap"><table><thead><tr><th>Veicolo</th><th>Attività</th><th>Inizio / fine</th><th>Stato</th></tr></thead><tbody>
        <?php foreach($events as $entry): $target=$detailsUrl($entry); ?><tr>
            <td><?= View::e($entry['plate']) ?></td>
            <td><?php if($target): ?><a href="<?= $target ?>"><?= View::e($entry['label']) ?></a><?php else: ?><?= View::e($entry['label']) ?><?php endif; ?>
                <small class="cell-subtitle"><?= View::e(FleetService::KINDS[$entry['kind']]) ?></small></td>
            <td><?= View::e(substr($entry['starts_at'],0,16).' / '.substr($entry['ends_at'],0,16)) ?></td>
            <td><?= View::e(FleetService::STATES[$entry['status']]) ?></td>
        </tr><?php endforeach; ?>
    </tbody></table></div>
</section>

<?php if($legacy): ?>
<section class="card data-card">
    <div class="card-header"><div><h2>Contratti Noleggio precedenti</h2><p>Questi contratti continuano a usare lo storico originale. Se il veicolo è ignoto, risolvilo prima di prenotare nell’intervallo.</p></div></div>
    <div class="table-wrap"><table><thead><tr><th>Contratto</th><th>Targa</th><th>Periodo inclusivo</th><th>Veicolo in anagrafica</th></tr></thead><tbody>
        <?php foreach($legacy as $entry): ?><tr><td><?= View::e($entry['contract_number']) ?></td><td><?= View::e($entry['vehicle_plate']??'—') ?></td>
        <td><?= View::date($entry['start_date']) ?> / <?= View::date($entry['end_date']) ?></td><td><?= $entry['vehicle_id']?'Collegato':'Da collegare' ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if(!$rental): ?>
<section class="card data-card" id="scadenze" data-no-table-tools>
    <div class="card-header"><div><h2>Promemoria e scadenze</h2><p>Avvisi in Luna2, ordinati per urgenza. Apri la scheda per registrare il rinnovo.</p></div></div>
    <?php $due=count(array_filter($deadlines,static fn($d)=>$d['flag']==='DUE')); $remind=count(array_filter($deadlines,static fn($d)=>$d['flag']==='REMIND')); ?>
    <p>Da gestire: <strong><?= $due ?></strong> · In promemoria: <strong><?= $remind ?></strong><?= count($deadlines)>500?' · Elenco limitato, usa il filtro veicolo.':'' ?></p>
    <div class="table-wrap"><table><thead><tr><th>Veicolo</th><th>Scadenza</th><th>Data / Km</th><th>Stato</th></tr></thead><tbody>
    <?php foreach(array_slice($deadlines,0,500) as $entry): ?><tr><td><a href="/operations/vehicles/<?= (int)$entry['vehicle_id'] ?>#scadenze-flotta"><?= View::e($entry['plate']) ?></a></td>
        <td><?= View::e($entry['label']) ?><small class="cell-subtitle"><?= View::e(FleetService::CATEGORIES[$entry['category']]) ?></small></td>
        <td><?= View::date($entry['due_on']) ?><?= $entry['due_km']!==null?' · '.(int)$entry['due_km'].' km':'' ?></td>
        <td><?= ['DUE'=>'Da gestire','REMIND'=>'Promemoria','LATER'=>'Pianificata'][$entry['flag']] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
</div>
