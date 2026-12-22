<?php

use App\Http\Controllers\BlogController;
use App\Http\Controllers\BookingTrackingController;
use App\Http\Middleware\TrackingPrivacyHeaders;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\Customer\AccountController;
use App\Http\Controllers\Customer\ForgotPasswordController;
use App\Http\Controllers\Customer\LoginController;
use App\Http\Controllers\Customer\LogoutController;
use App\Http\Controllers\Customer\RegisterController;
use App\Http\Controllers\Customer\ResetPasswordController;
use App\Http\Controllers\HomeApiController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaymentLinkController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TourController;
use App\Http\Controllers\WebhookController;
use App\Support\LocalizedPages;
use Illuminate\Support\Facades\Route;

// SEO automático
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('robots');
Route::get('/llms.txt', [SitemapController::class, 'llms'])->name('llms');

// Newsletter (sin locale)
Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])
    ->middleware('throttle:newsletter')
    ->name('newsletter.subscribe');

Route::get('/newsletter/confirm/{token}', [NewsletterController::class, 'confirm'])
    ->name('newsletter.confirm');

Route::get('/newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribe'])
    ->name('newsletter.unsubscribe');

// Redirección por idioma del navegador
Route::get('/', function () {
    $supported = config('app.supported_locales', ['es', 'en']);
    // Map pt-BR and pt-PT to our 'pt' locale
    $preferred = request()->getPreferredLanguage($supported);
    if (! $preferred) {
        $rawLang = substr(request()->server('HTTP_ACCEPT_LANGUAGE', ''), 0, 2);
        $preferred = ($rawLang === 'pt') ? 'pt' : config('app.locale');
    }
    $locale = $preferred;

    return redirect("/{$locale}");
});

Route::get('/mantenimiento', fn () => view('errors.maintenance'))->name('maintenance');

// ─────────────────────────────────────────────────────────────────────────────
// Links de pago — /pagar/{code}. Deliberadamente FUERA del grupo {locale}: un
// link de pago es un único enlace compartible (WhatsApp, correo, redes), no
// una página traducida por URL. El idioma se detecta del navegador dentro del
// propio PaymentLinkController (mismo criterio que la redirección de '/').
// noindex,nofollow (ver la vista) y fuera del sitemap — nunca contenido a
// indexar. 'throttle:checkout' reutiliza el mismo limitador que el checkout
// normal (5/min por IP): create/capture mueven dinero real.
// ─────────────────────────────────────────────────────────────────────────────
Route::get('/pagar/{code}', [PaymentLinkController::class, 'show'])
    ->middleware(['throttle:30,1', TrackingPrivacyHeaders::class])
    ->name('payment-links.show');
Route::post('/pagar/{code}/paypal/create', [PaymentLinkController::class, 'createOrder'])
    ->middleware('throttle:checkout')
    ->name('payment-links.paypal.create');
Route::post('/pagar/{code}/paypal/capture', [PaymentLinkController::class, 'captureOrder'])
    ->middleware('throttle:checkout')
    ->name('payment-links.paypal.capture');
// Errores de la ventana de Culqi / del 3DS reportados por el navegador (solo un registro de log).
Route::post('/culqi/client-error', \App\Http\Controllers\CulqiClientErrorController::class)
    ->middleware('throttle:culqi-client-error')
    ->name('culqi.client-error');
// Segundo envío del cobro de un link, tras la autenticación 3DS.
Route::post('/pagar/{code}/culqi/charge-3ds', [PaymentLinkController::class, 'culqiChargeThreeDs'])
    ->middleware('throttle:checkout-3ds')
    ->name('payment-links.culqi.charge-3ds');
// Saldo con tarjeta (Culqi): solo para links purpose=balance.
Route::post('/pagar/{code}/culqi/charge', [PaymentLinkController::class, 'culqiCharge'])
    ->middleware('throttle:card-charge')
    ->name('payment-links.culqi.charge');

