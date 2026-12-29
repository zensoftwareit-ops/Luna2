<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_dir($argv[1])) exit(2);
$dir = $argv[1];
$config = "$dir/tls.cnf";
file_put_contents($config, "[ req ]\ndistinguished_name = dn\n[ dn ]\n[ extensions ]\n"
    . "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,digitalSignature,keyEncipherment,keyCertSign\n"
    . "extendedKeyUsage=serverAuth\nsubjectAltName=IP:127.0.0.1\n");
$options = ['config'=>$config, 'private_key_bits'=>2048, 'digest_alg'=>'sha256', 'x509_extensions'=>'extensions'];
$key = openssl_pkey_new($options);
$csr = $key ? openssl_csr_new(['commonName'=>'Loopback SMTP Lab'], $key, $options) : false;
if (!$key || !$csr) throw new RuntimeException('Unable to build SMTP fixture key.');
$cert = openssl_csr_sign($csr, null, $key, 1, $options);
if (!$cert || !openssl_x509_export_to_file($cert, "$dir/tls-cert.pem")
    || !openssl_pkey_export_to_file($key, "$dir/tls-key.pem", null, $options)) {
    throw new RuntimeException('Unable to build local SMTP certificate.');
}
