<?php

declare(strict_types=1);

namespace App\Core;

/** Ajoute les en-têtes de sécurité à TOUTE réponse (pages d'erreur comprises). */
final class SecurityHeaders
{
    public static function apply(Response $response, ?Request $request): Response
    {
        $headers = [
            'Content-Security-Policy'      => (string) Config::get('security.headers.csp', "default-src 'self'"),
            'X-Content-Type-Options'       => 'nosniff',
            'X-Frame-Options'              => 'DENY',
            'Referrer-Policy'              => 'same-origin',
            'Permissions-Policy'           => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy'   => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        // HSTS : seulement en production et en HTTPS (jamais sur le MAMP local en http)
        if ($request?->isSecure() && Config::get('app.env') === 'production') {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            if ($response->getHeader($name) === null) {   // un contrôleur peut prévoir une exception
                $response->header($name, $value);
            }
        }
        return $response;
    }
}