Route::prefix('{locale}')
    ->where(['locale' => 'es|en|pt'])
    ->middleware('setlocale')
    ->group(function () {
        Route::get('/', [HomeController::class, 'index'])->name('home');

        Route::get('/tours', [TourController::class, 'index'])->name('tours.index');
        Route::get('/tours/categoria/{categoria}', [TourController::class, 'category'])
            ->where('categoria', 'lima|ica|cusco')
            ->name('tours.category');
        // Slug legacy (título renombrado antes del blindaje de slug) → 301 al slug vigente
        Route::get('/tours/detalle/tour-de-dia-completo-al-oasis-de-huacachina-con-buggie-privado-canam-islas-ballestas-en-paracas',
            fn (string $locale) => redirect("/{$locale}/tours/detalle/tour-privado-huacachina-islas-ballestas-atardecer-buggy-can-am", 301));
        Route::get('/tours/detalle/{slug}', [TourController::class, 'show'])->name('tours.show');
        Route::post('/tours/detalle/{slug}/resena', [TourController::class, 'storeReview'])
            ->middleware('throttle:6,1')
            ->name('tours.review.store');
        Route::get('/buscar', [TourController::class, 'search'])->name('tours.results');

        // ── JSON público de las ventanas del home TAL CUAL (21-nov) ─────────
        // Solo lectura, sin sesión ni cookies (respuesta cacheable pública) y
        // limitado por IP. Contrato: contrato-datos.md, "HOME TAL CUAL".
        Route::middleware('throttle:home-api')
            ->withoutMiddleware([
                \App\Http\Middleware\EncryptCookies::class,
                \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
                \Illuminate\Session\Middleware\StartSession::class,
                \Illuminate\View\Middleware\ShareErrorsFromSession::class,
                \App\Http\Middleware\VerifyCsrfToken::class,
            ])
            ->prefix('api')
            ->group(function () {
                Route::get('/tours/finder', [HomeApiController::class, 'finder'])->name('api.tours.finder');
                Route::get('/tours/{slug}/sheet', [HomeApiController::class, 'sheet'])->name('api.tours.sheet');
                Route::get('/reviews', [HomeApiController::class, 'reviews'])->name('api.reviews');
            });

        // Cart routes (Fase 2)
        Route::get('/carrito', [CartController::class, 'index'])->name('cart.index');
        // Sin throttle, cart.store no tenía tope de intentos por minuto —a
        // diferencia de cart.coupon y todo el checkout— y CartService::add()
        // no tenía tope de filas: 400 filas en una sesión dejaban un
        // `cart.items` de ~178 KB, copiado entero a `abandoned_carts.items`
        // en cada guardado de contacto.
        Route::post('/carrito/agregar', [CartController::class, 'store'])
            ->middleware('throttle:60,1')
            ->name('cart.store');
        Route::post('/carrito/cupon', [CartController::class, 'applyCoupon'])
            ->middleware('throttle:30,1')
            ->name('cart.coupon');
        Route::delete('/carrito/vaciar', [CartController::class, 'clear'])->name('cart.clear');
        // Resumen JSON del carrito (cajón de la ficha de tour).
        Route::get('/carrito/resumen', [CartController::class, 'summary'])->name('cart.summary');
        // Carrito abandonado: captura de contacto (AJAX) + link de recuperación
        Route::post('/carrito/guardar-contacto', [CartController::class, 'saveContact'])
            ->middleware('throttle:30,1')
            ->name('cart.contact');
        Route::get('/carrito/recuperar/{token}', [CartController::class, 'recover'])
            ->name('cart.recover');
        Route::patch('/carrito/{rowId}', [CartController::class, 'updateItem'])
            ->middleware('throttle:60,1')
            ->name('cart.update');
        // Mismo throttle que store/update, por simetría: sin él, cart.destroy
        // quedaba como la única mutación del carrito sin tope de intentos.
        Route::delete('/carrito/{rowId}', [CartController::class, 'destroy'])
            ->middleware('throttle:60,1')
            ->name('cart.destroy');

        // Legacy /checkout alias → redirect 301 to cart.index
        Route::get('/checkout', fn (string $locale) => redirect()->route('cart.index', ['locale' => $locale], 301))->name('checkout');

        // Checkout Phase 3 — payment flow
        Route::get('/checkout/pago', [CheckoutController::class, 'showPaymentForm'])->name('checkout.pay');
        Route::post('/checkout/procesar', [CheckoutController::class, 'processPayment'])
            ->middleware('throttle:checkout')
            ->name('checkout.process');
        Route::get('/checkout/gracias', [CheckoutController::class, 'thanks'])->name('checkout.thanks');
        // "Pagar ahora" de la página de gracias: redirige al link de pago de una reserva de ESTA sesión.
        Route::get('/checkout/pagar-reserva/{reference}', [CheckoutController::class, 'payBooking'])
            ->middleware(['throttle:30,1', TrackingPrivacyHeaders::class])
            ->name('checkout.pay-booking');
        // Resumen de pago en JSON (montos por modo 100%/50%/despues, metodos, GA4).
        Route::get('/checkout/resumen', [CheckoutController::class, 'summary'])->middleware('throttle:60,1')->name('checkout.summary');
        Route::post('/checkout/paypal/create', [CheckoutController::class, 'paypalCreateOrder'])
            ->middleware('throttle:checkout')
            ->name('checkout.paypal.create');
        Route::post('/checkout/paypal/capture', [CheckoutController::class, 'paypalCaptureOrder'])
            ->middleware('throttle:checkout')
            ->name('checkout.paypal.capture');
        // Culqi (tarjetas): token de Culqi Checkout v4 -> cargo -> reservas.
        Route::post('/checkout/culqi/charge', [CheckoutController::class, 'culqiCharge'])
            ->middleware('throttle:card-charge')
            ->name('checkout.culqi.charge');
        // Segundo envío tras la autenticación 3DS (mismo intento, mismo importe).
        Route::post('/checkout/culqi/charge-3ds', [CheckoutController::class, 'culqiChargeThreeDs'])
            ->middleware('throttle:checkout-3ds')
            ->name('checkout.culqi.charge-3ds');

        // ── Páginas institucionales con URL traducida por idioma ──────────
        // Slug por idioma en config/localized_pages.php (propuesta ESPASEO v3).
        // La ruta acepta el slug de los 3 idiomas para no romper enlaces ya
        // publicados; el middleware canonical.page emite el 301 al slug del
        // idioma activo y comparte los hreflang reales con el layout.
        // Son DOS rutas por página a propósito:
        //  · la del slug español conserva el nombre de ruta histórico, así
        //    cualquier route('about', ['locale' => x]) que quede en el código,
        //    en un correo o en un enlace viejo sigue generando una URL válida
        //    (y de ahí sale el 301). Con una sola ruta parametrizada eso
        //    reventaba: ->defaults() no alimenta la generación de URLs cuando
        //    el parámetro es obligatorio.
        //  · la parametrizada toma los slugs de los OTROS idiomas. Lleva un
        //    nombre de parámetro propio por página porque RouteCollection
        //    indexa por URI y varias rutas '/{pageSlug}' se sobrescriben entre
        //    ellas, dejando registrada solo la última.
        Route::get('/'.LocalizedPages::slugFor('contact', 'es'), [ContactController::class, 'show'])
            ->middleware('canonical.page')
            ->name('contact');
        Route::get('/{contactSlug}', [ContactController::class, 'show'])
            ->where('contactSlug', LocalizedPages::patternExcludingBase('contact'))
            ->middleware('canonical.page')
            ->name('contact.localized');
        Route::post('/contacto', [ContactController::class, 'submit'])
            ->middleware('throttle:contact')
            ->name('contact.submit');
        Route::get('/gracias', fn () => view('gracias'))->name('contact.thanks');

        // Página de reseñas/comentarios de clientes (Google + Tripadvisor + Web)
        Route::get('/'.LocalizedPages::slugFor('reviews', 'es'), [ReviewController::class, 'index'])
            ->middleware('canonical.page')
            ->name('reviews');
        Route::get('/{reviewsSlug}', [ReviewController::class, 'index'])
            ->where('reviewsSlug', LocalizedPages::patternExcludingBase('reviews'))
            ->middleware('canonical.page')
            ->name('reviews.localized');
        // Envío de reseña propia desde la página de reseñas (moderada antes de publicar)
        Route::post('/resenas/enviar', [ReviewController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('reviews.store');

        // Blog
        Route::get('/blog', [BlogController::class, 'index'])->name('blog.index');
        Route::get('/blog/{slug}', [BlogController::class, 'show'])->name('blog.show');

        // El closure se movió a PageController@about al traducir la URL: hacía
        // falta un handler nombrado para poder testearlo y para que el 301
        // canónico y los hreflang salgan del mismo lugar que los de las otras
        // páginas institucionales.
        Route::get('/'.LocalizedPages::slugFor('about', 'es'), [PageController::class, 'about'])
            ->middleware('canonical.page')
            ->name('about');
        Route::get('/{aboutSlug}', [PageController::class, 'about'])
            ->where('aboutSlug', LocalizedPages::patternExcludingBase('about'))
            ->middleware('canonical.page')
            ->name('about.localized');

        // Legal pages
        Route::get('/'.LocalizedPages::slugFor('legal.terms', 'es'), [PageController::class, 'terms'])
            ->middleware('canonical.page')
            ->name('legal.terms');
        Route::get('/{termsSlug}', [PageController::class, 'terms'])
            ->where('termsSlug', LocalizedPages::patternExcludingBase('legal.terms'))
            ->middleware('canonical.page')
            ->name('legal.terms.localized');
        Route::get('/'.LocalizedPages::slugFor('legal.privacy', 'es'), [PageController::class, 'privacy'])
            ->middleware('canonical.page')
            ->name('legal.privacy');
        Route::get('/{privacySlug}', [PageController::class, 'privacy'])
            ->where('privacySlug', LocalizedPages::patternExcludingBase('legal.privacy'))
            ->middleware('canonical.page')
            ->name('legal.privacy.localized');

        // Política de cambios y devoluciones + Libro de Reclamaciones virtual
        // (exigencias Culqi / INDECOPI). Mismo patrón de slug por idioma.
        Route::get('/'.LocalizedPages::slugFor('legal.refund', 'es'), [PageController::class, 'refund'])
            ->middleware('canonical.page')
            ->name('legal.refund');
        Route::get('/{refundSlug}', [PageController::class, 'refund'])
            ->where('refundSlug', LocalizedPages::patternExcludingBase('legal.refund'))
            ->middleware('canonical.page')
            ->name('legal.refund.localized');

        Route::get('/'.LocalizedPages::slugFor('complaints', 'es'), [ComplaintController::class, 'show'])
            ->middleware('canonical.page')
            ->name('complaints');
        Route::get('/{complaintsSlug}', [ComplaintController::class, 'show'])
            ->where('complaintsSlug', LocalizedPages::patternExcludingBase('complaints'))
            ->middleware('canonical.page')
            ->name('complaints.localized');
        Route::post('/libro-de-reclamaciones/registrar', [ComplaintController::class, 'submit'])
            ->middleware('throttle:6,1')
            ->name('complaints.submit');

        // ── Venta cruzada: baja del correo de tours recomendados (enlace firmado, 22-dic-2026) ──
        Route::get('/recomendaciones/baja/{booking}', [\App\Http\Controllers\CrossSellUnsubscribeController::class, 'show'])
            ->whereNumber('booking')->middleware(['signed', 'throttle:30,1'])->name('cross-sell.unsubscribe');
        Route::post('/recomendaciones/baja/{booking}', [\App\Http\Controllers\CrossSellUnsubscribeController::class, 'confirm'])
            ->whereNumber('booking')->middleware(['signed', 'throttle:30,1'])->name('cross-sell.unsubscribe.confirm');

        // ── Seguimiento de la compra (27-nov-2026) ──────────────────────────
        // Sin login: la URL con token (48 car. aleatorios, en BD, rotable) es la credencial.
        // noindex + no-store + no-referrer (TrackingPrivacyHeaders). Las rutas fijas (recuperar)
        // van ANTES de {token}. Token inválido => 404 genérico idéntico. Nunca id ni referencia como credencial.
        Route::middleware(TrackingPrivacyHeaders::class)->group(function () {
            Route::get('/mi-reserva/recuperar', [BookingTrackingController::class, 'recoverForm'])
                ->middleware('throttle:tracking-recover-form') // propio (pentest F5): ver páginas de seguimiento no lo bloquea
                ->name('tracking.recover');
            Route::post('/mi-reserva/recuperar', [BookingTrackingController::class, 'recover'])
                ->middleware('throttle:tracking-recover')
                ->name('tracking.recover.send');
            Route::get('/mi-reserva/{token}', [BookingTrackingController::class, 'show'])
                ->middleware('throttle:tracking-show')
                ->name('tracking.show');
            Route::post('/mi-reserva/{token}/recojo/{reference}', [BookingTrackingController::class, 'pickup'])
                ->where('reference', '[A-Za-z0-9\-]{4,32}')
                ->middleware('throttle:tracking-pickup')
                ->name('tracking.pickup');
            Route::get('/mi-reserva/{token}/calendario/{reference}', [BookingTrackingController::class, 'ics'])
                ->where('reference', '[A-Za-z0-9\-]{4,32}')
                ->middleware('throttle:tracking-ics')
                ->name('tracking.ics');
        });

        // ── Customer portal (Fase 1) ──────────────────────────────────────
        Route::get('/ingresar', [LoginController::class, 'showForm'])->name('customer.login');
        Route::post('/ingresar', [LoginController::class, 'login'])
            ->middleware('throttle:5,1')
            ->name('customer.login.post');

        Route::get('/registro', [RegisterController::class, 'showForm'])->name('customer.register');
        Route::post('/registro', [RegisterController::class, 'register'])
            ->middleware('throttle:10,1')
            ->name('customer.register.post');

        Route::post('/salir', [LogoutController::class, 'logout'])
            ->name('customer.logout');

        Route::get('/recuperar', [ForgotPasswordController::class, 'showForm'])->name('customer.password.request');
        Route::post('/recuperar', [ForgotPasswordController::class, 'sendResetLink'])
            ->middleware('throttle:5,1')
            ->name('customer.password.email');

        // Pentest F3: la URL lleva token de restablecimiento + correo -> mismas cabeceras que el seguimiento
        // (noindex, no-store, no-referrer). La vista además marca $trackingPage (sin GTM/Pixel, GA anonimizado).
        Route::get('/recuperar/{token}', [ResetPasswordController::class, 'showForm'])
            ->middleware(TrackingPrivacyHeaders::class)
            ->name('customer.password.reset');
        Route::post('/recuperar/reset', [ResetPasswordController::class, 'reset'])
            ->middleware(['throttle:5,1', TrackingPrivacyHeaders::class])
            ->name('customer.password.update');

        // Protected customer routes
        Route::middleware('auth:customer')->group(function () {
            Route::get('/mi-cuenta', [AccountController::class, 'dashboard'])->name('customer.account');
            Route::patch('/mi-cuenta/perfil', [AccountController::class, 'updateProfile'])->name('customer.profile.update');
        });
    });

// Culqi Webhook — outside locale group, CSRF exempt
Route::post('/webhooks/culqi', [WebhookController::class, 'culqi'])
    ->middleware('throttle:culqi-webhook')
    ->name('webhooks.culqi')
    ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);

// PayPal Webhook — outside locale group, CSRF exempt (webhooks/* also
// excluded globally in App\Http\Middleware\VerifyCsrfToken::$except, kept
// explicit here too for parity with the Culqi route above). M-4: throttled
// — sin autenticación previa, cada POST (headers inventados incluidos)
// dispara una llamada saliente nuestra a la API de PayPal.
Route::post('/webhooks/paypal', [WebhookController::class, 'paypal'])
    ->middleware('throttle:paypal-webhook')
    ->name('webhooks.paypal')
    ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);

