<?php

namespace App\Support;

/**
 * Hosts legítimos del sitio (pentest 28-nov-2026, F1/F2: envenenamiento por cabecera Host).
 *
 * Laravel arma route()/url()/asset() con el Host de la petición. Sin una lista blanca,
 * un POST con `Host: evil` hacía que los correos (enlace de seguimiento, "olvidé mi
 * contraseña") apuntaran al dominio del atacante. La lista sale de:
 *   - config('app.trusted_hosts') (APP_TRUSTED_HOSTS, por defecto apex + www de producción),
 *   - el host de APP_URL y su gemelo con/sin "www.".
 * La usan TrustHosts (rechaza el resto en producción) y ForceTrustedRootUrl (red de seguridad).
 */
class TrustedHosts
{
    /** @return array<int, string> hosts en minúsculas, sin puerto */
    public static function all(): array
    {
        $hosts = array_map('trim', explode(',', (string) config('app.trusted_hosts', '')));

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($appHost) && $appHost !== '') {
            $hosts[] = $appHost;
            $hosts[] = str_starts_with($appHost, 'www.') ? substr($appHost, 4) : 'www.'.$appHost;
        }

        $hosts = array_map(fn (string $h) => strtolower(rtrim($h, '.')), $hosts);

        return array_values(array_unique(array_filter($hosts, fn (string $h) => $h !== '')));
    }

    public static function isTrusted(?string $host): bool
    {
        return $host !== null && $host !== '' && in_array(strtolower(rtrim($host, '.')), self::all(), true);
    }

    /** Patrones para Request::setTrustedHosts (Symfony los envuelve como {patrón}i). */
    public static function patterns(): array
    {
        return array_map(fn (string $h) => '^'.preg_quote($h).'$', self::all());
    }
}
