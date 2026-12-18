<?php
declare(strict_types=1);

use Luna\Service\RecoveryCheckpoint;
use Luna\Service\SystemResetService;

if (PHP_SAPI !== 'cli' || $argc !== 4 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) {
    exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
[$script, $temp, $nonce, $bin] = $argv;
$host = '127.0.0.1';
$port = 33329;
$connect = static function (string $schema = '') use ($host, $port): PDO {
    return new PDO("mysql:host={$host};port={$port};charset=utf8mb4" . ($schema === '' ? '' : ";dbname={$schema}"), 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false, PDO::ATTR_TIMEOUT => 2,
    ]);
};
$admin = $connect();
$datadir = $admin->query('SELECT @@datadir')->fetchAll(PDO::FETCH_COLUMN)[0];
if (basename(str_replace('\\', '/', rtrim($datadir, '\\/'))) !== $nonce) {
    throw new RuntimeException('Unexpected MariaDB lab process.');
}
$assert = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test", PHP_EOL;
};
$run = static function (string $tool, array $args, ?string $input = null) use ($bin, $host, $port): void {
    $spec = [0 => $input === null ? ['pipe', 'r'] : ['file', $input, 'r'], 1 => ['pipe','w'], 2 => ['pipe','w']];
    $process = proc_open(array_merge([$bin . '/' . $tool . '.exe', '--no-defaults', "--host=$host", "--port=$port",
        '--user=root', '--skip-password'], $args), $spec, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to run lab client.');
    }
    if (isset($pipes[0])) {
        fclose($pipes[0]);
    }
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("Lab client failure: $stderr");
    }
};
$source = $connect('luna_b1_candidate');
$org = (int) $source->query("SELECT id FROM organizations WHERE business_name='B1 Lab'")->fetchAll(PDO::FETCH_COLUMN)[0];
$buildDisk = static function (string $target): string {
    foreach (['private', 'exports', 'imports'] as $directory) {
        mkdir($target . '/' . $directory, 0700, true);
    }
    file_put_contents($target . '/private/checkpoint.txt', 'synthetic baseline file');
    return $target;
};
$beforeDisk = $buildDisk($temp . '/before-storage');
$liveDisk = $buildDisk($temp . '/reference-storage');
$restoreDisk = $buildDisk($temp . '/restored-storage');
$oldDump = $temp . '/before.sql';
$newDump = $temp . '/after.sql';
$save = static fn(string $file) => $run('mariadb-dump', ['--single-transaction','--skip-lock-tables','--hex-blob',"--result-file=$file",'luna_b1_candidate']);

// Establish a checkpoint at the 038 boundary, then apply the real 039 SQL on a
// separate scratch schema already exercised by the migration CLI in b1-regression.
$source->exec('DROP TABLE lipe_article_classifications');
$source->exec("DELETE FROM migrations WHERE migration='039_lipe_article_classification.sql'");
$source->exec("DELETE FROM migration_steps WHERE migration='039_lipe_article_classification.sql'");
$before = RecoveryCheckpoint::capture($source, $beforeDisk, 'before-update');
$save($oldDump);
$sql = file_get_contents(dirname(__DIR__, 2) . '/database/migrations/039_lipe_article_classification.sql');
$source->exec($sql);
$source->exec("INSERT INTO migrations(migration) VALUES ('039_lipe_article_classification.sql')");

