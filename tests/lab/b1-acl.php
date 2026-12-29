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
$viewer = (int) $db->query("SELECT id FROM users WHERE email='viewer@example.invalid'")->fetchColumn();
$ownerB = (int) $db->query("SELECT id FROM users WHERE role='SUPERUSER' LIMIT 1")->fetchColumn();
$db->prepare("UPDATE users SET email='superuser@example.invalid', password_hash=? WHERE id=? AND role='SUPERUSER'")->execute([$hash,$ownerB]);
$db->exec("INSERT INTO licenses(status,max_users,max_organizations,licensed_organization_id,modules_json)
    VALUES ('REVOKED',1,1,$orgA,'[]')");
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
    '-d','extension=pdo_mysql','-d','extension=mbstring','-d','extension=zip','-d','extension=gd','-d','extension=fileinfo',
    '-S',"127.0.0.1:$port",'-t','public', __DIR__ . '/fixtures/browser-router.php'];
$httpEnv = array_replace(getenv(), [
    'DB_HOST'=>'127.0.0.1', 'DB_PORT'=>'33329','DB_DATABASE'=>'luna_b1_candidate','DB_USERNAME'=>'root','DB_PASSWORD'=>'',
    'APP_ENV'=>'local','APP_DEBUG'=>'false','APP_URL'=>"http://127.0.0.1:$port",
    'LUNA_AUTHORIZATION_ENFORCEMENT'=>'enforce','LUNA_LICENSE_ENFORCEMENT'=>'enforce',
    'LUNA_LICENSE_API_URL'=>'https://licensing-retired.example.invalid','SDI_DRIVER'=>'manual',
    'LUNA_VEHICLE_TESSERACT'=>'','LUNA_VEHICLE_PDFTOPPM'=>'',
    'LUNA_FIXTURE_WEBHOOK'=>$secret,
]);
$proc = proc_open($options, [
    0 => ['pipe','r'], 1 => ['file',$temp . '/http.out','w'], 2 => ['file',$temp . '/http.err','w'],
], $pipes, $clone, $httpEnv, ['bypass_shell'=>true]);
if (!is_resource($proc)) {
    throw new RuntimeException('Unable to start ACL HTTP lab.');
}
fclose($pipes[0]);
$request = static function (string $path, string &$cookie, array|string|null $form = null, string $extraHeaders = '') use ($port): array {
    $headers = $cookie === '' ? '' : "Cookie: {$cookie}\r\n";
    if ($form !== null) {
        $type = is_array($form) ? 'application/x-www-form-urlencoded' : 'application/json';
        if (stripos($extraHeaders, 'Content-Type:') === false) {
            $headers .= "Content-Type: $type\r\n";
        }
    }
    $context = stream_context_create(['http'=>[
        'method'=>$form === null ? 'GET' : 'POST','header'=>$headers . $extraHeaders,'content'=>is_array($form) ? http_build_query($form) : ($form ?? ''),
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
    require __DIR__ . '/b63-endpoints-http.php';
    foreach (['customers', 'suppliers'] as $partyTable) {
        [$code,$page] = $request('/r/' . $partyTable . '/create', $ownerCookie);
        $assert($code === 200 && preg_match('/name="_token" value="([^"]+)"/', $page, $partyCsrf) === 1,
            "B6.3 $partyTable create form available");
        foreach (['' => 30, '0' => 0] as $input => $days) {
            $partyCode = 'QA-TERMS-' . $days;
            [$code,,$where] = $request('/r/' . $partyTable . '/save', $ownerCookie, [
                '_token'=>$partyCsrf[1], 'code'=>$partyCode, 'business_name'=>'Synthetic payment terms',
                'country_code'=>'IT', 'active'=>'1', 'payment_days'=>(string)$input,
            ]);
            $lookup = $db->prepare("SELECT payment_days FROM $partyTable WHERE organization_id=? AND code=?");
            $lookup->execute([$orgA,$partyCode]);
            $value = $lookup->fetchColumn();
            $assert($code === 302 && $where === '/r/' . $partyTable && $value !== false && (int)$value === $days,
                "B6.3 $partyTable payment terms persist as $days days");
        }
    }
    $db->exec("INSERT INTO customers (organization_id,code,business_name) VALUES ($orgA,'QA-B63-ACL','B6.3 Synthetic ACL customer')");
    [$code,$list] = $request('/r/customers?q=QA-B63-ACL', $viewerCookie);
    $assert($code === 200 && str_contains($list, 'B6.3 Synthetic ACL customer') && str_contains($list, '/r/customers/export/csv')
        && !preg_match('~(?:href|action)="/r/customers/(?:create|bulk|\d+/(?:edit|delete))"~', $list)
        && !str_contains($list, 'data-select-all'), 'B6.3 viewer sees the customer and export, not unavailable write controls');
    [$code,$list] = $request('/r/customers?q=QA-B63-ACL', $ownerCookie);
    $assert($code === 200 && str_contains($list, 'href="/r/customers/create"') && str_contains($list, 'action="/r/customers/bulk"')
        && preg_match('~action="/r/customers/\d+/delete"~', $list) === 1, 'B6.3 owner retains original customer write controls');
    [$code,$bytes] = $request($download($own), $ownerCookie);
    $assert($code === 200 && $bytes === 'public only to A', 'owner receives exactly the verified bytes');
    [$code,$bytes,$location] = $request($download($other), $ownerCookie);
    $assert($code === 302 && $location === '/imports' && !str_contains($bytes, 'tenant B data'), 'other tenant original is not served');
    [$code,$bytes,$location] = $request($download($damaged), $ownerCookie);
    $assert($code === 302 && $location === '/imports' && !str_contains($bytes, 'substituted'), 'original with matching length but wrong checksum is not served');
    [$code,$bytes] = $request($download($own), $viewerCookie);
    $assert($code === 403 && !str_contains($bytes,'public only to A'), 'viewer cannot download DATEV originals even when export permission is broad');
    [$code,$csv] = $request('/documents/invoices/export/csv?from=2031-01-01&to=2031-12-31', $ownerCookie);
    $assert($code===200 && str_contains($csv, 'LUNA-ACL-A') && !str_contains($csv, 'LUNA-ACL-B') && !str_contains($csv,'Warning'),
        'invoice CSV export is tenant scoped and sends no rendering warnings');
    [$code] = $request('/settings/system/reset', $ownerCookie, ['confirmation'=>'RESET LUNA2']);
    $assert($code===419, 'destructive action without CSRF is rejected');
    [$code,$page] = $request('/imports', $ownerCookie);
    $assert($code===200 && preg_match('/name="_token" value="([^"]+)"/', $page, $csrf)===1, 'imports form uses authenticated CSRF token');
    [$code] = $request('/settings/system/reset', $ownerCookie, ['_token'=>$csrf[1], 'confirmation'=>'RESET LUNA2']);
    $assert($code===403, 'company owner cannot reset the installation even with CSRF');
    [$code] = $request('/settings/license', $ownerCookie);
    $assert($code===404, 'B2 licensing screen is removed');
    $request('/settings/users', $ownerCookie, ['_token'=>$csrf[1],'name'=>'B2 New User','email'=>'new@example.invalid','role'=>'VIEWER']);
    $assert((int)$db->query("SELECT COUNT(*) FROM users WHERE organization_id=$orgA AND email='new@example.invalid' AND active=1")->fetchColumn()===1,
        'B2 owner can create a user beyond the former commercial seat limit');
    $db->exec("UPDATE users SET active=0 WHERE id=$viewer AND organization_id=$orgA");
    $request("/settings/users/$viewer/toggle", $ownerCookie, ['_token'=>$csrf[1]]);
    $assert((int)$db->query("SELECT active FROM users WHERE id=$viewer")->fetchColumn()===1,
        'B2 activation beyond old limits still works');
    $request('/settings/company', $ownerCookie, ['_token'=>$csrf[1],'business_name'=>'Unauthorized B2']);
    $assert((int)$db->query("SELECT COUNT(*) FROM organizations WHERE business_name='Unauthorized B2'")->fetchColumn()===0,
        'B2 removing company limits does not grant organization creation to a company owner');
    $rootCookie = $login('superuser@example.invalid');
    [$code,$page] = $request('/settings/company', $rootCookie);
    $assert($code===200 && preg_match('/name="_token" value="([^"]+)"/', $page, $rootCsrf)===1, 'B2 superuser company form available');
    $request('/settings/company', $rootCookie, ['_token'=>$rootCsrf[1],'business_name'=>'B2 Additional Organization']);
    $assert((int)$db->query("SELECT COUNT(*) FROM organizations WHERE business_name='B2 Additional Organization'")->fetchColumn()===1,
        'B2 superuser can create an organization beyond the former commercial limit');

    $request('/settings/modules', $ownerCookie, ['_token'=>$csrf[1], 'modules'=>['sales']]);
    [$code,$bytes] = $request($download($own), $ownerCookie);
    $assert($code===403 && !str_contains($bytes, 'public only to A'), 'B2 disabling a module locally protects its direct download URL');
    $request('/settings/modules', $ownerCookie, ['_token'=>$csrf[1], 'modules'=>['sales','imports']]);
    [$code,$bytes] = $request($download($own), $ownerCookie);
    $assert($code===200 && $bytes==='public only to A', 'B2 re-enabling locally restores access to the unchanged archive');
    $db->exec("INSERT INTO ecommerce_channels (organization_id,name,platform,webhook_secret_reference) VALUES ($orgA,'B2 signed fixture','WOOCOMMERCE','ENV:LUNA_FIXTURE_WEBHOOK')");
    $channel = (int)$db->lastInsertId();
    $body = '{"id":"b2-fixture"}';
    $signedHeaders = 'X-WC-Webhook-Signature: ' . base64_encode(hash_hmac('sha256',$body,$secret,true)) . "\r\n";
    [$code] = $request("/webhooks/ecommerce/$channel", $anonymous, $body, $signedHeaders);
    $assert($code===404, 'B2 a webhook cannot start jobs while its tenant module is disabled');
    $request('/settings/modules', $ownerCookie, ['_token'=>$csrf[1], 'modules'=>['sales','imports','ecommerce']]);
    [$code] = $request("/webhooks/ecommerce/$channel", $anonymous, $body, $signedHeaders);
    $assert($code===202 && (int)$db->query("SELECT COUNT(*) FROM ecommerce_sync_queue WHERE ecommerce_channel_id=$channel AND organization_id=$orgA")->fetchColumn()===1,
        "B2 an authenticated marketplace webhook still queues locally without relying on licensing (HTTP $code)");
    $db->exec("INSERT INTO ecommerce_channels (organization_id,name,platform) VALUES ($orgA,'B2 fixture without key','WOOCOMMERCE')");
    $missingKey = (int)$db->lastInsertId();
    [$code] = $request("/webhooks/ecommerce/$missingKey", $anonymous, '{"id":"b2-no-key"}');
    $assert($code!==202 && (int)$db->query("SELECT COUNT(*) FROM ecommerce_sync_queue WHERE ecommerce_channel_id=$missingKey")->fetchColumn()===0,
        'B2 a channel without a webhook key never queues a request');
    require __DIR__ . '/b6-webhook-cases.php';

    require __DIR__ . '/b5-http-cases.php';

    $notes = '/help/whats-new';
    // Smoke the packaged release first, then replay historical B3 scenarios against an isolated manifest.
    $runtimePath = $clone . '/config/whats-new/manifest.json';
    $runtimeManifest = file_get_contents($runtimePath);
    $catalog = json_decode($runtimeManifest, true, 12, JSON_THROW_ON_ERROR);
    $db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES ($orgA,'accounting',1) ON DUPLICATE KEY UPDATE enabled=1");
    $db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES ($orgA,'vehicles',1) ON DUPLICATE KEY UPDATE enabled=1");
    [$code, $currentNotes] = $request($notes . '/pending', $ownerCookie);
    $assert($code === 200 && (json_decode($currentNotes, true)['releases'][0]['release_id'] ?? null) === $catalog['current_release'],
        'L29 packaged release is offered first for an authorized user');
    file_put_contents($runtimePath, json_encode(array_replace($catalog, [
        'releases'=>['luna-000001'], 'current_release'=>'luna-000001',
    ]), JSON_THROW_ON_ERROR));
    [$code] = $request($notes . '/pending', $anonymous);
    $assert($code === 302, 'L29 anonymous request cannot read the catalog');
    [$code, $pending] = $request($notes . '/pending', $ownerCookie);
    $assert($code === 200 && str_contains($pending, 'luna-000001') && str_contains($pending, 'Controlla l’anteprima'), 'L29 first launch offers visible current notes');
    [$code, $viewerNotes] = $request($notes, $viewerCookie);
    $assert($code === 200 && str_contains($viewerNotes, 'Novità di Luna') && !str_contains($viewerNotes, 'Controlla l’anteprima'), 'L29 archive is server-rendered but excludes content denied by the legacy route role');
    [$code, $viewerNotes] = $request($notes . '/pending', $viewerCookie);
    $assert($code === 200 && !str_contains($viewerNotes, 'Controlla l’anteprima'), 'L29 pending payload contains no inaccessible note');
    [$code] = $request($notes . '/acknowledge', $ownerCookie, ['release'=>'luna-000001']);
    $assert($code === 419, 'L29 acknowledgement requires CSRF');
    [$code] = $request($notes . '/acknowledge', $ownerCookie, ['_token'=>$csrf[1],'release'=>'luna-999999']);
    $assert($code === 404, 'L29 rejects acknowledgements for undistributed releases');
    $newDevice = $login('owner@example.invalid');
    [$code, $body] = $request($notes . '/defer', $ownerCookie, ['_token'=>$csrf[1]]);
    $assert($code === 200 && $db->query('SELECT COUNT(*) FROM release_acknowledgements')->fetchColumn() == 0, 'L29 defer saves no acknowledgement');
    [, $body] = $request($notes . '/pending', $ownerCookie);
    [, $otherBody] = $request($notes . '/pending', $newDevice);
    $assert(json_decode($body, true)['releases'] === [] && count(json_decode($otherBody, true)['releases']) === 1,
        'L29 postponement lasts only for the current session');
    [$code, $body] = $request($notes . '/acknowledge', $ownerCookie, ['_token'=>$csrf[1],'release'=>'luna-000001','user_id'=>$viewer,'organization_id'=>$orgB]);
    $assert($code === 200 && json_decode($body, true)['saved'] === true, 'L29 authenticated CSRF write confirms for the session user only');
    $db->exec("UPDATE release_acknowledgements SET seen_at='2026-01-03 04:05:06' WHERE user_id=$owner");
    $request($notes . '/acknowledge', $ownerCookie, ['_token'=>$csrf[1],'release'=>'luna-000001']);
    $assert($db->query("SELECT CONCAT(user_id, ':', seen_at) FROM release_acknowledgements")->fetchAll(PDO::FETCH_COLUMN) === ["$owner:2026-01-03 04:05:06"],
        'L29 duplicate acknowledgement never refreshes its first timestamp or writes to someone else');
    [, $body] = $request($notes . '/pending', $newDevice);
    [, $viewerPending] = $request($notes . '/pending', $viewerCookie);
    $assert(json_decode($body, true)['releases'] === [] && count(json_decode($viewerPending, true)['releases']) === 1,
        'L29 confirmation persists across sessions without marking another user');
    $db->exec('RENAME TABLE release_acknowledgements TO release_acknowledgements_fixture');
    try {
        [, $body] = $request($notes . '/pending', $viewerCookie);
        [$archive] = $request($notes, $viewerCookie);
        [$normal] = $request('/dashboard', $ownerCookie);
        [$failedSave] = $request($notes . '/acknowledge', $ownerCookie, ['_token'=>$csrf[1],'release'=>'luna-000001']);
        $assert(json_decode($body, true)['releases'] === [] && $archive === 200 && $normal === 200 && $failedSave === 503,
            'L29 absent migration leaves dashboard and archive usable and does not claim the write succeeded');
    } finally {
        $db->exec('RENAME TABLE release_acknowledgements_fixture TO release_acknowledgements');
    }

    require __DIR__ . '/b3-catalog-cases.php';
    if ($browserRunner = getenv('LUNA_B3_BROWSER_RUNNER')) {
        $db->prepare('DELETE FROM release_acknowledgements WHERE user_id = ?')->execute([$owner]);
        $db->exec("INSERT INTO module_settings (organization_id,module_key,enabled) VALUES ($orgA,'anagraphics',1) ON DUPLICATE KEY UPDATE enabled=1");
        $db->exec("INSERT INTO customers (organization_id,code,business_name) VALUES ($orgA,'B3-EXAMPLE','Cliente dimostrativo B3')");
        $options[array_search("127.0.0.1:$port", $options, true)] = '127.0.0.1:38032';
        $b2 = proc_open($options, [0=>['pipe','r'],1=>['file',$temp.'/b2-http.out','w'],2=>['file',$temp.'/b2-http.err','w']],
            $b2Pipes, $temp.'/baseline-b2', array_replace($httpEnv, ['APP_URL'=>'http://127.0.0.1:38032']), ['bypass_shell'=>true]);
        if (!is_resource($b2)) { throw new RuntimeException('Unable to start B2 baseline.'); }
        fclose($b2Pipes[0]);
        try {
            $procBrowser = proc_open(['node', $browserRunner], [0=>['pipe','r'],1=>STDOUT,2=>STDERR], $browserPipes, null, array_replace(getenv(), [
                'LUNA_B3_BROWSER_USER' => 'owner@example.invalid', 'LUNA_B3_BROWSER_PASSWORD' => $secret,
                'LUNA_B6_BROWSER_ORDER' => (string) $source,
            ]), ['bypass_shell'=>true]);
            if (!is_resource($procBrowser)) { throw new RuntimeException('Unable to start browser lab runner.'); }
            fclose($browserPipes[0]);
            $assert(proc_close($procBrowser) === 0, 'B3 browser regression and screenshots');
        } finally {
            proc_terminate($b2);
            proc_close($b2);
        }
    }
    if (getenv('LUNA_B6_PERF') === '1') { require __DIR__ . '/b6-performance.php'; }
    require __DIR__ . '/b62-vehicles-http.php';
    require __DIR__ . '/b62-fleet-http.php';
    require __DIR__ . '/b63-fleet.php';
    if (getenv('LUNA_B63_PERF') === '1') { require __DIR__ . '/b63-performance.php'; }
} finally {
    if (isset($runtimeManifest) && is_string($runtimeManifest)) {
        file_put_contents($runtimePath, $runtimeManifest);
    }
    proc_terminate($proc);
    proc_close($proc);
}
