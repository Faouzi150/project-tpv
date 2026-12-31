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

    /** No longer retain raw IP addresses or arbitrary User-Agent values. */
    public static function init(Request $request): void
    {
        self::setActor(null, null);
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
                    null,
                    null,
                ]
            );
            if (in_array($action, ['user.account_created', 'user.account_toggled', 'user.password_reset', 'company.activated', 'company.rejected'], true)) {
                Logger::warning('security.access_changed', ['action' => $action, 'entity_id' => $entityId]);
            }
        } catch (Throwable $e) {
            Logger::error('Écriture du journal d\'audit impossible', ['action' => $action, 'class' => $e::class]);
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
        // Only retain structured event metadata. Free text in business records can
        // contain personal information even when the field name looks harmless.
        $values = array_intersect_key($values, array_flip(['role', 'status', 'target_type', 'doc_type', 'intact', 'own', 'bus_id', 'driver_id', 'target_id', 'route_id']));
        return $values;
    }
}
