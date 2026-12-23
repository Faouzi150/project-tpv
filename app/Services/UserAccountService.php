<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use PDOException;
use RuntimeException;

/**
 * Comptes de connexion des utilisateurs de l'entreprise (console unique /utilisateurs).
 *
 * Un compte = un utilisateur `users` (user_type 'company', statut 'active') portant son rôle
 * unique `user_roles` (scope 'company', code lu dans la table `roles` : driver, accountant,
 * fleet_manager, manager, dispatcher…). Pour un chauffeur, la fiche `drivers` peut être
 * rattachée via `drivers.user_id` — c'est ce rattachement qui débloque les droits « *_own ».
 *
 * La création est atomique (compte + rôle + rattachement éventuel dans une seule transaction
 * SQL) ; l'email est unique globalement (clé uq_users_email) ; une fiche chauffeur ne peut
 * être rattachée qu'à un seul compte (user_id NULL exigé + clé unique uq_drivers_user).
 * La désactivation ne touche que `users.status` (« disabled », valeur de l'ENUM du schéma) :
 * ni la fiche ni l'historique (pleins, incidents, transactions) ne sont supprimés.
 *
 * Isolation : chaque lecture/écriture porte `company_id` ; un compte ou une fiche d'une
 * autre entreprise est introuvable (404), jamais divulgué.
 */
final class UserAccountService
{
    /** Filtres de la liste : tous, chauffeurs, comptables, ou « autres » rôles. */
    public const FILTERS = ['all', 'driver', 'accountant', 'other'];

    /** Rôle qui ne peut jamais être attribué depuis cette console. */
    public const ROLE_FORBIDDEN = 'company_admin';

    /**
     * Rôles métier seedés (seed_reference.sql, scope 'company') attribuables depuis la console.
     * Liste blanche stricte : les rôles sur mesure éventuels (la table `roles` est globale,
     * les suites de tests en créent) ne polluent pas le sélecteur de création.
     */
    public const CREATABLE_ROLES = ['driver', 'accountant', 'fleet_manager', 'manager', 'dispatcher'];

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
     * Utilisateurs de l'entreprise (compte + rôle + fiche chauffeur liée éventuelle),
     * filtrés par catégorie de rôle et/ou recherche (nom ou email, insensible à la casse).
     *
     * @return list<array<string, mixed>> id, first_name, last_name, email, status, role_code,
     *                                    role_name, driver_sheet_id, sheet_first_name, sheet_last_name
     */
    public function listUsers(string $roleFilter = 'all', string $search = ''): array
    {
        $where  = ['u.company_id = ?', "u.user_type = 'company'", 'u.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        if ($roleFilter === 'driver' || $roleFilter === 'accountant') {
            $where[]  = 'r.code = ?';
            $params[] = $roleFilter;
        } elseif ($roleFilter === 'other') {
            $where[] = "(r.code IS NULL OR r.code NOT IN ('driver', 'accountant'))";
        }

        $search = trim($search);
        if ($search !== '') {
            $like       = '%' . addcslashes($search, '%_\\') . '%';
            $where[]    = "(u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?)";
            $params     = [...$params, $like, $like, $like, $like];
        }

        return Database::select(
            "SELECT u.id, u.first_name, u.last_name, u.email, u.status,
                    r.code AS role_code, r.name AS role_name,
                    d.id AS driver_sheet_id, d.first_name AS sheet_first_name, d.last_name AS sheet_last_name
               FROM users u
               LEFT JOIN user_roles ur ON ur.user_id = u.id AND ur.scope = 'company'
               LEFT JOIN roles r ON r.id = ur.role_id AND r.scope = 'company'
               LEFT JOIN drivers d ON d.company_id = u.company_id AND d.user_id = u.id AND d.deleted_at IS NULL
              WHERE " . implode(' AND ', $where) . '
              ORDER BY u.last_name ASC, u.first_name ASC, u.email ASC',
            $params
        );
    }

    /**
     * Rôles attribuables depuis la console : la liste blanche des rôles métier seedés
     * (driver, accountant, fleet_manager, manager, dispatcher), dans cet ordre —
     * `company_admin` exclu (on ne crée pas un second administrateur depuis cet écran).
     *
     * @return list<array<string, string>> code, name
     */
    public function creatableRoles(): array
    {
        $placeholders = implode(',', array_fill(0, count(self::CREATABLE_ROLES), '?'));

        return Database::select(
            "SELECT code, name FROM roles
              WHERE scope = 'company' AND code IN ({$placeholders})
              ORDER BY CASE code
                           WHEN 'driver' THEN 0 WHEN 'accountant' THEN 1 WHEN 'fleet_manager' THEN 2
                           WHEN 'manager' THEN 3 WHEN 'dispatcher' THEN 4 ELSE 5
                       END, name ASC",
            self::CREATABLE_ROLES
        );
    }

