<?php

// PHP's local-only dev server does not read Apache rewrite rules.
if (preg_match('#\A/assets/[a-zA-Z0-9._-]+\z#D', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '')
    && is_file(getcwd() . '/public' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}
require getcwd() . '/public/index.php';
