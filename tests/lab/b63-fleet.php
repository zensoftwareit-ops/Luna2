<?php

declare(strict_types=1);

use Luna\Service\FleetService;
use Luna\Service\VehicleService;

// Runs only inside the verified B1 loopback lab after the B6.2 HTTP fixtures.
$appZone = date_default_timezone_get();
$dbZone = $db->query('SELECT @@session.time_zone')->fetchColumn();
$isolation = new FleetService($db,$orgA,$owner);
try {
    date_default_timezone_set('Pacific/Kiritimati');
    $db->exec("SET time_zone = '-12:00'");
    $boundary = date('Y-m-d H:i:s');
    $clockVehicle = (new VehicleService($db,$orgA,$owner))->save(null,['plate'=>'CLOCK63','make'=>'Lab','model'=>'Clock']);
    $db->prepare("INSERT INTO fleet_agenda (organization_id,vehicle_id,kind,status,starts_at,ends_at,label,terms_json,created_by)
        VALUES (?,?,'RENTAL','OUT',?,?,?,'{}',?)")->execute([$orgA,$clockVehicle,
        date('Y-m-d H:i:s',strtotime('-2 hours')),date('Y-m-d H:i:s',strtotime('-1 hour')),'Rientro in ritardo sintetico',$owner]);
    $future = ['starts_at'=>date('Y-m-d H:i:s',strtotime('+1 hour')),'ends_at'=>date('Y-m-d H:i:s',strtotime('+2 hours'))];
    $visible = $isolation->agenda($future['starts_at'],$future['ends_at'],$clockVehicle,true);
    $denied = false;
    try { $isolation->createSlot($clockVehicle,false,$future + ['kind'=>'SERVICE','label'=>'Fermo in conflitto']); }
    catch (InvalidArgumentException $exception) { $denied = str_contains($exception->getMessage(),'occupato'); }
    $assert($visible !== [] && $denied,'B6.3 DB timezone cannot hide an overdue checkout or permit a conflicting reservation');

    $deadline = $isolation->addDeadline($clockVehicle,['category'=>'INSPECTION','label'=>'Data civile sintetica','due_on'=>substr($boundary,0,10)]);
    $flags=array_column($isolation->deadlines($clockVehicle),'flag','id');
    $assert(($flags[$deadline]??null)==='DUE' && $isolation->reminderCount()>0,
        'B6.3 deadline and reminder use the effective Luna timezone, not the database session');
} finally {
    date_default_timezone_set($appZone);
    $db->prepare('SET time_zone = ?')->execute([$dbZone]);
}

$secondDb=new PDO('mysql:host=127.0.0.1;port=33329;dbname=luna_b1_candidate;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>2,
]);
if ($secondDb->query('SELECT @@datadir')->fetchColumn()!==$db->query('SELECT @@datadir')->fetchColumn()) {
    throw new RuntimeException('Unexpected concurrent lab server.');
}
$secondDb->exec('SET innodb_lock_wait_timeout = 1');
$contender = new FleetService($secondDb,$orgA,$owner);
$newVehicle = (new VehicleService($db,$orgA,$owner))->save(null,['plate'=>'RACE63','make'=>'Lab','model'=>'Concurrent']);
$period=['starts_at'=>'2037-09-10 09:00:00','ends_at'=>'2037-09-10 11:00:00','kind'=>'SERVICE','label'=>'Fermo sintetico 1'];
$busy=false;
$db->beginTransaction();
try {
    $isolation->lockOrganization();
    try { $contender->createSlot($newVehicle,false,$period); }
    catch (PDOException $exception) { $busy=(int)($exception->errorInfo[1]??0)===1205; }
    $assert($busy && !$secondDb->inTransaction(),'B6.3 concurrent writer waits for the fleet lock and rolls back cleanly');
} finally { $db->rollBack(); }
$entered=$isolation->createSlot($newVehicle,false,$period);
$conflict=false;
try { $contender->createSlot($newVehicle,false,array_replace($period,['label'=>'Fermo sintetico 2'])); }
catch (InvalidArgumentException $exception) { $conflict=str_contains($exception->getMessage(),'occupato'); }
$assert($entered>0 && $conflict && count($isolation->agenda('2037-09-10 09:00:00','2037-09-10 11:00:00',$newVehicle))===1,
    'B6.3 overlapping competitor never creates a second occupancy after lock release');
$isolation->createSlot($newVehicle,false,[
    'starts_at'=>'2037-09-11 09:00:00','ends_at'=>'2037-09-11 11:00:00','kind'=>'SERVICE','label'=>'00127',
]);
$query='?from=2037-09-11&to=2037-09-11&vehicle='.$newVehicle;
[$lowerCode,$lowerCsv]=$request('/operations/vehicles/calendar/export/csv'.$query,$ownerCookie);
[$upperCode,$upperCsv]=$request('/operations/vehicles/calendar/export/CSV'.$query,$ownerCookie);
[$xlsxCode,$xlsx]=$request('/operations/vehicles/calendar/export/xlsx'.$query,$ownerCookie);
$book=$temp.'/b63-calendar.xlsx';
file_put_contents($book,$xlsx);
$reader=new ZipArchive();
$assert($reader->open($book)===true,'B6.3 exported workbook opens successfully');
$strings=$reader->getFromName('xl/sharedStrings.xml');
$reader->close();
$assert($lowerCode===200 && $upperCode===200 && $lowerCsv===$upperCsv && str_contains($lowerCsv,'00127')
    && $xlsxCode===200 && is_string($strings) && str_contains($strings,'>00127<'),
    'B6.3 equivalent formats and literal XLSX identifier export without losing leading zeros');
