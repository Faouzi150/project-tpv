<?php

declare(strict_types=1);

return [
    'session' => [
        'name'             => 'TSAAS_SID',
        'idle_timeout'     => 1800,    // 30 min d'inactivité
        'absolute_timeout' => 28800,   // 8 h maximum
        'save_path'        => 'storage/sessions',
        'same_site'        => 'Lax',
    ],
    'login' => [
        'max_attempts' => 5,
        'lock_minutes' => 15,
    ],
    'headers' => [
        'csp' => "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; "
               . "font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
    ],
    'trusted_proxies' => [],
];
