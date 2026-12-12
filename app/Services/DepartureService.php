<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ScheduleConflictException;
use App\Repositories\BusRepository;
use App\Repositories\DepartureRepository;
use App\Repositories\DriverRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * Affectation des bus et des chauffeurs aux départs de l'entreprise courante.
 *
 * Suit le protocole de triggers.sql pour éviter les conflits entre deux utilisateurs simultanés :
 *   transaction -> verrou du départ -> sp_assert_bus_available(…, 1) -> sp_assert_driver_available(…, 1)
 *   (chauffeurs par id croissant) -> écritures (les triggers revalident) -> commit.
 * Un deadlock (1213) est retenté 3 fois. Toute erreur de trigger est traduite en ScheduleConflictException.
 *
 * Règles applicatives que triggers.sql laisse à ce service :
 *  - bus : assurance et contrôle technique valides jusqu'à l'arrivée (désactivable : $enforceBusDocuments) ;
 *  - chauffeur : permis valide jusqu'à l'arrivée ;
 *  - bus et chauffeur « active » ; un départ terminé ou en cours n'est plus modifiable ici.
 * Non couvert : durée de conduite journalière.
 */
final class DepartureService
{
    private Tenant $tenant;
    private DepartureRepository $departures;
    private BusRepository $buses;
    private DriverRepository $drivers;

    public function __construct(?Tenant $tenant = null, private readonly bool $enforceBusDocuments = true)
    {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant     = $tenant;
        $this->departures = new DepartureRepository($tenant);
        $this->buses      = new BusRepository($tenant);
        $this->drivers    = new DriverRepository($tenant);
    }

    /**
     * Affectation complète en une transaction : bus + chauffeur principal + renforts, puis statut « assigned ».
     * Sur un départ déjà « assigned », il est d'abord désaffecté puis réaffecté (remplacement).
     *
     * @param list<int> $reliefDriverIds
     * @throws ScheduleConflictException|BusinessRuleException
     */
    public function assign(int $departureId, int $busId, int $primaryDriverId, array $reliefDriverIds = []): void
    {
        $this->run(function () use ($departureId, $busId, $primaryDriverId, $reliefDriverIds): void {
            $dep = $this->lockDeparture($departureId);
            $this->assertEditable($dep);
            if ($dep['status'] === 'assigned') {
                $this->doUnassign($departureId);
            }
            $this->doAssignBus($departureId, $busId);
            $this->doAssignDrivers($departureId, $primaryDriverId, $reliefDriverIds);
            $this->doConfirm($departureId);
        });
        Audit::log('departure.assigned', 'departures', $departureId, null, [
            'bus_id' => $busId, 'primary_driver_id' => $primaryDriverId, 'relief_driver_ids' => array_values($reliefDriverIds),
        ]);
    }

    /** Affecte (ou change) le bus d'un départ « planned » ou « assigned ». */
    public function assignBus(int $departureId, int $busId): void
    {
        $this->run(fn () => $this->doAssignBus($departureId, $busId));
        Audit::log('departure.bus_assigned', 'departures', $departureId, null, ['bus_id' => $busId]);
    }

    /**
     * Définit l'équipage (remplace l'existant). Sur un départ « assigned », le principal ne peut pas changer.
     *
     * @param list<int> $reliefDriverIds
     */
    public function assignDrivers(int $departureId, int $primaryDriverId, array $reliefDriverIds = []): void
    {
        $this->run(fn () => $this->doAssignDrivers($departureId, $primaryDriverId, $reliefDriverIds));
        Audit::log('departure.crew_assigned', 'departures', $departureId, null, [
            'primary_driver_id' => $primaryDriverId, 'relief_driver_ids' => array_values($reliefDriverIds),
        ]);
    }

    /** « planned » -> « assigned » : exige un bus et exactement un chauffeur principal. Sans effet si déjà affecté. */
    public function confirm(int $departureId): void
    {
        $this->run(fn () => $this->doConfirm($departureId));
        Audit::log('departure.confirmed', 'departures', $departureId, null, null);
    }

