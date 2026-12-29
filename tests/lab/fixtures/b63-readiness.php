<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$log = getenv('LUNA_READINESS_LAB_LOG');
file_put_contents($log, ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . $path . PHP_EOL, FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !in_array($path, ['/test/v1/einvoices/readiness', '/pending/v1/einvoices/readiness'], true)) {
    http_response_code(405);
    echo '{}';
    return;
}
$ready = str_starts_with($path, '/test/');
http_response_code($ready ? 200 : 503);
echo json_encode(['ready'=>$ready, 'checks'=>['sdi_ca'=>$ready, 'pa_outbound_enabled'=>false]]);
