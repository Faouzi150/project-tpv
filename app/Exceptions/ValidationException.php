<?php

declare(strict_types=1);

namespace App\Exceptions;

final class ValidationException extends HttpException
{
    /** @param array<string, string> $errors champ => message */
    public function __construct(private array $errors)
    {
        parent::__construct(422, 'Données invalides.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
