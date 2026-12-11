<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
    private static ?string $requestId = null;

    /** Identifiant court propre à chaque requête (affiché sur les pages d'erreur, présent dans les logs). */
    public static function requestId(): string
    {
        return self::$requestId ??= bin2hex(random_bytes(6));
    }

    public static function debug(string $message, array $context = []): void   { self::write('debug', $message, $context); }
    public static function info(string $message, array $context = []): void    { self::write('info', $message, $context); }
    public static function warning(string $message, array $context = []): void { self::write('warning', $message, $context); }
    public static function error(string $message, array $context = []): void   { self::write('error', $message, $context); }

    private static function write(string $level, string $message, array $context): void
    {
        $minimum = self::LEVELS[(string) Config::get('app.log_level', 'info')] ?? self::LEVELS['info'];
        if (self::LEVELS[$level] < $minimum) {
            return;
        }
        $dir = Config::path('storage/logs');
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;   // un problème de journalisation ne doit jamais casser l'application
        }
        $line = json_encode([
            'ts'    => gmdate('c'),
            'level' => $level,
            'rid'   => self::requestId(),
            'msg'   => $message,
            'ctx'   => self::redact($context),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Masque tout ce qui ressemble à un secret avant écriture. */
    private static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/pass|token|secret|authorization|cookie|csrf/i', $key) === 1) {
                $data[$key] = '[masqué]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }
        return $data;
    }
}
