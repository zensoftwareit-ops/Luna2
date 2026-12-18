<?php
declare(strict_types=1);

use Luna\Service\ImportService;
use Luna\Service\VatService;
use Luna\Service\EcommerceService;
use Luna\Service\MailService;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) {
    exit(2);
}
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require __DIR__ . '/cases.php';
date_default_timezone_set('UTC');
[$script,$temp,$nonce] = $argv;
$db = new PDO('mysql:host=127.0.0.1;port=33329;dbname=luna_b1_candidate;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_TIMEOUT=>2,
]);
if (basename(str_replace('\\','/',rtrim((string)$db->query('SELECT @@datadir')->fetchColumn(),'\\/'))) !== $nonce) {
    throw new RuntimeException('Unexpected MariaDB lab process.');
}
$db->exec("INSERT INTO organizations (business_name) VALUES ('B1 DATEV synthetic')");
$org = (int) $db->lastInsertId();
$db->exec("INSERT INTO users (organization_id,name,email,password_hash,role) VALUES ($org,'DATEV test','datev-lab@example.invalid','synthetic','OWNER')");
$user = (int) $db->lastInsertId();
$db->exec("INSERT INTO fiscal_years (organization_id,year,starts_on,ends_on,status) VALUES ($org,2031,'2031-01-01','2031-12-31','OPEN')");

$storage = $temp . '/datev-storage';
mkdir($storage . '/imports', 0700, true);
fixtureBooks($temp);
$service = new ImportService($db,$org,$user,$storage);
$stage = new ReflectionMethod(ImportService::class, 'stageFile');
$refresh = new ReflectionMethod(ImportService::class, 'refreshCounters');

