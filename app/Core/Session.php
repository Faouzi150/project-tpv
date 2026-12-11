<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Session
{
    private static bool $secure = false;
    private static bool $expired = false;
    /** Simulation en mémoire pour l'environnement de test CLI */
    private static array $cliSession = [];

    /** À appeler une fois par requête : retient si la connexion est en HTTPS (cookie Secure). */
    public static function init(Request $request): void
    {
        self::$secure = $request->isSecure();
    }

    /** En HTTPS, le préfixe __Host- interdit au cookie d'être lu ou posé par un autre site ou sous-domaine. */
    private static function cookieName(): string
    {
        $name = (string) Config::get('security.session.name', 'SID');
        return self::$secure ? '__Host-' . $name : $name;
    }

    /** Un cookie de session est-il présent ? (sans démarrer de session pour les visiteurs anonymes) */
    public static function hasCookie(): bool
    {
        if (PHP_SAPI === 'cli') {
            return self::$cliSession !== [];
        }
        return isset($_COOKIE[self::cookieName()]);
    }

    public static function start(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            throw new RuntimeException('Session impossible : en-têtes déjà envoyés.');
        }
        $cfg  = (array) Config::get('security.session', []);
        $path = Config::path((string) ($cfg['save_path'] ?? 'storage/sessions'));
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Dossier des sessions inaccessible.');
        }

        if ((fileperms($path) & 0077) !== 0) {
            @chmod($path, 0700);
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) ($cfg['absolute_timeout'] ?? 28800));
        session_save_path($path);
        session_name(self::cookieName());
        session_cache_limiter('');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => self::$secure,
            'httponly' => true,
            'samesite' => (string) ($cfg['same_site'] ?? 'Lax'),
        ]);
        session_start();
        self::enforceLifetimes($cfg);
    }

    /** Expiration par inactivité et durée maximale absolue. */
    private static function enforceLifetimes(array $cfg): void
    {
        $now     = time();
        $created = $_SESSION['_created'] ?? null;
        $last    = $_SESSION['_last'] ?? null;

        if ($created !== null && $last !== null
            && ($now - (int) $created > (int) ($cfg['absolute_timeout'] ?? 28800)
                || $now - (int) $last > (int) ($cfg['idle_timeout'] ?? 1800))) {
            $_SESSION = [];
            session_regenerate_id(true);
            self::$expired = true;
            $created = null;
        }
        if ($created === null) {
            $_SESSION['_created'] = $now;
        }
        $_SESSION['_last'] = $now;
    }

    /** La session de ce visiteur vient-elle d'expirer pendant cette requête ? */
    public static function wasExpired(): bool
    {
        return self::$expired;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::start();
        if (PHP_SAPI === 'cli') {
            return self::$cliSession[$key] ?? $default;
        }
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::start();
        if (PHP_SAPI === 'cli') {
            self::$cliSession[$key] = $value;
            return;
        }
        $_SESSION[$key] = $value;
    }

    public static function has(string $key): bool
    {
        self::start();
        if (PHP_SAPI === 'cli') {
            return isset(self::$cliSession[$key]);
        }
        return isset($_SESSION[$key]);
    }

    public static function forget(string $key): void
    {
        self::start();
        if (PHP_SAPI === 'cli') {
            unset(self::$cliSession[$key]);
            return;
        }
        unset($_SESSION[$key]);
    }

    /** Nouvel identifiant (obligatoire à la connexion : empêche la fixation de session). */
    public static function regenerate(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        self::start();
        session_regenerate_id(true);
        $_SESSION['_created'] = time();
        $_SESSION['_last']    = time();
    }

    public static function flash(string $type, string $message): void
    {
        self::start();
        if (PHP_SAPI === 'cli') {
            self::$cliSession['_flash'][] = ['type' => $type, 'message' => $message];
            return;
        }
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type: string, message: string}> messages affichés une seule fois */
    public static function consumeFlash(): array
    {
        if (PHP_SAPI === 'cli') {
            $flash = (array) (self::$cliSession['_flash'] ?? []);
            unset(self::$cliSession['_flash']);
            return $flash;
        }
        if (session_status() !== PHP_SESSION_ACTIVE && !self::hasCookie()) {
            return [];
        }
        self::start();
        $flash = (array) ($_SESSION['_flash'] ?? []);
        unset($_SESSION['_flash']);
        return $flash;
    }

    public static function destroy(): void
    {
        if (PHP_SAPI === 'cli') {
            self::$cliSession = [];
            return;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (!self::hasCookie()) {
                return;
            }
            self::start();
        }
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => 1,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => $p['samesite'],
        ]);
        session_destroy();
    }
}
