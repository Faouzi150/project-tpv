<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class CompanyRepository extends PlatformRepository
{
    protected function table(): string
    {
        return 'companies';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByRegistrationNo(string $regNo): ?array
    {
        return Database::selectOne(
            'SELECT * FROM companies WHERE registration_no = ? AND deleted_at IS NULL LIMIT 1',
            [$regNo]
        );
    }
}
