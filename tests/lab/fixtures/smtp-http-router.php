<?php

declare(strict_types=1);

if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '33339' || !preg_match('/\Acommercial_lab_[a-f0-9]{12}\z/', (string) getenv('DB_DATABASE'))
    || is_file(getcwd() . '/.env')) exit(2);
require_once getcwd() . '/vendor/autoload.php';
\Luna\Core\Env::load((string) getenv('LUNA_SMTP_LAB_ENV'));
require __DIR__ . '/browser-router.php';
