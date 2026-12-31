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

        $failure = ['success' => false, 'error' => 'Identifiants incorrects.'];
        // Serialize the account counter; do not open a session until the transaction commits.
        $identity = Database::transaction(static function () use ($email, $password, $maxAttempts, $lockMinutes): ?array {
            $row = Database::selectOne(
                'SELECT u.*, c.status AS company_status
                 FROM users u
                 LEFT JOIN companies c ON c.id = u.company_id AND c.deleted_at IS NULL
                 WHERE u.email = ? AND u.deleted_at IS NULL FOR UPDATE OF u',
                [$email]
            );

            $now = new DateTimeImmutable('now');
            $valid = password_verify($password, $row['password_hash'] ?? '$2y$12$e0MYzXyjpJS7pd0RVv.2U.NqE6psoQ1U4z46L4xVp/yvN1Z.42U2S');
            if ($row === null) {
                Audit::log('auth.failed', 'users');
                return null;
            }
            $id = (int) $row['id'];
            $until = $row['locked_until'] ? new DateTimeImmutable($row['locked_until']) : null;
            if ($until !== null && $until > $now) {
                Audit::log('auth.locked_attempt', 'users', $id);
                return null;
            }
            if (!$valid) {
                $count = ($until === null ? (int) $row['failed_logins'] : 0) + 1;
                $lock = $count >= $maxAttempts ? $now->modify("+$lockMinutes minutes")->format('Y-m-d H:i:s') : null;
                Database::execute('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?', [$count, $lock, $id]);
                Audit::log('auth.failed', 'users', $id);
                if ($lock !== null) {
                    Logger::warning('auth.lockout', ['user_id' => $id]);
                }
                return null;
            }
            if (!AdminCertificate::allows($id, $row['user_type'])) {
                Audit::log('auth.certificate_refused', 'users', $id);
                Logger::warning('request.denied', ['user_id' => $id]);
                return null;
            }
            if ($row['status'] !== 'active' || ($row['user_type'] === 'company' && $row['company_status'] !== 'active')) {
                Audit::log('auth.inactive_attempt', 'users', $id);
                return null;
            }
            if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                $row['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [$row['password_hash'], $id]);
            }
            Database::execute('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login_at = ? WHERE id = ?', [$now->format('Y-m-d H:i:s'), $id]);
            return [$id, hash('sha256', $row['password_hash'])];
        });
        if ($identity === null) {
            return $failure;
        }

        [$userId, $stamp] = $identity;
        Session::regenerate();
        Csrf::rotate();
        Session::set('credential_stamp', $stamp);
        Session::set('user_id', $userId);

        self::$booted = false;
        self::boot();

        Audit::log('auth.login', 'users', $userId);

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
            'SELECT id, company_id, user_type, email, first_name, last_name, status, password_hash
             FROM users
             WHERE id = ? AND deleted_at IS NULL',
            [$userId]
        );

        if ($userRow === null || $userRow['status'] !== 'active'
            || !AdminCertificate::allows($userId, $userRow['user_type'])
            || !hash_equals(hash('sha256', $userRow['password_hash']), (string) Session::get('credential_stamp'))) {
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
