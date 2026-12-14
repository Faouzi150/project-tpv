<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;

/**
 * Assurances des bus (insurance_policies). Un bus peut avoir plusieurs polices (renouvellements) ;
 * le numéro de police est unique par entreprise parmi les polices non supprimées.
 */
final class InsurancePolicyRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;

    public const STATUSES = ['active', 'expired', 'cancelled'];

    protected function table(): string
    {
        return 'insurance_policies';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByPolicyNumber(string $number, ?int $excludeId = null): ?array
    {
        $sql    = 'SELECT * FROM insurance_policies WHERE company_id = ? AND policy_number = ? AND deleted_at IS NULL';
        $params = [$this->tenant->id(), $number];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Polices d'un bus, la plus récente d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function forBus(int $busId): array
    {
        return Database::select(
            'SELECT * FROM insurance_policies WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL ORDER BY expires_on DESC, id DESC',
            [$this->tenant->id(), $busId]
        );
    }

    /**
     * Liste paginée, échéance la plus proche d'abord.
     * $filters : bus_id, status, q (assureur, n° de police, plaque), expires_before (AAAA-MM-JJ).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['p.company_id = ?', 'p.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $busId = (int) ($filters['bus_id'] ?? 0);
        if ($busId > 0) {
            $where[]  = 'p.bus_id = ?';
            $params[] = $busId;
        }
        $status = (string) ($filters['status'] ?? '');
        if (in_array($status, self::STATUSES, true)) {
            $where[]  = 'p.status = ?';
            $params[] = $status;
        }
        $before = $this->dateOrNull($filters['expires_before'] ?? null);
        if ($before !== null) {
            $where[]  = 'p.expires_on <= ?';
            $params[] = $before;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like    = $this->likeTerm($q);
            $where[] = '(p.insurer LIKE ? OR p.policy_number LIKE ? OR b.plate_number LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        return $this->paginate(
            'p.*, b.plate_number',
            'FROM insurance_policies p JOIN buses b ON b.company_id = p.company_id AND b.id = p.bus_id',
            implode(' AND ', $where),
            $params,
            'p.expires_on ASC, p.id ASC',
            $page,
            $perPage
        );
    }

    /**
     * @param array<string, mixed> $data bus_id, insurer, policy_number, starts_on, expires_on, premium_amount (facultatif), status (facultatif)
     * @throws BusinessRuleException INSURANCE_INVALID, INSURANCE_DUPLICATE
     * @throws \App\Exceptions\NotFoundException bus d'une autre entreprise
     */
    public function create(array $data): int
    {
        (new BusRepository($this->tenant))->findOrFail((int) ($data['bus_id'] ?? 0));
        return $this->insert($this->normalize($data, null));
    }

    /**
     * @param array<string, mixed> $data
     * @throws BusinessRuleException INSURANCE_INVALID, INSURANCE_DUPLICATE, INSURANCE_BUS_LOCKED
     */
    public function update(int $id, array $data): int
    {
        $old = $this->findOrFail($id);
        if (isset($data['bus_id']) && (int) $data['bus_id'] !== (int) $old['bus_id']) {
            throw new BusinessRuleException('INSURANCE_BUS_LOCKED', 'Le bus d\'une police ne peut pas être modifié : créez une nouvelle police.');
        }
        unset($data['bus_id']);

        return parent::update($id, $this->normalize(array_merge($old, $data), $id));
    }

    /** Passe en « expired » les polices actives dont l'échéance est dépassée. @return int nombre de polices modifiées */
    public function expireOutdated(?string $today = null): int
    {
        return Database::execute(
            "UPDATE insurance_policies SET status = 'expired'
              WHERE company_id = ? AND deleted_at IS NULL AND status = 'active' AND expires_on < ?",
            [$this->tenant->id(), $today ?? $this->localToday()]
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data, ?int $excludeId): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('INSURANCE_INVALID', $message);

        $insurer = trim((string) ($data['insurer'] ?? ''));
        if ($insurer === '' || mb_strlen($insurer) > 120) {
            throw $fail('L\'assureur est obligatoire (120 caractères maximum).');
        }
        $number = trim((string) ($data['policy_number'] ?? ''));
        if ($number === '' || mb_strlen($number) > 60) {
            throw $fail('Le numéro de police est obligatoire (60 caractères maximum).');
        }
        $starts  = $this->dateOrNull($data['starts_on'] ?? null);
        $expires = $this->dateOrNull($data['expires_on'] ?? null);
        if ($starts === null || $expires === null) {
            throw $fail('Les dates de début et d\'échéance sont obligatoires (AAAA-MM-JJ).');
        }
        if ($expires <= $starts) {
            throw $fail('L\'échéance doit être postérieure au début de la police.');
        }

        $premium = null;
        if (isset($data['premium_amount']) && $data['premium_amount'] !== '') {
            $premium = $this->decimalOrNull($data['premium_amount']);
            if ($premium === null || $premium > 9999999999.99) {
                throw $fail('La prime doit être un montant positif.');
            }
        }
        $status = (string) ($data['status'] ?? 'active');
        if (!in_array($status, self::STATUSES, true)) {
            throw $fail('Statut de police invalide.');
        }
        if ($this->findByPolicyNumber($number, $excludeId) !== null) {
            throw new BusinessRuleException('INSURANCE_DUPLICATE', 'Ce numéro de police est déjà enregistré.');
        }

        $clean = [
            'insurer'        => $insurer,
            'policy_number'  => $number,
            'starts_on'      => $starts,
            'expires_on'     => $expires,
            'premium_amount' => $premium,
            'status'         => $status,
        ];
        if (isset($data['bus_id']) && $excludeId === null) {
            $clean['bus_id'] = (int) $data['bus_id'];
        }
        return $clean;
    }
}
