<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use Throwable;

final class ErrorController
{
    private const TITLES = [
        400 => 'Requête invalide',
        403 => 'Accès refusé',
        404 => 'Page introuvable',
        405 => 'Méthode non autorisée',
        413 => 'Requête trop volumineuse',
        422 => 'Données invalides',
        429 => 'Trop de requêtes',
        500 => 'Erreur interne',
        503 => 'Service indisponible',
    ];

    public static function render(Throwable $e, ?Request $request): Response
    {
        $status    = $e instanceof HttpException ? $e->status() : 500;
        $title     = self::TITLES[$status] ?? 'Erreur';
        $reference = Logger::requestId();
        $debug     = Config::isDebug();
        // Les messages des erreurs HTTP 4xx sont rédigés par l'application : ils peuvent être montrés.
        $detail    = ($e instanceof HttpException && $status < 500) ? $e->getMessage() : '';

        self::log($e, $status, $request);

        if ($request?->wantsJson()) {
            $payload = ['error' => ['status' => $status, 'message' => $detail !== '' ? $detail : $title, 'reference' => $reference]];
            if ($debug) {
                $payload['error']['debug'] = ['class' => $e::class, 'message' => $e->getMessage()];
            }
            $response = Response::json($payload, $status);
        } else {
            $e_ = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>' . $e_($title)
                  . '</title></head><body><h1>' . $e_((string) $status) . ' : ' . $e_($title) . '</h1>'
                  . ($detail !== '' ? '<p>' . $e_($detail) . '</p>' : '')
                  . '<p>Référence : ' . $e_($reference) . '</p>';
            if ($debug) {
                $html .= '<pre>' . $e_($e::class . ': ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine()
                       . "\n\n" . $e->getTraceAsString()) . '</pre>';
            }
            $response = Response::html($html . '</body></html>', $status);
        }

        if ($e instanceof HttpException) {
            foreach ($e->headers() as $name => $value) {
                $response->header($name, $value);
            }
        }
        return $response;
    }

    private static function log(Throwable $e, int $status, ?Request $request): void
    {
        $context = [
            'status' => $status,
            'class'  => $e::class,
            'method' => $request?->method(),
            'path'   => $request?->path(),
            'ip'     => $request?->ip(),
        ];
        if ($status >= 500) {
            Logger::error($e->getMessage(), $context + [
                'file' => $e->getFile(), 'line' => $e->getLine(), 'trace' => $e->getTraceAsString(),
            ]);
        } elseif ($status === 401 || $status === 403 || $status === 429) {
            Logger::warning($e->getMessage() !== '' ? $e->getMessage() : 'Accès refusé', $context);
        } else {
            Logger::debug($e->getMessage() !== '' ? $e->getMessage() : 'Erreur client', $context);
        }
    }
}
