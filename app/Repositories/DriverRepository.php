<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class DriverRepository extends TenantRepository
{
    protected function table(): string
    {
        return 'drivers';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByLicense(string $license): ?array
    {
        return Database::selectOne(
            'SELECT * FROM drivers WHERE company_id = ? AND license_number = ? AND deleted_at IS NULL LIMIT 1',
            [$this->tenant->id(), $license]
        );
    }
}
