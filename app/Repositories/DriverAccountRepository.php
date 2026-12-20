<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use PDOException;
use RuntimeException;

/**
 * Comptes de connexion des chauffeurs (page /chauffeurs/comptes, Lot « Admin chauffeurs »).
 *
 * Un compte chauffeur = un utilisateur `users` (user_type 'company', statut 'active') portant
 * le rôle unique `driver`, rattaché à la fiche `drivers` via `drivers.user_id`. C'est ce
 * rattachement qui débloque côté serveur les droits « *_own » (ses pleins, ses incidents…).
 *
 * La création est atomique (compte + rôle + rattachement dans une seule transaction SQL) ;
 * la désactivation ne touche que `users.status` (« disabled ») : ni la fiche chauffeur ni
 * l'historique (pleins, incidents, transactions) ne sont supprimés.
 *
 * Isolation : chaque lecture/écriture porte `company_id` ; une fiche ou un compte d'une
 * autre entreprise est introuvable (404), jamais divulgué.
 */
final class DriverAccountRepository extends TenantRepository
{
    /** Actions d'audit affichées dans la colonne « Dernière action » de la page. */
    public const ACTIONS = ['driver.account_created', 'driver.password_reset', 'driver.account_toggled'];

    protected function table(): string
    {
        return 'drivers';
    }

    /**
     * Tous les chauffeurs de l'entreprise (non supprimés) avec l'état de leur compte
     * éventuel et leur dernière action d'administration (journal d'audit).
     *
     * @return list<array<string, mixed>> id, first_name, last_name, license_number, driver_status,
     *                                    user_id, account_email, account_status, last_action, last_action_at
     */
    public function listWithAccounts(): array
    {
        return Database::select(
            "SELECT d.id, d.first_name, d.last_name, d.license_number, d.status AS driver_status, d.user_id,
                    u.email AS account_email, u.status AS account_status,
                    a.action AS last_action, a.created_at AS last_action_at
               FROM drivers d
               LEFT JOIN users u ON u.company_id = d.company_id AND u.id = d.user_id
               LEFT JOIN audit_logs a ON a.id = (
                        SELECT a2.id FROM audit_logs a2
                         WHERE a2.entity_type = 'users' AND a2.entity_id = d.user_id
                           AND a2.action IN ('driver.account_created', 'driver.password_reset', 'driver.account_toggled')
                         ORDER BY a2.id DESC LIMIT 1)
              WHERE d.company_id = ? AND d.deleted_at IS NULL
              ORDER BY d.last_name ASC, d.first_name ASC",
            [$this->tenant->id()]
        );
    }

    /**
     * Crée le compte de connexion d'un chauffeur qui n'en possède pas encore, lui attribue
     * le rôle `driver` et le rattache à sa fiche — le tout dans une seule transaction SQL.
     *
     * @throws BusinessRuleException DRIVER_ACCOUNT_EXISTS (déjà un compte),
     *                               DRIVER_ACCOUNT_EMAIL_TAKEN (email déjà utilisé, unicité globale)
     * @throws NotFoundException fiche chauffeur d'une autre entreprise
     */
    public function createAccount(int $driverId, string $email, string $plainPassword): int
    {
        $email  = strtolower(trim($email));
        $userId = 0;

        try {
            Database::transaction(function () use ($driverId, $email, $plainPassword, &$userId): void {
                $driver = $this->findOrFail($driverId);   // 404 si autre entreprise
                if ($driver['user_id'] !== null) {
                    throw new BusinessRuleException('DRIVER_ACCOUNT_EXISTS', 'Ce chauffeur possède déjà un compte de connexion.');
                }
                if (Database::selectOne('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]) !== null) {
                    throw new BusinessRuleException('DRIVER_ACCOUNT_EMAIL_TAKEN', 'Cette adresse email est déjà utilisée par un autre compte.');
                }
                $role = Database::selectOne("SELECT id FROM roles WHERE code = 'driver' AND scope = 'company' LIMIT 1");
                if ($role === null) {
                    throw new RuntimeException('Rôle « driver » introuvable (exécutez seed_reference.sql).');
                }

                $userId = Database::insert(
                    "INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, phone, status)
                     VALUES (?, 'company', ?, ?, ?, ?, ?, 'active')",
                    [
                        $this->tenant->id(),
                        $email,
                        password_hash($plainPassword, PASSWORD_DEFAULT),
                        (string) $driver['first_name'],
                        (string) $driver['last_name'],
                        $driver['phone'] ?? null,
                    ]
                );
                Database::execute(
                    "INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, 'company')",
                    [$userId, (int) $role['id']]
                );
                Database::execute(
                    'UPDATE drivers SET user_id = ? WHERE company_id = ? AND id = ?',
                    [$userId, $this->tenant->id(), $driverId]
                );
            });
        } catch (PDOException $e) {
            // Course entre le contrôle et l'insertion : l'unicité globale de l'email tranche.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new BusinessRuleException('DRIVER_ACCOUNT_EMAIL_TAKEN', 'Cette adresse email est déjà utilisée par un autre compte.');
            }
            throw $e;
        }

        return $userId;
    }

    /**
     * Réinitialise le mot de passe d'un compte chauffeur (et lève tout verrouillage temporaire).
     *
     * @throws NotFoundException compte absent, sans fiche chauffeur liée, ou d'une autre entreprise
     */
    public function resetPassword(int $userId, string $plainPassword): void
    {
        $this->findDriverAccountOrFail($userId);
        Database::execute(
            'UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE company_id = ? AND id = ?',
            [password_hash($plainPassword, PASSWORD_DEFAULT), $this->tenant->id(), $userId]
        );
    }

    /**
     * Active (« active ») ou désactive (« disabled ») un compte chauffeur, sans toucher à la
     * fiche ni à l'historique. La (ré)activation lève aussi le verrouillage temporaire.
     *
     * @throws NotFoundException compte absent, sans fiche chauffeur liée, ou d'une autre entreprise
     */
    public function setStatus(int $userId, string $status): void
    {
        $this->findDriverAccountOrFail($userId);
        Database::execute(
            'UPDATE users SET status = ?, failed_logins = 0, locked_until = NULL WHERE company_id = ? AND id = ?',
            [$status, $this->tenant->id(), $userId]
        );
    }

    /**
     * Retrouve le compte utilisateur d'un chauffeur de cette entreprise.
     *
     * @return array<string, mixed> ligne de la table users
     * @throws NotFoundException si le compte n'existe pas, n'est rattaché à aucun chauffeur
     *                           de l'entreprise, ou appartient à une autre entreprise
     */
    public function findDriverAccountOrFail(int $userId): array
    {
        $user = Database::selectOne(
            "SELECT u.* FROM users u
              JOIN drivers d ON d.company_id = u.company_id AND d.user_id = u.id AND d.deleted_at IS NULL
             WHERE u.company_id = ? AND u.id = ? AND u.deleted_at IS NULL LIMIT 1",
            [$this->tenant->id(), $userId]
        );
        if ($user === null) {
            throw new NotFoundException('Compte chauffeur introuvable.');
        }

        return $user;
    }
}
