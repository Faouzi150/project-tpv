<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Levée quand l'ajout d'un bus / chauffeur dépasse le plafond de l'abonnement courant
 * (ou quand l'entreprise n'a aucun abonnement ouvert).
 * Les contrôleurs l'attrapent et affichent getMessage() à l'utilisateur.
 */
final class QuotaExceededException extends RuntimeException
{
    public function __construct(
        private readonly string $resource,
        private readonly ?int $limit,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** 'buses' ou 'drivers' */
    public function resource(): string
    {
        return $this->resource;
    }

    /** Plafond atteint (0 = aucun abonnement). */
    public function limit(): ?int
    {
        return $this->limit;
    }
}
