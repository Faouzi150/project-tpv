<?php

declare(strict_types=1);

namespace App\Exceptions;

use PDOException;
use Throwable;

/**
 * Conflit d'affectation (bus ou chauffeur) : levé par le service d'exploitation, ou traduit
 * à partir d'une erreur SQL 51010 à 51032 émise par les triggers / procédures de triggers.sql.
 */
final class ScheduleConflictException extends BusinessRuleException
{
    private const MESSAGES = [
        'BUS_NOT_AVAILABLE'          => 'Ce bus n\'est pas disponible (en maintenance, hors service, vendu ou supprimé).',
        'BUS_OVERLAP'                => 'Ce bus effectue déjà un autre départ sur ce créneau (délai de rotation compris).',
        'BUS_IN_MAINTENANCE'         => 'Ce bus est immobilisé par une maintenance sur ce créneau.',
        'DRIVER_NOT_AVAILABLE'       => 'Ce chauffeur n\'est pas disponible (en congé, suspendu, parti ou supprimé).',
        'DRIVER_OVERLAP'             => 'Ce chauffeur assure déjà un autre départ sur ce créneau (repos minimal compris).',
        'DRIVER_ABSENT'              => 'Ce chauffeur est absent sur ce créneau.',
        'PRIMARY_DRIVER_REQUIRED'    => 'Un chauffeur principal est obligatoire pour affecter ce départ.',
        'PRIMARY_DRIVER_LOCKED'      => 'Le chauffeur principal d\'un départ affecté ne peut pas être modifié : désaffectez d\'abord le départ.',
        'DEPARTURE_COMPLETED_LOCKED' => 'Ce départ est terminé : son bus et son équipage ne peuvent plus être modifiés.',
    ];

    /** Codes d'erreur MySQL émis par SIGNAL dans triggers.sql */
    private const BY_ERRNO = [
        51010 => 'BUS_NOT_AVAILABLE',
        51011 => 'BUS_OVERLAP',
        51012 => 'BUS_IN_MAINTENANCE',
        51020 => 'DRIVER_NOT_AVAILABLE',
        51021 => 'DRIVER_OVERLAP',
        51022 => 'DRIVER_ABSENT',
        51030 => 'PRIMARY_DRIVER_REQUIRED',
        51031 => 'PRIMARY_DRIVER_LOCKED',
        51032 => 'DEPARTURE_COMPLETED_LOCKED',
    ];

    /** Fabrique un conflit à partir de son code (clé de MESSAGES). */
    public static function of(string $code, ?Throwable $previous = null): self
    {
        return new self($code, self::MESSAGES[$code] ?? $code, $previous);
    }

    /**
     * Traduit une erreur SQL de trigger en conflit lisible ; null si l'erreur n'en est pas une.
     * Cherche dans toute la chaîne d'exceptions (la couche Database peut envelopper PDOException).
     */
    public static function tryFrom(Throwable $e): ?self
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof self) {
                return $cur;
            }
            if ($cur instanceof PDOException) {
                $errno = (int) ($cur->errorInfo[1] ?? 0);
                if (isset(self::BY_ERRNO[$errno])) {
                    return self::of(self::BY_ERRNO[$errno], $e);
                }
            }
            foreach (array_keys(self::MESSAGES) as $code) {
                if (str_contains($cur->getMessage(), $code)) {
                    return self::of($code, $e);
                }
            }
        }
        return null;
    }
}