$import = static function(string $source, string $target, int $rows) use ($db,$org,$user,$storage,$service,$stage,$refresh): array {
    $uuid = bin2hex(random_bytes(16));
    $dir = $storage . '/imports/' . $uuid;
    mkdir($dir,0700);
    $copy = $dir . '/' . basename($source);
    if (!copy($source, $copy)) { throw new RuntimeException('Fixture copy'); }
    $db->prepare("INSERT INTO import_batches(organization_id,uuid,source_system,import_type,status,original_filename,checksum_sha256,file_size,created_by) VALUES(?,?,'DATEV_KOINOS',?,'STAGING',?,?,?,?)")
        ->execute([$org,$uuid,$target,basename($copy),hash_file('sha256',$copy),filesize($copy),$user]);
    $batch = (int)$db->lastInsertId();
    $stage->invoke($service,$batch,$copy,basename($copy),$target,131072,0);
    $refresh->invoke($service,$batch,'READY');
    $snapshot = $db->query("SELECT status,total_rows FROM import_batches WHERE id=$batch")->fetch();
    b0Assert($snapshot['status']==='READY' && (int)$snapshot['total_rows']===$rows, 'STAGE ' . basename($source));
    $outcome = $service->commit($batch);
    $reasons = $db->query("SELECT error_message FROM import_rows WHERE batch_id=$batch AND status='ERROR' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    return [$outcome,$reasons,$batch];
};
$fixtures = __DIR__ . '/fixtures/';
[$result] = $import($fixtures.'conti.csv','chart_of_accounts',2);
b0Assert($result['imported']===2 && $result['errors']===0, 'I01 import conti');
[$result,$errors] = $import($fixtures.'giornale.csv','journal_entries',4);
if (($result['imported'] ?? 0) !== 2) {
    throw new RuntimeException('I02 sintesi errori fixture: ' . json_encode($errors, JSON_THROW_ON_ERROR));
}
$sums = $db->query("SELECT COUNT(*) AS n,SUM(total_debit) AS d,SUM(total_credit) AS c FROM journal_entries WHERE organization_id=$org")->fetch();
b0Assert($result['errors']===2 && (int)$sums['n']===1 && (string)$sums['d']==='122.00' && (string)$sums['c']==='122.00', 'I02 articolo quadrato e gruppo errato senza scrittura');
[$replay] = $import($fixtures.'giornale.csv','journal_entries',4);
b0Assert($replay['skipped']===2 && $replay['errors']===2, 'I03 replay protocolli senza duplicati');
[$result,$errors] = $import($fixtures.'iva.csv','vat_movements',3);
if (($result['imported'] ?? 0) !== 2) { throw new RuntimeException('I04: ' . json_encode($errors, JSON_THROW_ON_ERROR)); }
$signed = $db->query("SELECT SUM(taxable_amount * IF(document_fiscal_type='TD04',-1,1)) FROM vat_movements WHERE organization_id=$org AND source_type='DATEV_PDF'")->fetchColumn();
b0Assert($result['errors']===1 && (float)$signed===80.0, 'I04 IVA due fonti distinte, segno nota e chiave errata isolata');
[$replay] = $import($fixtures.'iva.csv','vat_movements',3);
b0Assert($replay['skipped']===2 && $replay['errors']===1, 'I05 replay chiavi IVA');
[$result,,$originalBatch] = $import($temp.'/testate.xls','datev_koinos',1);
b0Assert($result['imported']===1 && (int)$db->query("SELECT COUNT(*) FROM journal_entries WHERE organization_id=$org")->fetchColumn()===1, 'I06 XLS originale conservato senza nuova scrittura');
[$result,$errors] = $import($temp.'/originali-cespiti.xlsx','datev_koinos',3);
if (($result['imported'] ?? 0) !== 3) { throw new RuntimeException('I07: ' . json_encode($errors, JSON_THROW_ON_ERROR)); }
$asset = $db->query("SELECT accumulated_depreciation,net_book_value FROM fixed_assets WHERE organization_id=$org AND asset_code='B0-X'")->fetch();
b0Assert($result['errors']===0 && (float)$asset['accumulated_depreciation']===200.0 && (float)$asset['net_book_value']===800.0
    && (int)$db->query("SELECT COUNT(*) FROM datev_fixed_asset_movements WHERE organization_id=$org")->fetchColumn()===1, 'I07 originale cespite master progressivo e movimento');
[$replay] = $import($temp.'/originali-cespiti.xlsx','datev_koinos',3);
b0Assert($replay['skipped']===3, 'I08 replay originali cespiti');
[$result] = $import($fixtures.'piano-koinos.csv','datev_koinos',4);
b0Assert($result['imported']===4 && $result['errors']===0
    && (int)$db->query("SELECT COUNT(*) FROM datev_reference_records WHERE organization_id=$org AND record_kind='accounts' AND application_status='NEEDS_DATA'")->fetchColumn()===1,
    'I09 stampa piano originale acquisita senza promuovere il conto d’ordine');
$archive = $temp . '/testate-originali.zip';
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true
    || !$zip->addFile($temp.'/testate.xls', 'testate.xls')
    || !$zip->addFromString('nota.log', 'Metadato sintetico non supportato')
    || !$zip->close()) {
    throw new RuntimeException('Creazione ZIP sintetico non riuscita.');
}
[$result] = $import($archive,'datev_koinos',1);
b0Assert($result['skipped']===1 && $result['errors']===0, 'I10 ZIP originale ignora formato non supportato e deduplica testata');
$keys = static fn (): array => $db->query("SELECT source_key FROM vat_movements WHERE organization_id=$org ORDER BY source_key")->fetchAll(PDO::FETCH_COLUMN);
$preRollbackKeys = $keys();
[$result,,$rollbackBatch] = $import($fixtures.'iva-rollback.csv','vat_movements',2);
b0Assert($result['imported']===1 && $result['skipped']===1 && $result['errors']===0 && count($keys()) === count($preRollbackKeys)+1,
    'I11 fixture rollback IVA con riga nuova e riga preesistente');
$removed = $service->rollback($rollbackBatch);
$batchStatus = $db->query("SELECT status FROM import_batches WHERE id=$rollbackBatch")->fetchColumn();
$auditCount = (int)$db->query("SELECT COUNT(*) FROM import_records WHERE batch_id=$rollbackBatch AND organization_id=$org")->fetchColumn();
$repeatRejected = false;
try {
    $service->rollback($rollbackBatch);
} catch (InvalidArgumentException $exception) {
    $repeatRejected = $exception->getMessage() === 'Questo lotto non può essere annullato.';
}
b0Assert($removed===1 && $batchStatus==='ROLLED_BACK' && $keys()===$preRollbackKeys && $auditCount===1 && $repeatRejected,
    'I12 rollback selettivo preserva le righe precedenti e traccia del lotto; ripetizione rifiutata');
$referenceCount = static fn (): int => (int)$db->query("SELECT COUNT(*) FROM datev_reference_records WHERE batch_id=$originalBatch AND organization_id=$org")->fetchColumn();
$before = $referenceCount();
$originalRejected = false;
try {
    $service->rollback($originalBatch);
} catch (InvalidArgumentException $exception) {
    $originalRejected = str_contains($exception->getMessage(), 'non prevedono cancellazione massiva');
}
b0Assert($originalRejected && $before===1 && $referenceCount()===$before
    && $db->query("SELECT status FROM import_batches WHERE id=$originalBatch")->fetchColumn()==='COMPLETED',
    'I13 originali Koinos non annullabili dal rollback standard; storico invariato');

