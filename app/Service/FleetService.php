<?php

declare(strict_types=1);

namespace Luna\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

final class FleetService
{
    public const TENURES = ['UNKNOWN'=>'Da classificare','OWNED'=>'Proprietà','LEASING'=>'Leasing','LOAN'=>'Comodato','PASSIVE_RENTAL'=>'Noleggio passivo'];
    public const CATEGORIES = ['INSPECTION'=>'Revisione','INSURANCE'=>'Assicurazione','TAX'=>'Bollo','SERVICE'=>'Manutenzione','CONTRACT'=>'Contratto','CUSTOM'=>'Personalizzata'];
    public const KINDS = ['RENTAL'=>'Noleggio','ASSIGNMENT'=>'Assegnazione interna','SERVICE'=>'Manutenzione','UNAVAILABLE'=>'Indisponibilità'];
    public const STATES = ['QUOTE'=>'Preventivo','RESERVED'=>'Prenotato','OUT'=>'Consegnato','CLOSED'=>'Chiuso','CANCELLED'=>'Annullato'];
    public const UNITS = ['HOUR'=>'Ora','DAY'=>'Giorno','WEEK'=>'Settimana','MONTH'=>'Mese'];
    public const REGISTRY = ['category'=>'Categoria (J)','fuel'=>'Alimentazione (P.3)','power'=>'Potenza kW (P.2)','displacement'=>'Cilindrata (P.1)',
        'seats'=>'Posti (S.1)','version'=>'Tipo / variante (D.2)','mass'=>'Massa ammessa (F.2)','trailer'=>'Rimorchio frenato (O.1)',
        'emissions'=>'Classe ambientale (V.9)','color'=>'Colore','reference'=>'Riferimento disponibilità'];

    public function __construct(private readonly PDO $db, private readonly int $org, private readonly int $actor)
    {
    }

    public function profile(int $vehicle): array
    {
        $row = $this->get('SELECT tenure,registry_json FROM fleet_profiles WHERE organization_id=? AND vehicle_id=?', [$this->org,$vehicle]);
        return ['tenure'=>$row['tenure'] ?? 'UNKNOWN','registry'=>self::decode($row['registry_json'] ?? '')];
    }

    public function saveProfile(int $vehicle, array $data): void
    {
        $this->atomic(function () use ($vehicle,$data): void {
            $this->lockVehicle($vehicle);
            $old = $this->profile($vehicle);
            $tenure = self::option($data['tenure'] ?? '', self::TENURES);
            $registry = [];
            foreach (self::REGISTRY as $key => $_) {
                $registry[$key] = self::text($data[$key] ?? '',120);
            }
            $this->sql('INSERT INTO fleet_profiles(organization_id,vehicle_id,tenure,registry_json,updated_by) VALUES(?,?,?,?,?)
                ON DUPLICATE KEY UPDATE tenure=VALUES(tenure), registry_json=VALUES(registry_json), updated_by=VALUES(updated_by)',
                [$this->org,$vehicle,$tenure,self::json($registry),$this->actor]);
            $this->sql('UPDATE vehicles SET revision=revision+1,updated_by=? WHERE organization_id=? AND id=?',[$this->actor,$this->org,$vehicle]);
            $this->history($vehicle,null,'PROFILE',['before'=>$old,'after'=>compact('tenure','registry')]);
        });
    }

    public function mergeRegistryFromOcr(int $vehicle,array $data): array
    {
        if (!$this->db->inTransaction()) { throw new \LogicException('Expected an active OCR review.'); }
        $profile=$this->profile($vehicle);
        $registry=$profile['registry'];
        foreach (array_intersect_key($data,array_diff_key(self::REGISTRY,['reference'=>true])) as $key=>$value) {
            $registry[$key]=self::text($value,120);
        }
        $this->sql('INSERT INTO fleet_profiles(organization_id,vehicle_id,tenure,registry_json,updated_by) VALUES(?,?,?,?,?)
            ON DUPLICATE KEY UPDATE registry_json=VALUES(registry_json),updated_by=VALUES(updated_by)',
            [$this->org,$vehicle,$profile['tenure'],self::json($registry),$this->actor]);
        return $registry;
    }

    public function noteVehicleUpdate(array $vehicle,array $fields,bool $archived,string $source): void
    {
        $before=[]; $after=[];
        foreach ($fields+['archived'=>(int)$archived] as $key=>$value) {
            $old=$vehicle[$key] ?? null;
            if (($value===null)!==($old===null) || (string)$value!==(string)$old) {
                $before[$key]=$old; $after[$key]=$value;
            }
        }
        if ($after) { $this->history((int)$vehicle['id'],null,'REGISTRY',compact('source','before','after')); }
    }

    public function vehicleChoices(): array
    {
        return $this->rows('SELECT id,plate,make,model FROM vehicles WHERE organization_id=? AND archived=0 ORDER BY plate', [$this->org]);
    }

