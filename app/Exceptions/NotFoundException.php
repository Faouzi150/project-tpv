<?php

declare(strict_types=1);

namespace App\Exceptions;

/** 404 : aussi utilisée quand une donnée appartient à une autre entreprise (réponse identique). */
final class NotFoundException extends HttpException
{
    public function __construct(string $message = '')
    {
        parent::__construct(404, $message);
    }
}