// ─────────────────────────────────────────────────────────────────────────────
// Legacy → locale (2026-07-26).
// La estructura anterior no llevaba prefijo de idioma (/nosotros, /tours,
// /tours/detalle/city-tour-cusco). Al migrar a /es|/en|/pt esas 30 URLs
// quedaron en 404 aunque su gemelo sigue publicado, y Google las conserva
// indexadas: el usuario aterriza en un 404 y se pierde el posicionamiento.
//
// Cualquier path SIN locale que tenga ruta equivalente bajo el locale por
// defecto se redirige con 301. Lo que no tiene equivalente sigue siendo 404
// legítimo — no inventamos destinos.
//
// De paso arregla las cadenas /limaprogramacion/<path-sin-locale> → 301 → 404
// que dejó el .htaccess del 2026-07-02.
//
// IMPORTANTE: Route::fallback() debe quedar SIEMPRE al final del archivo.
// ─────────────────────────────────────────────────────────────────────────────
Route::fallback(function (\Illuminate\Http\Request $request) {
    // Solo navegación. Un POST perdido no se redirige: se cae con 404.
    abort_unless($request->isMethodSafe(), 404);

    $path = trim($request->path(), '/');
    abort_if($path === '', 404);

    $legacy = config('legacy_redirects');
    $key = strtolower($path);
    $qs = $request->getQueryString() ? '?'.$request->getQueryString() : '';

    // ── Era WordPress/WooCommerce (mapa en config/legacy_redirects.php) ──

    // 1. Producto descontinuado o basura declarada → 410 Gone.
    abort_if(in_array($key, $legacy['gone'], true), 410);

    // 2. Mapa explícito URL vieja → equivalente vivo. Va ANTES del corte por
    //    locale porque incluye claves 'en/...' de la estructura inglesa vieja.
    if (isset($legacy['map'][$key])) {
        return redirect()->to($legacy['map'][$key].$qs, 301);
    }

    // 3. Restos de WordPress: feeds, wp-content, wp-admin, xmlrpc. Se borró
    //    el CMS entero, no van a volver.
    abort_if(str_ends_with($key, '/feed'), 410);
    abort_if((bool) preg_match('#^(wp-content|wp-admin|wp-includes|wp-json|wp-login\.php|xmlrpc\.php)(/|$)#', $key), 410);

    // 4. Fichas de WooCommerce: /product/<slug>. El slug se conservó al migrar,
    //    así que si el tour sigue publicado se redirige; si no, se fue.
    if (str_starts_with($key, 'product/')) {
        $slug = explode('/', $key)[1] ?? '';
        $exists = $slug !== '' && \App\Models\Tour::published()->where('slug', $slug)->exists();
        abort_unless($exists, 410);

        return redirect()->to('/'.config('app.locale', 'es').'/tours/detalle/'.$slug.$qs, 301);
    }

    // 5. WordPress también publicaba tours y posts como slug suelto en la raíz
    //    (/laguna-humantay/, /conoce-machu-picchu-si-no-tienes-entrada/).
    //    Regla genérica: si el slug coincide con contenido publicado, va a su
    //    ficha actual. Cubre lo que no esté en el mapa explícito.
    if (! str_contains($key, '/')) {
        $default = config('app.locale', 'es');

        if (\App\Models\Tour::published()->where('slug', $key)->exists()) {
            return redirect()->to("/{$default}/tours/detalle/{$key}".$qs, 301);
        }

        if (\App\Models\BlogPost::published()->where('slug', $key)->exists()) {
            return redirect()->to("/{$default}/blog/{$key}".$qs, 301);
        }
    }

    $segments = explode('/', $path);

    // Ya viene localizado → el 404 es real, no un problema de estructura.
    abort_if(in_array($segments[0], ['es', 'en', 'pt'], true), 404);

    // Prefijos técnicos y ficheros: nunca se mandan a una vista pública.
    $excluded = ['admin', 'api', 'livewire', 'storage', 'webhooks', 'newsletter', '_diag', 'build', 'vendor', 'up'];
    abort_if(in_array($segments[0], $excluded, true), 404);
    abort_if(pathinfo($path, PATHINFO_EXTENSION) !== '', 404);

    $locale = config('app.locale', 'es');
    $candidate = "/{$locale}/{$path}";

    // ¿Existe realmente esa ruta? Se excluye el propio fallback del cotejo,
    // porque si no matchearía cualquier cosa y redirigiríamos 301 a otro 404.
    $probe = \Illuminate\Http\Request::create($candidate, 'GET');
    $exists = collect(Route::getRoutes()->getRoutes())
        ->contains(fn ($route) => ! $route->isFallback && $route->matches($probe));

    abort_unless($exists, 404);

    return redirect()->to(
        $candidate.($request->getQueryString() ? '?'.$request->getQueryString() : ''),
        301
    );
});
