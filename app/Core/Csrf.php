<?php

declare(strict_types=1);

namespace App\Core;

final class Csrf
{
    private const KEY = '_csrf';

    /** Jeton lié à la session : créé à la première demande. */
    public static function token(): string
    {
        $token = Session::get(self::KEY);
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            Session::set(self::KEY, $token);
        }
        return $token;
    }

    public static function verify(mixed $given): bool
    {
        $expected = Session::get(self::KEY);
        return is_string($expected) && is_string($given) && $given !== '' && hash_equals($expected, $given);
    }

    /** Nouveau jeton (à la connexion et à la déconnexion). */
    public static function rotate(): void
    {
        Session::set(self::KEY, bin2hex(random_bytes(32)));
    }
}
