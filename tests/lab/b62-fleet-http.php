<?php

declare(strict_types=1);

use Luna\Service\FleetService;
use Luna\Service\VehicleOcr;
use Luna\Service\WorkspaceService;
require_once dirname(__DIR__,2).'/vendor/autoload.php';

$proposal=VehicleOcr::proposal("(A) ZZ123XY\n(B) 22/06/2022\n(D.1) FORMA\n(D.3) CAMPIONE\n(E) VF7TEST0000000000\n(P.2) XX\n(P.3) BENZINA\n(S.1) 5");
$assert($proposal['fields']['plate']==='ZZ123XY' && $proposal['fields']['registration_date']==='2022-06-22'
    && $proposal['fields']['fuel']==='BENZINA' && isset($proposal['warnings']['power'],$proposal['warnings']['category']),
    'Fleet OCR structured EU fields, normalised date, uncertain and missing values');
$month=FleetService::price('MONTH',10000,'2037-01-31 10:00:00','2037-02-28 10:00:00');
$week=FleetService::price('WEEK',20000,'2037-02-01 10:00:00','2037-02-08 10:01:00');
$day=FleetService::price('DAY',6500,'2037-02-01 10:00:00','2037-02-02 10:00:00');
$hour=FleetService::price('HOUR',3000,'2037-02-01 10:00:00','2037-02-01 11:01:00');
$assert([$month['subtotal_cents'],$week['subtotal_cents'],$day['subtotal_cents'],$hour['subtotal_cents']]===[10000,40000,6500,6000],
    'Fleet hourly, daily, weekly and month-end commercial rates have numeric expectations');

$modules(true,true);
$base='/operations/vehicles';
$calendar=$base.'/calendar';
$planner='/operations/rental/planning';
[$code,, $fleetVehiclePath]=$request($base,$ownerCookie,['plate'=>'ZZ123XY','make'=>'Forma','model'=>'Campione','odometer_km'=>'49800','_token'=>$nonceToken]);
$fleetVehicle=(int)basename($fleetVehiclePath);
$assert($code===302 && $fleetVehicle>0,'Fleet dedicated operational example vehicle');
$post=static fn(string $url,array $data): array=>$request($url,$ownerCookie,$data+['_token'=>$nonceToken]);
$post($fleetVehiclePath.'/profile',['tenure'=>'LEASING','category'=>'M1','fuel'=>'Ibrida','power'=>'74','seats'=>'5','reference'=>'Contratto laboratorio']);
$assert($db->query("SELECT tenure FROM fleet_profiles WHERE vehicle_id=$fleetVehicle")->fetchColumn()==='LEASING','Fleet operational title and technical profile saved');
$post($fleetVehiclePath.'/deadlines',['category'=>'SERVICE','label'=>'Tagliando sintetico','due_on'=>'2099-12-01',
    'due_km'=>'50000','remind_km'=>'300','remind_days'=>'30']);
$due=(int)$db->query("SELECT id FROM fleet_deadlines WHERE vehicle_id=$fleetVehicle")->fetchColumn();
[$code,$state]=$request($calendar.'?vehicle='.$fleetVehicle,$ownerCookie);
$assert($code===200 && str_contains($state,'Tagliando sintetico') && str_contains($state,'Promemoria'),'Fleet 49800 km warns at 300 km from service');
$post($fleetVehiclePath.'/odometer',['km'=>'50100','notes'=>'Passaggio soglia']);
$post($fleetVehiclePath.'/odometer',['km'=>'49000']);
$odometer=static fn(): int=>(int)$db->query("SELECT odometer_km FROM vehicles WHERE id=$fleetVehicle")->fetchColumn();
$assert($odometer()===50100,'Fleet odometer history cannot accept a decreasing reading');
$post($fleetVehiclePath.'/deadlines/'.$due,['closed_on'=>'2025-03-01','next_date'=>'2099-12-01','next_km'=>'60000','cost'=>'123,45','outcome'=>'Controllo eseguito']);
$post($fleetVehiclePath.'/deadlines/'.$due,['closed_on'=>'2025-03-02','next_date'=>'2099-12-01','next_km'=>'65000','cost'=>'300']);
$deadlineState=$db->query("SELECT CONCAT(closed_on,':',expense) FROM fleet_deadlines WHERE id=$due")->fetchColumn();
$assert($deadlineState==='2025-03-01:123.45' && (int)$db->query("SELECT COUNT(*) FROM fleet_deadlines WHERE previous_id=$due AND due_km=60000")->fetchColumn()===1,
    'Fleet maintenance expense and linked renewal survive repeat completion');

