<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Core\Auth;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Repositories\BusRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\DriverRepository;
use App\Repositories\IncidentRepository;
use DateTimeImmutable;

/** Outils communs aux contrôleurs du parc (conformité, maintenance, carburant, incidents, documents, alertes). */
trait ParcHelpers
{
    use ExploitationHelpers;

    /** @param list<string> $permissions */
    private function canAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (Auth::can($permission)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $permissions @throws ForbiddenException */
    private function requireAny(array $permissions): void
    {
        if (!$this->canAny($permissions)) {
            throw new ForbiddenException('Permission requise manquante : ' . implode(' ou ', $permissions) . '.');
        }
    }

    /**
     * Chauffeur rattaché au compte connecté (drivers.user_id), pour les droits « *_own » :
     * l'identifiant est toujours déterminé côté serveur, jamais lu dans la requête.
     */
    private function ownDriverId(): ?int
    {
        $userId = Auth::id();
        return $userId === null ? null : (new IncidentRepository())->driverIdOfUser($userId);
    }

    /** Bus non vendus, par plaque (listes déroulantes). @return list<array<string, mixed>> */
    private function busOptions(): array
    {
        return array_values(array_filter(
            (new BusRepository())->all([], 'plate_number ASC'),
            static fn (array $b): bool => $b['status'] !== 'sold'
        ));
    }

    /** Chauffeurs qui n'ont pas quitté l'entreprise, par nom. @return list<array<string, mixed>> */
    private function driverOptions(): array
    {
        return array_values(array_filter(
            (new DriverRepository())->all([], 'last_name ASC, first_name ASC'),
            static fn (array $d): bool => $d['status'] !== 'left'
        ));
    }

    /** Valeur d'un champ <input type="datetime-local"> (heure locale) à partir d'un DATETIME UTC. */
    private function datetimeInput(mixed $utc): string
    {
        return $this->toLocal($utc, 'Y-m-d\TH:i');
    }

    private function nowLocalInput(): string
    {
        return (new DateTimeImmutable('now', $this->tenantZone()))->format('Y-m-d\TH:i');
    }

    /** Jours restants avant $date (négatif si passée), null si $date est vide. */
    private function daysLeft(mixed $date): ?int
    {
        if (!is_string($date) || $date === '') {
            return null;
        }
        $diff = (new DateTimeImmutable($this->today()))->diff(new DateTimeImmutable($date));
        return $diff->invert === 1 ? -(int) $diff->days : (int) $diff->days;
    }

    /**
     * Documents rattachés à un élément (vide si l'utilisateur ne peut pas voir les documents).
     *
     * @return list<array<string, mixed>>
     */
    private function documentsOf(string $targetType, int $targetId): array
    {
        return Auth::can('documents.view') ? (new DocumentRepository())->forTarget($targetType, $targetId) : [];
    }

    /**
     * Erreurs de formulaire à partir d'une règle métier : le champ désigné si le code est connu, sinon une erreur générale.
     *
     * @param array<string, string> $fieldByCode code de règle => champ
     * @return array<string, string>
     */
    private function ruleErrors(BusinessRuleException $e, array $fieldByCode = []): array
    {
        return [$fieldByCode[$e->ruleCode()] ?? '_global' => $e->getMessage()];
    }
}
