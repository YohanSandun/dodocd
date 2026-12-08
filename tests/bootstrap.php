<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Same constants, autoloader and helpers as a real request. Tests never read agent/config.php.
$_SERVER['SCRIPT_NAME'] ??= '/index.php';
require dirname(__DIR__) . '/agent/bootstrap.php';
