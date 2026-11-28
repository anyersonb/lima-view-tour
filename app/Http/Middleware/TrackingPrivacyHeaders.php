<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de privacidad de las páginas de seguimiento (/{locale}/mi-reserva/...):
 * la URL lleva un token personal, así que nada se indexa, cachea ni se filtra
 * por Referer. SecurityHeaders respeta un Referrer-Policy ya presente.
 */
class TrackingPrivacyHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
