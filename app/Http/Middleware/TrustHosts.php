<?php

namespace App\Http\Middleware;

use App\Support\TrustedHosts;
use Illuminate\Http\Middleware\TrustHosts as Middleware;
use Illuminate\Http\Request;

/**
 * Pentest 28-nov-2026 (F1/F2): solo se aceptan los hosts de App\Support\TrustedHosts
 * (apex + www de producción y el host de APP_URL). Cualquier otro Host => 404
 * ("Bad hostname provided"), así un Host falseado nunca llega a armar URLs de correo.
 *
 * No se usa allSubdomainsOfApplicationUrl(): con APP_URL=https://www.limaviewtours.com
 * dejaría fuera el apex (limaviewtours.com), y con el apex aceptaría cualquier subdominio.
 */
class TrustHosts extends Middleware
{
    /**
     * @return array<int, string|null>
     */
    public function hosts(): array
    {
        return TrustedHosts::patterns();
    }

    /**
     * Host ajeno => 404 de texto plano, aquí mismo. Si se deja a Symfony (SuspiciousOperationException),
     * Laravel intenta pintar la vista 404 con el layout completo antes de pasar por el grupo `web`
     * ($errors sin definir, URLs con host vacío) y acaba en 500.
     */
    public function handle(Request $request, $next)
    {
        if ($this->shouldSpecifyTrustedHosts()) {
            $raw = (string) ($request->headers->get('HOST') ?: $request->server->get('SERVER_NAME', ''));
            $host = strtolower((string) preg_replace('/:\d+$/', '', trim($raw)));

            if (! TrustedHosts::isTrusted($host)) {
                return response('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
        }

        return parent::handle($request, $next);
    }

    /**
     * Por defecto (Laravel) se aplica fuera de local y de los tests.
     * APP_ENFORCE_TRUSTED_HOSTS=true|false lo fuerza en cualquier sentido.
     */
    protected function shouldSpecifyTrustedHosts()
    {
        $forced = config('app.enforce_trusted_hosts');

        return ($forced === null || $forced === '') ? parent::shouldSpecifyTrustedHosts() : (bool) $forced;
    }
}
