<?php

declare(strict_types=1);

namespace App\Core;

/** Optional platform MFA on direct Apache TLS. Never accept a browser/proxy HTTP header. */
final class AdminCertificate
{
    public static function allows(int $userId, string $type): bool
    {
        if ($type !== 'platform' || Config::env('ADMIN_MTLS_REQUIRED', 'false') === 'false') {
            return true;
        }
        if (($_SERVER['SSL_CLIENT_VERIFY'] ?? '') !== 'SUCCESS') {
            return false;
        }
        $pins = json_decode((string) Config::env('ADMIN_MTLS_PINS', '{}'), true);
        $expected = $pins[$userId] ?? null;
        $cert = $_SERVER['SSL_CLIENT_CERT'] ?? '';
        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected) || !$cert) {
            return false;
        }
        $fingerprint = openssl_x509_fingerprint($cert, 'sha256');
        return is_string($fingerprint) && hash_equals($expected, $fingerprint);
    }
}