    /**
     * Fiches chauffeurs de l'entreprise pouvant être rattachées à un nouveau compte
     * (sans utilisateur lié, hors fiches « parti »), pour le sélecteur de liaison.
     *
     * @return list<array<string, mixed>> id, first_name, last_name, license_number
     */
    public function availableDriverSheets(): array
    {
        return Database::select(
            "SELECT d.id, d.first_name, d.last_name, d.license_number
               FROM drivers d
              WHERE d.company_id = ? AND d.deleted_at IS NULL AND d.user_id IS NULL AND d.status <> 'left'
              ORDER BY d.last_name ASC, d.first_name ASC",
            [$this->tenant->id()]
        );
    }

    /**
     * Crée un compte de connexion (compte + rôle + rattachement éventuel à une fiche
     * chauffeur si le rôle est `driver`) — le tout dans une seule transaction SQL.
     *
     * @throws BusinessRuleException USER_ACCOUNT_EMAIL_TAKEN (unicité globale),
     *                               USER_ACCOUNT_DRIVER_TAKEN (fiche déjà rattachée),
     *                               USER_ACCOUNT_ROLE_INVALID / USER_ACCOUNT_ROLE_FORBIDDEN
     * @throws NotFoundException fiche chauffeur d'une autre entreprise
     */
    public function createAccount(string $firstName, string $lastName, string $email, string $plainPassword, string $roleCode, ?int $driverId): int
    {
        $email  = strtolower(trim($email));
        $userId = 0;

        try {
            Database::transaction(function () use ($firstName, $lastName, $email, $plainPassword, $roleCode, $driverId, &$userId): void {
                if ($roleCode === self::ROLE_FORBIDDEN) {
                    throw new BusinessRuleException('USER_ACCOUNT_ROLE_FORBIDDEN', 'Impossible de créer un compte administrateur depuis cette console.');
                }
                if (!in_array($roleCode, self::CREATABLE_ROLES, true)) {
                    throw new BusinessRuleException('USER_ACCOUNT_ROLE_INVALID', 'Rôle inconnu pour cette entreprise.');
                }
                $role = Database::selectOne("SELECT id FROM roles WHERE code = ? AND scope = 'company' LIMIT 1", [$roleCode]);
                if ($role === null) {
                    throw new BusinessRuleException('USER_ACCOUNT_ROLE_INVALID', 'Rôle inconnu pour cette entreprise.');
                }
                if (Database::selectOne('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]) !== null) {
                    throw new BusinessRuleException('USER_ACCOUNT_EMAIL_TAKEN', 'Cette adresse email est déjà utilisée par un autre compte.');
                }

                // Liaison éventuelle (rôle chauffeur uniquement) : la fiche doit être de cette
                // entreprise (404 sinon) et ne doit pas déjà être rattachée à un compte.
                $linkDriverId = null;
                if ($roleCode === 'driver' && $driverId !== null) {
                    $sheet = Database::selectOne(
                        'SELECT id, user_id FROM drivers WHERE company_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1',
                        [$this->tenant->id(), $driverId]
                    );
                    if ($sheet === null) {
                        throw new NotFoundException('Fiche chauffeur introuvable.');
                    }
                    if ($sheet['user_id'] !== null) {
                        throw new BusinessRuleException('USER_ACCOUNT_DRIVER_TAKEN', 'Cette fiche chauffeur est déjà rattachée à un compte de connexion.');
                    }
                    $linkDriverId = (int) $sheet['id'];
                }

                $userId = Database::insert(
                    "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, status)
                     VALUES (?, 'company', ?, ?, ?, ?, 'active')",
                    [$this->tenant->id(), $email, password_hash($plainPassword, PASSWORD_DEFAULT), trim($firstName), trim($lastName)]
                );
                Database::execute(
                    "INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')",
                    [$userId, (int) $role['id']]
                );
                if ($linkDriverId !== null) {
                    $affected = Database::execute(
                        'UPDATE drivers SET user_id = ? WHERE company_id = ? AND id = ? AND user_id IS NULL',
                        [$userId, $this->tenant->id(), $linkDriverId]
                    );
                    if ($affected !== 1) {
                        throw new BusinessRuleException('USER_ACCOUNT_DRIVER_TAKEN', 'Cette fiche chauffeur est déjà rattachée à un compte de connexion.');
                    }
                }
            });
        } catch (PDOException $e) {
            // Course entre les contrôles et les insertions : les clés uniques tranchent.
            $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($message, 'uq_drivers_user')) {
                throw new BusinessRuleException('USER_ACCOUNT_DRIVER_TAKEN', 'Cette fiche chauffeur est déjà rattachée à un compte de connexion.');
            }
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new BusinessRuleException('USER_ACCOUNT_EMAIL_TAKEN', 'Cette adresse email est déjà utilisée par un autre compte.');
            }
            throw $e;
        }

