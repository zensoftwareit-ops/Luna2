<?php
declare(strict_types=1);

// Included only by the authenticated loopback HTTP lab.
$endpointPath = '/settings/endpoints';
[$initialStatus, $endpointPage] = $request($endpointPath, $ownerCookie);
$assert($initialStatus === 200 && preg_match('/name="_token" value="([^"]+)"/', $endpointPage, $endpointCsrf) === 1,
    'SdI settings open with authenticated CSRF token');
$saveEndpoint = static fn (array $form): array => $request($endpointPath, $ownerCookie, $form + ['_token'=>$endpointCsrf[1]]);
$verifyEndpoint = static fn (int $id): array => $request($endpointPath . '/test', $ownerCookie, ['id'=>$id, '_token'=>$endpointCsrf[1]]);
$editEndpoint = static fn (int $id): string => $endpointPath . '?endpoint_id=' . $id;
$endpointDraft = [
    'id'=>'0', 'service_key'=>'EINVOICE_SDI', 'display_name'=>'Mock TEST', 'environment'=>'TEST',
    'base_url'=>'http://127.0.0.1:38035/test', 'send_path'=>'/v1/einvoices/outbound', 'receive_path'=>'/v1/einvoices',
    'status_path'=>'/v1/einvoices/outbound/{id}', 'auth_type'=>'NONE', 'timeout_seconds'=>'2', 'verify_tls'=>'on',
];
$endpointLog = $temp . '/b63-readiness.requests';
$endpointStub = proc_open([PHP_BINARY, '-n', '-S', '127.0.0.1:38035', __DIR__ . '/fixtures/b63-readiness.php'],
    [0=>['pipe','r'], 1=>['file',$temp . '/b63-readiness.out','w'], 2=>['file',$temp . '/b63-readiness.err','w']],
    $stubPipes, null, array_replace(getenv(), ['LUNA_READINESS_LAB_LOG'=>$endpointLog]), ['bypass_shell'=>true]);
