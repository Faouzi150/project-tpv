<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Entité Utilisateur immuable représentant l'utilisateur authentifié.
 */
final class AuthUser
{
    /**
     * @param list<string> $permissions
     */
    public function __construct(
        private readonly int $id,
        private readonly ?int $companyId,
        private readonly string $userType,
        private readonly string $email,
        private readonly string $firstName,
        private readonly string $lastName,
        private readonly string $roleCode,
        private readonly string $roleName,
        private readonly array $permissions = [],
    ) {
    }

    public function id(): int
    {
        return $this->id;
    }

    public function companyId(): ?int
    {
        return $this->companyId;
    }

    public function userType(): string
    {
        return $this->userType;
    }

    public function isPlatform(): bool
    {
        return $this->userType === 'platform';
    }

    public function isCompany(): bool
    {
        return $this->userType === 'company';
    }

    public function email(): string
    {
        return $this->email;
    }

    public function firstName(): string
    {
        return $this->firstName;
    }

    public function lastName(): string
    {
        return $this->lastName;
    }

    public function fullName(): string
    {
        return $this->firstName . ' ' . $this->lastName;
    }

    public function roleCode(): string
    {
        return $this->roleCode;
    }

    public function roleName(): string
    {
        return $this->roleName;
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return $this->permissions;
    }

    public function can(string $permission): bool
    {
        if ($this->roleCode === 'super_admin') {
            return true;
        }
        return in_array($permission, $this->permissions, true);
    }
}
