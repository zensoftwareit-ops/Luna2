<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) {
    exit(2);
}
[$script, $temp, $nonce] = $argv;
$clone = $temp . '/web';
$db = new PDO('mysql:host=127.0.0.1;port=33329;dbname=luna_b1_candidate;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2,
]);
if (basename(str_replace('\\', '/', rtrim((string) $db->query('SELECT @@datadir')->fetchColumn(), '\\/'))) !== $nonce) {
    throw new RuntimeException('Unexpected MariaDB lab process.');
}
$assert = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test", PHP_EOL;
};
$orgA = (int) $db->query("SELECT id FROM organizations WHERE business_name='B1 Lab'")->fetchColumn();
$orgB = (int) $db->query("SELECT id FROM organizations WHERE business_name='B1 Other'")->fetchColumn();
$secret = bin2hex(random_bytes(16));
$insert = $db->prepare('INSERT INTO users(organization_id,name,email,password_hash,role) VALUES (?, ?, ?, ?, ?)');
$hash = password_hash($secret, PASSWORD_ARGON2ID);
$insert->execute([$orgA,'ACL Owner','owner@example.invalid',$hash,'OWNER']);
$insert->execute([$orgA,'ACL Viewer','viewer@example.invalid',$hash,'VIEWER']);
$owner = (int) $db->query("SELECT id FROM users WHERE email='owner@example.invalid'")->fetchColumn();
$ownerB = (int) $db->query("SELECT id FROM users WHERE role='SUPERUSER' LIMIT 1")->fetchColumn();
foreach ([$orgA=>'LUNA-ACL-A', $orgB=>'LUNA-ACL-B'] as $org => $number) {
    $db->prepare("INSERT INTO documents (organization_id,document_type,number,fiscal_year,document_date,counterparty_type,counterparty_id,counterparty_name,total,status)
        VALUES (?,'SALES_INVOICE',?,2031,'2031-02-01','CUSTOMER',1,'ACL Synthetic',122,'ISSUED')")->execute([$org,$number]);
}
$fixture = static function (int $org, int $user, string $label, string $actual, string $expected) use ($db, $clone): int {
    $db->prepare("INSERT INTO import_batches (organization_id,uuid,source_system,import_type,status,original_filename,checksum_sha256,file_size,created_by)
        VALUES (?,?,'DATEV_KOINOS','datev_koinos','READY',?,?,?,?)")
        ->execute([$org, bin2hex(random_bytes(16)), "$label.csv", hash('sha256',$expected), strlen($expected), $user]);
    $batch = (int) $db->lastInsertId();
    file_put_contents($clone . "/storage/imports/{$label}.csv", $actual);
    $db->prepare('INSERT INTO import_files (organization_id,batch_id,filename,media_type,file_size,checksum_sha256,stored_relative_path)
        VALUES (?,?,?,\'csv\',?,?,?)')->execute([$org,$batch,"$label.csv",strlen($expected),hash('sha256',$expected),"$label.csv"]);
    return (int)$db->lastInsertId();
};
$own = $fixture($orgA,$owner,'owned','public only to A','public only to A');
$other = $fixture($orgB,$ownerB,'other','tenant B data','tenant B data');
$damaged = $fixture($orgA,$owner,'damaged','substituted','original123');

$port = 38029;
$options = [PHP_BINARY, '-n', '-d', 'extension_dir=' . dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext',
    '-d','extension=pdo_mysql','-d','extension=mbstring','-S',"127.0.0.1:$port",'-t','public','public/index.php'];
$proc = proc_open($options, [
    0 => ['pipe','r'], 1 => ['file',$temp . '/http.out','w'], 2 => ['file',$temp . '/http.err','w'],
], $pipes, $clone, array_replace(getenv(), [
    'DB_HOST'=>'127.0.0.1', 'DB_PORT'=>'33329','DB_DATABASE'=>'luna_b1_candidate','DB_USERNAME'=>'root','DB_PASSWORD'=>'',
    'APP_ENV'=>'local','APP_DEBUG'=>'false','APP_URL'=>"http://127.0.0.1:$port",
    'LUNA_AUTHORIZATION_ENFORCEMENT'=>'enforce','LUNA_LICENSE_ENFORCEMENT'=>'shadow','SDI_DRIVER'=>'manual',
]), ['bypass_shell'=>true]);
if (!is_resource($proc)) {
    throw new RuntimeException('Unable to start ACL HTTP lab.');
}
fclose($pipes[0]);
$request = static function (string $path, string &$cookie, ?array $form = null) use ($port): array {
    $headers = $cookie === '' ? '' : "Cookie: {$cookie}\r\n";
    if ($form !== null) {
        $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }
    $context = stream_context_create(['http'=>[
        'method'=>$form === null ? 'GET' : 'POST','header'=>$headers,'content'=>$form === null ? '' : http_build_query($form),
        'ignore_errors'=>true,'follow_location'=>0,'timeout'=>3,
    ]]);
    $data = @file_get_contents("http://127.0.0.1:$port" . $path, false, $context);
    $response = $http_response_header ?? [];
    $code = preg_match('/^HTTP\/\S+ (\d+)/', $response[0] ?? '', $m) ? (int)$m[1] : 0;
    $location = '';
    foreach ($response as $line) {
        if (preg_match('/^Set-Cookie: (luna2_session=[^;]+)/i', $line, $m)) {
            $cookie = $m[1];
        }
        if (preg_match('/^Location:\s*(\S+)/i', $line, $m)) {
            $location = $m[1];
        }
    }
    return [$code, (string) $data, $location];
};
try {
    $anonymous = '';
    for ($i=0; $i<40; $i++) {
        [$code] = $request('/health', $anonymous);
        if ($code === 200) { break; }
        usleep(100000);
    }
    $assert($code === 200, 'local HTTP lab is ready');
    $download = static fn(int $id): string => "/imports/files/$id/download";
    [$code,, $location] = $request($download($own), $anonymous);
    $assert($code === 302 && $location === '/login', 'original download requires authentication');
    $login = static function (string $email) use ($request, $secret, $assert): string {
        $session = '';
        [$code,$page] = $request('/login', $session);
        $assert($code === 200 && preg_match('/name="_token" value="([^"]+)"/', $page,$csrf) === 1, 'login has a CSRF token');
        [$code,,$where] = $request('/login', $session, ['_token'=>$csrf[1],'email'=>$email,'password'=>$secret]);
        $assert($code === 302 && $where !== '/login' && $session !== '', 'synthetic account authenticated');
        return $session;
    };
    $ownerCookie = $login('owner@example.invalid');
    $viewerCookie = $login('viewer@example.invalid');
    [$code,$bytes] = $request($download($own), $ownerCookie);
    $assert($code === 200 && $bytes === 'public only to A', 'owner receives exactly the verified bytes');
    [$code,$bytes,$location] = $request($download($other), $ownerCookie);
    $assert($code === 302 && $location === '/imports' && !str_contains($bytes, 'tenant B data'), 'other tenant original is not served');
    [$code,$bytes,$location] = $request($download($damaged), $ownerCookie);
    $assert($code === 302 && $location === '/imports' && !str_contains($bytes, 'substituted'), 'original with matching length but wrong checksum is not served');
    [$code,$bytes] = $request($download($own), $viewerCookie);
    $assert($code === 403 && !str_contains($bytes,'public only to A'), 'viewer cannot download DATEV originals even when export permission is broad');
    [$code,$csv] = $request('/documents/invoices/export/csv?from=2031-01-01&to=2031-12-31', $ownerCookie);
    $assert($code===200 && str_contains($csv, 'LUNA-ACL-A') && !str_contains($csv, 'LUNA-ACL-B'), 'invoice CSV export is tenant scoped');
    [$code] = $request('/settings/system/reset', $ownerCookie, ['confirmation'=>'RESET LUNA2']);
    $assert($code===419, 'destructive action without CSRF is rejected');
    [$code,$page] = $request('/imports', $ownerCookie);
    $assert($code===200 && preg_match('/name="_token" value="([^"]+)"/', $page, $csrf)===1, 'imports form uses authenticated CSRF token');
    [$code] = $request('/settings/system/reset', $ownerCookie, ['_token'=>$csrf[1], 'confirmation'=>'RESET LUNA2']);
    $assert($code===403, 'company owner cannot reset the installation even with CSRF');
} finally {
    proc_terminate($proc);
    proc_close($proc);
}
