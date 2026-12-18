<?php
declare(strict_types=1);

// Simulated HTTP contract for local B2 smoke tests. Never call any other service.
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
parse_str((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY), $query);
$reply = match (true) {
    $method === 'GET' && $path === '/ready' => ['ok'=>true],
    $method === 'GET' && $path === '/fixtures/einvoices' && ($query['direction'] ?? '') === 'inbound'
        && ($query['pending_only'] ?? '') === 'true' => ['environment'=>'test','invoices'=>[
            ['external_id'=>'fixture-in','filename'=>'fixture.xml','sdi_id'=>'901','sdi_received_at'=>'2031-02-01T10:00:00Z'],
        ]],
    $method === 'GET' && $path === '/fixtures/einvoices/inbound/fixture-in/content' => ['content_base64'=>base64_encode('<synthetic/>')],
    $method === 'POST' && $path === '/fixtures/einvoices/inbound/fixture-in/ack' => ['acknowledged'=>true],
    $method === 'GET' && $path === '/fixtures/einvoices/outbound/22222222-2222-4222-8222-222222222222'
        => ['document'=>['status'=>'DELIVERED','sdi_id'=>'902','sdi_received_at'=>'2031-02-01T11:00:00Z']],
    default => null,
};
if ($reply === null) {
    http_response_code(404);
    $reply = ['message'=>'Unexpected fixture route'];
}
echo json_encode($reply, JSON_THROW_ON_ERROR);
