<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Exceptions\BusinessRuleException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Dates et montants : conversions heure locale <-> UTC et validations communes.
 * Convention du projet : les DATETIME de la base sont en UTC (comme departures.scheduled_*), les DATE en heure locale.
 * Les repositories reçoivent donc des DATETIME en UTC ('Y-m-d H:i:s') ; toUtc() convertit la saisie d'un formulaire.
 * Nécessite $this->tenant (TenantRepository).
 */
trait TenantClock
{
    /**
     * Date et heure locales de l'entreprise -> UTC 'Y-m-d H:i:s'.
     * Accepte 'AAAA-MM-JJ HH:MM', 'AAAA-MM-JJ HH:MM:SS' et le format <input type="datetime-local"> ('AAAA-MM-JJTHH:MM').
     *
     * @throws BusinessRuleException DATETIME_INVALID
     */
    public function toUtc(string $local): string
    {
        $local = trim(str_replace('T', ' ', $local));
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!' . $format, $local, new DateTimeZone($this->tenant->timezone()));
            if ($d !== false && $d->format($format) === $local) {
                return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        throw new BusinessRuleException('DATETIME_INVALID', 'Date et heure invalides (format AAAA-MM-JJ HH:MM).');
    }

    /** UTC de la base -> heure locale de l'entreprise (chaîne vide si null). */
    public function toLocal(mixed $utc, string $format = 'd/m/Y H:i'): string
    {
        if (!is_string($utc) || $utc === '') {
            return '';
        }
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($this->tenant->timezone()))
            ->format($format);
    }

    /** Date du jour (AAAA-MM-JJ) dans le fuseau de l'entreprise. */
    protected function localToday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->tenant->timezone())))->format('Y-m-d');
    }

    protected function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** DATETIME UTC strict 'Y-m-d H:i:s' ou null. */
    protected function utcOrNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return ($d !== false && $d->format('Y-m-d H:i:s') === $value) ? $value : null;
    }

    /** DATE 'Y-m-d' valide ou null. */
    protected function dateOrNull(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($d !== false && $d->format('Y-m-d') === $value) ? $value : null;
    }

    /** Montant décimal >= 0 arrondi ($scale décimales) ou null si vide / invalide. */
    protected function decimalOrNull(mixed $value, int $scale = 2): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value < 0) {
            return null;
        }
        return round((float) $value, $scale);
    }

    /** Début et fin UTC d'un jour local : [jour 00:00, lendemain 00:00[. @return array{0: string, 1: string} */
    protected function utcDayRange(string $localDate): array
    {
        $next = (new DateTimeImmutable($localDate))->modify('+1 day')->format('Y-m-d');
        return [$this->toUtc($localDate . ' 00:00'), $this->toUtc($next . ' 00:00')];
    }
}
