<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

final class Auth
{
    private static ?AuthUser $user = null;
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        if (!Session::hasCookie()) {
            return;
        }

        $userId = Session::get('user_id');
        if ($userId === null || !is_int($userId)) {
            return;
        }

        $user = self::loadUser((int) $userId);
        if ($user === null) {
            self::logout();
            return;
        }

        self::$user = $user;
        Audit::setActor($user->id(), $user->companyId());

        if ($user->isCompany() && $user->companyId() !== null) {
            $company = Database::selectOne(
                'SELECT id, name, timezone, currency, locale, status FROM companies WHERE id = ? AND deleted_at IS NULL',
                [$user->companyId()]
            );
            if ($company !== null) {
                Tenant::setCurrent(new Tenant(
                    (int) $company['id'],
                    (string) $company['name'],
                    (string) ($company['timezone'] ?? 'UTC'),
                    (string) ($company['currency'] ?? 'DZD'),
                    (string) ($company['locale'] ?? 'fr'),
                    (string) ($company['status'] ?? 'active'),
                ));
            }
        }
    }

    public static function check(): bool
    {
        self::boot();
        return self::$user !== null;
    }

    public static function user(): ?AuthUser
    {
        self::boot();
        return self::$user;
    }

    public static function id(): ?int
    {
        return self::user()?->id();
    }

    public static function companyId(): ?int
    {
        return self::user()?->companyId();
    }

    public static function can(string $permission): bool
    {
        return self::user()?->can($permission) ?? false;
    }

    public static function attempt(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $maxAttempts = (int) Config::get('security.login.max_attempts', 5);
        $lockMinutes = (int) Config::get('security.login.lock_minutes', 15);

        $row = Database::selectOne(
            'SELECT u.*, c.status AS company_status, c.name AS company_name
             FROM users u
             LEFT JOIN companies c ON c.id = u.company_id
             WHERE u.email = ? AND u.deleted_at IS NULL',
            [$email]
        );

        if ($row === null) {
            password_verify($password, '$2y$12$e0MYzXyjpJS7pd0RVv.2U.NqE6psoQ1U4z46L4xVp/yvN1Z.42U2S');
            Audit::log('auth.failed', 'users', null, null, ['email' => $email, 'reason' => 'unknown_user']);
            return ['success' => false, 'error' => 'Identifiants incorrects.'];
        }

        $userId = (int) $row['id'];
        $now = new DateTimeImmutable('now');

        if (!empty($row['locked_until'])) {
            $lockedUntil = new DateTimeImmutable((string) $row['locked_until']);
            if ($lockedUntil > $now) {
                $diff = $lockedUntil->getTimestamp() - $now->getTimestamp();
                $minutes = (int) ceil($diff / 60);
                Audit::log('auth.locked_attempt', 'users', $userId, null, ['email' => $email]);
                return [
                    'success' => false,
                    'locked'  => true,
                    'error'   => sprintf('Compte temporairement verrouillé pour des raisons de sécurité. Réessayez dans %d minute(s).', $minutes),
                ];
            }
            Database::execute('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?', [$userId]);
            $row['failed_logins'] = 0;
            $row['locked_until'] = null;
        }

        if ($row['status'] !== 'active') {
            Audit::log('auth.inactive_attempt', 'users', $userId, null, ['status' => $row['status']]);
            $msg = $row['status'] === 'disabled'
                ? 'Ce compte a été désactivé. Veuillez contacter un administrateur.'
                : 'Votre compte est en attente d\'activation par un administrateur.';
            return ['success' => false, 'error' => $msg];
        }

        if ($row['user_type'] === 'company') {
            $companyStatus = (string) ($row['company_status'] ?? '');
            if ($companyStatus === 'pending') {
                Audit::log('auth.company_pending', 'users', $userId, null, ['company_id' => $row['company_id']]);
                return ['success' => false, 'error' => 'Votre entreprise est en attente de validation par le Super Administrateur.'];
            }
            if ($companyStatus === 'suspended') {
                Audit::log('auth.company_suspended', 'users', $userId, null, ['company_id' => $row['company_id']]);
                return ['success' => false, 'error' => 'L\'accès de votre entreprise est temporairement suspendu. Contactez le support.'];
            }
            if ($companyStatus === 'closed') {
                Audit::log('auth.company_closed', 'users', $userId, null, ['company_id' => $row['company_id']]);
                return ['success' => false, 'error' => 'Le compte de votre entreprise est fermé.'];
            }
        }

        if (!password_verify($password, (string) $row['password_hash'])) {
            $failedLogins = ((int) $row['failed_logins']) + 1;
            $lockedSql = '';
            $params = [$failedLogins];

            if ($failedLogins >= $maxAttempts) {
                $lockedUntilStr = $now->modify(sprintf('+%d minutes', $lockMinutes))->format('Y-m-d H:i:s');
                $lockedSql = ', locked_until = ?';
                $params[] = $lockedUntilStr;
            }
            $params[] = $userId;

            Database::execute("UPDATE users SET failed_logins = ?{$lockedSql} WHERE id = ?", $params);

            Audit::log('auth.failed', 'users', $userId, null, [
                'email'         => $email,
                'failed_logins' => $failedLogins,
                'locked'        => $failedLogins >= $maxAttempts,
            ]);

            if ($failedLogins >= $maxAttempts) {
                return [
                    'success' => false,
                    'locked'  => true,
                    'error'   => sprintf('Trop de tentatives infructueuses. Votre compte est verrouillé pour %d minutes.', $lockMinutes),
                ];
            }

            $remaining = $maxAttempts - $failedLogins;
            return [
                'success' => false,
                'error'   => sprintf('Identifiants incorrects. %d tentative(s) restante(s) avant verrouillage.', $remaining),
            ];
        }

        if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [$newHash, $userId]);
        }

        Database::execute(
            'UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = ? WHERE id = ?',
            [$now->format('Y-m-d H:i:s'), $userId]
        );

        Session::regenerate();
        Session::set('user_id', $userId);

        self::$booted = false;
        self::boot();

        Audit::log('auth.login', 'users', $userId, null, [
            'email'     => $email,
            'user_type' => $row['user_type'],
        ]);

        return ['success' => true];
    }

    public static function logout(): void
    {
        if (self::check()) {
            Audit::log('auth.logout', 'users', self::id());
        }
        Session::forget('user_id');
        Session::destroy();
        self::$user = null;
        self::$booted = false;
        Audit::setActor(null, null);
        Tenant::setCurrent(null);
    }

    private static function loadUser(int $userId): ?AuthUser
    {
        $userRow = Database::selectOne(
            'SELECT id, company_id, user_type, email, first_name, last_name, status
             FROM users
             WHERE id = ? AND deleted_at IS NULL',
            [$userId]
        );

        if ($userRow === null || $userRow['status'] !== 'active') {
            return null;
        }

        $roleRow = Database::selectOne(
            'SELECT r.code, r.name
             FROM user_roles ur
             JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = ?',
            [$userId]
        );

        $roleCode = (string) ($roleRow['code'] ?? 'user');
        $roleName = (string) ($roleRow['name'] ?? 'Utilisateur');

        $permRows = Database::select(
            'SELECT p.code
             FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = ?',
            [$userId]
        );

        $permissions = array_values(array_map(static fn (array $p) => (string) $p['code'], $permRows));

        return new AuthUser(
            (int) $userRow['id'],
            $userRow['company_id'] !== null ? (int) $userRow['company_id'] : null,
            (string) $userRow['user_type'],
            (string) $userRow['email'],
            (string) $userRow['first_name'],
            (string) $userRow['last_name'],
            $roleCode,
            $roleName,
            $permissions
        );
    }
}