$tomorrow=(new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$day2=(new DateTimeImmutable('tomorrow +1 day'))->format('Y-m-d');
$post($fleetVehiclePath.'/deadlines',['category'=>'INSURANCE','label'=>'Rinnovo assicurazione di prova','due_on'=>$tomorrow,'remind_days'=>'30']);
$post($fleetVehiclePath.'/deadlines',['category'=>'SERVICE','label'=>'Solo chilometraggio','due_km'=>'62000','remind_km'=>'1000']);
$assert((int)$db->query("SELECT COUNT(*) FROM fleet_deadlines WHERE vehicle_id=$fleetVehicle AND due_on IS NULL AND due_km=62000")->fetchColumn()===1,
    'Fleet a service reminder can be kilometre-only');
(new WorkspaceService($db,$orgA,$owner))->refreshOperationalNotifications();
$assert((int)$db->query("SELECT COUNT(*) FROM workspace_notifications WHERE organization_id=$orgA AND user_id=$owner AND dedupe_key='fleet-deadlines:user:$owner'
    AND expires_at IS NULL")->fetchColumn()===1,'Fleet reminders integrate with existing workspace notifications');
$future=['starts_at'=>$tomorrow.'T08:00','ends_at'=>$tomorrow.'T11:00'];
[$code,, $assignment]=$post($calendar,$future+['vehicle_id'=>$fleetVehicle,'kind'=>'ASSIGNMENT','assignee_id'=>$owner,'label'=>'Assegnazione interna sintetica']);
$assert($code===302 && (int)basename($assignment)>0,'Fleet internal assignment reserves the same agenda as rentals');
$rentalData=['vehicle_id'=>$fleetVehicle,'customer_id'=>$customer,'unit'=>'DAY','rate'=>'100,00','deposit'=>'50','included_km'=>'100',
    'extra_km'=>'0,50','billing'=>'PERIODIC','label'=>'Noleggio dimostrativo','notes'=>'Condizioni di prova.'];
[$code,, $quote]=$post($planner,$future+$rentalData+['mode'=>'QUOTE']);
$quoteId=(int)basename($quote);
$post($quote,['action'=>'CONFIRM']);
$slotState=static fn (int $id): string=>(string)$db->query("SELECT status FROM fleet_agenda WHERE id=$id")->fetchColumn();
$assert($code===302 && $slotState($quoteId)==='QUOTE','Fleet quote may be recorded but cannot displace an assignment');
$post($assignment,['action'=>'CANCEL']);
$post($quote,['action'=>'CONFIRM']);
$service=['starts_at'=>$tomorrow.'T11:00','ends_at'=>$day2.'T13:00','kind'=>'SERVICE','vehicle_id'=>$fleetVehicle,'label'=>'Fermo in officina'];
[$code,, $work]=$post($calendar,$service);
$post($quote,['action'=>'EXTEND','ends_at'=>$tomorrow.'T12:00']);
$assert($slotState($quoteId)==='RESERVED' && (int)basename($work)>0
    && $db->query("SELECT ends_at FROM fleet_agenda WHERE id=$quoteId")->fetchColumn()===$tomorrow.' 11:00:00',
    'Fleet touching intervals are allowed; extension into a real service window is blocked');
$form=$post('/r/rental-contracts/save',['contract_number'=>'FLEET-LEGACY-CONFLICT','customer_name'=>'Laboratorio','vehicle_plate'=>'ZZ 123 XY',
    'start_date'=>$tomorrow,'end_date'=>$day2,'status'=>'ACTIVE']);
$assert($form[2]==='/r/rental-contracts/create'
    && (int)$db->query("SELECT COUNT(*) FROM rental_contracts WHERE contract_number='FLEET-LEGACY-CONFLICT'")->fetchColumn()===0,
    'Fleet legacy writes cannot bypass calendar conflicts by using a formatted plate');

[$code,$html]=$request('/documents/invoices/create?'.http_build_query(['fleet_slot'=>$quoteId,'starts_at'=>$future['starts_at'],'ends_at'=>$future['ends_at']]),$ownerCookie);
$assert($code===200 && str_contains($html,'data-fleet-amount="100.00"'),'Fleet reuses standard document editor with prorated interval and a proposed net amount');
$db->exec("INSERT INTO vat_codes (organization_id,code,description,rate) VALUES ($orgA,'FLEET22','Articolo IVA sintetico',22)");
$form=['fleet_slot'=>$quoteId,'document_date'=>date('Y-m-d'),'counterparty_id'=>$customer,'starts_at'=>$future['starts_at'],'ends_at'=>$future['ends_at'],
    'fatturapa_type'=>'TD01','vat_collectability'=>'I','lines'=>[['description'=>'Canone laboratorio','quantity'=>1,'unit_price'=>'100.00','vat_code'=>'FLEET22','vat_rate'=>22]]];
$missingArticle = $form;
unset($missingArticle['lines'][0]['vat_code']);
[$code,, $where] = $post('/documents/invoices/save', $missingArticle);
[$pageCode, $notice] = $request($quote, $ownerCookie);
$assert($code === 302 && $where === $quote && $pageCode === 200 && str_contains($notice, 'Seleziona l’articolo IVA')
    && (int) $db->query("SELECT COUNT(*) FROM fleet_sales_links WHERE agenda_id=$quoteId")->fetchColumn() === 0,
    'B6.3 missing VAT article returns a validation message without creating a fleet draft');
$saved=$post('/documents/invoices/save',$form);
$replay=$post('/documents/invoices/save',$form);
$draftLink=$db->query("SELECT CONCAT(d.status,':',d.total) FROM fleet_sales_links l JOIN documents d ON d.id=l.document_id WHERE l.agenda_id=$quoteId")->fetchAll(PDO::FETCH_COLUMN);
$assert(str_starts_with($saved[2],'/documents/invoices/') && $replay[2]===$quote && $draftLink===['DRAFT:122.00'],
    'Fleet one commercial draft with explicit article 100 + 22; repeat cannot invoice the interval twice');
$post($quote,['action'=>'DEPOSIT_RECEIVED','event_key'=>str_repeat('a',32),'deposit_amount'=>'20']);
$post($quote,['action'=>'DEPOSIT_RECEIVED','event_key'=>str_repeat('a',32),'deposit_amount'=>'20']);
$post($quote,['action'=>'DEPOSIT_REFUNDED','event_key'=>str_repeat('b',32),'deposit_amount'=>'5']);
$sum=FleetService::decode((string)$db->query("SELECT terms_json FROM fleet_agenda WHERE id=$quoteId")->fetchColumn());
$assert($sum['deposit_received']===2000 && $sum['deposit_refunded']===500,'Fleet tracking-only deposit: 20 sent twice, 5 returned, residual 15');

$rome=new DateTimeZone('Europe/Rome');
$currentStart=(new DateTimeImmutable('-10 minutes',$rome))->format('Y-m-d\TH:i');
$currentEnd=(new DateTimeImmutable('+40 minutes',$rome))->format('Y-m-d\TH:i');
[$code,,$immediate]=$post($planner,array_replace($rentalData,['starts_at'=>$currentStart,'ends_at'=>$currentEnd,
    'mode'=>'RESERVE','label'=>'Consegna di prova','unit'=>'HOUR','included_km'=>'20','billing'=>'SINGLE']));
$immediateId=(int)basename($immediate);
$photoBytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jSqsAAAAASUVORK5CYII=',true);
$formBoundary='FleetPhotoBoundary';
$body="--{$formBoundary}\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\n{$nonceToken}\r\n"
    ."--{$formBoundary}\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nFotografia sintetica\r\n"
    ."--{$formBoundary}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"fixture.png\"\r\nContent-Type: image/png\r\n\r\n"
    .$photoBytes."\r\n--{$formBoundary}--\r\n";
$request($immediate.'/photo',$ownerCookie,$body,"Content-Type: multipart/form-data; boundary={$formBoundary}\r\n");
$photoId=(int)$db->query("SELECT id FROM vehicle_documents WHERE vehicle_id=$fleetVehicle AND title='Fotografia sintetica'")->fetchColumn();
[$photoCode,$photoBody]=$request($immediate.'/photo/'.$photoId.'/download',$ownerCookie);
[$badPhoto]=$request($quote.'/photo/'.$photoId.'/download',$ownerCookie);
$assert($photoId>0 && $photoCode===200 && $photoBody===$photoBytes && $badPhoto===404,'Fleet verbale photo remains scoped to its booking');
$post($immediate,['action'=>'DELIVER','km'=>'50100','fuel'=>'80','accessories'=>'Kit base','photo_id'=>$photoId]);
$post($immediate,['action'=>'RETURN','km'=>'50126','fuel'=>'61','damage'=>'Nota di collaudo']);
$returns=FleetService::decode((string)$db->query("SELECT payload_json FROM fleet_history WHERE agenda_id=$immediateId AND action='RETURN'")->fetchColumn());
$assert($code===302 && $slotState($immediateId)==='CLOSED' && $returns['driven_km']===26 && $returns['extra_km']===6
    && $returns['estimated_extra_cents']===300 && $odometer()===50126,'Fleet handover and early return: 26 km, 6 extra, estimate 3 EUR');
[$code,$csv]=$request($calendar.'/export/csv', $ownerCookie);
$assert($code===200 && str_contains($csv,'Fermo in officina'),'Fleet agenda export uses the standard Luna2 pipeline');
[$code]=$request($planner.'/'.$quoteId.'/contract',$ownerCookie);
$assert($code===200,'Fleet confirmed rental has a printable contract record');
[$code]=$request($planner.'/'.$quoteId,$viewerCookie);
[$write]=$request($planner.'/'.$quoteId,$viewerCookie,['action'=>'CANCEL','_token'=>$viewerMatch[1]??'']);
$assert($code===200 && $write===403,'Fleet granular rental write permissions enforced with real HTTP');

if (($capture=getenv('LUNA_FLEET_SCREENSHOTS')) && is_dir($capture)) {
    $env=array_replace(getenv(),['FLEET_HTTP_ORIGIN'=>'http://127.0.0.1:38029','FLEET_BROWSER_COOKIE'=>$ownerCookie,
        'FLEET_VEHICLE'=>$fleetVehiclePath,'FLEET_RENTAL'=>$quote,'FLEET_DAY'=>$tomorrow,'FLEET_VEHICLE_ID'=>(string)$fleetVehicle]);
    $process=proc_open(['node',__DIR__.'/fleet-screenshots.cjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes,null,$env,['bypass_shell'=>true]);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start screenshot browser.'); }
    fclose($pipes[0]);
    $assert(proc_close($process)===0,'Fleet desktop and mobile screenshots in isolated browser');
}
