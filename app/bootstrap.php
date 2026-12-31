<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Logger;

ini_set('display_errors', '0');
umask(0077); // Runtime state and newly created log files are private by default.

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('PHP 8.1 ou plus est requis.');
}

define('BASE_PATH', dirname(__DIR__));

// Autoload PSR-4 : App\Core\Router => app/Core/Router.php (respecter la casse exacte des noms)
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Config::init(BASE_PATH);
require __DIR__ . '/helpers.php';

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
ini_set('default_charset', 'UTF-8');
ini_set('zend.exception_ignore_args', '1');   // pas de mots de passe dans les traces

// Erreurs : jamais affichées brutes ; journalisées. Le mode debug est géré par ErrorController.
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', Config::path('storage/logs/php-error.log'));

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        // Une dépréciation (ex. mise à jour de PHP) est journalisée, elle ne doit pas casser la page.
        Logger::warning('Déprécation PHP', ['file' => $file, 'line' => $line]);
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Filet de sécurité : exception hors du routeur (avant le routage, par exemple)
set_exception_handler(static function (Throwable $e): void {
    Logger::error('Exception non interceptée', [
        'class' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine(),
    ]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'Erreur interne. Référence : ' . Logger::requestId();
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        Logger::error('Erreur fatale PHP', array_intersect_key($error, array_flip(['type', 'file', 'line'])));
    }
});
