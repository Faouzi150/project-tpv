<?php

declare(strict_types=1);

namespace App\Core;

final class Config
{
    private static string $base = '';
    /** @var array<string, string> */
    private static array $env = [];
    /** @var array<string, array<string, mixed>> */
    private static array $files = [];

    public static function init(string $basePath): void
    {
        self::$base  = rtrim($basePath, '/');
        self::$files = [];
        self::$env   = self::parseEnvFile(self::$base . '/.env');
    }

    public static function path(string $relative = ''): string
    {
        return $relative === '' ? self::$base : self::$base . '/' . ltrim($relative, '/');
    }

    /** Priorité : variable d'environnement réelle > fichier .env > valeur par défaut. */
    public static function env(string $key, ?string $default = null): ?string
    {
        $real = getenv($key);
        if ($real !== false) {
            return $real;
        }
        return self::$env[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::env($key);
        if ($value === null) {
            return $default;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** Lecture pointée : Config::get('database.host') lit config/database.php. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $file     = (string) array_shift($segments);
        if (preg_match('/^[a-z_]+$/', $file) !== 1) {
            return $default;
        }
        if (!isset(self::$files[$file])) {
            $path = self::$base . '/config/' . $file . '.php';
            self::$files[$file] = is_file($path) ? (array) require $path : [];
        }
        $value = self::$files[$file];
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /** Le debug n'est jamais actif en production, quelle que soit la valeur de APP_DEBUG. */
    public static function isDebug(): bool
    {
        return (bool) self::get('app.debug', false) && in_array(self::get('app.env'), ['local', 'test'], true);
    }

    /** @return array<string, string> */
    private static function parseEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $vars = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1) {
                continue;
            }
            $value = trim($value);
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $end   = strpos($value, $value[0], 1);
                $value = $end === false ? substr($value, 1) : substr($value, 1, $end - 1);
            } elseif ($value !== '' && $value[0] === '#') {
                $value = '';   // "CLE=   # commentaire" : valeur vide
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $vars[$name] = $value;
        }
        return $vars;
    }
}
