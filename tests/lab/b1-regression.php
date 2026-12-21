<?php
declare(strict_types=1);

use Luna\Core\MigrationLock;
use Luna\Service\ImportService;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) {
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = dirname(__DIR__, 2);
date_default_timezone_set('UTC');
[$script, $temp, $nonce] = $argv;
$port = 33329;
$connect = static function (string $schema = '') use ($port): PDO {
    return new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4" . ($schema !== '' ? ";dbname={$schema}" : ''), 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 2,
    ]);
};
$admin = $connect();
if (basename(str_replace('\\', '/', rtrim((string) $admin->query('SELECT @@datadir')->fetchColumn(), '\\/'))) !== $nonce) {
    throw new RuntimeException('Unexpected MariaDB lab process.');
}
$assert = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test", PHP_EOL;
};
$runMigration = static function (string $schema) use ($port): array {
    $cmd = [PHP_BINARY, '-n', '-d', 'extension_dir=' . dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext',
        '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', dirname(__DIR__, 2) . '/bin/luna', 'migrate'];
    $process = proc_open($cmd, [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__, 2), array_replace(getenv(), [
        'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port, 'DB_DATABASE' => $schema, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '',
        'APP_ENV' => 'local', 'APP_URL' => 'http://luna-b1.invalid', 'SUPERUSER_EMAIL' => 'superuser@luna-b1.invalid',
    ]), ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to run the migration CLI.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};
foreach (['luna_b1_candidate','luna_b1_independent'] as $schema) {
    $admin->exec("CREATE DATABASE {$schema} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}
$db = $connect('luna_b1_candidate');
$lock = MigrationLock::acquire($db);
try {
    [$code, $stdout, $stderr] = $runMigration('luna_b1_candidate');
    $assert($code !== 0 && str_contains($stdout . $stderr, 'già in esecuzione')
        && (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn() === 0,
        'migrator skips all writes while a second session owns its schema lock');
    [$otherCode, $otherOutput] = $runMigration('luna_b1_independent');
    $assert($otherCode === 0 && substr_count($otherOutput, 'Applicata:') === count(glob($app . '/database/migrations/*.sql')), 'a different schema can migrate while the first is locked');
} finally {
    MigrationLock::release($db, $lock);
}
[$code, $output] = $runMigration('luna_b1_candidate');
$assert($code === 0 && substr_count($output, 'Applicata:') === count(glob($app . '/database/migrations/*.sql')), 'same schema migrates after release');
$before = $db->query('SELECT installation_uuid FROM instance_identity')->fetchColumn();
[$code, $output] = $runMigration('luna_b1_candidate');
$assert($code === 0 && !str_contains($output, 'Applicata:') && $before === $db->query('SELECT installation_uuid FROM instance_identity')->fetchColumn(),
    'repeated migration preserves identity and does not apply SQL again');
$second = $connect('luna_b1_candidate');
$secondLock = MigrationLock::acquire($second);
MigrationLock::release($second, $secondLock);

// Recreate the 038 boundary in the separate lab database. 039 adds only this
// table; the stable migration files remain unchanged.
$upgrade = $connect('luna_b1_independent');
$upgrade->exec('DROP TABLE lipe_article_classifications');
$upgrade->exec("DELETE FROM migration_steps WHERE migration='039_lipe_article_classification.sql'");
$upgrade->exec("DELETE FROM migrations WHERE migration='039_lipe_article_classification.sql'");
$upgrade->exec("INSERT INTO organizations (business_name) VALUES ('Upgrade witness')");
$upgradeOrg = (int) $upgrade->lastInsertId();
$upgrade->exec("INSERT INTO chart_of_accounts (organization_id,code,name,account_type) VALUES ($upgradeOrg,'B1-WITNESS','Conto esistente','ASSET')");
$upgradeId = $upgrade->query('SELECT installation_uuid FROM instance_identity')->fetchColumn();
[$code, $output] = $runMigration('luna_b1_independent');
$assert($code === 0 && substr_count($output, 'Applicata:') === 1 && str_contains($output, 'Applicata: 039_lipe_article_classification.sql')
    && $upgradeId === $upgrade->query('SELECT installation_uuid FROM instance_identity')->fetchColumn()
    && $upgrade->query("SELECT name FROM chart_of_accounts WHERE organization_id=$upgradeOrg AND code='B1-WITNESS'")->fetchColumn() === 'Conto esistente',
    'upgrade from the 038 boundary preserves existing account and instance identity');

// Recreate B2's boundary: only the user-owned acknowledgement table is new.
$upgrade->exec('DROP TABLE release_acknowledgements');
$upgrade->exec("DELETE FROM migration_steps WHERE migration='040_release_acknowledgements.sql'");
$upgrade->exec("DELETE FROM migrations WHERE migration='040_release_acknowledgements.sql'");
[$code, $output] = $runMigration('luna_b1_independent');
$assert($code === 0 && substr_count($output, 'Applicata:') === 1 && str_contains($output, 'Applicata: 040_release_acknowledgements.sql')
    && $upgradeId === $upgrade->query('SELECT installation_uuid FROM instance_identity')->fetchColumn()
    && $upgrade->query("SELECT name FROM chart_of_accounts WHERE organization_id=$upgradeOrg AND code='B1-WITNESS'")->fetchColumn() === 'Conto esistente'
    && (int) $upgrade->query('SELECT COUNT(*) FROM release_acknowledgements')->fetchColumn() === 0,
    'B3 additive upgrade from B2 preserves identity and business data without backfilling acknowledgements');

// B4 -> B5 boundary. Existing organization, accounting witness and release history are unchanged.
$upgrade->exec('DROP TABLE document_conversion_requests');
$upgrade->exec("DELETE FROM migration_steps WHERE migration='041_document_conversion_requests.sql'");
$upgrade->exec("DELETE FROM migrations WHERE migration='041_document_conversion_requests.sql'");
[$code, $output] = $runMigration('luna_b1_independent');
$assert($code === 0 && substr_count($output, 'Applicata:') === 1 && str_contains($output, 'Applicata: 041_document_conversion_requests.sql')
    && $upgradeId === $upgrade->query('SELECT installation_uuid FROM instance_identity')->fetchColumn()
    && $upgrade->query("SELECT name FROM chart_of_accounts WHERE organization_id=$upgradeOrg AND code='B1-WITNESS'")->fetchColumn() === 'Conto esistente'
    && (int) $upgrade->query('SELECT COUNT(*) FROM document_conversion_requests')->fetchColumn() === 0,
    'B5 additive upgrade preserves identity and existing data without backfilling conversion requests');

// Application regression: stage the real normalized CSV importer on synthetic data.
$db->exec("INSERT INTO organizations (business_name) VALUES ('B1 Lab'), ('B1 Other')");
$org = (int) $db->query("SELECT id FROM organizations WHERE business_name='B1 Lab'")->fetchColumn();
$otherOrg = (int) $db->query("SELECT id FROM organizations WHERE business_name='B1 Other'")->fetchColumn();
$db->exec("INSERT INTO users (organization_id,name,email,password_hash,role) VALUES ($org,'Fixture','fixture@example.invalid','not-a-password','OWNER')");
$user = (int) $db->lastInsertId();

$cat = $db->prepare('INSERT INTO fixed_asset_categories (organization_id,code,name,civil_rate,tax_rate,active) VALUES (?,?,?,10,20,?)');
foreach ([[$org,'D1','Dotazioni',1],[$org,'D2','Ambigua',1],[$org,'D3','Ambigua',1],
    [$org,'OFF','Non attiva',0],[$otherOrg,'FOREIGN','Altra azienda',1],[$otherOrg,'D1','Dotazioni',1]] as $data) {
    $cat->execute($data);
}
$selected = (int) $db->query("SELECT id FROM fixed_asset_categories WHERE organization_id=$org AND code='D1'")->fetchColumn();
$storage = $temp . '/storage';
mkdir($storage . '/imports/test', 0700, true);
$fixture = __DIR__ . '/fixtures/normalized-assets.csv';
$staged = $storage . '/imports/test/original.csv';
if (!copy($fixture, $staged)) {
    throw new RuntimeException('Could not stage fixture.');
}
$db->prepare("INSERT INTO import_batches (organization_id,uuid,source_system,import_type,status,original_filename,checksum_sha256,file_size,created_by) VALUES (?,'b1-assets','DATEV_KOINOS','fixed_assets','STAGING',?,?,?,?)")
    ->execute([$org, basename($fixture), hash_file('sha256', $fixture), filesize($fixture), $user]);
$batch = (int) $db->lastInsertId();
$service = new ImportService($db,$org,$user,$storage);
(new ReflectionMethod($service, 'stageFile'))->invoke($service,$batch,$staged,basename($fixture),'fixed_assets',131072,0);
(new ReflectionMethod($service, 'refreshCounters'))->invoke($service,$batch,'READY');
$result = $service->commit($batch);
$assets = $db->query("SELECT asset_code,category_id,accumulated_depreciation,net_book_value,tax_accumulated_depreciation,tax_net_value FROM fixed_assets WHERE organization_id=$org ORDER BY asset_code")->fetchAll();
$expected = array_column($assets, null, 'asset_code');
$valid = $expected['B1-VALID'] ?? null;
$assert($result['imported']===2 && $result['errors']===6 && count($assets)===2, 'two valid assets imported; bad values, missing, ambiguous, inactive and cross-tenant rows rejected');
$assert((int)$expected['B1-LEGACY']['category_id'] === $selected && (int)$valid['category_id'] === $selected
    && (float)$valid['accumulated_depreciation']===200.0 && (float)$valid['net_book_value']===800.0
    && (float)$valid['tax_accumulated_depreciation']===0.0 && (float)$valid['tax_net_value']===1000.0,
    'explicit category code and unique legacy label match; zero fiscal fund is preserved');

$messages = $db->query("SELECT error_message FROM import_rows WHERE batch_id=$batch AND status='ERROR' ORDER BY source_row_number")->fetchAll(PDO::FETCH_COLUMN);
$expectedMessages = ['non sono coerenti','ambigua','non trovata o non attiva','non trovata o non attiva','codice_categoria','Importo del cespite non valido'];
foreach ($expectedMessages as $i => $message) {
    $assert(str_contains((string)($messages[$i] ?? ''), $message), 'specific safe diagnostic for rejected asset row ' . ($i+1));
}
$assert($service->rollback($batch) === 2 && (int)$db->query("SELECT COUNT(*) FROM fixed_assets WHERE organization_id=$org")->fetchColumn()===0
    && (int)$db->query("SELECT COUNT(*) FROM import_records WHERE batch_id=$batch")->fetchColumn()===2,
    'rollback removes only imported assets and retains audit records');
