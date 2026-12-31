<?php

declare(strict_types=1);

use App\Core\Config;

// Versioned defaults contain no credentials. Existing private database.php still wins.
return [
    'host' => Config::env('DB_HOST', '127.0.0.1'),
    'port' => Config::env('DB_PORT', '3306'),
    'socket' => Config::env('DB_SOCKET', ''),
    'name' => Config::env('DB_NAME', 'transport_saas'),
    'user' => Config::env('DB_USER', ''),
    'pass' => Config::env('DB_PASS', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'timezone' => '+00:00',
    'sql_mode' => 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY',
];
