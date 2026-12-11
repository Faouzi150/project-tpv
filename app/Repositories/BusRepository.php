<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class BusRepository extends TenantRepository
{
    protected function table(): string
    {
        return 'buses';
    }

    /**
     * Recherche un bus par son numéro de plaque dans l'entreprise.
     *
     * @return array<string, mixed>|null
     */
    public function findByPlate(string $plate): ?array
    {
        return Database::selectOne(
            'SELECT * FROM buses WHERE company_id = ? AND plate_number = ? AND deleted_at IS NULL LIMIT 1',
            [$this->tenant->id(), $plate]
        );
    }
}
