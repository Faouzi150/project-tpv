<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/Core/Config.php';
App\Core\Config::init(dirname(__DIR__));
if (!in_array(App\Core\Config::env('APP_ENV'), ['local', 'test'], true)) {
    fwrite(STDERR, "Réservé à une base jetable en environnement local/test.\n");
    exit(1);
}