    public function partyChoices(bool $rental, string $search = ''): array
    {
        if ($rental) {
            $query = '%' . mb_substr($search,0,100) . '%';
            return $this->rows('SELECT id,business_name AS name FROM customers WHERE organization_id=? AND active=1
                AND (business_name LIKE ? OR code LIKE ?) ORDER BY business_name LIMIT 150', [$this->org,$query,$query]);
        }
        return $this->rows('SELECT id,name FROM users WHERE organization_id=? AND active=1 ORDER BY name', [$this->org]);
    }

    public function agenda(string $first, string $last, int $vehicle = 0, bool $rentalOnly = false, bool $showRentals = true): array
    {
        return $this->rows("SELECT a.*, v.plate, c.business_name AS customer_name, u.name AS assignee_name
            FROM fleet_agenda a JOIN vehicles v ON v.id=a.vehicle_id AND v.organization_id=a.organization_id
            LEFT JOIN customers c ON c.id=a.customer_id AND c.organization_id=a.organization_id
            LEFT JOIN users u ON u.id=a.assignee_id AND u.organization_id=a.organization_id
            WHERE a.organization_id=? AND a.starts_at<? AND (a.ends_at>? OR (a.status='OUT' AND a.ends_at<=?))
              AND (?=0 OR a.vehicle_id=?)"
              . ($rentalOnly ? " AND a.kind='RENTAL'" : (!$showRentals ? " AND a.kind<>'RENTAL'" : ''))
              . ' ORDER BY a.starts_at,a.id LIMIT 501', [$this->org,$last,$first,date('Y-m-d H:i:s'),$vehicle,$vehicle]);
    }

    public function rentalLegacy(string $first, string $last, int $vehicle = 0): array
    {
        return $this->rows("SELECT c.id,c.contract_number,c.vehicle_plate,c.start_date,c.end_date,c.status,l.vehicle_id
            FROM rental_contracts c LEFT JOIN vehicle_rental_links l ON l.organization_id=c.organization_id AND l.rental_contract_id=c.id
            WHERE c.organization_id=? AND c.status IN ('ACTIVE','EXPIRING') AND c.start_date < ? AND c.end_date >= ?
              AND (?=0 OR l.vehicle_id=?)
            ORDER BY c.start_date,c.id LIMIT 250", [$this->org,$last,substr($first,0,10),$vehicle,$vehicle]);
    }

    public function blockedCalendar(string $first,string $last,int $vehicle): array
    {
        return $this->rows("SELECT a.id,a.starts_at,a.ends_at,a.status,v.plate,
               'UNAVAILABLE' AS kind,'Veicolo non disponibile' AS label, 1 AS restricted
            FROM fleet_agenda a JOIN vehicles v ON v.id=a.vehicle_id AND v.organization_id=a.organization_id
            WHERE a.organization_id=? AND a.kind<>'RENTAL' AND a.status='RESERVED'
              AND a.starts_at<? AND a.ends_at>? AND (?=0 OR a.vehicle_id=?)
            ORDER BY a.starts_at,a.id LIMIT 501",[$this->org,$last,$first,$vehicle,$vehicle]);
    }

    public function slot(int $id, bool $rental): array
    {
        $slot = $this->get("SELECT a.*,v.plate,v.odometer_km,c.business_name AS customer_name,u.name AS assignee_name
             FROM fleet_agenda a JOIN vehicles v ON v.organization_id=a.organization_id AND v.id=a.vehicle_id
             LEFT JOIN customers c ON c.organization_id=a.organization_id AND c.id=a.customer_id
             LEFT JOIN users u ON u.organization_id=a.organization_id AND u.id=a.assignee_id
             WHERE a.organization_id=? AND a.id=? AND (a.kind='RENTAL')=?", [$this->org,$id,(int)$rental]);
        if (!$slot) {
            throw new InvalidArgumentException('Attività non trovata.');
        }
        return $slot;
    }

    public function createSlot(int $vehicle, bool $rental, array $data): int
    {
        [$start,$end] = self::interval($data);
        $kind = $rental ? 'RENTAL' : self::option($data['kind'] ?? '',array_diff_key(self::KINDS,['RENTAL'=>true]));
        $state = $rental && ($data['mode'] ?? '') !== 'RESERVE' ? 'QUOTE' : 'RESERVED';
        $label = self::text($data['label'] ?? '',120,true);
        $customer = $rental ? (int)($data['customer_id'] ?? 0) : null;
        $assignee = $kind === 'ASSIGNMENT' ? (int)($data['assignee_id'] ?? 0) : null;
        $terms = $rental ? self::terms($data,$start,$end) : ['notes'=>self::text($data['notes'] ?? '',1000)];
        return $this->atomic(function () use ($vehicle,$kind,$state,$start,$end,$label,$customer,$assignee,$terms): int {
            $v = $this->lockVehicle($vehicle);
            if ($customer !== null && !$this->get('SELECT id FROM customers WHERE organization_id=? AND id=? AND active=1',[$this->org,$customer])) {
                throw new InvalidArgumentException('Seleziona un cliente attivo di questa azienda.');
            }
            if ($assignee !== null && !$this->get('SELECT id FROM users WHERE organization_id=? AND id=? AND active=1',[$this->org,$assignee])) {
                throw new InvalidArgumentException('Seleziona un assegnatario attivo di questa azienda.');
            }
            if ($state === 'RESERVED') {
                $this->assertFree($v,$start,$end,0,0,$kind === 'RENTAL');
            }
            $this->sql('INSERT INTO fleet_agenda(organization_id,vehicle_id,kind,status,starts_at,ends_at,label,customer_id,assignee_id,terms_json,created_by)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$this->org,$vehicle,$kind,$state,$start,$end,$label,$customer,$assignee,self::json($terms),$this->actor]);
            $id = (int)$this->db->lastInsertId();
            $this->history($vehicle,$id,'CREATE',['status'=>$state,'start'=>$start,'end'=>$end]);
            return $id;
        });
    }

    public function transition(int $id, bool $rental, string $action, array $input): void
    {
        $prior = $this->slot($id,$rental);
        $this->atomic(function () use ($id,$rental,$action,$input,$prior): void {
            $v = $this->lockVehicle((int)$prior['vehicle_id']);
            $row = $this->get('SELECT * FROM fleet_agenda WHERE organization_id=? AND vehicle_id=? AND id=? FOR UPDATE',[$this->org,$v['id'],$id]);
            if ($rental && in_array($action,['DEPOSIT_RECEIVED','DEPOSIT_REFUNDED'],true)) {
                $this->recordDeposit($row,$action,$input);
                return;
            }
            $allowed = match ($row['status'] ?? '') {
                'QUOTE' => ['CONFIRM','CANCEL'],
                'RESERVED' => $rental ? ['DELIVER','EXTEND','CANCEL'] : ['EXTEND','FINISH','CANCEL'],
                'OUT' => ['EXTEND','RETURN'],
                default => [],
            };
            if (!in_array($action,$allowed,true)) {
                throw new InvalidArgumentException('Operazione incompatibile con lo stato corrente.');
            }
            $terms = self::decode($row['terms_json']);
            $event = [];
            $now = date('Y-m-d H:i:s');
            $end = $row['ends_at'];
            $start = $row['starts_at'];
            $actualStart = $row['actual_start'];
            $actualEnd = $row['actual_end'];
            $state = $row['status'];
            if ($action === 'CONFIRM') {
                $this->assertFree($v,$start,$end,$id,0,true);
                $state = 'RESERVED';
            } elseif ($action === 'CANCEL') {
                $state = 'CANCELLED';
            } elseif ($action === 'EXTEND') {
                $end = self::datetime($input['ends_at'] ?? '');
                if ($end <= $row['ends_at'] || $end <= $now || $end > self::time($start)->modify('+5 years')->format('Y-m-d H:i:s')) {
                    throw new InvalidArgumentException('La proroga deve superare la fine attuale ed essere entro cinque anni dall’inizio.');
                }
                $this->assertFree($v,$start,$end,$id,0,$rental);
                $event = ['old_end'=>$row['ends_at'],'new_end'=>$end,'terms_before'=>$terms];
                if ($rental) {
                    $priced = self::price($terms['unit'],(int)$terms['rate_cents'],$start,$end);
                    $terms = $priced + $terms;
                }
            } elseif ($action === 'DELIVER' || $action === 'RETURN') {
                $km = self::integer($input['km'] ?? '',0,99999999,true);
                $fuel = self::integer($input['fuel'] ?? '',0,100,true);
                if ($km < (int)($v['odometer_km'] ?? 0)) {
                    throw new InvalidArgumentException('Il chilometraggio non può essere inferiore alla lettura corrente.');
                }
                if ($action === 'DELIVER') {
                    // The handover itself may not stack with another checked-out rental.
                    $alreadyOut = $this->get("SELECT id FROM fleet_agenda WHERE organization_id=? AND vehicle_id=? AND status='OUT' AND id<>? LIMIT 1",[$this->org,$v['id'],$id]);
                    if ($alreadyOut || $now < $start || $now >= $end) {
                        throw new InvalidArgumentException('Consegna fuori intervallo o veicolo non ancora riconsegnato.');
                    }
                    $this->assertFree($v,$now,$end,$id,0,true);
                    $actualStart = $now;
                    $state = 'OUT';
                } else {
                    $actualEnd = $now;
                    $state = 'CLOSED';
                    $terms['ending_reason'] = $now < $end ? 'EARLY' : ($now > $end ? 'LATE' : 'ON_TIME');
                }
                $event = ['km'=>$km,'fuel'=>$fuel,'damage'=>self::text($input['damage'] ?? '',1000),
                    'accessories'=>self::text($input['accessories'] ?? '',1000),'photo_id'=>$this->photo((int)$v['id'],$id,$input['photo_id'] ?? '')];
                if ($action === 'RETURN') {
                    $startEvent = $this->get("SELECT payload_json FROM fleet_history WHERE organization_id=? AND agenda_id=? AND action='DELIVER'",[$this->org,$id]);
                    $startKm = (int)(self::decode($startEvent['payload_json'] ?? '')['km'] ?? $km);
                    if ($km<$startKm) { throw new InvalidArgumentException('La riconsegna non può avere meno km della consegna.'); }
                    $event['driven_km'] = $km - $startKm;
                    $event['extra_km'] = $terms['included_km'] === null ? 0 : max(0,$event['driven_km'] - (int)$terms['included_km']);
                    $event['estimated_extra_cents'] = $event['extra_km'] * (int)$terms['extra_km_cents'];
                }
                $this->setOdometer((int)$v['id'],$km);
            } else {
                $state = 'CLOSED';
                $actualEnd = $now;
                $event = ['cost_cents'=>self::money($input['cost'] ?? ''),'outcome'=>self::text($input['notes'] ?? '',1000)];
            }
            $this->sql('UPDATE fleet_agenda SET status=?,ends_at=?,terms_json=?,actual_start=?,actual_end=? WHERE organization_id=? AND id=?',
                [$state,$end,self::json($terms),$actualStart,$actualEnd,$this->org,$id]);
            $this->history((int)$v['id'],$id,$action,$event+['status'=>$state]);
        });
    }

    private function recordDeposit(array $row,string $action,array $input): void
    {
        $key = is_string($input['event_key'] ?? null) ? $input['event_key'] : '';
        if (!preg_match('/\A[a-f0-9]{32}\z/',$key)) { throw new InvalidArgumentException('Aggiorna il modulo cauzione prima di registrare.'); }
        if ($this->get('SELECT id FROM fleet_history WHERE organization_id=? AND agenda_id=? AND event_key=?',[$this->org,$row['id'],$key])) { return; }
        $amount = self::money($input['deposit_amount'] ?? '',true);
        $terms = self::decode($row['terms_json']);
        $incoming = $action==='DEPOSIT_RECEIVED';
        $received = (int)($terms['deposit_received'] ?? 0);
        $refunded = (int)($terms['deposit_refunded'] ?? 0);
        if ($amount<1 || ($incoming && (!in_array($row['status'],['RESERVED','OUT'],true) || $received-$refunded+$amount>$terms['deposit_cents']))
            || (!$incoming && $amount>$received-$refunded)) {
            throw new InvalidArgumentException('Importo o stato non compatibile con la cauzione pattuita e il residuo.');
        }
        $terms['deposit_received'] = $received+($incoming?$amount:0);
        $terms['deposit_refunded'] = $refunded+($incoming?0:$amount);
        $this->sql('UPDATE fleet_agenda SET terms_json=? WHERE organization_id=? AND id=?',[self::json($terms),$this->org,$row['id']]);
        $this->history((int)$row['vehicle_id'],(int)$row['id'],$action,['amount_cents'=>$amount],$key);
    }

    public function recordOdometer(int $vehicle, mixed $raw, mixed $notes): void
    {
        $km = self::integer($raw,0,99999999,true);
        $this->atomic(function () use ($vehicle,$km,$notes): void {
            $v = $this->lockVehicle($vehicle);
            if ($km < (int)($v['odometer_km'] ?? 0)) {
                throw new InvalidArgumentException('La nuova lettura non può diminuire.');
            }
            $this->setOdometer($vehicle,$km);
            $this->history($vehicle,null,'ODOMETER',['before'=>$v['odometer_km'],'km'=>$km,'notes'=>self::text($notes,500)]);
        });
    }

    public function historyRows(int $vehicle, ?int $slot = null): array
    {
        return $this->rows('SELECT id,action,payload_json,actor_id,created_at FROM fleet_history WHERE organization_id=? AND vehicle_id=? '
            . ($slot === null ? 'AND agenda_id IS NULL' : 'AND agenda_id=?') . ' ORDER BY id DESC LIMIT 100',
            $slot === null ? [$this->org,$vehicle] : [$this->org,$vehicle,$slot]);
    }

    public function deadlines(int $vehicle = 0, bool $history = false): array
    {
        $today=date('Y-m-d');
        return $this->rows("SELECT d.*,v.plate,v.odometer_km,
              CASE WHEN d.closed_on IS NOT NULL THEN 'DONE'
                   WHEN d.due_on<=? OR d.due_km<=v.odometer_km THEN 'DUE'
                   WHEN d.due_on<=DATE_ADD(CAST(? AS DATE),INTERVAL d.remind_days DAY)
                        OR d.due_km<=v.odometer_km+d.remind_km THEN 'REMIND' ELSE 'LATER' END AS flag
             FROM fleet_deadlines d JOIN vehicles v ON v.organization_id=d.organization_id AND v.id=d.vehicle_id
             WHERE d.organization_id=? AND (?=0 OR d.vehicle_id=?)"
            . ($history ? '' : ' AND d.closed_on IS NULL AND v.archived=0')
            . " ORDER BY FIELD(flag,'DUE','REMIND','LATER','DONE'), d.due_on,d.id LIMIT 501",[$today,$today,$this->org,$vehicle,$vehicle]);
    }

    public function reminderCount(): int
    {
        return (int)$this->sql("SELECT COUNT(*) FROM fleet_deadlines d
            JOIN vehicles v ON v.id=d.vehicle_id AND v.organization_id=d.organization_id
            WHERE d.organization_id=? AND d.closed_on IS NULL AND v.archived=0
              AND (d.due_on<=DATE_ADD(CAST(? AS DATE),INTERVAL d.remind_days DAY)
                   OR d.due_km<=v.odometer_km+d.remind_km)",[$this->org,date('Y-m-d')])->fetchColumn();
    }

    public function addDeadline(int $vehicle, array $data): int
    {
        return $this->atomic(function () use ($vehicle,$data): int {
            $this->lockVehicle($vehicle);
            return $this->writeDeadline($vehicle,$data,null);
        });
    }

    public function finishDeadline(int $vehicle,int $id,array $data): void
    {
        $this->atomic(function () use ($vehicle,$id,$data): void {
            $this->lockVehicle($vehicle);
            $row = $this->get('SELECT * FROM fleet_deadlines WHERE organization_id=? AND vehicle_id=? AND id=? AND closed_on IS NULL FOR UPDATE',[$this->org,$vehicle,$id]);
            if (!$row) { throw new InvalidArgumentException('Scadenza non trovata o già chiusa.'); }
            $date = self::date($data['closed_on'] ?? date('Y-m-d'));
            if ($date > date('Y-m-d')) { throw new InvalidArgumentException('Il completamento non può essere futuro.'); }
            $nextDate = self::text($data['next_date'] ?? '',10);
            $nextKm = self::integer($data['next_km'] ?? '',0,99999999);
            if (($nextDate !== '' && self::date($nextDate) <= $date)
                || ($nextKm !== null && $row['due_km'] !== null && $nextKm <= (int)$row['due_km'])) {
                throw new InvalidArgumentException('La nuova data deve seguire il completamento e la soglia deve avanzare.');
            }
            $cost = self::money($data['cost'] ?? '');
            $this->sql('UPDATE fleet_deadlines SET closed_on=?,expense=?,outcome=?,closed_by=? WHERE organization_id=? AND id=?',
                [$date,$cost === null ? null : self::amount($cost),self::text($data['outcome'] ?? '',1000),$this->actor,$this->org,$id]);
            if ($nextDate !== '' || $nextKm !== null) {
                $this->writeDeadline($vehicle,['category'=>$row['category'],'label'=>$row['label'],'due_on'=>$nextDate,'due_km'=>$nextKm,
                    'remind_days'=>$row['remind_days'],'remind_km'=>$row['remind_km']],$id);
            }
        });
    }

    public function salesContext(int $id, string $kind, array $period, bool $lock = false): array
    {
        $row = $this->slot($id,true);
        if ($lock) {
            $this->lockOrganization();
            $this->lockVehicle((int)$row['vehicle_id'], false);
            $current = $this->get('SELECT * FROM fleet_agenda WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$id]);
            $row = $current + $row;
        }
        if (!$row['customer_id'] || !in_array($kind,['QUOTE','INVOICE'],true) || $row['status'] === 'CANCELLED') {
            throw new InvalidArgumentException('Pratica o cliente non disponibili per il documento.');
        }
        $terms = self::decode($row['terms_json']);
        $start = $row['starts_at'];
        $end = $row['ends_at'];
        if ($kind === 'INVOICE') {
            if ($row['status'] === 'QUOTE') { throw new InvalidArgumentException('Conferma prima la prenotazione.'); }
            if ($row['status'] === 'CLOSED' && $row['actual_end'] && $row['actual_end'] < $end) {
                $end = $row['actual_end'];
            }
            if ($terms['billing'] === 'PERIODIC') {
                [$from,$to] = self::interval($period);
                if ($from < $start || $to > $end) { throw new InvalidArgumentException('Il periodo deve rientrare nella durata effettiva del noleggio.'); }
                $start = $from; $end = $to;
            }
        }
        if ($end <= $start) { throw new InvalidArgumentException('Il periodo non contiene una durata fatturabile.'); }
        $duplicate = $this->get("SELECT d.id,d.number FROM fleet_sales_links l JOIN documents d ON d.id=l.document_id AND d.organization_id=l.organization_id
           WHERE l.organization_id=? AND l.agenda_id=? AND l.kind=? AND (l.kind='QUOTE' OR (l.period_start<? AND l.period_end>?)) LIMIT 1"
            . ($lock ? ' FOR UPDATE' : ''),
           [$this->org,$id,$kind,$end,$start]);
        if ($duplicate) { throw new InvalidArgumentException('Esiste già un documento collegato per questo periodo: ' . $duplicate['number']); }
        $price = self::price($terms['unit'],(int)$terms['rate_cents'],$start,$end);
        return ['slot'=>$row,'kind'=>$kind,'start'=>$start,'end'=>$end,'price'=>$price,
            'label'=>'Noleggio ' . $row['plate'] . ' · ' . substr($start,0,16) . ' / ' . substr($end,0,16)];
    }

    public function attachSales(array $context,int $document): void
    {
        if (!$this->db->inTransaction()) { throw new \LogicException('Expected an active sales transaction.'); }
        $row = $context['slot'];
        $this->sql('INSERT INTO fleet_sales_links(organization_id,vehicle_id,agenda_id,document_id,kind,period_start,period_end) VALUES(?,?,?,?,?,?,?)',
            [$this->org,$row['vehicle_id'],$row['id'],$document,$context['kind'],$context['start'],$context['end']]);
    }

    public function linkedSales(int $id): array
    {
        return $this->rows('SELECT l.kind,l.period_start,l.period_end,d.id,d.number,d.status,d.total FROM fleet_sales_links l
            JOIN documents d ON d.organization_id=l.organization_id AND d.id=l.document_id
            WHERE l.organization_id=? AND l.agenda_id=? ORDER BY l.period_start,l.id',[$this->org,$id]);
    }

    public function legacyWrite(?int $id,array $values): void
    {
        $this->lockOrganization();
        if (!in_array($values['status'] ?? '',['ACTIVE','EXPIRING'],true)) { return; }
        if ($id!==null) {
            $current=$this->get('SELECT status,vehicle_plate,start_date,end_date FROM rental_contracts WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$id]);
            if ($current && in_array($current['status'],['ACTIVE','EXPIRING'],true)
                && self::plate((string)$current['vehicle_plate'])===self::plate((string)($values['vehicle_plate'] ?? ''))
                && $current['start_date']===($values['start_date'] ?? null) && $current['end_date']===($values['end_date'] ?? null)) {
                return; // A legacy edit that does not change occupancy remains possible.
            }
        }
        $start = self::date($values['start_date'] ?? '');
        $end = self::date($values['end_date'] ?? '');
        if ($end < $start) { throw new InvalidArgumentException('La fine del contratto non può precedere l’inizio.'); }
        $plate = self::plate((string)($values['vehicle_plate'] ?? ''));
        $vehicles = $this->rows("SELECT v.* FROM vehicles v LEFT JOIN vehicle_rental_links l
            ON l.organization_id=v.organization_id AND l.vehicle_id=v.id AND l.rental_contract_id=?
            WHERE v.organization_id=? AND (l.rental_contract_id IS NOT NULL OR (?<>'' AND v.plate=?)) ORDER BY v.id",[$id,$this->org,$plate,$plate]);
        foreach ($vehicles as $vehicle) {
            $this->assertFree($this->lockVehicle((int)$vehicle['id'],false),$start.' 00:00:00',
                self::time($end)->modify('+1 day')->format('Y-m-d H:i:s'),0,$id ?? 0);
        }
    }

    public function checkLegacyLink(int $vehicle,int $contract): void
    {
        $this->lockOrganization();
        $v = $this->lockVehicle($vehicle);
        $legacy = $this->get('SELECT start_date,end_date,status FROM rental_contracts WHERE organization_id=? AND id=?',[$this->org,$contract]);
        if ($legacy && in_array($legacy['status'],['ACTIVE','EXPIRING'],true)) {
            $this->assertFree($v,$legacy['start_date'].' 00:00:00',self::time($legacy['end_date'])->modify('+1 day')->format('Y-m-d H:i:s'),0,$contract,true);
        }
    }

    public function assertVehicleChange(array $vehicle,string $plate,bool $archived): void
    {
        $now=date('Y-m-d H:i:s');
        if ($archived && !$vehicle['archived']
            && $this->get("SELECT id FROM fleet_agenda WHERE organization_id=? AND vehicle_id=? AND (status='OUT' OR (status='RESERVED' AND ends_at>?)) LIMIT 1",
                [$this->org,$vehicle['id'],$now])) {
            throw new InvalidArgumentException('Il veicolo ha occupazioni attive o future. Chiudile o annullale prima di archiviarlo.');
        }
        if ($archived && !$vehicle['archived'] && $this->get("SELECT c.id FROM rental_contracts c LEFT JOIN vehicle_rental_links l
            ON l.organization_id=c.organization_id AND l.rental_contract_id=c.id
            WHERE c.organization_id=? AND c.status IN ('ACTIVE','EXPIRING') AND c.end_date>=?
              AND (l.vehicle_id=? OR (l.vehicle_id IS NULL AND UPPER(REPLACE(REPLACE(TRIM(c.vehicle_plate),' ',''),'-',''))=?)) LIMIT 1",
            [$this->org,substr($now,0,10),$vehicle['id'],$vehicle['plate']])) {
            throw new InvalidArgumentException('Il veicolo è ancora impegnato da un contratto Noleggio storico.');
        }
        if ($plate !== $vehicle['plate']) {
            $slots = $this->rows("SELECT id,starts_at,ends_at FROM fleet_agenda WHERE organization_id=? AND vehicle_id=? AND status IN ('RESERVED','OUT') AND ends_at>?",
                [$this->org,$vehicle['id'],$now]);
            foreach ($slots as $slot) {
                $this->assertFree(array_replace($vehicle,['plate'=>$plate]),$slot['starts_at'],$slot['ends_at'],(int)$slot['id']);
            }
        }
    }

    public function lockOrganization(): void
    {
        if (!$this->db->inTransaction()) { throw new \LogicException('Fleet operations require an active transaction.'); }
        $this->get('SELECT id FROM organizations WHERE id=? FOR UPDATE',[$this->org]);
    }

    private function assertFree(array $v,string $start,string $end,int $skip = 0,int $skipLegacy = 0,bool $rental = false): void
    {
        $hit = $this->get("SELECT id FROM fleet_agenda WHERE organization_id=? AND vehicle_id=? AND id<>?
           AND status IN ('RESERVED','OUT') AND starts_at<? AND (ends_at>? OR (status='OUT' AND ends_at<=?)) LIMIT 1",
           [$this->org,$v['id'],$skip,$end,$start,date('Y-m-d H:i:s')]);
        if ($hit) { throw new InvalidArgumentException('Veicolo occupato nell’intervallo: controlla prenotazioni, assegnazioni o manutenzioni.'); }
        $hit = $this->get("SELECT c.id FROM rental_contracts c LEFT JOIN vehicle_rental_links l
           ON l.organization_id=c.organization_id AND l.rental_contract_id=c.id
           WHERE c.organization_id=? AND c.id<>? AND c.status IN ('ACTIVE','EXPIRING')
             AND c.start_date<? AND DATE_ADD(c.end_date, INTERVAL 1 DAY)>?
             AND (l.vehicle_id=? OR (l.vehicle_id IS NULL AND UPPER(REPLACE(REPLACE(TRIM(c.vehicle_plate),' ',''),'-',''))=?)) LIMIT 1",
            [$this->org,$skipLegacy,$end,$start,$v['id'],$v['plate']]);
        if ($hit) { throw new InvalidArgumentException('Possibile sovrapposizione con un contratto Noleggio storico.'); }
        if ($rental && $this->get("SELECT c.id FROM rental_contracts c LEFT JOIN vehicle_rental_links l
            ON l.organization_id=c.organization_id AND l.rental_contract_id=c.id
            WHERE c.organization_id=? AND c.id<>? AND c.status IN ('ACTIVE','EXPIRING') AND l.vehicle_id IS NULL
             AND COALESCE(TRIM(c.vehicle_plate),'')='' AND c.start_date<? AND DATE_ADD(c.end_date,INTERVAL 1 DAY)>? LIMIT 1",
            [$this->org,$skipLegacy,$end,$start])) {
            throw new InvalidArgumentException('Un contratto storico senza veicolo identificato copre il periodo: collegalo esplicitamente prima di prenotare.');
        }
    }

    private function writeDeadline(int $vehicle,array $data,?int $previous): int
    {
        $category=self::option($data['category'] ?? '',self::CATEGORIES);
        $raw=$data['due_on'] ?? '';
        $day=$raw==='' ? null : self::date($raw);
        $km=self::integer($data['due_km'] ?? '',0,99999999);
        if ($day===null && ($category!=='SERVICE' || $km===null)) {
            throw new InvalidArgumentException('Indica la data, oppure una soglia km per la manutenzione.');
        }
        $this->sql('INSERT INTO fleet_deadlines(organization_id,vehicle_id,category,label,due_on,due_km,remind_days,remind_km,previous_id,created_by)
             VALUES(?,?,?,?,?,?,?,?,?,?)',[$this->org,$vehicle,$category,
            self::text($data['label'] ?? '',120,true),$day,
            $km,self::integer($data['remind_days'] ?? '',0,365) ?? 0,
            self::integer($data['remind_km'] ?? '',0,99999999) ?? 0,$previous,$this->actor]);
        return (int)$this->db->lastInsertId();
    }

    private function lockVehicle(int $id,bool $active = true): array
    {
        $row = $this->get('SELECT * FROM vehicles WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$id]);
        if (!$row || ($active && $row['archived'])) { throw new InvalidArgumentException('Veicolo non disponibile.'); }
        return $row;
    }

    private function photo(int $vehicle,int $slot,mixed $raw): ?int
    {
        $id = self::integer($raw,1,PHP_INT_MAX);
        if ($id !== null && !in_array($id,array_map('intval',array_column($this->photos($vehicle,$slot),'id')),true)) {
            throw new InvalidArgumentException('Seleziona una fotografia caricata per questa pratica.');
        }
        return $id;
    }

    public function photos(int $vehicle,int $slot): array
    {
        return $this->rows("SELECT d.id,d.title FROM fleet_history h JOIN vehicle_documents d
              ON d.organization_id=h.organization_id AND d.vehicle_id=h.vehicle_id
              AND d.id=CAST(JSON_UNQUOTE(JSON_EXTRACT(h.payload_json,'$.photo_id')) AS UNSIGNED)
            WHERE h.organization_id=? AND h.vehicle_id=? AND h.agenda_id=? AND h.action='PHOTO_ADDED' ORDER BY d.id DESC",
            [$this->org,$vehicle,$slot]);
    }

    public function addPhoto(int $slot,string $title,string $bytes): void
    {
        $prior=$this->slot($slot,true);
        $this->atomic(function () use($slot,$prior,$title,$bytes): void {
            $vehicle=(int)$prior['vehicle_id']; $this->lockVehicle($vehicle);
            $row=$this->get('SELECT status FROM fleet_agenda WHERE organization_id=? AND id=? FOR UPDATE',[$this->org,$slot]);
            if (!$row || !in_array($row['status'],['RESERVED','OUT'],true)) {
                throw new InvalidArgumentException('La pratica non è aperta per il verbale.');
            }
            $photo=(new VehicleService($this->db,$this->org,$this->actor))->addDocument($vehicle,$title,$bytes);
            $this->history($vehicle,$slot,'PHOTO_ADDED',['photo_id'=>$photo]);
        });
    }

    private function setOdometer(int $vehicle,int $km): void
    {
        $this->sql('UPDATE vehicles SET odometer_km=?,revision=revision+1,updated_by=? WHERE organization_id=? AND id=?',
            [$km,$this->actor,$this->org,$vehicle]);
    }

    private function history(int $vehicle,?int $slot,string $action,array $payload,?string $key = null): void
    {
        $this->sql('INSERT INTO fleet_history(organization_id,vehicle_id,agenda_id,action,event_key,payload_json,actor_id) VALUES(?,?,?,?,?,?,?)',
            [$this->org,$vehicle,$slot,$action,$key,self::json($payload),$this->actor]);
    }

    private static function terms(array $data,string $start,string $end): array
    {
        $unit = self::option($data['unit'] ?? '',self::UNITS);
        $rate = self::money($data['rate'] ?? '',true);
        return self::price($unit,$rate,$start,$end) + [
            'unit'=>$unit,'rate_cents'=>$rate,'deposit_cents'=>self::money($data['deposit'] ?? '') ?? 0,
            'included_km'=>self::integer($data['included_km'] ?? '',0,99999999),
            'extra_km_cents'=>self::money($data['extra_km'] ?? '') ?? 0,
            'billing'=>self::option($data['billing'] ?? '',['SINGLE'=>1,'PERIODIC'=>1]),
            'conditions'=>self::text($data['notes'] ?? '',2000),
        ];
    }

    public static function price(string $unit,int $rate,string $start,string $end): array
    {
        $a = self::time($start); $b = self::time($end);
        if ($b <= $a) { throw new InvalidArgumentException('La fine deve seguire l’inizio.'); }
        if ($unit === 'MONTH') {
            $units = 0;
            do {
                $target = $a->modify('first day of this month')->modify('+' . ++$units . ' months');
                $target = $target->setDate((int)$target->format('Y'),(int)$target->format('n'),min((int)$a->format('j'),(int)$target->format('t')));
            } while ($target < $b && $units < 61);
        } else {
            $seconds = match ($unit) { 'HOUR'=>3600,'DAY'=>86400,'WEEK'=>604800,default=>throw new InvalidArgumentException('Tariffa non valida.') };
            $units = (int)ceil(($b->getTimestamp()-$a->getTimestamp())/$seconds);
        }
        $subtotal = $units*$rate;
        if ($subtotal > 99999999999) { throw new InvalidArgumentException('Importo operativo troppo elevato.'); }
        return ['units'=>$units,'subtotal_cents'=>$subtotal];
    }

    public static function amount(int $cents): string { return number_format($cents/100,2,'.',''); }
    public static function decode(string $value): array { return (array)json_decode($value,true); }
    private static function json(array $value): string { return json_encode($value,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE); }
    private static function plate(string $value): string { return strtoupper(str_replace([' ','-'],'',trim($value))); }
    private static function time(string $value): DateTimeImmutable { return new DateTimeImmutable($value,new DateTimeZone('UTC')); }

    public static function date(mixed $value): string
    {
        $value = is_scalar($value) ? (string)$value : '';
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $value || (int)$parsed->format('Y') < 1900) { throw new InvalidArgumentException('Data non valida.'); }
        return $value;
    }

    private static function datetime(mixed $value): string
    {
        $value = is_scalar($value) ? (string)$value : '';
        $parts = str_replace('T',' ',$value);
        if (strlen($parts) === 16) { $parts .= ':00'; }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$parts,new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $parts || (int)$parsed->format('Y') < 1900) {
            throw new InvalidArgumentException('Indica data e ora valide.');
        }
        return $parts;
    }

    private static function interval(array $data): array
    {
        $start = self::datetime($data['starts_at'] ?? ''); $end = self::datetime($data['ends_at'] ?? '');
        if ($end <= $start || $end > self::time($start)->modify('+5 years')->format('Y-m-d H:i:s')) {
            throw new InvalidArgumentException('Intervallo non valido o superiore a cinque anni.');
        }
        return [$start,$end];
    }

    private static function option(mixed $value,array $allowed): string
    {
        if (!is_string($value) || !array_key_exists($value,$allowed)) { throw new InvalidArgumentException('Opzione non valida.'); }
        return $value;
    }

    private static function text(mixed $value,int $max,bool $required = false): string
    {
        $value = is_scalar($value) ? trim((string)$value) : '';
        if (!mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$max || ($required && $value==='')) {
            throw new InvalidArgumentException('Controlla i campi obbligatori e la lunghezza dei testi.');
        }
        return $value;
    }

    private static function integer(mixed $value,int $min,int $max,bool $required = false): ?int
    {
        if (($value === '' || $value === null) && !$required) { return null; }
        $result = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
        if ($result === false) { throw new InvalidArgumentException('Valore intero fuori intervallo.'); }
        return $result;
    }

    private static function money(mixed $value,bool $required = false): ?int
    {
        if ($value === '' && !$required) { return null; }
        if (!is_scalar($value) || !preg_match('/^\d{1,7}(?:[.,]\d{1,2})?$/D',(string)$value)) { throw new InvalidArgumentException('Importo non valido.'); }
        [$whole,$decimal] = array_pad(explode('.',str_replace(',','.',(string)$value),2),2,'');
        return (int)$whole*100+(int)str_pad($decimal,2,'0');
    }

    private function atomic(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $this->lockOrganization();
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    private function sql(string $sql,array $args): \PDOStatement { $s=$this->db->prepare($sql); $s->execute($args); return $s; }
    private function get(string $sql,array $args): array|false { return $this->sql($sql,$args)->fetch(PDO::FETCH_ASSOC); }
    private function rows(string $sql,array $args): array { return $this->sql($sql,$args)->fetchAll(PDO::FETCH_ASSOC); }
}