if (!is_resource($endpointStub)) {
    throw new RuntimeException('Unable to start the loopback readiness fixture.');
}
fclose($stubPipes[0]);
try {
    for ($try=0; $try<40; $try++) {
        $listener = @stream_socket_client('tcp://127.0.0.1:38035', $errno, $errstr, .10);
        if ($listener) { fclose($listener); break; }
        usleep(100000);
    }
    $assert(is_resource($endpointStub) && !empty($listener), 'loopback readiness fixture is available');

    [$code,, $where] = $saveEndpoint($endpointDraft);
    $testId = (int) $db->query("SELECT id FROM api_endpoint_configs WHERE organization_id=$orgA AND service_key='EINVOICE_SDI' AND environment='TEST'")->fetchColumn();
    $assert($code === 302 && $testId > 0 && $where === $editEndpoint($testId), 'creating TEST returns to the saved endpoint');
    [$code,$page] = $request($where, $ownerCookie);
    $assert($code === 200 && str_contains($page, 'value="Mock TEST"') && str_contains($page, 'value="http://127.0.0.1:38035/test"')
        && str_contains($page, 'name="id" value="' . $testId . '"') && str_contains($page, 'action="/settings/endpoints/test"'),
        'Edit loads the TEST identifier and fields; readiness visible even before activation');
    $assert(str_contains($page, 'href="' . $editEndpoint($testId) . '">Modifica'), 'Edit link targets the saved endpoint');
    [$code,, $where] = $saveEndpoint(array_replace($endpointDraft, ['id'=>$testId, 'display_name'=>'Mock TEST updated', 'enabled'=>'on']));
    $assert($code === 302 && $where === $editEndpoint($testId), 'saving TEST again updates the same record');
    [$code,, $where] = $saveEndpoint($endpointDraft);
    [$pageCode,$page] = $request($where, $ownerCookie);
    $assert($code === 302 && $pageCode === 200 && str_contains($page, 'Esiste già un endpoint') && str_contains($page, 'Mock TEST updated'),
        'duplicate creation is a validation error, not a 500 or an implicit overwrite');

    $production = array_replace($endpointDraft, [
        'display_name'=>'Mock production', 'environment'=>'PRODUCTION', 'base_url'=>'https://127.0.0.1:38035/production',
        'auth_type'=>'BEARER', 'secret_reference'=>'ENV:LUNA_FIXTURE_WEBHOOK',
    ]);
    [$code,,$where] = $saveEndpoint($production);
    $prodId = (int) $db->query("SELECT id FROM api_endpoint_configs WHERE organization_id=$orgA AND service_key='EINVOICE_SDI' AND environment='PRODUCTION'")->fetchColumn();
    $assert($code === 302 && $prodId > 0 && $where === $editEndpoint($prodId), 'PRODUCTION is a distinct endpoint');
    foreach ([true, false, true] as $enabled) {
        $form = array_replace($production, ['id'=>$prodId, 'display_name'=>'Mock production edited']);
        if ($enabled) { $form['enabled'] = 'on'; }
        [$code,, $where] = $saveEndpoint($form);
        $assert($code === 302 && $where === $editEndpoint($prodId)
            && (bool)$db->query("SELECT enabled FROM api_endpoint_configs WHERE id=$prodId")->fetchColumn() === $enabled,
            'PRODUCTION edit preserves record and sets activation to ' . (int)$enabled);
    }
    [$code,,$where] = $saveEndpoint(array_replace($endpointDraft, ['id'=>$testId, 'environment'=>'PRODUCTION', 'base_url'=>'https://127.0.0.1:38035/test']));
    [$pageCode,$page] = $request($where, $ownerCookie);
    $assert($code === 302 && $where === $editEndpoint($testId) && $pageCode === 200 && str_contains($page, 'Esiste già un endpoint'),
        'duplicate on update retains edit mode and reports validation');

    [$code,, $where] = $verifyEndpoint($testId);
    [, $page] = $request($where, $ownerCookie);
    $assert($code === 302 && $where === $editEndpoint($testId) && str_contains($page, 'Collegamento verificato')
        && file($endpointLog, FILE_IGNORE_NEW_LINES) === ['GET /test/v1/einvoices/readiness'],
        'readiness checks the selected saved TEST, not the enabled PRODUCTION');
    $saveEndpoint(array_replace($endpointDraft, ['id'=>$testId, 'base_url'=>'http://127.0.0.1:38035/pending']));
    $assert((int)$db->query("SELECT enabled FROM api_endpoint_configs WHERE id=$testId")->fetchColumn() === 0, 'TEST can be disabled');
    [$code,, $where] = $verifyEndpoint($testId);
    [, $page] = $request($where, $ownerCookie);
    $assert($code === 302 && $where === $editEndpoint($testId) && str_contains($page, 'Canale non pronto: sdi_ca')
        && !str_contains($page, 'Canale non pronto: sdi_ca, pa_outbound_enabled'), 'disabled TEST can be checked; 503 reports only failed readiness checks');

    $db->exec("INSERT INTO api_endpoint_configs (organization_id,service_key,display_name,environment,base_url)
        VALUES ($orgB,'EINVOICE_SDI','Foreign endpoint fixture','TEST','http://127.0.0.1:38035/test')");
    $foreignEndpoint = (int) $db->lastInsertId();
    $requestsBefore = file($endpointLog, FILE_IGNORE_NEW_LINES);
    [$code,, $where] = $request($editEndpoint($foreignEndpoint), $ownerCookie);
    $assert($code === 302 && $where === $endpointPath, 'foreign endpoint cannot enter edit mode');
    [$code,, $where] = $saveEndpoint(array_replace($endpointDraft, ['id'=>$foreignEndpoint, 'display_name'=>'Must not overwrite']));
    $assert($code === 302 && $db->query("SELECT display_name FROM api_endpoint_configs WHERE id=$foreignEndpoint")->fetchColumn() === 'Foreign endpoint fixture',
        'foreign endpoint cannot be updated');
    $verifyEndpoint($foreignEndpoint);
    [$code] = $request($endpointPath . '/test', $ownerCookie, ['id'=>$testId]);
    $assert($code === 419 && file($endpointLog, FILE_IGNORE_NEW_LINES) === $requestsBefore
        && $requestsBefore === ['GET /test/v1/einvoices/readiness', 'GET /pending/v1/einvoices/readiness'],
        'foreign or CSRF-invalid requests do not reach the stub; only GET readiness was sent');
} finally {
    proc_terminate($endpointStub);
    proc_close($endpointStub);
    $db->exec("DELETE FROM api_endpoint_configs WHERE organization_id IN ($orgA,$orgB) AND service_key='EINVOICE_SDI'");
}