// Same register and month, deliberately different source documents. Test actual
// exclusion evidence, not the correct fiscal treatment of a partial register.
$db->exec("INSERT INTO vat_movements
    (organization_id,register_type,source_type,period_year,period_month,movement_date,vat_code,vat_rate,taxable_amount,vat_amount,vat_due_amount)
    VALUES ($org,'SALES','DATEV_PDF',2031,3,'2031-03-01','P22',22,100,22,22),
           ($org,'SALES','DOCUMENT',2031,3,'2031-03-02','P22',22,50,11,11)");
$vat = new VatService($db,$org,$user);
$settlement = $vat->calculateSettlement(['period_type'=>'MONTHLY','period_year'=>2031,'period_number'=>3]);
$detail = $db->query("SELECT vat_debit,excluded_document_rows,excluded_document_vat_debit FROM vat_settlements WHERE id=$settlement")->fetch();
b0Assert((float)$detail['vat_debit']===22.0 && (int)$detail['excluded_document_rows']===1
    && (float)$detail['excluded_document_vat_debit']===11.0, 'I14 precedenza DATEV su fonte parziale riprodotta, senza approvare il risultato fiscale');

// Retry a locally failing job without calling any provider. A null product
// deliberately fails validation before the adapter creates an HTTP client.
date_default_timezone_set('Etc/GMT+10');
$db->exec("SET time_zone = '+02:00'");
$db->exec("INSERT INTO ecommerce_channels (organization_id,name,platform) VALUES ($org,'Queue lab','WOOCOMMERCE')");
$channel = (int) $db->lastInsertId();
$queue = new EcommerceService($db,$org,$user);
$item = $queue->enqueue($channel, 'PUSH_STOCK');
$first = $queue->processQueue();
$second = $queue->processQueue();
$state = $db->query("SELECT status,attempts,available_at>NOW() AS deferred FROM ecommerce_sync_queue WHERE id=$item AND organization_id=$org")->fetch();
b0Assert($first === ['processed'=>0,'failed'=>1] && $second === ['processed'=>0,'failed'=>0]
    && $state['status']==='RETRY' && (int)$state['attempts']===1 && (int)$state['deferred']===1,
    'Q01 errore locale rinvia il secondo tentativo senza rete');
$db->exec("UPDATE ecommerce_sync_queue SET attempts=4, available_at=NOW() WHERE id=$item AND organization_id=$org");
$queue->processQueue();
$terminal = $db->query("SELECT status,attempts FROM ecommerce_sync_queue WHERE id=$item AND organization_id=$org")->fetch();
b0Assert($terminal['status']==='FAILED' && (int)$terminal['attempts']===5 && $queue->processQueue() === ['processed'=>0,'failed'=>0],
    'Q02 retry terminale non riparte dopo il quinto errore');

$mail = new MailService($db,$org,$user);
// A deliberately missing sender is rejected while constructing the mailer.
// Neither the SMTP connection nor the recipient is contacted.
$mail->saveSettings(['transport'=>'SMTP','host'=>'127.0.0.1','port'=>1,'max_attempts'=>2]);
$message = $mail->queue('fixture@example.invalid','Retry fixture','Deterministic HTML');
$first = $mail->processQueue();
$second = $mail->processQueue();
$state = $db->query("SELECT status,attempts,next_attempt_at>NOW() AS deferred FROM outbound_emails WHERE id=$message AND organization_id=$org")->fetch();
b0Assert($first === ['sent'=>0,'failed'=>1] && $second === ['sent'=>0,'failed'=>0]
    && $state['status']==='RETRY' && (int)$state['attempts']===1 && (int)$state['deferred']===1,
    'Q03 coda mail mantiene il ritardo con fusi PHP e DB diversi');
$db->exec("UPDATE outbound_emails SET next_attempt_at=NOW() WHERE id=$message AND organization_id=$org");
$mail->processQueue();
$terminal = $db->query("SELECT status,attempts FROM outbound_emails WHERE id=$message AND organization_id=$org")->fetch();
b0Assert($terminal['status']==='FAILED' && (int)$terminal['attempts']===2
    && $mail->processQueue() === ['sent'=>0,'failed'=>0], 'Q04 tentativi mail rispettano il limite impostato');
