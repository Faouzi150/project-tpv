<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Règle métier non respectée (ex. arrêt encore utilisé par une ligne, permis expiré).
 * getMessage() est un texte français affichable tel quel ; ruleCode() un identifiant stable pour le code et les tests.
 */
class BusinessRuleException extends RuntimeException
{
    public function __construct(private readonly string $ruleCode, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function ruleCode(): string
    {
        return $this->ruleCode;
    }
}
