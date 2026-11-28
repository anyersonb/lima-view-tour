<?php

namespace App\Http\Middleware;

use App\Support\TrustedHosts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pentest 28-nov-2026 (F1/F2), red de seguridad detrás de TrustHosts.
 *
 * Si la petición trae un Host que no está en la lista blanca (p. ej. en local/tests,
 * donde TrustHosts no rechaza, o si alguien lo desactiva), todas las URLs que se generen
 * en esa petición (route(), url(), asset(): enlaces y logo de los correos) salen de
 * APP_URL y no del Host. Con un host legítimo (apex o www) no cambia nada: las páginas
 * siguen enlazando al mismo host que pidió el visitante (no se fuerza APP_URL para no
 * romper el caso "APP_URL apex, visitante en www" que ya contemplan ImageVariants y CORS).
 */
class ForceTrustedRootUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        // getHost() puede lanzar si TrustHosts está activo y el host no es válido;
        // en ese caso TrustHosts ya cortó la petición antes de llegar aquí.
        if (TrustedHosts::isTrusted($request->getHost())) {
            URL::forceRootUrl(null);
        } else {
            URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
        }

        return $next($request);
    }
}
