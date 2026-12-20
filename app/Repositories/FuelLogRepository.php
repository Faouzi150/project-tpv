<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Repositories\Concerns\Paginates;
use App\Repositories\Concerns\TenantClock;
use App\Repositories\Concerns\TracksBusMileage;
use App\Services\FinanceSyncService;

/**
 * Pleins de carburant (fuel_logs). Montants dans la devise de l'entreprise (DZD).
 *
 * Règles : litres > 0 ; il faut le prix unitaire ou le montant total (l'autre est calculé) ; le total doit rester cohérent
 * avec litres x prix (écart max. 1,00) ; pas de date plus d'un jour dans le futur ; un bus vendu n'a plus de plein ;
 * le kilométrage saisi met à jour celui du bus (sans jamais le faire reculer).
 *
 * Lot 7 : chaque plein engendre une transaction de dépense « Carburant » (FinanceSyncService) dans la même
 * transaction SQL — créée à l'enregistrement, mise à jour (sans doublon) à la modification, supprimée
 * logiquement à la suppression du plein. L'auteur est le paramètre $actorId (défaut : $data['created_by'],
 * puis l'utilisateur connecté) ; sans aucun auteur, la liaison est différée (transaction_id NULL,
 * rattrapage par FinanceSyncService::backfill()). Options acceptées en plus des champs du plein :
 * created_by, payment_method_id, category_id (consommés par la synchro, non stockés sur le plein).
 */
final class FuelLogRepository extends TenantRepository
{
    use Paginates;
    use TenantClock;
    use TracksBusMileage;

    private const TOLERANCE = 1.00;

    protected function table(): string
    {
        return 'fuel_logs';
    }

    /**
     * Liste paginée, le plus récent d'abord. $filters : bus_id, driver_id, date_from / date_to (jours locaux).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['f.company_id = ?', 'f.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        foreach (['bus_id' => 'f.bus_id', 'driver_id' => 'f.driver_id'] as $key => $column) {
            $v = (int) ($filters[$key] ?? 0);
            if ($v > 0) {
                $where[]  = "{$column} = ?";
                $params[] = $v;
            }
        }
        $from = $this->dateOrNull($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[]  = 'f.filled_at >= ?';
            $params[] = $this->utcDayRange($from)[0];
        }
        $to = $this->dateOrNull($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[]  = 'f.filled_at < ?';
            $params[] = $this->utcDayRange($to)[1];
        }

        return $this->paginate(
            "f.*, b.plate_number, CONCAT(d.last_name, ' ', d.first_name) AS driver_name",
            'FROM fuel_logs f
               JOIN buses b ON b.company_id = f.company_id AND b.id = f.bus_id
               LEFT JOIN drivers d ON d.company_id = f.company_id AND d.id = f.driver_id',
            implode(' AND ', $where),
            $params,
            'f.filled_at DESC, f.id DESC',
            $page,
            $perPage
        );
    }

    /**
     * Enregistre un plein, met à jour le kilométrage du bus et génère sa transaction de dépense.
     *
     * @param array<string, mixed> $data bus_id, driver_id (facultatif), filled_at (UTC), liters, unit_price ou total_amount, mileage_km, station,
     *                                   created_by / payment_method_id / category_id (options de la transaction générée)
     * @param int|null $actorId auteur de la transaction générée (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException FUEL_INVALID, FUEL_TOTAL_MISMATCH, FUEL_DATE_FUTURE, MILEAGE_DECREASE, BUS_SOLD
     * @throws NotFoundException bus ou chauffeur d'une autre entreprise
     */
    public function record(array $data, ?int $actorId = null): int
    {
        $actorId = $actorId ?? ((int) ($data['created_by'] ?? 0) > 0 ? (int) $data['created_by'] : null);
        $options = $this->syncOptions($data);
        $clean = $this->normalize($data);
        if ($clean['driver_id'] !== null) {
            (new DriverRepository($this->tenant))->findOrFail((int) $clean['driver_id']);
        }

        $id = 0;
        Database::transaction(function () use (&$id, $clean, $actorId, $options): void {
            $bus = Database::selectOne(
                'SELECT status FROM buses WHERE company_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE',
                [$this->tenant->id(), $clean['bus_id']]
            );
            if ($bus === null) {
                throw new NotFoundException('Bus introuvable.');
            }
            if ($bus['status'] === 'sold') {
                throw new BusinessRuleException('BUS_SOLD', 'Ce bus est vendu : aucun plein ne peut lui être attribué.');
            }
            $this->registerMileage((int) $clean['bus_id'], $clean['mileage_km'], (string) $clean['filled_at']);
            $id = $this->insert($clean);
            (new FinanceSyncService($this->tenant))->syncFuelLog($id, $actorId, $options);
        });
        return $id;
    }

