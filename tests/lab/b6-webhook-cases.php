<?php

declare(strict_types=1);

$jobs = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM ecommerce_sync_queue WHERE organization_id=$orgA AND ecommerce_channel_id=$channel")->fetchColumn();
$webhook = "/webhooks/ecommerce/$channel";
[$code] = $request($webhook, $anonymous, $body, $signedHeaders);
$assert($code === 202 && $jobs() === 1, 'B6 repeated signed webhook accepts the retry without another job');
$freshBody = '{"id":"b2-fixture","total":"42.00","date_created_gmt":"2034-01-02T10:00:00"}';
$signed = 'X-WC-Webhook-Signature: ' . base64_encode(hash_hmac('sha256', $freshBody, $secret, true)) . "\r\n";
[$code] = $request($webhook, $anonymous, $freshBody, $signed);
$assert($code === 202 && $jobs() === 2, 'B6 a different update to the same order is not confused with a repeated delivery');
$headersDelivery = $signed . "X-WC-Webhook-Delivery-ID: lab-delivery-b6\r\n";
[$code] = $request($webhook, $anonymous, $freshBody, $headersDelivery);
[$replayCode] = $request($webhook, $anonymous, $freshBody, $headersDelivery);
$assert($code === 202 && $replayCode === 202 && $jobs() === 3, 'B6 a stable provider delivery is queued exactly once');
$legacy = $db->prepare("INSERT INTO webhook_events (organization_id,channel_id,provider,event_type,external_id,signature_valid,payload_json,status,received_at)
    VALUES (?,?,'WOOCOMMERCE','order.updated','legacy-demo',1,?,'PROCESSED',NOW())");
$legacyBody = '{"id":"legacy-demo"}';
$legacy->execute([$orgA,$channel,$legacyBody]);
$legacySigned = 'X-WC-Webhook-Signature: ' . base64_encode(hash_hmac('sha256', $legacyBody, $secret, true)) . "\r\n";
[$code] = $request($webhook, $anonymous, $legacyBody, $legacySigned);
$assert($code === 202 && $jobs() === 3, 'B6 exact replay of a processed legacy webhook does not recreate its job');
$db->exec("UPDATE module_settings SET enabled=0 WHERE organization_id=$orgA AND module_key='ecommerce'");
$cron = static function () use ($httpEnv): array {
    $ext = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext';
    $proc = proc_open([PHP_BINARY,'-n','-d',"extension_dir=$ext",'-d','extension=mbstring','-d','extension=pdo_mysql',
        dirname(__DIR__,2).'/bin/luna','cron:daily'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes, null, $httpEnv, ['bypass_shell'=>true]);
    if (!is_resource($proc)) { throw new RuntimeException('Unable to run loopback cron.'); }
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($proc), $out];
};
[$code] = $cron();
$assert($code === 0 && (int)$db->query("SELECT SUM(attempts) FROM ecommerce_sync_queue WHERE ecommerce_channel_id=$channel")->fetchColumn() === 0,
    'B6 scheduled worker respects disabled module');
$db->exec("UPDATE module_settings SET enabled=1 WHERE organization_id=$orgA AND module_key='ecommerce'");
[$code] = $cron();
[$again] = $cron();
$orderTotal = $db->query("SELECT total FROM ecommerce_orders WHERE organization_id=$orgA AND ecommerce_channel_id=$channel AND external_order_id='b2-fixture'")->fetchColumn();
$assert($code === 0 && $again === 0 && (float)$orderTotal === 42.0 &&
    (int)$db->query("SELECT COUNT(*) FROM ecommerce_sync_queue WHERE ecommerce_channel_id=$channel AND status='DONE' AND attempts=1")->fetchColumn() === 3,
    'B6 signed inbound event reaches its order via cron; repeated cron has no extra attempts');

$smtp = proc_open([PHP_BINARY,'-n',__DIR__.'/fixtures/b6-smtp.php',$temp,$nonce],
    [0=>['pipe','r'],1=>['file',$temp.'/smtp.out','w'],2=>['file',$temp.'/smtp.err','w']], $smtpPipes, null, null, ['bypass_shell'=>true]);
if (!is_resource($smtp)) { throw new RuntimeException('Unable to start SMTP lab fixture.'); }
fclose($smtpPipes[0]);
try {
    $ready = false;
    for ($i=0; $i<30; $i++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:38034', $errno, $errstr, .15);
        if (is_resource($socket)) { fclose($socket); $ready = true; break; }
        usleep(100000);
    }
    $assert($ready, 'B6 SMTP receiver listens on loopback only');
    require_once dirname(__DIR__,2).'/vendor/autoload.php';
    $mail = new \Luna\Service\MailService($db,$orgA,$owner);
    $mail->saveSettings(['transport'=>'SMTP','host'=>'127.0.0.1','port'=>38034,'encryption'=>'NONE','from_email'=>'lab@example.invalid','max_attempts'=>3]);
    $message = $mail->queue('recipient@example.invalid','B6 test','Synthetic body');
    $first = $mail->processQueue();
    $next = $mail->processQueue();
    $read = static fn (): array => $db->query("SELECT status,attempts,next_attempt_at>NOW() AS deferred FROM outbound_emails WHERE id=$message")->fetch();
    $retry = $read();
    $assert($first['failed'] === 1 && $next['failed'] === 0 && $retry['status'] === 'RETRY' && (int)$retry['attempts'] === 1 && (int)$retry['deferred'] === 1,
        'B6 SMTP 451 defers retry without a premature second send');
    $db->exec("UPDATE outbound_emails SET next_attempt_at=NOW() WHERE id=$message");
    $second = $mail->processQueue();
    $again = $mail->processQueue();
    $sent = $read();
    $assert($second['sent'] === 1 && $again['sent'] === 0 && $sent['status'] === 'SENT' && (int)$sent['attempts'] === 2
        && (int)file_get_contents($temp.'/smtp-attempts') === 2, 'B6 SMTP accepts the scheduled retry; no third send after success');
    $mail->saveSettings(['transport'=>'DISABLED']);
} finally {
    proc_terminate($smtp);
    proc_close($smtp);
}
