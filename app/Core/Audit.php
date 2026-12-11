<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

/** Écrit dans audit_logs (table en ajout seul : jamais de modification ni de suppression). */
final class Audit
{
    private const MAX_JSON_BYTES = 65535;

    private static ?int $userId    = null;
    private static ?int $companyId = null;
    private static string $ip      = '';
    private static string $userAgent = '';

    public static function init(Request $request): void
    {
        self::$ip        = substr($request->ip(), 0, 45);
        self::$userAgent = $request->userAgent();
    }

    /** Qui agit ? Renseigné par l'authentification (lot 2B) pour que chaque écriture porte l'acteur. */
    public static function setActor(?int $userId, ?int $companyId): void
    {
        self::$userId    = $userId;
        self::$companyId = $companyId;
    }

    /**
     * @param array<string, mixed>|null $old valeurs avant (les secrets sont masqués)
     * @param array<string, mixed>|null $new valeurs après
     * @param bool $critical si vrai, un échec d'écriture est relancé : l'action (et sa transaction) est annulée
     */
    public static function log(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?array $old = null,
        ?array $new = null,
        bool $critical = false,
    ): void {
        try {
            Database::insert(
                'INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    self::$companyId,
                    self::$userId,
                    substr($action, 0, 80),
                    $entityType === null ? null : substr($entityType, 0, 60),
                    $entityId,
                    self::encode($old),
                    self::encode($new),
                    self::$ip !== '' ? self::$ip : null,
                    self::$userAgent !== '' ? self::$userAgent : null,
                ]
            );
        } catch (Throwable $e) {
            Logger::error('Écriture du journal d\'audit impossible', ['action' => $action, 'error' => $e->getMessage()]);
            if ($critical) {
                throw $e;
            }
        }
    }

    private static function encode(?array $values): ?string
    {
        if ($values === null) {
            return null;
        }
        $json = json_encode(self::redact($values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false || strlen($json) > self::MAX_JSON_BYTES) {
            return '{"_tronque":true}';
        }
        return $json;
    }

    /** Jamais de mot de passe, de hachage ni de jeton dans le journal. */
    private static function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match('/pass|hash|token|secret|csrf/i', $key) === 1) {
                $values[$key] = '[masqué]';
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }
        return $values;
    }
}
