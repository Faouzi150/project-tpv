<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\ForbiddenException;
use App\Exceptions\QuotaExceededException;
use InvalidArgumentException;

/**
 * Lecture de l'abonnement de l'entreprise courante et contrôle des quotas.
 *
 * N'hérite volontairement PAS de TenantRepository : la table `subscriptions` n'a ni
 * `deleted_at` ni `deleted_by`, donc find()/all()/count()/delete() hérités échoueraient.
 * La contrainte uq_subscriptions_open garantit au plus UN abonnement ouvert
 * (trial / active / past_due) par entreprise.
 */
final class SubscriptionRepository
{
    /** ressource => colonne de plafond dans `plans` */
    private const LIMIT_COLUMNS = ['buses' => 'max_buses', 'drivers' => 'max_drivers'];

    /** ressource => libellé pour les messages */
    private const LABELS = ['buses' => 'bus', 'drivers' => 'chauffeurs'];

    private Tenant $tenant;

    public function __construct(?Tenant $tenant = null)
    {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant = $tenant;
    }

    /**
     * Abonnement ouvert de l'entreprise courante avec les plafonds de sa formule.
     * $lock = true : verrouille la ligne de l'abonnement (SELECT ... FOR UPDATE OF s) ;
     * à n'utiliser qu'à l'intérieur d'une transaction. La ligne de `plans` n'est PAS
     * verrouillée (sinon toutes les entreprises d'une même formule se bloqueraient).
     *
     * @return array<string, mixed>|null
     */
    public function current(bool $lock = false): ?array
    {
        $sql = "SELECT s.id, s.status, s.billing_cycle, s.starts_at, s.ends_at, s.trial_ends_at,
                       p.id AS plan_id, p.code AS plan_code, p.name AS plan_name,
                       p.max_buses, p.max_drivers, p.max_users
                FROM subscriptions s
                JOIN plans p ON p.id = s.plan_id
                WHERE s.company_id = ? AND s.status IN ('trial', 'active', 'past_due')
                ORDER BY s.id DESC
                LIMIT 1";
        if ($lock) {
            $sql .= ' FOR UPDATE OF s';
        }
        return Database::selectOne($sql, [$this->tenant->id()]);
    }

    /**
     * Consommation et plafonds (pour afficher « 3 / 5 » sur les écrans).
     * limit = null : illimité (ou aucun abonnement si 'subscription' vaut null).
     *
     * @return array{subscription: array<string, mixed>|null,
     *               buses: array{used: int, limit: int|null},
     *               drivers: array{used: int, limit: int|null}}
     */
    public function usage(): array
    {
        $sub = $this->current();
        $id  = $this->tenant->id();

        $counts = Database::selectOne(
            'SELECT (SELECT COUNT(*) FROM buses   WHERE company_id = ? AND deleted_at IS NULL) AS buses,
                    (SELECT COUNT(*) FROM drivers WHERE company_id = ? AND deleted_at IS NULL) AS drivers',
            [$id, $id]
        );

        return [
            'subscription' => $sub,
            'buses'   => [
                'used'  => (int) ($counts['buses'] ?? 0),
                'limit' => ($sub !== null && $sub['max_buses'] !== null) ? (int) $sub['max_buses'] : null,
            ],
            'drivers' => [
                'used'  => (int) ($counts['drivers'] ?? 0),
                'limit' => ($sub !== null && $sub['max_drivers'] !== null) ? (int) $sub['max_drivers'] : null,
            ],
        ];
    }

    /**
     * Insère une ressource en respectant le plafond, de façon atomique :
     * transaction -> verrou sur l'abonnement -> comptage -> contrôle -> insertion.
     * Deux ajouts simultanés pour la même entreprise sont ainsi sérialisés.
     *
     * Le comptage ($countUsed) est exécuté APRES le verrou : en REPEATABLE READ, le
     * snapshot est créé à la première lecture non verrouillante, donc il voit les
     * ajouts déjà validés par la transaction qui nous précédait.
     *
     * @param 'buses'|'drivers' $resource
     * @param callable():int    $countUsed nombre actuel (non supprimés logiquement)
     * @param callable():int    $insert    exécute l'INSERT et renvoie l'id créé
     * @throws QuotaExceededException
     */
    public function insertWithinQuota(string $resource, callable $countUsed, callable $insert): int
    {
        if (!isset(self::LIMIT_COLUMNS[$resource])) {
            throw new InvalidArgumentException('Ressource de quota inconnue : ' . $resource);
        }

        $column = self::LIMIT_COLUMNS[$resource];
        $label  = self::LABELS[$resource];
        $newId  = 0;

        Database::transaction(function () use ($resource, $column, $label, $countUsed, $insert, &$newId): void {
            $sub = $this->current(true);

            if ($sub === null) {
                throw new QuotaExceededException(
                    $resource,
                    0,
                    'Aucun abonnement actif : impossible d\'ajouter des ' . $label . '. Contactez le support.'
                );
            }

            $limit = $sub[$column] !== null ? (int) $sub[$column] : null;

            if ($limit !== null && $countUsed() >= $limit) {
                throw new QuotaExceededException(
                    $resource,
                    $limit,
                    sprintf(
                        'Le plafond de %d %s de la formule « %s » est atteint. Passez à une formule supérieure pour en ajouter.',
                        $limit,
                        $label,
                        (string) $sub['plan_name']
                    )
                );
            }

            $newId = $insert();
        });

        return $newId;
    }
}
