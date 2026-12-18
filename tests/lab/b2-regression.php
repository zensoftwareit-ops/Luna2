<?php
declare(strict_types=1);

use Luna\Core\ModuleManager;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) {
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$schema = 'luna_b1_independent';
$db = new PDO("mysql:host=127.0.0.1;port=33329;dbname=$schema;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 2,
]);
if (basename(str_replace('\\', '/', rtrim((string) $db->query('SELECT @@datadir')->fetchColumn(), '\\/'))) !== $argv[2]) {
    throw new RuntimeException('Unexpected MariaDB lab process.');
}
$assert = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test", PHP_EOL;
};
$org = (int) $db->query("SELECT id FROM organizations WHERE business_name='Upgrade witness'")->fetchColumn();
$db->exec("INSERT INTO licenses(status,max_users,max_organizations,licensed_organization_id,modules_json,license_key_ciphertext)
    VALUES ('REVOKED',1,1,$org,'[]','legacy-fixture')");
$db->exec("INSERT INTO tax_deadlines(organization_id,due_date,deadline_type,description) VALUES ($org,'2000-01-01','VAT','Due B2')");
$db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES ($org,'accounting',1),($org,'communications',0)");
$rows = $db->query('SELECT installation_uuid,instance_id,canonical_domain,software_version,last_seen_at FROM instance_identity')->fetch();
$run = static function (string $command, array $env = []) use ($schema): array {
    $cmd = [PHP_BINARY, '-n', '-d', 'extension_dir=' . dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext',
        '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', dirname(__DIR__, 2) . '/bin/luna', $command];
    $process = proc_open($cmd, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__, 2), array_replace(getenv(), [
        'DB_HOST'=>'127.0.0.1','DB_PORT'=>'33329','DB_DATABASE'=>$schema,'DB_USERNAME'=>'root','DB_PASSWORD'=>'',
        'APP_ENV'=>'local','SDI_DRIVER'=>'manual','LUNA_EINVOICE_TOKEN'=>'','PLESK_API_KEY'=>'',
        'LUNA_LICENSE_ENFORCEMENT'=>'enforce','LUNA_LICENSE_API_URL'=>'https://licensing-retired.example.invalid',
        'LUNA_LICENSE_PUBLIC_KEY'=>'invalid-fixture',
    ], $env), ['bypass_shell'=>true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to run lab CLI.');
    }
    fclose($pipes[0]);
    $stdout=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr=stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};
[$code,$output] = $run('cron:daily');
$assert($code===0 && str_contains($output,'Scadenze: fiscali 1') && !str_contains($output, 'Avviso licenza')
    && $db->query("SELECT status FROM tax_deadlines WHERE organization_id=$org")->fetchColumn()==='OVERDUE',
    'B2 cron processes local deadlines despite the revoked legacy licence and unreachable commercial URL');
$assert($db->query('SELECT status FROM licenses LIMIT 1')->fetchColumn()==='REVOKED'
    && (int) $db->query('SELECT COUNT(*) FROM license_sync_logs')->fetchColumn()===0, 'B2 runtime neither changes legacy data nor contacts the legacy client');
[$code,$output] = $run('cron:license',['DB_PORT'=>'1']);
$assert($code===0 && str_contains($output,'nessuna operazione'), 'B2 obsolete scheduled command is an inert no-op even without a database');
[$code,$output] = $run('instance:status');
$assert($code===0 && str_contains($output,$rows['instance_id']) &&
    $rows === $db->query('SELECT installation_uuid,instance_id,canonical_domain,software_version,last_seen_at FROM instance_identity')->fetch(),
    'B2 instance identity is preserved and diagnostic reads without rewrites');
$features = require dirname(__DIR__, 2) . '/config/features.php';
$modules = new ModuleManager($db,$features,$org);
$assert($modules->operationallyEnabled('accounting') && !$modules->operationallyEnabled('communications')
    && !$modules->operationallyEnabled('ecommerce'),'B2 modules follow explicit local settings and catalog defaults');
$db->exec('CREATE DATABASE luna_b2_without_archive CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
// The separate schema proves the runtime needs no licensing tables. Move only
// the unused old archives from the scratch source schema; never drop data.
foreach (['license_sync_logs','license_module_history','license_modules','license_overrides','licenses'] as $table) {
    $db->exec("RENAME TABLE {$table} TO luna_b2_without_archive.{$table}");
}
$db->exec("INSERT INTO tax_deadlines (organization_id,due_date,deadline_type,description) VALUES ($org,'2000-01-02','VAT','Due without archive')");
[$code,$output] = $run('cron:daily');
$assert($code===0 && str_contains($output,'fiscali 1') && (new ModuleManager($db,$features,$org))->enabled('accounting'),
    'B2 runtime still works on a schema with no licensing tables');


// The real outbound-status and inbound adapters talk only to this loopback stub,
// after the legacy archive has been moved out of the selected schema.
$port = 38030;
putenv('NO_PROXY=127.0.0.1,localhost');
$proc = proc_open([PHP_BINARY,'-n','-S',"127.0.0.1:$port",__DIR__.'/fixtures/b2-sdi-stub.php'],
    [0=>['pipe','r'],1=>['file',$argv[1].'/sdi-lab.out','w'],2=>['file',$argv[1].'/sdi-lab.err','w']],
    $pipes, null, null, ['bypass_shell'=>true]);
if (!is_resource($proc)) {
    throw new RuntimeException('Unable to start SDI loopback fixture.');
}
fclose($pipes[0]);
try {
    $ready = false;
    for ($i=0; $i<30; $i++) {
        if (@file_get_contents("http://127.0.0.1:$port/ready") === '{"ok":true}') { $ready=true; break; }
        usleep(100000);
    }
    $assert($ready,'B2 local-only SDI substitute is ready');
    $db->exec("INSERT INTO api_endpoint_configs (organization_id,service_key,display_name,environment,base_url,send_path,receive_path,status_path,timeout_seconds,enabled)
        VALUES ($org,'EINVOICE_SDI','Loopback fixture','TEST','http://127.0.0.1:$port','/fixtures/einvoices/outbound','/fixtures/einvoices','/fixtures/einvoices/outbound/{id}',2,1)");
    $incoming = new \Luna\Service\InboundInvoiceService($db,$org);
    $files = $incoming->receive();
    $assert(count($files)===1 && $files[0]['content']==='<synthetic/>' && $files[0]['sdi_id']==='901','B2 inbound listing and receipt metadata remain unchanged');
    $incoming->acknowledge($files);
    $assert(true,'B2 inbound ACK is accepted by the mock endpoint');
    $db->exec("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,counterparty_name,status)
        VALUES ($org,'SALES_INVOICE','B2-STUB',2031,'2031-02-01','CUSTOMER',1,'Local stub','SENT')");
    $document = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO sdi_transmissions (organization_id,document_id,provider,filename,external_id,checksum_sha256,status)
        VALUES (?,?,'LUNA2_API','stub.xml','22222222-2222-4222-8222-222222222222',?,'SENT')")
        ->execute([$org,$document,hash('sha256','stub')]);
    $user = (int)$db->query("SELECT id FROM users WHERE role='SUPERUSER'")->fetchColumn();
    $outgoing = new \Luna\Service\EinvoiceService($db,$org,$user);
    $status = $outgoing->syncTransmission($document);
    $assert($status['status']==='DELIVERED' && (string)$status['sdi_id']==='902', 'B2 outbound status remains operational without licensing');
} finally {
    proc_terminate($proc);
    proc_close($proc);
}
$db->exec('RENAME TABLE module_settings TO b2_fixture_module_settings');
try {
    $assert(!(new ModuleManager($db,$features,$org))->enabled('accounting'), 'B2 incomplete schema never falls back to enabling modules');
} finally {
    $db->exec('RENAME TABLE b2_fixture_module_settings TO module_settings');
}
