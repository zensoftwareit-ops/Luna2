<?php

declare(strict_types=1);

// Only called from the isolated HTTP lab. Dataset creation is not timed.
$db->beginTransaction();
try {
    $vehicleInsert = $db->prepare("INSERT INTO vehicles
        (organization_id,plate,make,model,odometer_km,created_by,updated_by) VALUES (?,?,'Campione','Lab',48000,?,?)");
    $activityInsert = $db->prepare("INSERT INTO fleet_agenda
        (organization_id,vehicle_id,kind,status,starts_at,ends_at,label,terms_json,created_by)
        VALUES (?,?,'SERVICE','RESERVED',?,?,?,'{}',?)");
    $focus = 0;
    for ($i=1;$i<=400;$i++) {
        $vehicleInsert->execute([$orgA,sprintf('SYNTH%04d',$i),$owner,$owner]);
        $reference=(int)$db->lastInsertId();
        if ($i===1) { $focus=$reference; }
        for ($j=1;$j<=10;$j++) {
            $day=sprintf('2040-04-%02d',$j);
            $activityInsert->execute([$orgA,$reference,$day.' 09:00:00',$day.' 11:00:00','Intervento sintetico '.$j,$owner]);
        }
    }
    $db->commit();
} catch (Throwable $exception) {
    if ($db->inTransaction()) { $db->rollBack(); }
    throw $exception;
}

$cases = [];
$params = '?from=2040-04-01&to=2040-04-30&vehicle='.$focus;
foreach ([
    'filtered_calendar'=>['/operations/vehicles/calendar'.$params,'Agenda e scadenze veicoli',null],
    'filtered_csv'=>['/operations/vehicles/calendar/export/csv'.$params,'Intervento sintetico 10',10],
] as $name=>[$path,$marker,$expected]) {
    $times=[];
    for ($i=-3;$i<25;$i++) {
        $start=hrtime(true);
        [$status,$body]=$request($path,$ownerCookie);
        $duration=(hrtime(true)-$start)/1e6;
        if ($status!==200 || !str_contains($body,$marker)
            || ($expected!==null && substr_count($body,"\r\n")!==$expected+1)) {
            throw new RuntimeException('Unexpected B6.3 fleet performance response: '.$name);
        }
        if ($i>=0) { $times[]=$duration; }
    }
    sort($times);
    $cases[$name]=['p50_ms'=>round($times[12],1),'p95_ms'=>round($times[23],1),'max_ms'=>round(max($times),1)];
}
echo 'B63_PERF ',json_encode(['vehicles'=>400,'events'=>4000,'warmups'=>3,'samples'=>25,'cases'=>$cases],JSON_THROW_ON_ERROR),PHP_EOL;