    /** Retire bus et équipage et repasse le départ en « planned ». */
    public function unassign(int $departureId): void
    {
        $this->run(fn () => $this->doUnassign($departureId));
        Audit::log('departure.unassigned', 'departures', $departureId, null, null);
    }

    /**
     * Déplace un départ « planned » ou « assigned » (bus et équipage conservés s'ils restent disponibles).
     *
     * @throws ScheduleConflictException|BusinessRuleException
     */
    public function reschedule(int $departureId, string $serviceDate, string $departureTime, ?int $durationMin = null): void
    {
        $this->run(function () use ($departureId, $serviceDate, $departureTime, $durationMin): void {
            $dep = $this->lockDeparture($departureId);
            $this->assertEditable($dep);

            $route = Database::selectOne(
                'SELECT duration_min FROM routes WHERE company_id = ? AND id = ?',
                [$this->tenant->id(), $dep['route_id']]
            );
            $duration = $durationMin ?? (int) ($route['duration_min'] ?? 0);
            [$start, $end] = $this->departures->window($serviceDate, $departureTime, $duration);

            $candidate = array_merge($dep, [
                'service_date' => $serviceDate, 'scheduled_departure_at' => $start, 'scheduled_arrival_at' => $end,
            ]);

            if ($dep['bus_id'] !== null) {
                $busId = (int) $dep['bus_id'];
                $this->assertBusFit($this->buses->findOrFail($busId), $candidate);
                $this->callBusProc($candidate, $busId);
            }
            foreach ($this->crewIds($departureId) as $driverId) {
                $this->assertDriverFit($this->drivers->findOrFail($driverId), $candidate);
                $this->callDriverProc($candidate, $driverId);
            }

            $this->departures->update($departureId, [
                'service_date' => $serviceDate, 'scheduled_departure_at' => $start, 'scheduled_arrival_at' => $end,
            ]);
        });
        Audit::log('departure.rescheduled', 'departures', $departureId, null, ['service_date' => $serviceDate, 'time' => $departureTime]);
    }

    // ------------------------------------------------------------------ étapes (dans une transaction)

    private function doAssignBus(int $departureId, int $busId): void
    {
        $dep = $this->lockDeparture($departureId);
        $this->assertEditable($dep);

        $bus = $this->buses->findOrFail($busId);
        $this->assertBusFit($bus, $dep);
        $this->callBusProc($dep, $busId);

        $this->departures->update($departureId, ['bus_id' => $busId]);
    }

    /** @param list<int> $reliefIds */
    private function doAssignDrivers(int $departureId, int $primaryId, array $reliefIds): void
    {
        $dep = $this->lockDeparture($departureId);
        $this->assertEditable($dep);

        if ($primaryId <= 0) {
            throw ScheduleConflictException::of('PRIMARY_DRIVER_REQUIRED');
        }
        $reliefIds = array_values(array_unique(array_filter(array_map('intval', $reliefIds), static fn (int $id): bool => $id > 0)));
        if (in_array($primaryId, $reliefIds, true)) {
            throw new BusinessRuleException('DRIVER_DUPLICATE', 'Un chauffeur ne peut pas être à la fois principal et de renfort.');
        }

        $wanted = [$primaryId => 'primary'];
        foreach ($reliefIds as $id) {
            $wanted[$id] = 'relief';
        }

        $current = [];
        foreach (Database::select(
            'SELECT driver_id, duty FROM departure_drivers WHERE company_id = ? AND departure_id = ?',
            [$this->tenant->id(), $departureId]
        ) as $row) {
            $current[(int) $row['driver_id']] = (string) $row['duty'];
        }

        if ($dep['status'] === 'assigned' && array_search('primary', $current, true) !== $primaryId) {
            throw ScheduleConflictException::of('PRIMARY_DRIVER_LOCKED');
        }

        // à insérer : nouveaux chauffeurs ou chauffeurs dont le rôle change ; à retirer : le reste de l'existant
        $toInsert = [];
        foreach ($wanted as $driverId => $duty) {
            if (($current[$driverId] ?? null) !== $duty) {
                $toInsert[$driverId] = $duty;
            }
        }
        $toDelete = array_keys(array_diff_key($current, $wanted) + array_intersect_key($current, $toInsert));

        // contrôles et verrous : uniquement pour les chauffeurs ajoutés, par id croissant (évite les deadlocks)
        $ids = array_keys($toInsert);
        sort($ids);
        foreach ($ids as $driverId) {
            $this->assertDriverFit($this->drivers->findOrFail($driverId), $dep);
            $this->callDriverProc($dep, $driverId);
        }

        // suppressions d'abord (le principal est unique), puis principal, puis renforts
        foreach ($toDelete as $driverId) {
            Database::execute(
                'DELETE FROM departure_drivers WHERE company_id = ? AND departure_id = ? AND driver_id = ?',
                [$this->tenant->id(), $departureId, $driverId]
            );
        }
        foreach (['primary', 'relief'] as $duty) {
            foreach ($toInsert as $driverId => $d) {
                if ($d === $duty) {
                    Database::execute(
                        'INSERT INTO departure_drivers (company_id, departure_id, driver_id, duty) VALUES (?, ?, ?, ?)',
                        [$this->tenant->id(), $departureId, $driverId, $duty]
                    );
                }
            }
        }
    }

