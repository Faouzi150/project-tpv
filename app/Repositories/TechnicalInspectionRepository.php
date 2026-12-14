<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;

/**
 * Contrôles techniques des bus (technical_inspections). Le contrôle qui fait foi est le plus récent
 * (par date de contrôle, puis par id) ; un contrôle « failed » rend le bus non conforme.
 */
final class TechnicalInspectionRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;

    public const RESULTS = ['passed', 'passed_with_remarks', 'failed'];

    protected function table(): string
    {
        return 'technical_inspections';
    }

    /**
     * Contrôle technique en vigueur d'un bus (le plus récent), ou null.
     *
     * @return array<string, mixed>|null
     */
    public function latestForBus(int $busId): ?array
    {
        return Database::selectOne(
            'SELECT * FROM technical_inspections WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL
              ORDER BY inspected_on DESC, id DESC LIMIT 1',
            [$this->tenant->id(), $busId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forBus(int $busId): array
    {
        return Database::select(
            'SELECT * FROM technical_inspections WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL ORDER BY inspected_on DESC, id DESC',
            [$this->tenant->id(), $busId]
        );
    }

    /**
     * Liste paginée, prochaine échéance d'abord. $filters : bus_id, result, due_before (AAAA-MM-JJ), q (centre, plaque).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['t.company_id = ?', 't.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $busId = (int) ($filters['bus_id'] ?? 0);
        if ($busId > 0) {
            $where[]  = 't.bus_id = ?';
            $params[] = $busId;
        }
        $result = (string) ($filters['result'] ?? '');
        if (in_array($result, self::RESULTS, true)) {
            $where[]  = 't.result = ?';
            $params[] = $result;
        }
        $before = $this->dateOrNull($filters['due_before'] ?? null);
        if ($before !== null) {
            $where[]  = 't.next_due_on <= ?';
            $params[] = $before;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like    = $this->likeTerm($q);
            $where[] = '(t.center LIKE ? OR b.plate_number LIKE ?)';
            array_push($params, $like, $like);
        }

        return $this->paginate(
            't.*, b.plate_number',
            'FROM technical_inspections t JOIN buses b ON b.company_id = t.company_id AND b.id = t.bus_id',
            implode(' AND ', $where),
            $params,
            't.next_due_on ASC, t.id ASC',
            $page,
            $perPage
        );
    }

    /**
     * @param array<string, mixed> $data bus_id, inspected_on, next_due_on, result, center (facultatif), cost (facultatif)
     * @throws BusinessRuleException INSPECTION_INVALID
     * @throws \App\Exceptions\NotFoundException bus d'une autre entreprise
     */
    public function create(array $data): int
    {
        (new BusRepository($this->tenant))->findOrFail((int) ($data['bus_id'] ?? 0));
        $clean = $this->normalize($data);
        $clean['bus_id'] = (int) $data['bus_id'];
        return $this->insert($clean);
    }

    /**
     * @param array<string, mixed> $data
     * @throws BusinessRuleException INSPECTION_INVALID, INSPECTION_BUS_LOCKED
     */
    public function update(int $id, array $data): int
    {
        $old = $this->findOrFail($id);
        if (isset($data['bus_id']) && (int) $data['bus_id'] !== (int) $old['bus_id']) {
            throw new BusinessRuleException('INSPECTION_BUS_LOCKED', 'Le bus d\'un contrôle ne peut pas être modifié : créez un nouveau contrôle.');
        }
        unset($data['bus_id']);

        return parent::update($id, $this->normalize(array_merge($old, $data)));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('INSPECTION_INVALID', $message);

        $inspected = $this->dateOrNull($data['inspected_on'] ?? null);
        $due       = $this->dateOrNull($data['next_due_on'] ?? null);
        if ($inspected === null || $due === null) {
            throw $fail('Les dates du contrôle et de la prochaine échéance sont obligatoires (AAAA-MM-JJ).');
        }
        if ($due <= $inspected) {
            throw $fail('La prochaine échéance doit être postérieure à la date du contrôle.');
        }
        $result = (string) ($data['result'] ?? '');
        if (!in_array($result, self::RESULTS, true)) {
            throw $fail('Résultat du contrôle invalide.');
        }
        $center = trim((string) ($data['center'] ?? ''));
        if (mb_strlen($center) > 150) {
            throw $fail('Le centre est limité à 150 caractères.');
        }
        $cost = null;
        if (isset($data['cost']) && $data['cost'] !== '') {
            $cost = $this->decimalOrNull($data['cost']);
            if ($cost === null || $cost > 9999999999.99) {
                throw $fail('Le coût doit être un montant positif.');
            }
        }

        return [
            'inspected_on' => $inspected,
            'next_due_on'  => $due,
            'result'       => $result,
            'center'       => $center !== '' ? $center : null,
            'cost'         => $cost,
        ];
    }
}
