<?php

declare(strict_types=1);

namespace Luna\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
use Luna\Core\Auth;
use Luna\Core\ModuleManager;
use Luna\Core\PermissionGate;
use Luna\Core\SystemHealth;
use Luna\Service\FleetService;
use Luna\Service\TabularExportService;
use Luna\Service\VehicleService;
use RuntimeException;

final class FleetController extends BaseController
{
    public function calendar(): never { $this->board(false); }
    public function rentals(): never { $this->board(true); }
    public function activity(string $id): never { $this->detail((int)$id,false); }
    public function rental(string $id): never { $this->detail((int)$id,true); }
    public function addActivity(): never { $this->create(false); }
    public function addRental(): never { $this->create(true); }
    public function changeActivity(string $id): never { $this->change((int)$id,false); }
    public function changeRental(string $id): never { $this->change((int)$id,true); }

    public function contract(string $id): never
    {
        $this->authorize('rental','read');
        try {
            $slot=$this->fleet()->slot((int)$id,true);
            if ($slot['status']==='QUOTE') { throw new InvalidArgumentException('Il noleggio non è confermato.'); }
        } catch (InvalidArgumentException $exception) {
            $this->view->render('error',['title'=>'Contratto non disponibile','message'=>$exception->getMessage()],404);
        }
        $terms=FleetService::decode($slot['terms_json']);
        $this->view->render('operations/fleet-contract',compact('slot','terms')+['title'=>'Scheda contrattuale']);
    }

