@php
    $locale = app()->getLocale();
    $altLocale = $locale === 'es' ? 'en' : 'es';
    $pathWithoutLocale = ltrim(preg_replace('#^/?(es|en|pt)(/|$)#', '', request()->path()), '/');
    // Views whose URL segment is a per-locale TRANSLATED slug (tours/detalle,
    // blog) cannot assume "same path, different locale prefix" — that would
    // point hreflang/canonical at URLs that may not exist. Those views define
    // $localizedAlternates = ['es' => url, 'en' => url, 'pt' => url] with the
    // real per-locale slug BEFORE @extends (Blade appends the parent render
    // at the end of the compiled template, so it sees variables set anywhere
    // in the child). Every other view keeps the old same-path assumption,
    // which is correct for them because their path segments are fixed
    // Spanish words (/nosotros, /contacto…), not a translatable slug column.
    $localizedAlternates = $localizedAlternates ?? null;
    $settings = $siteSettings ?? [];

    $siteName = $settings['site_name'] ?? __('seo.site_name');
    $defaultTitle = $settings['seo_default_title'] ?? __('seo.default_title');
    $defaultDescription = $settings['seo_default_description'] ?? __('seo.default_description');
    $defaultOgImage = $settings['seo_og_image'] ?? null;

    $title = trim($__env->yieldContent('title'));
    $description = trim($__env->yieldContent('description'));
    if ($title === '') { $title = $defaultTitle; }
    if ($description === '') { $description = $defaultDescription; }

    $ogImage = trim($__env->yieldContent('og_image'));
    if ($ogImage === '') {
        // Ajustes > SEO "OG Image por defecto": la sube Filament al disco "public" (seo/xxx.webp), servido en /storage/.
        // ImagePath::url resuelve eso y también los valores sembrados bajo public/ ("assets/...") y URLs absolutas.
        $ogImage = \App\Support\ImagePath::url(is_array($defaultOgImage) ? (string) (array_values($defaultOgImage)[0] ?? '') : (string) $defaultOgImage)
            ?: asset('assets/banners/banner-hero.jpg');
    }

    $gaId = $settings['seo_google_analytics_id'] ?? null;
    $gtmId = $settings['seo_gtm_id'] ?? null;
    $fbPixel = $settings['seo_facebook_pixel'] ?? null;
    $googleVerify = $settings['seo_google_site_verification'] ?? null;
    $bingVerify = $settings['seo_bing_site_verification'] ?? null;

    // Páginas con un secreto en la URL ($trackingPage: seguimiento /mi-reserva/{token}, restablecimiento
    // /recuperar/{token}?email=). $trackingPath es la ruta pública SIN el secreto: se usa en canonical,
    // og:url y como page_path anonimizado de GA; no se emiten hreflang (pentest 28-nov-2026, F3/F8).
    $trackingPage = $trackingPage ?? false;
    $trackingPath = $trackingPath ?? '/mi-reserva';
    $trackingCanonical = $trackingPage ? ($trackingCanonical ?? url('/'.$locale.$trackingPath)) : null;
    // Páginas de pago por link (/pagar/{code}): además, ni siquiera GA4.
    $noAnalytics = $noAnalytics ?? false;