    private function doConfirm(int $departureId): void
    {
        $dep = $this->lockDeparture($departureId);
        if ($dep['status'] === 'assigned') {
            return;
        }
        if ($dep['status'] !== 'planned') {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Seul un départ planifié peut être confirmé.');
        }
        if ($dep['bus_id'] === null) {
            throw new BusinessRuleException('BUS_REQUIRED', 'Affectez un bus avant de confirmer le départ.');
        }
        $primary = Database::selectOne(
            "SELECT COUNT(*) AS n FROM departure_drivers WHERE company_id = ? AND departure_id = ? AND duty = 'primary'",
            [$this->tenant->id(), $departureId]
        );
        if ((int) ($primary['n'] ?? 0) !== 1) {
            throw ScheduleConflictException::of('PRIMARY_DRIVER_REQUIRED');
        }

        $this->departures->update($departureId, ['status' => 'assigned']);
    }

    private function doUnassign(int $departureId): void
    {
        $dep = $this->lockDeparture($departureId);
        $this->assertEditable($dep);

        // statut d'abord : un départ « assigned » interdit de retirer son chauffeur principal
        $this->departures->update($departureId, ['status' => 'planned', 'bus_id' => null]);
        Database::execute(
            'DELETE FROM departure_drivers WHERE company_id = ? AND departure_id = ?',
            [$this->tenant->id(), $departureId]
        );
    }

    // ------------------------------------------------------------------ contrôles

    /**
     * @return array<string, mixed>
     */
    private function lockDeparture(int $id): array
    {
        $row = Database::selectOne(
            'SELECT * FROM departures WHERE company_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
            [$this->tenant->id(), $id]
        );
        if ($row === null) {
            throw new NotFoundException('Départ introuvable.');
        }
        return $row;
    }

    /** @param array<string, mixed> $dep */
    private function assertEditable(array $dep): void
    {
        if (!in_array($dep['status'], ['planned', 'assigned'], true)) {
            throw new BusinessRuleException('DEPARTURE_STATE', 'Ce départ est en cours, terminé ou annulé : l\'affectation n\'est plus modifiable.');
        }
    }

