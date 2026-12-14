<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;

/**
 * Kilométrage du bus (buses.mileage_km) mis à jour à chaque plein ou maintenance terminée.
 * Règle : un compteur ne recule pas. Un relevé plus faible que le kilométrage du bus n'est accepté que s'il s'agit d'une
 * saisie a posteriori : antérieur à un relevé déjà enregistré, ou daté de plus de 24 heures (historique, par exemple la
 * dernière vidange d'un bus repris en cours de route). Il ne modifie alors pas le kilométrage du bus.
 * À appeler DANS une transaction (la ligne du bus est verrouillée). Nécessite $this->tenant.
 */
trait TracksBusMileage
{
    /**
     * @param string $at date UTC du relevé
     * @throws BusinessRuleException MILEAGE_DECREASE
     * @throws NotFoundException
     */
    protected function registerMileage(int $busId, ?int $km, string $at): void
    {
        if ($km === null) {
            return;
        }
        $company = $this->tenant->id();
        $bus = Database::selectOne(
            'SELECT mileage_km FROM buses WHERE company_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE',
            [$company, $busId]
        );
        if ($bus === null) {
            throw new NotFoundException('Bus introuvable.');
        }

        $current = (int) $bus['mileage_km'];
        if ($km > $current) {
            Database::execute('UPDATE buses SET mileage_km = ? WHERE company_id = ? AND id = ?', [$km, $company, $busId]);
            return;
        }
        if ($km === $current) {
            return;
        }

        $latest = Database::selectOne(
            "SELECT GREATEST(
                COALESCE((SELECT MAX(filled_at) FROM fuel_logs
                           WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL AND mileage_km IS NOT NULL), '1970-01-01 00:00:00'),
                COALESCE((SELECT MAX(COALESCE(ends_at, starts_at)) FROM maintenance_records
                           WHERE company_id = ? AND bus_id = ? AND deleted_at IS NULL AND status = 'done' AND mileage_km IS NOT NULL), '1970-01-01 00:00:00')
             ) AS last_at",
            [$company, $busId, $company, $busId]
        );
        if ((string) ($latest['last_at'] ?? '') > $at || $at < gmdate('Y-m-d H:i:s', time() - 86400)) {
            return;   // saisie a posteriori : relevé antérieur à un relevé plus récent, ou ancien de plus de 24 h
        }

        throw new BusinessRuleException(
            'MILEAGE_DECREASE',
            sprintf(
                'Le kilométrage saisi (%s km) est inférieur au kilométrage actuel du bus (%s km).',
                number_format($km, 0, ',', ' '),
                number_format($current, 0, ',', ' ')
            )
        );
    }

    /** Augmente le kilométrage du bus si $km est supérieur ; ne signale jamais d'erreur (utilisé en modification). */
    protected function raiseMileage(int $busId, ?int $km): void
    {
        if ($km === null) {
            return;
        }
        Database::execute(
            'UPDATE buses SET mileage_km = ? WHERE company_id = ? AND id = ? AND deleted_at IS NULL AND mileage_km < ?',
            [$km, $this->tenant->id(), $busId, $km]
        );
    }
}
