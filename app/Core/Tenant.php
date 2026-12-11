<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Contexte tenant immuable représentant l'entreprise courante.
 * Garantit qu'un company_id valide et vérifié est porté tout au long du cycle de vie de la requête.
 */
final class Tenant
{
    private static ?self $current = null;

    public function __construct(
        private readonly int $id,
        private readonly string $name,
        private readonly string $timezone = 'UTC',
        private readonly string $currency = 'DZD',
        private readonly string $locale = 'fr',
        private readonly string $status = 'active',
    ) {
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public static function setCurrent(?self $tenant): void
    {
        self::$current = $tenant;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