// Simulate business activity after update without sending or acknowledging anything.
$source->exec("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,counterparty_name,total,status)
    VALUES ($org,'SALES_INVOICE','REC-42',2031,'2031-04-04','CUSTOMER',1,'Synthetic B1',122,'ISSUED')");
$document = (int) $source->lastInsertId();
$source->exec("INSERT INTO payments (organization_id,document_id,payment_date,amount,method) VALUES ($org,$document,'2031-04-06',50,'BANK_TRANSFER')");
$source->exec("INSERT INTO sdi_notifications (organization_id,notification_type,payload_xml,received_at)
    VALUES ($org,'RicevutaConsegna','<synthetic/>','2031-04-06 12:00:00')");
$source->exec("INSERT INTO document_sequences (organization_id,sequence_key,next_value) VALUES ($org,'recovery-fixture',43)");
$content = 'synthetic attachment after update';
file_put_contents($liveDisk . '/private/new.txt', $content);
$source->prepare("INSERT INTO attachments (organization_id,entity_type,entity_id,original_name,stored_name,media_type,file_size,checksum_sha256)
    VALUES (?,'document',?,'new.txt','new.txt','text/plain',?,?)")->execute([$org, $document, strlen($content), hash('sha256', $content)]);
$reference = RecoveryCheckpoint::capture($source, $liveDisk, 'frozen-reference');
$save($newDump);

foreach (['luna_b1_restore_old' => $oldDump, 'luna_b1_restore_new' => $newDump] as $schema => $file) {
    $admin->exec("CREATE DATABASE {$schema} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $run('mariadb', [$schema], $file);
}
$old = $connect('luna_b1_restore_old');
$new = $connect('luna_b1_restore_new');
$result = RecoveryCheckpoint::compare($before, $reference, RecoveryCheckpoint::capture($old, $beforeDisk, 'restored-candidate'));
$assert($result['status'] === 'BLOCKED_DIFFERENT_FROM_FROZEN_REFERENCE'
    && $result['different_objects_in_candidate']['database'] >= 6 && $result['different_objects_in_candidate']['storage'] === 1,
    'backup before update cannot hide post-update document, payment, notification, sequence or attachment');
$result = RecoveryCheckpoint::compare($before, $reference, RecoveryCheckpoint::capture($new, $restoreDisk, 'restored-candidate'));
$assert($result['status'] === 'BLOCKED_DIFFERENT_FROM_FROZEN_REFERENCE'
    && $result['different_objects_in_candidate'] === ['database'=>0, 'storage'=>1], 'full SQL restore alone is insufficient without matching storage');
file_put_contents($restoreDisk . '/private/new.txt', $content);
$restored = RecoveryCheckpoint::capture($new, $restoreDisk, 'restored-candidate');
$assert(RecoveryCheckpoint::compare($before, $reference, $restored)['status'] === 'MATCH_FROZEN_REFERENCE',
    'isolated restore of final SQL and storage preserves all captured data');
$cli = static function (array $args): array {
    $ext = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext';
    $command = array_merge([PHP_BINARY, '-n', '-d', "extension_dir=$ext", '-d', 'extension=pdo_mysql',
        dirname(__DIR__, 2) . '/bin/recovery'], $args);
    $proc = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, null, ['bypass_shell'=>true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Unable to run lab recovery CLI.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($proc), $stdout, $stderr];
};
[$exit, $stdout] = $cli(['capture-lab','restored-candidate','luna_b1_restore_new',$temp,$nonce,$restoreDisk]);
$assert($exit === 0 && json_decode($stdout, true, 8, JSON_THROW_ON_ERROR) === $restored,
    'standalone CLI captures the same evidence without using application configuration');
foreach (['before'=>$before, 'reference'=>$reference, 'candidate'=>$restored] as $name => $checkpoint) {
    file_put_contents("$temp/$name.json", json_encode($checkpoint, JSON_THROW_ON_ERROR));
}
[$exit,$stdout] = $cli(['compare',"$temp/before.json","$temp/reference.json","$temp/candidate.json"]);
$assert($exit === 0 && str_contains($stdout, 'MATCH_FROZEN_REFERENCE'), 'CLI reports an exact match');
[$exit] = $cli(['compare',"$temp/before.json","$temp/before.json","$temp/candidate.json"]);
$assert($exit === 2, 'CLI refuses a checkpoint with the wrong phase');
$new->exec("UPDATE payments SET amount=51 WHERE document_id=$document");
$changed = RecoveryCheckpoint::capture($new, $restoreDisk, 'restored-candidate');
$assert(RecoveryCheckpoint::compare($before, $reference, $changed)['different_objects_in_candidate']['database'] === 1,
    'same number of rows does not hide a changed payment amount');
file_put_contents("$temp/candidate.json", json_encode($changed, JSON_THROW_ON_ERROR));
[$exit,$stdout] = $cli(['compare',"$temp/before.json","$temp/reference.json","$temp/candidate.json"]);
$assert($exit === 1 && str_contains($stdout, 'BLOCKED_DIFFERENT_FROM_FROZEN_REFERENCE'), 'CLI returns a blocking status for missing or different data');
$rejected = false;
try {
    RecoveryCheckpoint::compare($before, $before, $restored);
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'cannot use the pre-update phase as the frozen final reference');

// Safety of the separate destructive UI operation: never erase a customized
// unknown table or discard tracked migration steps.
$new->exec('CREATE TABLE b1_custom_data (id INT PRIMARY KEY) ENGINE=InnoDB');
$new->exec('INSERT INTO b1_custom_data VALUES (1)');
$who = $new->query("SELECT id, organization_id FROM users WHERE role='SUPERUSER'")->fetchAll()[0];
$reset = new SystemResetService($new, dirname(__DIR__, 2));
$rejected = false;
try {
    $reset->reset((int)$who['id'], (int)$who['organization_id'], true);
} catch (RuntimeException $exception) {
    $rejected = str_contains($exception->getMessage(), 'non riconosciute');
}
$assert($rejected && (int)$new->query('SELECT COUNT(*) FROM b1_custom_data')->fetchAll(PDO::FETCH_COLUMN)[0] === 1
    && (int)$new->query("SELECT COUNT(*) FROM documents WHERE id=$document")->fetchAll(PDO::FETCH_COLUMN)[0] === 1,
    'reset refuses custom schema before touching any data');
$new->exec('DROP TABLE b1_custom_data');
$labApp = $temp . '/reset-app';
mkdir($labApp . '/database/migrations', 0700, true);
foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') as $migration) {
    copy($migration, $labApp . '/database/migrations/' . basename($migration));
}
$buildDisk($labApp . '/storage');
$steps = (int) $new->query('SELECT COUNT(*) FROM migration_steps')->fetchAll(PDO::FETCH_COLUMN)[0];
(new SystemResetService($new, $labApp))->reset((int)$who['id'], (int)$who['organization_id'], true);
$assert($steps > 0 && (int)$new->query('SELECT COUNT(*) FROM migration_steps')->fetchAll(PDO::FETCH_COLUMN)[0] === $steps
    && (int)$new->query("SELECT COUNT(*) FROM documents WHERE id=$document")->fetchAll(PDO::FETCH_COLUMN)[0] === 0,
    'explicit lab reset retains migration steps');
