<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('contact', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });

        RateLimiter::for('newsletter', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        RateLimiter::for('filament-login', function (Request $request) {
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perMinute(10)->by($request->input('email').$request->ip()),
            ];
        });

        // JSON de las ventanas del home (sheet/finder/reviews): solo lectura, 60/min por IP.
        RateLimiter::for('home-api', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        // Seguimiento: "Perdí mi enlace" (referencia + correo). 5/min por IP; además hay tope por correo en el controlador.
        RateLimiter::for('tracking-recover', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Seguimiento: limitadores NOMBRADOS. Con throttle:N,M (numérico) todas las rutas comparten el mismo contador por IP,
        // y 6 vistas de la página bloqueaban el guardado del recojo (429) y el login.
        RateLimiter::for('tracking-show', fn (Request $request) => Limit::perMinute(30)->by('tk-show|'.$request->ip()));
        RateLimiter::for('tracking-pickup', fn (Request $request) => Limit::perMinute(5)->by('tk-pickup|'.$request->ip()));
        RateLimiter::for('tracking-recover-form', fn (Request $request) => Limit::perMinute(30)->by('tk-recover-form|'.$request->ip()));
        RateLimiter::for('tracking-ics', fn (Request $request) => Limit::perMinute(30)->by('tk-ics|'.$request->ip()));

        RateLimiter::for('checkout', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip())->response(self::tooManyPayments());
        });

        // Cobro con tarjeta: además del límite por IP, uno por link y otro por sesión. Con solo la IP, cambiar
        // de red daba intentos infinitos para probar tarjetas. El reintento normal de un cliente no llega a 10.
        RateLimiter::for('card-charge', fn (Request $request) => array_map(fn (Limit $l) => $l->response(self::tooManyPayments()), array_filter([
            Limit::perMinute(5)->by('card-ip|'.$request->ip()),
            $request->route('code') ? Limit::perHour(10)->by('card-link|'.$request->route('code')) : null,
            $request->hasSession() ? Limit::perHour(15)->by('card-session|'.$request->session()->getId()) : null,
        ])));

        // Segundo envío del cobro con 3DS: aparte de 'checkout' para que un cobro con 3DS (2 envíos) no gaste el cupo de reintentos.
        RateLimiter::for('checkout-3ds', fn (Request $request) => Limit::perMinute(5)->by('3ds|'.$request->ip())->response(self::tooManyPayments()));
        RateLimiter::for('culqi-client-error', fn (Request $request) => Limit::perMinute(10)->by('cce|'.$request->ip()));

        // M-4 (docs/payment-links/SECURITY.md): el webhook de PayPal no
        // exige autenticación previa (la firma se valida DESPUÉS de leer el
        // body, y esa validación en sí misma llama a la API de PayPal con
        // nuestras credenciales) — sin límite, un atacante puede amplificar
        // tráfico contra nuestra cuenta de PayPal con solo mandar POSTs con
        // headers inventados.
        RateLimiter::for('paypal-webhook', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        // Cada notificación de Culqi válida genera una consulta nuestra a su API.
        RateLimiter::for('culqi-webhook', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /** El navegador muestra este mensaje tal cual: sin esto el cliente veía "Too Many Attempts." en inglés. */
    private static function tooManyPayments(): \Closure
    {
        return function (Request $request, array $headers) {
            $supported = config('app.supported_locales', ['es', 'en', 'pt']);
            $locale = collect([$request->query('lang'), $request->route('locale'), $request->getPreferredLanguage($supported)])
                ->first(fn ($l) => is_string($l) && in_array($l, $supported, true)) ?? 'es';
            $message = __('checkout_culqi.too_many_attempts', [], $locale);

            return $request->expectsJson()
                ? response()->json(['success' => false, 'code' => 'too_many_attempts', 'message' => $message], 429, $headers)
                : response($message, 429, $headers);
        };
    }
}
