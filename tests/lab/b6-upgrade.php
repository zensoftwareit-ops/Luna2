<?php

declare(strict_types=1);

use Luna\Service\DocumentWorkflowService;
use Luna\Service\RecoveryCheckpoint;
use Luna\Service\VehicleService;
use Luna\Service\FleetService;

if (PHP_SAPI !== 'cli' || $argc < 4 || !preg_match('/\Aluna-stable-verify-[a-f0-9]{32}\z/', basename($argv[1]))) { exit(2); }
[$script, $temp, $bin] = $argv;
$candidate = $temp . '/install';
require $candidate . '/vendor/autoload.php';
$connect = static function (string $schema = ''): PDO {
    return new PDO('mysql:host=127.0.0.1;port=33328;charset=utf8mb4' . ($schema ? ';dbname='.$schema : ''), 'root', '', [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_TIMEOUT=>2,
    ]);
};
$admin = $connect();
if (realpath((string)$admin->query('SELECT @@datadir')->fetchColumn()) !== realpath($temp . '/data')) {
    throw new RuntimeException('Unexpected upgrade lab process.');
}
$run = static function (array $command, array $env, ?string $input = null, ?string $cwd = null): string {
    $spec = [0 => $input === null ? ['pipe','r'] : ['file',$input,'r'], 1=>['pipe','w'], 2=>['pipe','w']];
    $proc = proc_open($command, $spec, $pipes, $cwd, $env, ['bypass_shell'=>true]);
    if (!is_resource($proc)) { throw new RuntimeException('Cannot start upgrade lab command.'); }
    if ($input === null) { fclose($pipes[0]); }
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc) !== 0) { throw new RuntimeException('Upgrade lab command failed; no app configuration or secrets printed.'); }
    return $stdout;
};
$migrate = static function (string $root, string $db) use ($run): array {
    $start = hrtime(true);
    $output = $run([PHP_BINARY, '-n', '-d', 'extension_dir='.dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext',
        '-d','extension=pdo_mysql','-d','extension=mbstring', $root.'/bin/luna','migrate'], array_replace(getenv(), [
        'DB_HOST'=>'127.0.0.1','DB_PORT'=>'33328','DB_DATABASE'=>$db,'DB_USERNAME'=>'root','DB_PASSWORD'=>'',
        'APP_ENV'=>'local','APP_URL'=>'http://127.0.0.1:38028','SDI_DRIVER'=>'manual',
    ]), null, $root);
    return [preg_match_all('/^Applicata: (.+)$/m', str_replace("\r", '', $output), $matches) ? $matches[1] : [], round((hrtime(true)-$start)/1e6,1)];
};
$client = static fn(string $exe, array $args, ?string $input = null): string => $run(array_merge([
    $bin . '/' . $exe . '.exe','--no-defaults','--host=127.0.0.1','--port=33328','--user=root','--skip-password',
], $args), getenv(), $input);
$assert = static function (bool $ok, string $test): void {
    if (!$ok) { throw new RuntimeException($test); }
    echo "PASS: $test", PHP_EOL;
};
$identity = static fn(PDO $db): array => $db->query('SELECT installation_uuid,instance_id,canonical_domain,environment,installed_at FROM instance_identity')->fetch();
$names = static fn(string $root): array => array_map('basename', glob($root . '/database/migrations/*.sql'));
foreach (array_slice($argv,3) as $index => $prior) {
    if (realpath($prior) !== realpath($temp . '/previous-' . $index) || !is_file($prior.'/vendor/autoload.php') || is_file($prior.'/.env')) {
        throw new RuntimeException('Baseline not owned by this lab.');
    }
    $schema = 'luna_b6_upgrade_' . $index;
    $admin->exec("CREATE DATABASE {$schema} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    [$applied] = $migrate($prior,$schema);
    $assert($applied === $names($prior), 'B6 installed the original baseline executable ('. count($applied) .' migrations)');
    $db = $connect($schema);
    $db->exec("INSERT INTO organizations (business_name) VALUES ('Upgrade B6 synthetic'),('B6 separate synthetic tenant')");
    $org = (int) $db->query("SELECT id FROM organizations WHERE business_name='Upgrade B6 synthetic'")->fetchColumn();
    $db->exec("INSERT INTO users (organization_id,name,email,password_hash,role) VALUES ($org,'Lab owner','b6-upgrade@example.invalid','synthetic','OWNER')");
    $owner = (int)$db->lastInsertId();
    $db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES ($org,'sales',1),($org,'ecommerce',0)");
    $db->exec("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,counterparty_name,status,taxable_total,vat_total,total)
        VALUES ($org,'SALES_ORDER','B6-MIGRATION-ORDER',2034,'2034-01-10','CUSTOMER',1,'Synthetic','CONFIRMED',100,22,122)");
    $source = (int) $db->lastInsertId();
    $db->exec("INSERT INTO document_lines (organization_id,document_id,line_number,description,quantity,unit,taxable_amount,vat_amount,total_amount)
        VALUES ($org,$source,1,'Synthetic line',10,'NR',100,22,122)");
    $line = (int) $db->lastInsertId();
    $sourceHeader = $db->query("SELECT * FROM documents WHERE id=$source")->fetch();
    $roles = $db->query("SELECT id, organization_id, role, active FROM users WHERE id=$owner")->fetch();
    $modules = $db->query("SELECT module_key,enabled FROM module_settings WHERE organization_id=$org ORDER BY module_key")->fetchAll();
    $db->exec("INSERT INTO rental_contracts (organization_id,contract_number,customer_name,vehicle_plate,start_date,end_date,current_km,monthly_fee,status)
        VALUES ($org,'LEGACY-UPGRADE','Synthetic rental','OLD-PLATE','2034-01-01','2034-12-31',12800,150,'ACTIVE')");
    $rental = (int) $db->lastInsertId();
    $db->exec("INSERT INTO rental_meter_readings (organization_id,rental_contract_id,reading_date,kilometers,source)
        VALUES ($org,$rental,'2034-01-10',12800,'MANUAL')");
    $db->exec("INSERT INTO rental_deadlines (organization_id,rental_contract_id,deadline_type,due_date,description)
        VALUES ($org,$rental,'RENEWAL','2034-12-31','Synthetic renewal')");
    $legacy = static fn (): array => array_map(static fn (string $table): array =>
        $db->query("SELECT * FROM `$table` WHERE organization_id=$org ORDER BY id")->fetchAll(),
        ['rental_contracts','rental_deadlines','rental_meter_readings','rental_tickets','rental_ticket_events','rental_invoice_links']);
    $legacyBefore = $legacy();
    $previousVehicle = null;
    if (count($applied)>=42) {
        $db->exec("INSERT INTO vehicles (organization_id,plate,make,model,odometer_km,created_by,updated_by)
            VALUES ($org,'BASE42','Marca sintetica','Originale',12800,$owner,$owner)");
        $previousVehicle=(int)$db->lastInsertId();
        $db->exec("INSERT INTO vehicle_rental_links (organization_id,vehicle_id,rental_contract_id,linked_by) VALUES ($org,$previousVehicle,$rental,$owner)");
        $db->exec("INSERT INTO vehicle_tasks (organization_id,vehicle_id,kind,title,due_date,created_by)
            VALUES($org,$previousVehicle,'MAINTENANCE','Storico 042','2034-02-01',$owner)");
    }
    $instance = $identity($db);
    if (count($applied) >= 40) {
        $db->exec("INSERT INTO release_acknowledgements (user_id,release_id,seen_at) VALUES ($owner,'luna-000002','2034-01-01 09:00:00')");
    }
    $storage = $temp . '/upgrade-storage-' . $index;
    foreach (['private','exports','imports'] as $directory) { mkdir($storage.'/'.$directory,0700,true); }
    file_put_contents($storage.'/private/original.txt','original synthetic attachment');
    $before = RecoveryCheckpoint::capture($db,$storage,'before-update');
    [$delta,$duration] = $migrate($candidate,$schema);
    [$replay] = $migrate($candidate,$schema);
    $assert($delta === array_values(array_diff($names($candidate),$names($prior))) && !$replay
        && $instance === $identity($db) && $sourceHeader === $db->query("SELECT * FROM documents WHERE id=$source")->fetch()
        && $roles === $db->query("SELECT id, organization_id, role, active FROM users WHERE id=$owner")->fetch()
        && $modules === $db->query("SELECT module_key,enabled FROM module_settings WHERE organization_id=$org ORDER BY module_key")->fetchAll(),
        'B6 real upgrade preserves identity, historical document, user and module settings; replay applies nothing');
    if (count($applied) >= 40) {
        $assert($db->query("SELECT seen_at FROM release_acknowledgements WHERE user_id=$owner AND release_id='luna-000002'")->fetchColumn() === '2034-01-01 09:00:00',
            'B6 existing release acknowledgement survives upgrade');
    }
    echo 'B6_UPGRADE ', json_encode(['from'=>count($applied),'applied'=>$delta,'elapsed_ms'=>$duration], JSON_THROW_ON_ERROR), PHP_EOL;
    $vehicleService = class_exists(VehicleService::class) ? new VehicleService($db,$org,$owner) : null;
    if ($vehicleService !== null) {
        $vehicles=$vehicleService->listing('',false,1);
        $assert($legacy() === $legacyBefore && array_column($vehicles,'plate') === ($previousVehicle===null?[]:['BASE42']),
            'B6.2 legacy rental data unchanged; upgrade does not auto-create or auto-link vehicles');
        if ($previousVehicle!==null) {
            $assert($vehicleService->detail($previousVehicle)['tasks'][0]['title']==='Storico 042'
                && $vehicleService->rentals($previousVehicle)['linked'][0]['contract_number']==='LEGACY-UPGRADE',
                'B6.2 extension preserves the existing 042 vehicle, task and explicit legacy link');
        }
        $vehicleId = $vehicleService->save(null, ['plate'=>'TEST62','make'=>'Lab','model'=>'Upgrade']);
        $attachmentBytes = "%PDF-1.4\n% synthetic migration attachment\n%%EOF\n";
        $attachment = $vehicleService->addDocument($vehicleId, 'Test backup', $attachmentBytes);
    }
    if (isset($vehicleId) && class_exists(FleetService::class)) {
        $fleet=new FleetService($db,$org,$owner);
        $activity=$fleet->createSlot($vehicleId,false,['kind'=>'SERVICE','label'=>'Intervento dopo 043',
            'starts_at'=>'2037-01-19T10:00','ends_at'=>'2037-01-19T12:00']);
        $fleet->addDeadline($vehicleId,['category'=>'SERVICE','label'=>'Scadenza ripristino','due_km'=>'60000']);
    }
    $workflow = new DocumentWorkflowService($db,$org,$owner);
    $plan = $workflow->preview($source,'SALES_INVOICE',[$line=>4],'2034-01-11',null);
    $key = bin2hex(random_bytes(16));
    $draft = $workflow->convert($source,'SALES_INVOICE',[$line=>4],'2034-01-11',null,$key,$plan['hash']);
    $db->exec("INSERT INTO payments (organization_id,document_id,payment_date,amount,method) VALUES ($org,$draft,'2034-01-12',10,'BANK_TRANSFER')");
    $db->exec("INSERT INTO release_acknowledgements (user_id,release_id,seen_at) VALUES ($owner,'luna-000004','2034-01-12 11:00:00')");
    file_put_contents($storage.'/private/after.txt','attachment after synthetic conversion');
    $frozen = RecoveryCheckpoint::capture($db,$storage,'frozen-reference');
    $dump = $temp . '/frozen-' . $index . '.sql';
    $client('mariadb-dump',['--single-transaction','--skip-lock-tables','--hex-blob',"--result-file=$dump",$schema]);
    $restore = $schema . '_restore';
    $admin->exec("CREATE DATABASE {$restore} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $client('mariadb',[$restore],$dump);
    $restored = $connect($restore);
    $restoreStorage = $temp . '/restore-storage-' . $index;
    foreach (['private','exports','imports'] as $directory) { mkdir($restoreStorage.'/'.$directory,0700,true); }
    copy($storage.'/private/original.txt',$restoreStorage.'/private/original.txt');
    $assert(RecoveryCheckpoint::compare($before,$frozen,RecoveryCheckpoint::capture($restored,$restoreStorage,'restored-candidate'))['status']
        === 'BLOCKED_DIFFERENT_FROM_FROZEN_REFERENCE', 'B6 restore without post-upgrade attachment is blocked');
    copy($storage.'/private/after.txt',$restoreStorage.'/private/after.txt');
    $assert(RecoveryCheckpoint::compare($before,$frozen,RecoveryCheckpoint::capture($restored,$restoreStorage,'restored-candidate'))['status']
        === 'MATCH_FROZEN_REFERENCE', 'B6 actual post-upgrade SQL and storage restore match the frozen reference');
    if ($vehicleService !== null) {
        $assert((new VehicleService($restored,$org,$owner))->document($vehicleId,$attachment)['file_bytes'] === $attachmentBytes,
            'B6.2 binary vehicle attachment survives real SQL dump and restore');
    }
    if (isset($activity)) {
        $restoredFleet=new FleetService($restored,$org,$owner);
        $assert($restoredFleet->slot($activity,false)['label']==='Intervento dopo 043'
            && (int)$restoredFleet->deadlines($vehicleId)[0]['due_km']===60000,
            'Fleet agenda and km-only deadline survive the post-043 backup and restore');
    }
    $replayWorkflow = new DocumentWorkflowService($restored,$org,$owner);
    $assert($replayWorkflow->convert($source,'SALES_INVOICE',[$line=>4],'2034-01-11',null,$key,$plan['hash'],$wasReplay) === $draft && $wasReplay,
        'B6 recovered confirmation receipt still prevents a duplicate draft');
}