    public function addPhoto(string $id): never
    {
        $this->authorize('rental','write');
        $this->perform($this->path(true).'/'.(int)$id,function () use($id): void {
            $bytes=VehicleController::uploadedAttachment();
            if (!in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes),['image/jpeg','image/png'],true)) {
                throw new InvalidArgumentException('Seleziona una foto JPEG o PNG.');
            }
            $this->fleet()->addPhoto((int)$id,(string)($_POST['title'] ?? ''),$bytes);
        },'Fotografia del veicolo caricata. Selezionala nel verbale.');
    }

    public function getPhoto(string $id,string $photo): never
    {
        $this->authorize('rental','export');
        try {
            $slot=$this->fleet()->slot((int)$id,true);
            if (!in_array((int)$photo,array_map('intval',array_column($this->fleet()->photos((int)$slot['vehicle_id'],(int)$id),'id')),true)) {
                throw new InvalidArgumentException('Fotografia non associata.');
            }
            $file=(new VehicleService($this->db,Auth::organizationId(),Auth::id()))->document((int)$slot['vehicle_id'],(int)$photo);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->view->render('error',['title'=>'Fotografia non disponibile'],404);
        }
        VehicleController::sendAttachment($file);
    }

    public function rentalVehicle(): never
    {
        $this->authorize('rental','write');
        $this->perform('/operations/rental/planning', function (): void {
            (new VehicleService($this->db,Auth::organizationId(),Auth::id()))->save(null,$_POST);
        },'Veicolo disponibile nel parco noleggio.');
    }

    public function profile(string $id): never
    {
        $this->authorize('vehicles','write');
        $this->perform('/operations/vehicles/' . (int)$id, fn ()=>$this->fleet()->saveProfile((int)$id,$_POST),'Profilo tecnico e disponibilità aggiornati.');
    }

    public function odometer(string $id): never
    {
        $this->authorize('vehicles','write');
        $this->perform('/operations/vehicles/' . (int)$id,
            fn ()=>$this->fleet()->recordOdometer((int)$id,$_POST['km'] ?? '',$_POST['notes'] ?? ''),'Lettura registrata nello storico.');
    }

    public function addDeadline(string $id): never
    {
        $this->authorize('vehicles','write');
        $this->perform('/operations/vehicles/' . (int)$id, fn ()=>$this->fleet()->addDeadline((int)$id,$_POST),'Scadenza pianificata.');
    }

    public function closeDeadline(string $id,string $deadline): never
    {
        $this->authorize('vehicles','write');
        $this->perform('/operations/vehicles/' . (int)$id, fn ()=>$this->fleet()->finishDeadline((int)$id,(int)$deadline,$_POST),'Esito e rinnovo registrati.');
    }

    public function export(string $format): never
    {
        $this->authorize('vehicles','export');
        $this->stream($format,false);
    }

    public function exportRental(string $format): never
    {
        $this->authorize('rental','export');
        $this->stream($format,true);
    }

    private function stream(string $format,bool $rental): never
    {
        $format=strtolower($format);
        if (!in_array($format,['csv','xlsx','pdf'],true)) {
            $this->redirect($this->path($rental),'Formato di esportazione non supportato.','error');
        }
        [$first,$last,$vehicle] = $this->filters();
        $rows = $this->fleet()->agenda($first,$last,$vehicle,$rental,$this->rentalVisible());
        $columns = [
            ['key'=>'plate','label'=>'Targa'],['key'=>'label','label'=>'Attività'],['key'=>'kind','label'=>'Tipo'],
            ['key'=>'starts_at','label'=>'Inizio'],['key'=>'ends_at','label'=>'Fine'],['key'=>'status','label'=>'Stato'],
        ];
        if ($rental) { $columns[] = ['key'=>'customer_name','label'=>'Cliente']; }
        if (count($rows)>500) {
            $this->redirect($this->path($rental),'Per esportare, restringi il periodo o il filtro veicolo.','error');
        }
        foreach ($rows as &$row) {
            $row['kind'] = FleetService::KINDS[$row['kind']];
            $row['status'] = FleetService::STATES[$row['status']];
            if ($format==='csv') {
                foreach (['plate','label','customer_name'] as $key) {
                    if (isset($row[$key]) && preg_match('/^\s*[=+\-@]/u',(string)$row[$key])) { $row[$key]="'".$row[$key]; }
                }
            }
        }
        unset($row);
        (new TabularExportService())->stream($format,$rental?'Agenda Noleggio':'Agenda Veicoli',$columns,$rows,
            ['Periodo'=>substr($first,0,10) . ' / ' . (new DateTimeImmutable($last))->modify('-1 day')->format('Y-m-d')],
            Auth::organizationName(),$rental?'agenda-noleggio':'agenda-veicoli');
    }

    private function board(bool $rental): never
    {
        $module = $rental ? 'rental' : 'vehicles';
        $this->authorize($module,'read');
        [$first,$last,$vehicle] = $this->filters();
        $service = $this->fleet();
        $showRentals = $this->rentalVisible();
        $events = $service->agenda($first,$last,$vehicle,$rental,$showRentals);
        if ($rental) {
            $events = array_merge($events,$service->blockedCalendar($first,$last,$vehicle));
            usort($events,static fn ($a,$b)=>[$a['starts_at'],$a['id']]<=>[$b['starts_at'],$b['id']]);
        }
        $overflow = count($events)>500;
        $events = array_slice($events,0,500);
        $legacy = $showRentals ? $service->rentalLegacy($first,$last,$vehicle) : [];
        $vehicles = $service->vehicleChoices();
        $search = is_string($_GET['party'] ?? null) ? trim($_GET['party']) : '';
        $parties = $this->allows($module.'.write') ? $service->partyChoices($rental,$search) : [];
        $deadlines = $rental ? [] : $service->deadlines($vehicle);
        $from = substr($first,0,10);
        $to = (new DateTimeImmutable($last))->modify('-1 day')->format('Y-m-d');
        $path = $this->path($rental);
        $this->view->render('operations/fleet-board',compact('rental','events','legacy','vehicles','parties','deadlines','from','to','vehicle','search','path','overflow','showRentals')+[
            'title'=>$rental?'Noleggio · Prenotazioni':'Veicoli · Agenda e scadenze',
            'canWrite'=>$this->allows($module.'.write'),'canExport'=>$this->allows($module.'.export'),
        ]);
    }

    private function detail(int $id,bool $rental): never
    {
        $module = $rental?'rental':'vehicles';
        $this->authorize($module,'read');
        $service = $this->fleet();
        try { $slot = $service->slot($id,$rental); }
        catch (InvalidArgumentException $exception) {
            $this->view->render('error',['title'=>'Attività non trovata','message'=>$exception->getMessage()],404);
        }
        $path = $this->path($rental);
        $terms = FleetService::decode($slot['terms_json']);
        $history = $service->historyRows((int)$slot['vehicle_id'],$id);
        $docs = $rental && $this->sales('read') ? $service->linkedSales($id) : [];
        $photos = $rental ? $service->photos((int)$slot['vehicle_id'],$id) : [];
        $this->view->render('operations/fleet-activity',compact('slot','terms','history','docs','photos','path','rental')+[
            'title'=>$slot['label'],'canWrite'=>$this->allows($module.'.write'),'canCreateSales'=>$this->sales('write') && $this->allows($module.'.write'),
        ]);
    }

    private function create(bool $rental): never
    {
        $this->authorize($rental?'rental':'vehicles','write');
        $path = $this->path($rental);
        try { $id=$this->fleet()->createSlot((int)($_POST['vehicle_id'] ?? 0),$rental,$_POST); }
        catch (InvalidArgumentException $exception) { $this->redirect($path,$exception->getMessage(),'error'); }
        $this->redirect($path.'/'.$id,'Attività registrata.');
    }

    private function change(int $id,bool $rental): never
    {
        $this->authorize($rental?'rental':'vehicles','write');
        $this->perform($this->path($rental).'/'.$id,
            fn ()=>$this->fleet()->transition($id,$rental,(string)($_POST['action'] ?? ''),$_POST),'Variazione registrata.');
    }

    private function filters(): array
    {
        try {
            $from = new DateTimeImmutable(FleetService::date($_GET['from'] ?? date('Y-m-01')));
            $to = new DateTimeImmutable(FleetService::date($_GET['to'] ?? $from->modify('last day of this month')->format('Y-m-d')));
            if ($to < $from || $to > $from->modify('+92 days')) {
                throw new InvalidArgumentException('Intervallo massimo 93 giorni.');
            }
        } catch (InvalidArgumentException) {
            $from = new DateTimeImmutable(date('Y-m-01')); $to = $from->modify('last day of this month');
        }
        return [$from->format('Y-m-d 00:00:00'),$to->modify('+1 day')->format('Y-m-d 00:00:00'),max(0,(int)($_GET['vehicle'] ?? 0))];
    }

    private function perform(string $path,callable $fn,string $message): never
    {
        try { $fn(); }
        catch (InvalidArgumentException $exception) { $this->redirect($path,$exception->getMessage(),'error'); }
        $this->redirect($path,$message);
    }

    private function path(bool $rental): string { return $rental?'/operations/rental/planning':'/operations/vehicles/calendar'; }
    private function fleet(): FleetService { return new FleetService($this->db,Auth::organizationId(),Auth::id()); }
    private function allows(string $grant): bool { return (new PermissionGate($this->config['permissions']))->allows((string)(Auth::user()['role'] ?? ''),$grant); }
    private function sales(string $action): bool { return $this->module('sales') && $this->allows('sales.'.$action); }
    private function rentalVisible(): bool { return $this->module('rental') && $this->allows('rental.read'); }
    private function module(string $key): bool { return (new ModuleManager($this->db,$this->config['features'],Auth::organizationId()))->enabled($key); }
    private function authorize(string $feature,string $action): void
    {
        $this->requireFeature($feature);
        $this->requirePermission($feature.'.'.$action);
        if (!SystemHealth::tableExists($this->db,'fleet_history') || !SystemHealth::tableExists($this->db,'fleet_sales_links')) {
            $this->view->render('error',['title'=>'Agenda non inizializzata','message'=>'Aggiorna lo schema prima di usare la pianificazione.'],503);
        }
    }
}