    /**
     * @param array<string, mixed> $bus
     * @param array<string, mixed> $dep
     */
    private function assertBusFit(array $bus, array $dep): void
    {
        if ($bus['status'] !== 'active') {
            throw ScheduleConflictException::of('BUS_NOT_AVAILABLE');
        }
        if (!$this->enforceBusDocuments) {
            return;
        }

        $company = $this->tenant->id();
        $busId   = (int) $bus['id'];
        $until   = $this->arrivalDate($dep);

        $insurance = Database::selectOne(
            "SELECT COUNT(*) AS n FROM insurance_policies
              WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL AND status = 'active'
                AND starts_on <= ? AND expires_on >= ?",
            [$company, $busId, $dep['service_date'], $until]
        );
        if ((int) ($insurance['n'] ?? 0) === 0) {
            throw new BusinessRuleException('BUS_INSURANCE_INVALID', 'Aucune assurance valide ne couvre ce bus pendant tout le départ.');
        }

        $inspection = Database::selectOne(
            'SELECT result, next_due_on FROM technical_inspections
              WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL
              ORDER BY inspected_on DESC, id DESC LIMIT 1',
            [$company, $busId]
        );
        if ($inspection === null || $inspection['result'] === 'failed' || $inspection['next_due_on'] < $until) {
            throw new BusinessRuleException('BUS_INSPECTION_INVALID', 'Le contrôle technique de ce bus est absent, échoué ou expiré avant la fin du départ.');
        }
    }

    /**
     * @param array<string, mixed> $driver
     * @param array<string, mixed> $dep
     */
    private function assertDriverFit(array $driver, array $dep): void
    {
        if ($driver['status'] !== 'active') {
            throw ScheduleConflictException::of('DRIVER_NOT_AVAILABLE');
        }
        if ($driver['license_expires_on'] < $this->arrivalDate($dep)) {
            throw new BusinessRuleException('DRIVER_LICENSE_EXPIRED', 'Le permis de ce chauffeur expire avant la fin du départ.');
        }
    }

    /** Jour local (heure de l'entreprise) de l'arrivée prévue. @param array<string, mixed> $dep */
    private function arrivalDate(array $dep): string
    {
        return (new DateTimeImmutable((string) $dep['scheduled_arrival_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->tenant->timezone()))
            ->format('Y-m-d');
    }

    /** @return list<int> chauffeurs du départ, par id croissant */
    private function crewIds(int $departureId): array
    {
        $rows = Database::select(
            'SELECT driver_id FROM departure_drivers WHERE company_id = ? AND departure_id = ? ORDER BY driver_id',
            [$this->tenant->id(), $departureId]
        );
        return array_map(static fn (array $r): int => (int) $r['driver_id'], $rows);
    }

    // ------------------------------------------------------------------ procédures de triggers.sql

    /** @param array<string, mixed> $dep */
    private function callBusProc(array $dep, int $busId): void
    {
        Database::execute(
            'CALL sp_assert_bus_available(?, ?, ?, ?, ?, 1)',
            [$this->tenant->id(), (int) $dep['id'], $busId, $dep['scheduled_departure_at'], $dep['scheduled_arrival_at']]
        );
    }

    /** @param array<string, mixed> $dep */
    private function callDriverProc(array $dep, int $driverId): void
    {
        Database::execute(
            'CALL sp_assert_driver_available(?, ?, ?, ?, ?, 1)',
            [$this->tenant->id(), (int) $dep['id'], $driverId, $dep['scheduled_departure_at'], $dep['scheduled_arrival_at']]
        );
    }

    // ------------------------------------------------------------------ transaction

    private function run(callable $work): void
    {
        $attempt = 0;
        while (true) {
            try {
                Database::transaction($work);
                return;
            } catch (Throwable $e) {
                if ($this->chainHas($e, 1213) && ++$attempt < 3) {
                    continue;
                }
                $conflict = ScheduleConflictException::tryFrom($e);
                if ($conflict !== null) {
                    throw $conflict;
                }
                if ($this->chainHas($e, 1062)) {
                    throw new BusinessRuleException('DEPARTURE_DUPLICATE', 'Un départ de ce service existe déjà ce jour-là.', $e);
                }
                throw $e;
            }
        }
    }

    private function chainHas(Throwable $e, int $mysqlErrno): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof PDOException && (int) ($cur->errorInfo[1] ?? 0) === $mysqlErrno) {
                return true;
            }
        }
        return false;
    }
}