    /**
     * Modifie un plein (pas son bus) et resynchronise sa transaction (mise à jour, sans doublon).
     * Le kilométrage du bus ne fait que progresser.
     *
     * @param array<string, mixed> $data
     * @param int|null $actorId auteur de la transaction générée (défaut : $data['created_by'], puis Auth::id())
     * @throws BusinessRuleException FUEL_BUS_LOCKED, FUEL_INVALID, FUEL_TOTAL_MISMATCH, FUEL_DATE_FUTURE
     */
    public function update(int $id, array $data, ?int $actorId = null): int
    {
        $actorId = $actorId ?? ((int) ($data['created_by'] ?? 0) > 0 ? (int) $data['created_by'] : null);
        $options = $this->syncOptions($data);
        $old = $this->findOrFail($id);
        if (isset($data['bus_id']) && (int) $data['bus_id'] !== (int) $old['bus_id']) {
            throw new BusinessRuleException('FUEL_BUS_LOCKED', 'Le bus d\'un plein ne peut pas être modifié : supprimez-le et saisissez-le de nouveau.');
        }
        unset($data['bus_id']);

        // les montants recalculés partent des valeurs saisies ; sinon on repart de celles enregistrées
        $merged = array_merge($old, $data);
        if (array_key_exists('liters', $data) || array_key_exists('unit_price', $data)) {
            if (!array_key_exists('total_amount', $data)) {
                $merged['total_amount'] = null;
            }
        }
        $clean = $this->normalize($merged);
        unset($clean['bus_id']);
        if ($clean['driver_id'] !== null) {
            (new DriverRepository($this->tenant))->findOrFail((int) $clean['driver_id']);
        }

        $affected = 0;
        Database::transaction(function () use (&$affected, $id, $clean, $old, $actorId, $options): void {
            $affected = parent::update($id, $clean);
            $this->raiseMileage((int) $old['bus_id'], $clean['mileage_km']);
            (new FinanceSyncService($this->tenant))->syncFuelLog($id, $actorId, $options);
        });
        return $affected;
    }

    /**
     * Suppression logique du plein ET de sa transaction générée, dans la même transaction SQL :
     * la liaison est débranchée (transaction_id = NULL) puis la transaction est supprimée logiquement.
     */
    public function delete(int $id, ?int $deletedBy = null): bool
    {
        $this->findOrFail($id);

        $deleted = false;
        Database::transaction(function () use (&$deleted, $id, $deletedBy): void {
            $deleted = parent::delete($id, $deletedBy);
            (new FinanceSyncService($this->tenant))->deleteFuelTransaction($id, $deletedBy);
        });
        return $deleted;
    }

