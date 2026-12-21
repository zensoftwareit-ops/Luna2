<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/\A[a-f0-9]{24}\z/', $argv[2])
    || !is_file($argv[1] . '/.luna-b1-' . $argv[2])) { exit(2); }
$server = stream_socket_server('tcp://127.0.0.1:38034');
if (!$server) { exit(1); }
$attempts = 0;
while ($peer = stream_socket_accept($server, 15)) {
    stream_set_timeout($peer, 3);
    fwrite($peer, "220 test ESMTP loopback\r\n");
    $data = false;
    while (($line = fgets($peer, 8192)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($data) {
            if ($line !== '.') { continue; }
            $data = false;
            $attempts++;
            file_put_contents($argv[1] . '/smtp-attempts', (string) $attempts);
            fwrite($peer, $attempts === 1 ? "451 synthetic retry\r\n" : "250 synthetic accepted\r\n");
            continue;
        }
        $verb = strtoupper(strtok($line, ' ') ?: '');
        if ($verb === 'DATA') { $data = true; fwrite($peer, "354 synthetic content\r\n"); }
        elseif ($verb === 'QUIT') { fwrite($peer, "221 bye\r\n"); break; }
        else { fwrite($peer, "250 test loopback\r\n"); }
    }
    fclose($peer);
}
fclose($server);