@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="ltr" class="no-js">
<head>
    <meta charset="UTF-8">
    <script>document.documentElement.classList.remove('no-js');document.documentElement.classList.add('js');</script>
    <script>(function(d){var h=d.documentElement,m=function(e){h.setAttribute("data-input",e.type==="keydown"?"key":"pointer")};d.addEventListener("pointerdown",m,true);d.addEventListener("keydown",m,true);})(document);</script>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    {{-- Evita el "flash" de elementos Alpine (menú/drawer) antes de inicializar --}}
    <style>[x-cloak]{display:none!important}</style>

    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    {{-- $forceNoindex: variable opcional que una vista puede definir ANTES
         de @extends (ver payment-links/show.blade.php) para pedir noindex
         sin que el layout imprima TAMBIÉN su meta "index,follow" por
         defecto — antes, una vista que quería noindex la agregaba con su
         propio @push('head'), y esta etiqueta de acá se imprimía IGUAL,
         dejando DOS <meta name="robots"> conflictivos en el HTML. --}}
    @if (env('NOINDEX', false) || ($forceNoindex ?? false))
        <meta name="robots" content="{{ ($noindexFollow ?? false) && ! env('NOINDEX', false) ? 'noindex,follow' : 'noindex,nofollow' }}">
    @else
        <meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1">
    @endif
    <meta name="theme-color" content="#153f32">
    <meta name="author" content="{{ $siteName }}">
    @isset($settings['seo_default_keywords'])
        <meta name="keywords" content="{{ $settings['seo_default_keywords'] }}">
    @endisset
    @if ($googleVerify)
        <meta name="google-site-verification" content="{{ $googleVerify }}">
    @endif
    @if ($bingVerify)
        <meta name="msvalidate.01" content="{{ $bingVerify }}">
    @endif

    <link rel="canonical" href="{{ $trackingCanonical ?? url()->current() }}">
    @if ($trackingPage)
        {{-- Sin hreflang: llevarían el token/correo de la URL actual (F8). --}}
    @elseif ($localizedAlternates)
        {{-- 2026-09-24: $localizedAlternates puede traer solo un subconjunto
             de idiomas (blog: una nota sin traducir a EN/PT no debe listarse
             en hreflang). Antes eran 3 líneas fijas asumiendo que las 3 claves
             siempre existían — sigue siendo así para tours/páginas, que
             siguen mandando las 3. x-default cae a 'es', que siempre está
             presente (obligatorio en todo el sitio). --}}
        @foreach ($localizedAlternates as $hreflangLocale => $hreflangHref)
            <link rel="alternate" hreflang="{{ $hreflangLocale }}" href="{{ $hreflangHref }}">
        @endforeach
        <link rel="alternate" hreflang="x-default" href="{{ $localizedAlternates['es'] ?? reset($localizedAlternates) }}">
    @else
        <link rel="alternate" hreflang="es"      href="{{ url('/es/' . $pathWithoutLocale) }}">
        <link rel="alternate" hreflang="en"      href="{{ url('/en/' . $pathWithoutLocale) }}">
        <link rel="alternate" hreflang="pt"      href="{{ url('/pt/' . $pathWithoutLocale) }}">
        <link rel="alternate" hreflang="x-default" href="{{ url('/es/' . $pathWithoutLocale) }}">
    @endif

    {{-- GEO meta tags (solo si hay coordenadas configuradas) --}}
    @php
        $geoRegionCode = $settings['geo_region_code'] ?? 'PE-LIM';
        $geoPlacename  = ($settings['geo_city'] ?? 'Lima') . ', ' . ($settings['geo_country'] ?? 'PE');
        $geoLat        = $settings['geo_latitude']  ?? null;
        $geoLong       = $settings['geo_longitude'] ?? null;
    @endphp
    <meta name="geo.region"    content="{{ $geoRegionCode }}">
    <meta name="geo.placename" content="{{ $geoPlacename }}">
    @if ($geoLat && $geoLong)
        <meta name="geo.position" content="{{ $geoLat }};{{ $geoLong }}">
        <meta name="ICBM"         content="{{ $geoLat }}, {{ $geoLong }}">
    @endif

    <meta property="og:type" content="website">
    @php
        $ogLocaleMap = ['es' => 'es_PE', 'en' => 'en_US', 'pt' => 'pt_BR'];
        $ogLocale    = $ogLocaleMap[$locale] ?? 'es_PE';
    @endphp
    <meta property="og:locale" content="{{ $ogLocale }}">
    @foreach ($ogLocaleMap as $l => $ol)
        @if ($l !== $locale)
            <meta property="og:locale:alternate" content="{{ $ol }}">
        @endif
    @endforeach
    <meta property="og:site_name" content="{{ $siteName }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <meta property="og:url" content="{{ $trackingCanonical ?? url()->current() }}">
    <meta property="og:image" content="{{ $ogImage }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">

    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    <meta name="twitter:image" content="{{ $ogImage }}">

    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    <link rel="manifest" href="{{ asset('site.webmanifest') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    {{-- Fuentes (display=swap) sin bloquear el render: la hoja se aplica al cargar; sin JS, el <noscript> la carga normal. --}}
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hedvig+Letters+Serif:opsz@12..24&family=Instrument+Serif:ital@0;1&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hedvig+Letters+Serif:opsz@12..24&family=Instrument+Serif:ital@0;1&display=swap"></noscript>

    @php
        // Configuración → SEO → "Schema global del sitio". Vacío por defecto:
        // solo imprime si el equipo SEO lo carga a mano.
        // Lote B (2026-08-31): se apagó el Organization/WebSite automático
        // que emitía <x-jsonld /> (components/jsonld.blade.php, ahora
        // borrado). Con este campo vacío, ninguna página imprime JSON-LD
        // global — todo el marcado lo carga el equipo SEO a mano.
        $globalSchemaJsonLd = \App\Models\Setting::getLocalized('schema_jsonld_global');
    @endphp
    @if ($globalSchemaJsonLd)
        <x-schema-raw :json="$globalSchemaJsonLd" :strip-types="($stripFaqSchema ?? false) ? ['FAQPage'] : []" />
    @endif
    @stack('schema')

    {{--
        =====================================================================
        CONVERSION EVENTS HELPER — window.lvtTrack(name, params, meta)
        =====================================================================
        Single entry point used across the site (ficha, carrito, checkout,
        gracias, WhatsApp links) to fire a conversion/engagement event in the
        two required channels:
          (a) gtag('event', name, params) — direct GA4 hit, only if GTM/GA4
              already loaded window.gtag.
          (b) dataLayer.push({event: name, ecommerce: {...}}) — for GTM
              triggers. Ecommerce events (params.items present) push
              {ecommerce: null} first, per GA4's documented pattern to clear
              any previous ecommerce object before pushing a new one.
        (c) fbq('track', meta.fb, ...) — Meta Pixel equivalent, only for the
            events that have one (ViewContent, AddToCart, InitiateCheckout,
            Purchase, Lead) and only if fbq is already loaded.

        No-op safe: if gtag/dataLayer/fbq never load (e.g. the site owner
        left the GTM/Pixel Setting fields empty), this never throws — it
        simply sends nothing. Never call GTM/GA4/Pixel loading logic from
        here; this only feeds tags that are already on the page.
    --}}
    <script>
        window.dataLayer = window.dataLayer || [];
        window.lvtTrack = function (name, params, meta) {
            params = params || {};
            meta = meta || {};

            try {
                if (typeof window.gtag === 'function') {
                    window.gtag('event', name, params);
                }
            } catch (e) {}

            try {
                if (params.items) {
                    // Clear any previous ecommerce object before pushing a new one.
                    window.dataLayer.push({ ecommerce: null });
                    window.dataLayer.push({ event: name, ecommerce: params });
                } else {
                    window.dataLayer.push(Object.assign({ event: name }, params));
                }
            } catch (e) {}

            try {
                if (meta.fb && typeof window.fbq === 'function') {
                    window.fbq('track', meta.fb, meta.fbParams || params);
                }
            } catch (e) {}
        };
    </script>

    {{--
        =====================================================================
        ANALYTICS — Google Consent Mode v2 (granted) + GA4 / GTM / Meta Pixel
        =====================================================================
        Decision del dueno (2026-10-26): no hay banner de cookies. Toda la
        medicion carga siempre; solo depende de que el ID exista en Settings.
          1. consent default = granted (lo primero que corre, antes de gtag/GTM).
          2. gtag/GA4 directo.
          3. GTM (contenedor ajeno: arrastra Clarity y Hotjar).
          4. Meta Pixel.
        La politica de privacidad (legal.privacy_s4_body) declara estas herramientas.
        =====================================================================
    --}}
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('consent', 'default', {
            ad_storage:         'granted',
            ad_user_data:       'granted',
            ad_personalization: 'granted',
            analytics_storage:  'granted'
        });
    </script>

    @if ($gaId && ! $noAnalytics)
        <script async src="https://www.googletagmanager.com/gtag/js?id={{ $gaId }}"></script>
        <script>
            gtag('js', new Date());
            {{-- Seguimiento con token ($trackingPage): GA recibe una ruta anonimizada, nunca el token. --}}
            gtag('config', '{{ $gaId }}', { anonymize_ip: true @if ($trackingPage), page_path: '{{ $trackingPath }}/*', page_location: location.origin + '{{ $trackingPath }}/*' @endif });
        </script>
    @endif

    @if ($gtmId && ! ($trackingPage ?? false))
        <script>
            (function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','{{ $gtmId }}');
        </script>
    @endif

    @if ($fbPixel && ! ($trackingPage ?? false))
        <script>
            !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
            fbq('init', '{{ $fbPixel }}');
            fbq('track', 'PageView');
        </script>
    @endif

    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
    @stack('head')
    {{-- CRO móvil 18-nov-2026: CSS plano SIN build (no depende de recompilar Vite). Va DESPUÉS de Vite y de los
         <style> de cada vista para ganar por orden de cascada. Subir ?v= en cada cambio. --}}
    <link rel="stylesheet" href="{{ asset('css/cro-fixes.css') }}?v=20261204b">
    <link rel="stylesheet" href="{{ asset('css/redesign.css') }}?v=20261210a">
</head>
<body class="bg-white @yield('body_class')">
    {{-- Sin <noscript> de GTM: el iframe no aporta medicion util (los eventos dependen de JS). --}}

    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:top-4 focus:left-4 focus:z-[60] focus:bg-orange-500 focus:text-white focus:px-4 focus:py-2 focus:rounded-lg">
        {{ __('nav.skip_to_content') }}
    </a>

    {{-- 2026-09-24: $langSwitcherAlternates (blog/show.blade.php) reasigna el
         selector de idioma del header a las URLs reales por idioma (o al
         listado del blog cuando la nota no está traducida) en vez de asumir
         "mismo path, distinto prefijo" — ver x-lang-switcher. Páginas que no
         la definan (todas menos la ficha de blog) mantienen el comportamiento
         de siempre. --}}
    {{-- $minimalChrome: pantallas de pago (checkout, gracias) llevan su propia barra mínima: sin header/footer/WhatsApp flotante. --}}
    @unless ($minimalChrome ?? false)
    <x-header :variant="trim($__env->yieldContent('header_variant')) ?: 'solid'"
              :alternates="$langSwitcherAlternates ?? null" />
    @endunless

    <main id="main" role="main">
        @yield('content')
    </main>

    @unless ($minimalChrome ?? false)
    <x-footer />
    @endunless

    {{-- Botón flotante WhatsApp — posición inline (funciona sin rebuild de Tailwind).
         Mensaje precargado contextual (?text= urlencoded) por idioma: ficha de tour → nombre + URL; resto → genérico + URL.
         Tamaño/posición vía variables CSS (--wa-*) que cro-fixes.css ajusta en móvil (48px, sobre las barras fijas). --}}
    @unless (($minimalChrome ?? false) || request()->is('pagar/*') || ($trackingPage ?? false))
    @php
        $waNumber = \App\Models\Setting::get('whatsapp') ?: '51925886725';
        $waTourName = (isset($tour) && is_object($tour)) ? trim((string) ($tour->title ?? '')) : '';
        $waText = ($waTourName !== '' && request()->routeIs('tours.show'))
            ? __('cro.wa_tour', ['tour' => $waTourName, 'url' => url()->current()])
            : __('cro.wa_generic', ['url' => url()->current()]);
        $waHref = 'https://wa.me/' . $waNumber . '?text=' . rawurlencode($waText);
    @endphp
    <a href="{{ $waHref }}"
       target="_blank"
       rel="noopener noreferrer"
       aria-label="WhatsApp"
       class="lvt-wa{{ request()->routeIs('home') ? ' lvt-wa--late' : '' }}"
       data-wa-location="flotante"
       data-ga-cta="whatsapp" data-ga-location="whatsapp"
       style="position:fixed;bottom:calc(var(--wa-bottom,24px) + var(--sticky-bar-h, 0px));right:var(--wa-right,20px);z-index:9000;width:var(--wa-size,56px);height:var(--wa-size,56px);border-radius:9999px;background-color:#25D366;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 20px rgba(0,0,0,0.3);transition:transform .2s ease, opacity .2s ease;color:#fff;text-decoration:none;"
       onmouseover="this.style.transform='scale(1.1)'"
       onmouseout="this.style.transform='scale(1)'">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <path d="M.057 24l1.687-6.163a11.867 11.867 0 01-1.587-5.946C.16 5.335 5.495 0 12.05 0a11.817 11.817 0 018.413 3.488 11.824 11.824 0 013.48 8.414c-.003 6.557-5.338 11.892-11.893 11.892a11.9 11.9 0 01-5.688-1.448L.057 24zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884a9.86 9.86 0 001.51 5.26l-.999 3.648 3.978-1.045zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.148-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372-.272.297-1.04 1.017-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.872.118.571-.085 1.758-.719 2.006-1.413.247-.694.247-1.289.173-1.413z"/>
        </svg>
    </a>
    @endunless

    {{--
        whatsapp_click — delegated on document so it also catches links added
        later by other views/components (ficha, contacto, footer) without
        needing their own listener. ubicacion comes from data-wa-location on
        the link; today only the floating button above sets it — any new
        wa.me/api.whatsapp.com link should add its own
        data-wa-location="ficha|contacto|footer" for correct attribution.
    --}}
    @php
        // Contexto para whatsapp_click: slug de la ficha (solo en tours.show) e idioma de la página.
        $waTour = request()->routeIs('tours.show') ? (string) request()->route('slug') : '';
    @endphp
    <script>
        var lvtWaContext = { tour: @json($waTour), idioma: @json(app()->getLocale()) };
        document.addEventListener('click', function (e) {
            var link = e.target.closest && e.target.closest('a[href]');
            if (!link || typeof window.lvtTrack !== 'function') return;
            var href = link.getAttribute('href') || '';

            if (/wa\.me|api\.whatsapp\.com/.test(href)) {
                var waParams = {
                    ubicacion: link.dataset.waLocation || 'flotante',
                    idioma: lvtWaContext.idioma,
                };
                if (lvtWaContext.tour) waParams.tour = lvtWaContext.tour;
                window.lvtTrack('whatsapp_click', waParams, { fb: null });
                return;
            }

            var name = null;
            if (/^tel:/i.test(href)) name = 'phone_click';
            else if (/^mailto:/i.test(href)) name = 'email_click';
            else if (/(^|\/\/)maps\.google\.[a-z.]+|google\.[a-z.]+\/maps|goo\.gl\/maps|maps\.app\.goo\.gl/i.test(href)) name = 'maps_click';
            if (!name) return;

            var ubicacion = link.dataset.trackLocation;
            if (!ubicacion) {
                var holder = link.closest('[data-track-location]');
                if (holder) ubicacion = holder.dataset.trackLocation;
            }
            if (!ubicacion) {
                if (link.closest('header')) ubicacion = 'header';
                else if (link.closest('footer')) ubicacion = 'footer';
                else if (link.closest('#main')) {
                    ubicacion = /contact|contacto|contato/i.test(location.pathname) ? 'contacto'
                        : /\/(tours?|tour)\//i.test(location.pathname) ? 'ficha' : 'contenido';
                } else ubicacion = 'otro';
            }
            window.lvtTrack(name, { ubicacion: ubicacion }, { fb: null });
        }, true);
    </script>

    <script>
        // WhatsApp flotante: no tapa lo que el usuario escribe ni los datos del primer pantallazo de la home (móvil/tablet).
        (function () {
            var wa = document.querySelector('.lvt-wa');
            if (!wa) return;
            var late = wa.classList.contains('lvt-wa--late');
            var typing = false;
            var mq = window.matchMedia('(max-width: 1023px)');
            function sync() {
                wa.classList.toggle('is-away', typing || (late && mq.matches && window.scrollY < 480));
            }
            document.addEventListener('focusin', function (e) { typing = mq.matches && /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName); sync(); });
            document.addEventListener('focusout', function () { typing = false; sync(); });
            window.addEventListener('scroll', sync, { passive: true });
            window.addEventListener('resize', sync);
            sync();
        })();
    </script>

    {{-- view_cart: la página del carrito (checkout.blade.php) no se toca; el payload sale de aquí. --}}
    @if (request()->routeIs('cart.index'))
        @php
            $gaCartItems = app(\App\Services\CartService::class)->items()->map(fn ($it) => [
                'item_id' => (string) ($it['tour_id'] ?? ''),
                'item_name' => (string) ($it['title_snapshot'] ?? ''),
                'price' => (float) ($it['unit_price'] ?? 0),
                'quantity' => (int) ($it['adults'] ?? 0) + (int) ($it['children'] ?? 0),
            ])->values();
            $gaCartTotal = 0.0;
            foreach ($gaCartItems as $gaIt) { $gaCartTotal += $gaIt['price'] * $gaIt['quantity']; }
            $gaCartPayload = ['currency' => 'USD', 'value' => round($gaCartTotal, 2), 'items' => $gaCartItems];
        @endphp
        @if ($gaCartItems->isNotEmpty())
            <script type="application/json" id="lvt-ga-cart">{!! json_encode($gaCartPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
        @endif
    @endif

    {{-- Eventos GA4 por delegación (select_item, cta_click, faq_open, view_cart, social_proof_view). Atributos data-ga-*. --}}
    <script src="{{ asset('js/ga4-events.js') }}?v=20261118" defer></script>

    @stack('scripts')
</body>
</html>