        return $userId;
    }

    /**
     * Réinitialise le mot de passe d'un compte (et lève tout verrouillage temporaire).
     *
     * @throws NotFoundException compte absent ou d'une autre entreprise
     */
    public function resetPassword(int $userId, string $plainPassword): void
    {
        $this->findUserOrFail($userId);
        Database::execute(
            'UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE company_id = ? AND id = ?',
            [password_hash($plainPassword, PASSWORD_DEFAULT), $this->tenant->id(), $userId]
        );
    }

    /**
     * Active (« active ») ou désactive (« disabled ») un compte, sans supprimer ni la fiche
     * ni l'historique. Un administrateur ne peut pas se désactiver lui-même.
     *
     * @throws BusinessRuleException USER_ACCOUNT_SELF_DISABLE (auto-désactivation),
     *                               USER_ACCOUNT_STATUS_INVALID (statut hors ENUM)
     * @throws NotFoundException compte absent ou d'une autre entreprise
     * @throws RuntimeException aucun acteur connecté identifié
     */
    public function setStatus(int $userId, string $status, int $actorUserId): void
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new BusinessRuleException('USER_ACCOUNT_STATUS_INVALID', 'Statut de compte invalide.');
        }
        if ($actorUserId <= 0) {
            throw new RuntimeException('Administrateur connecté introuvable.');
        }
        $this->findUserOrFail($userId);
        if ($status === 'disabled' && $userId === $actorUserId) {
            throw new BusinessRuleException('USER_ACCOUNT_SELF_DISABLE', 'Vous ne pouvez pas désactiver votre propre compte administrateur.');
        }
        Database::execute(
            'UPDATE users SET status = ?, failed_logins = 0, locked_until = NULL WHERE company_id = ? AND id = ?',
            [$status, $this->tenant->id(), $userId]
        );
    }

    /**
     * Supprime (suppression logique) un compte utilisateur de l'entreprise et délie
     * toute fiche chauffeur associée. Un administrateur ne peut pas se supprimer lui-même.
     *
     * @throws BusinessRuleException USER_ACCOUNT_SELF_DELETE (auto-suppression)
     * @throws NotFoundException compte absent ou d'une autre entreprise
     * @throws RuntimeException aucun acteur connecté identifié
     */
    public function deleteAccount(int $userId, int $actorUserId): void
    {
        if ($actorUserId <= 0) {
            throw new RuntimeException('Administrateur connecté introuvable.');
        }
        $this->findUserOrFail($userId);
        if ($userId === $actorUserId) {
            throw new BusinessRuleException('USER_ACCOUNT_SELF_DELETE', 'Vous ne pouvez pas supprimer votre propre compte administrateur.');
        }
        Database::transaction(function () use ($userId): void {
            Database::execute(
                'UPDATE drivers SET user_id = NULL WHERE company_id = ? AND user_id = ?',
                [$this->tenant->id(), $userId]
            );
            Database::execute(
                "UPDATE users SET status = 'disabled', deleted_at = CURRENT_TIMESTAMP, failed_logins = 0, locked_until = NULL WHERE company_id = ? AND id = ? AND deleted_at IS NULL",
                [$this->tenant->id(), $userId]
            );
        });
    }

    /**
     * Retrouve un compte utilisateur de cette entreprise.
     *
     * @return array<string, mixed> ligne de la table users
     * @throws NotFoundException si le compte n'existe pas ou appartient à une autre entreprise
     */
    public function findUserOrFail(int $userId): array
    {
        $user = Database::selectOne(
            "SELECT * FROM users WHERE company_id = ? AND user_type = 'company' AND deleted_at IS NULL AND id = ? LIMIT 1",
            [$this->tenant->id(), $userId]
        );
        if ($user === null) {
            throw new NotFoundException('Utilisateur introuvable.');
        }

        return $user;
    }
}
