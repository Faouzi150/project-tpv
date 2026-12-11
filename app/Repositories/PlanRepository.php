<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class PlanRepository extends PlatformRepository
{
    protected function table(): string
    {
        return 'plans';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        return Database::selectOne(
            'SELECT * FROM plans WHERE code = ? AND deleted_at IS NULL LIMIT 1',
            [$code]
        );
    }
}
