<?php

declare(strict_types=1);

use App\Core\Config;

return [
    'name'      => 'Transport SaaS',
    'env'       => in_array(Config::env('APP_ENV'), ['local', 'test'], true) ? Config::env('APP_ENV') : 'production',
    'debug'     => Config::bool('APP_DEBUG', false),   // ignoré si env = production
    'url'       => Config::env('APP_URL', 'http://localhost'),
    'locale'    => 'fr',
    'log_level' => Config::env('LOG_LEVEL', 'info'),
];
