<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\NotFoundException;

final class HealthController
{
    public function home(Request $request): Response
    {
        return Response::html('<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>Transport SaaS</title></head>'
            . '<body><p>Squelette PHP MVC opérationnel.</p></body></html>');
    }

    public function status(Request $request): Response
    {
        return Response::json(['status' => 'ok', 'time' => gmdate('c')]);
    }

    /** Vérifie PDO et la configuration MySQL. Disponible uniquement en mode debug (jamais en production). */
    public function database(Request $request): Response
    {
        if (!Config::isDebug()) {
            throw new NotFoundException();
        }
        $row = Database::selectOne(
            'SELECT VERSION() AS mysql_version, @@session.time_zone AS time_zone, @@session.collation_connection AS collation'
        );
        return Response::json(['status' => 'ok', 'database' => $row]);
    }
}