    /**
     * Options de la transaction générée transmises dans $data (non stockées sur le plein).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function syncOptions(array $data): array
    {
        $options = [];
        foreach (['payment_method_id', 'category_id'] as $key) {
            if (isset($data[$key]) && (int) $data[$key] > 0) {
                $options[$key] = (int) $data[$key];
            }
        }

        return $options;
    }

    /**
     * Synthèse d'une période (jours locaux, inclus) : pleins, litres, montant, et consommation L/100 km.
     * La consommation suppose des pleins faits « à ras » : litres des pleins suivant le premier relevé / kilomètres parcourus
     * entre le premier et le dernier relevé kilométrique ; null avec moins de 2 relevés.
     *
     * @return array{fills: int, liters: float, amount: float, km: int|null, l_per_100km: float|null}
     */
    public function summary(?int $busId, string $fromDate, string $toDate): array
    {
        $from = $this->dateOrNull($fromDate);
        $to   = $this->dateOrNull($toDate);
        if ($from === null || $to === null || $to < $from) {
            throw new BusinessRuleException('FUEL_INVALID', 'Période invalide (AAAA-MM-JJ, début avant fin).');
        }

        $sql    = 'SELECT liters, total_amount, mileage_km FROM fuel_logs WHERE company_id = ? AND deleted_at IS NULL AND filled_at >= ? AND filled_at < ?';
        $params = [$this->tenant->id(), $this->utcDayRange($from)[0], $this->utcDayRange($to)[1]];
        if ($busId !== null) {
            $sql .= ' AND bus_id = ?';
            $params[] = $busId;
        }
        $rows = Database::select($sql . ' ORDER BY bus_id, filled_at, id', $params);

        $liters = 0.0;
        $amount = 0.0;
        foreach ($rows as $r) {
            $liters += (float) $r['liters'];
            $amount += (float) $r['total_amount'];
        }

        $km = null;
        $consumption = null;
        if ($busId !== null) {
            $readings = array_values(array_filter($rows, static fn (array $r): bool => $r['mileage_km'] !== null));
            if (count($readings) >= 2) {
                $km = (int) $readings[count($readings) - 1]['mileage_km'] - (int) $readings[0]['mileage_km'];
                $used = array_sum(array_map(static fn (array $r): float => (float) $r['liters'], array_slice($readings, 1)));
                $consumption = $km > 0 ? round($used / $km * 100, 2) : null;
            }
        }

        return ['fills' => count($rows), 'liters' => round($liters, 2), 'amount' => round($amount, 2), 'km' => $km, 'l_per_100km' => $consumption];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalize(array $data): array
    {
        $fail = static fn (string $message): BusinessRuleException => new BusinessRuleException('FUEL_INVALID', $message);

        $busId = (int) ($data['bus_id'] ?? 0);
        if ($busId <= 0) {
            throw $fail('Le bus est obligatoire.');
        }
        $filledAt = $this->utcOrNull($data['filled_at'] ?? null);
        if ($filledAt === null) {
            throw $fail('La date du plein est obligatoire (UTC, AAAA-MM-JJ HH:MM:SS).');
        }
        if ($filledAt > gmdate('Y-m-d H:i:s', time() + 86400)) {
            throw new BusinessRuleException('FUEL_DATE_FUTURE', 'La date du plein ne peut pas être dans le futur.');
        }

        $liters = $this->decimalOrNull($data['liters'] ?? null);
        if ($liters === null || $liters <= 0 || $liters > 99999999.99) {
            throw $fail('Le nombre de litres doit être supérieur à 0.');
        }
        $unit  = $this->decimalOrNull($data['unit_price'] ?? null, 3);
        $total = $this->decimalOrNull($data['total_amount'] ?? null, 2);
        if (($data['unit_price'] ?? null) !== null && ($data['unit_price'] ?? '') !== '' && $unit === null) {
            throw $fail('Le prix unitaire doit être un montant positif.');
        }
        if (($data['total_amount'] ?? null) !== null && ($data['total_amount'] ?? '') !== '' && $total === null) {
            throw $fail('Le montant total doit être un montant positif.');
        }
        if ($unit === null && $total === null) {
            throw $fail('Indiquez le prix unitaire ou le montant total.');
        }
        if ($total === null) {
            $total = round($liters * $unit, 2);
        } elseif ($unit === null) {
            $unit = round($total / $liters, 3);
        } elseif (abs($total - $liters * $unit) > self::TOLERANCE) {
            throw new BusinessRuleException(
                'FUEL_TOTAL_MISMATCH',
                sprintf('Le montant total ne correspond pas aux litres × prix unitaire (écart de %s).', number_format(abs($total - $liters * $unit), 2, ',', ' '))
            );
        }
        if ($unit > 9999999.999 || $total > 9999999999.99) {
            throw $fail('Montant hors limites.');
        }

        $mileage = null;
        if (isset($data['mileage_km']) && $data['mileage_km'] !== '') {
            if (!is_numeric($data['mileage_km']) || (int) $data['mileage_km'] < 0 || (int) $data['mileage_km'] != $data['mileage_km'] || (int) $data['mileage_km'] > 4294967295) {
                throw $fail('Le kilométrage doit être un nombre entier positif.');
            }
            $mileage = (int) $data['mileage_km'];
        }
        $station = trim((string) ($data['station'] ?? ''));
        if (mb_strlen($station) > 150) {
            throw $fail('La station est limitée à 150 caractères.');
        }
        $driverId = (int) ($data['driver_id'] ?? 0);

        return [
            'bus_id'       => $busId,
            'driver_id'    => $driverId > 0 ? $driverId : null,
            'filled_at'    => $filledAt,
            'liters'       => $liters,
            'unit_price'   => $unit,
            'total_amount' => $total,
            'mileage_km'   => $mileage,
            'station'      => $station !== '' ? $station : null,
        ];
    }
}
