<?php

declare(strict_types=1);

namespace App\Repositories;

final class StopRepository extends TenantRepository
{
    protected function table(): string
    {
        return 'stops';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByCity(string $city): array
    {
        return $this->all(['city' => $city], 'name ASC');
    }
}
