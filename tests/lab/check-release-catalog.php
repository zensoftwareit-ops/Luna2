<?php

declare(strict_types=1);

use Luna\Service\ReleaseNotes;

$root = dirname(__DIR__, 2);
require $root . '/app/Core/Env.php';
require $root . '/app/Service/ReleaseNotes.php';
$config = require $root . '/config/app.php';
$catalog = ReleaseNotes::catalog($root . '/config/whats-new', $config['version'], true);
echo 'Catalogo release valido: ', count($catalog['releases']), ' versioni; build ', $config['version'], PHP_EOL;
