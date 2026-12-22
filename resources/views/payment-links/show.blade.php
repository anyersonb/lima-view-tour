@extends('layouts.app')

@php
    $reason = null;
    if (! $link) {
        $reason = 'not_found';
    } else {
        $link->checkAndExpire();
        if (in_array($link->status, ['paid', \App\Models\PaymentLink::BOOKING_DELETED], true)) {
            $reason = 'already_paid';
        } elseif ($beingVerified ?? false) {
            // Se mandó un cobro y Culqi no respondió: no se ofrece pagar hasta saber qué pasó.
            $reason = 'verifying';
        } elseif ($link->status === 'cancelled') {
            // De una reserva que aún debe: lo reemplazó otro link (cambió el importe), no "se anuló".
            $reason = $link->isBalance() && $link->booking?->hasPayableAmount() ? 'not_available' : 'cancelled';
        } elseif ($link->status === 'expired' || $link->isPastExpiry()) {
            $reason = 'expired';
        } elseif ($link->status !== 'pending') {
            $reason = 'not_available'; // reembolsado, rechazado...
        } elseif (! $link->balanceIsPayable()) {
            // Link de saldo cuya reserva ya se pagó por otra vía (o cambió el saldo): no se ofrece el pago.
            $reason = $link->booking?->payment_status === 'paid' ? 'already_paid' : 'not_available';
        }
    }
    $usable = $link && $reason === null;
    $pageTitle = $tour?->title ?? __('payment_links.generic_tour_name');
    // Un link de pago es un enlace privado compartido con un cliente
    // concreto: nunca debe indexarse ni aparecer en el sitemap (ver
    // routes/web.php y SitemapController, que no lo lista). $forceNoindex
    // lo lee el layout (resources/views/layouts/app.blade.php) para NO
    // imprimir a la vez su propio meta "index,follow" por defecto — antes
    // esta vista lo agregaba con su propio @push('head') y quedaban DOS
    // <meta name="robots"> conflictivos en el HTML (X-Robots-Tag va aparte,
    // como cabecera, en PaymentLinkController::show()).
    $forceNoindex = true;
    // El código de la URL es la credencial del link: el layout no carga GTM, GA4 ni Meta, y canonical y
    // og:url van sin él (mismo trato que /mi-reserva). El selector de idioma usa ?lang= en esta misma URL.
    $trackingPage = true;
    $trackingCanonical = url('/pagar');
    $noAnalytics = true;
    $langSwitcherAlternates = $link
        ? collect(['es', 'en', 'pt'])->mapWithKeys(fn ($l) => [$l => route('payment-links.show', ['code' => $link->code, 'lang' => $l])])->all()
        : null;
    // Locale del SDK de PayPal según el idioma resuelto del link.
    $paypalLocale = ['es' => 'es_PE', 'en' => 'en_US', 'pt' => 'pt_BR'][$locale] ?? 'en_US';
    // PayPal oculto por el admin (Ajustes > Pagos): ver PayPalService::offeredForLink().
    $paypalOffered = \App\Services\PayPalService::offeredForLink($link ?? null);
@endphp

@section('title', __('payment_links.page_title', ['tour' => $pageTitle]) . ' — ' . __('seo.site_name'))
@section('description', __('payment_links.meta_description'))

@section('content')

<section class="relative isolate text-white">
    <div class="absolute inset-0 -z-10">
        <img src="{{ $tour?->cover_url ?? asset('assets/banners/Rectangle 19215.jpg') }}"
             alt="" class="w-full h-full object-cover" loading="eager">
        <div class="absolute inset-0 bg-teal-900/70"></div>
    </div>
    <div class="container mx-auto px-5 lg:px-10 py-14 md:py-20 text-center">
        <h1 class="font-display text-3xl md:text-4xl lg:text-5xl leading-tight">
            {{ __('payment_links.page_heading') }}
        </h1>
        @if ($tour)
            <p class="mt-3 mx-auto max-w-xl text-sm md:text-base text-white/85">{{ $tour->title }}</p>
        @endif
    </div>
</section>

<section class="bg-cream-100 py-14 lg:py-20">
    <div class="container mx-auto px-5 lg:px-10 max-w-2xl">

        @if (! $usable)
            {{-- Link no disponible: sin botón de pago, mensaje claro. --}}
            <div class="bg-white rounded-2xl p-8 shadow-sm text-center">
                <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-orange-100 text-orange-500 mb-5">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </div>
                <h2 class="font-display text-2xl text-teal-800 mb-3">
                    @switch($reason)
                        @case('not_found') {{ __('payment_links.not_found_title') }} @break
                        @case('already_paid') {{ __('payment_links.already_paid_title') }} @break
                        @case('verifying') {{ __('payment_links.verifying_title') }} @break
                        @case('cancelled') {{ __('payment_links.cancelled_title') }} @break
                        @case('expired') {{ __('payment_links.expired_title') }} @break
                        @default {{ __('payment_links.not_available_title') }}
                    @endswitch
                </h2>
                <p class="text-teal-800/70 text-sm leading-relaxed">
                    @switch($reason)
                        @case('not_found') {{ __('payment_links.not_found') }} @break
                        @case('already_paid') {{ __('payment_links.already_paid') }} @break
                        @case('verifying') {{ __('payment_links.verifying') }} @break
                        @case('cancelled') {{ __('payment_links.cancelled') }} @break
                        @case('expired') {{ __('payment_links.expired') }} @break
                        @default {{ __('payment_links.not_available') }}
                    @endswitch
                </p>
                @if ($reason !== 'already_paid')
                    @php $waNumber = preg_replace('/\D/', '', (string) (\App\Models\Setting::get('whatsapp') ?: '51925886725')); @endphp
                    <a href="https://wa.me/{{ $waNumber }}?text={{ rawurlencode(__('checkout_ui.help_wa_text')) }}" target="_blank" rel="noopener noreferrer"
                       class="btn--primary mt-6 inline-block" data-wa-location="link-pago">WhatsApp</a>
                    <p class="mt-4"><a href="{{ route('home', ['locale' => $locale]) }}" class="text-sm text-teal-800 underline" style="display:inline-flex;align-items:center;min-height:44px">{{ __('ui.explore_tours') }}</a></p>
                @else
                    <a href="{{ route('home', ['locale' => $locale]) }}" class="btn--primary mt-6 inline-block">
                        {{ __('ui.explore_tours') }}
                    </a>
                @endif
            </div>
        @else
            <div class="bg-white rounded-2xl p-6 md:p-8 shadow-sm">
                <h2 class="font-display text-xl text-teal-800 mb-1">{{ $pageTitle }}</h2>
                {{-- M-1 (docs/payment-links/SECURITY.md): "note" es la nota
                     INTERNA del admin (PaymentLinkResource la etiqueta "Solo
                     visible en el panel — no se muestra al comprador") — no
                     se imprime nunca en esta vista pública. --}}

                <div class="grid gap-2 text-sm border-t border-teal-800/10 pt-4 mt-4">
                    <div class="flex justify-between">
                        <span class="text-teal-800/70">{{ __('ui.passengers') }}</span>
                        <b class="text-teal-800">{{ trans_choice('payment_links.adults_count', $link->adults, ['count' => $link->adults]) }}@if($link->children > 0), {{ trans_choice('payment_links.children_count', $link->children, ['count' => $link->children]) }}@endif</b>
                    </div>
                    @if ($link->travel_date)
                        <div class="flex justify-between">
                            <span class="text-teal-800/70">{{ __('checkout.travel_date') }}</span>
                            <b class="text-teal-800">{{ $link->travel_date->locale($locale)->translatedFormat('d M Y') }}</b>
                        </div>
                    @endif
                    @if ($link->travel_date && $link->booking)
                        <div class="flex justify-between">
                            <span class="text-teal-800/70">{{ __('checkout_ui.time_label') }}</span>
                            <b class="text-teal-800">{{ $link->booking->departureTimeLabel($locale) }}</b>
                        </div>
                    @endif
                </div>

                {{-- Reserva ya pagada que subió de precio: que quede claro que esto es solo la diferencia.
                     Con un adelanto, que esto es el saldo y no el total. --}}
                @php
                    $isDifference = $isBalance && $booking?->isPriceIncreaseDue();
                    $isDepositBalance = $isBalance && ! $isDifference && $booking?->payment_status === 'partial' && (float) $booking->amount_paid > 0;
                    // Reserva sin pagar a la que el operador le pidió solo un adelanto (22-dic).
                    $isDepositAsk = $isBalance && $booking?->payment_status === 'pending' && $booking->isDepositRequested();
                @endphp
                @if ($isDepositAsk)
                    <div class="mt-5 grid gap-2 text-sm" data-deposit-ask>
                        <div class="flex justify-between">
                            <span class="text-teal-800/70">{{ __('payment_links.deposit_total_label') }}</span>
                            <b class="text-teal-800">US${{ number_format($booking->pendingFullCents() / 100, 2) }}</b>
                        </div>
                    </div>
                @endif
                @if ($isDifference || $isDepositBalance)
                    <div class="mt-5 grid gap-2 text-sm">
                        <div class="flex justify-between">
                            <span class="text-teal-800/70">{{ __('payment_links.balance_paid_label') }}</span>
                            <b class="text-teal-800">US${{ number_format((float) $booking->amount_paid, 2) }}</b>
                        </div>
                    </div>
                @endif
                <div class="mt-5 bg-cream-100 rounded-xl p-4 flex items-center justify-between">
                    <span class="text-xs font-bold uppercase tracking-wide text-teal-800/70">{{ $isDifference ? __('payment_links.difference_due_label') : ($isDepositBalance ? __('payment_links.balance_due_label') : ($isDepositAsk ? __('payment_links.deposit_due_label') : __('checkout.total'))) }}</span>
                    <span class="font-price text-2xl text-teal-800">US${{ number_format((float) $link->amount, 2) }}</span>
                </div>
                @if ($isDepositAsk)
                    <p class="mt-2 text-xs text-teal-800/70">{{ __('payment_links.deposit_note', ['balance' => number_format(($booking->pendingFullCents() - $booking->payableCents()) / 100, 2)]) }}</p>
                @endif

                {{-- Datos del comprador: mínimos para poder crear la reserva y
                     enviar la confirmación. Igual que el checkout, se validan
                     en servidor en captureOrder() — esto es solo UX. --}}
                @if ($isBalance)
                {{-- Reserva existente: datos enmascarados (los completos no salen del servidor). --}}
                <div class="mt-6 grid gap-2 text-sm" data-masked-customer>
                    @foreach ([[__('checkout.customer_name'), $maskedCustomer['name'] ?? ''], [__('checkout.customer_email'), $maskedCustomer['email'] ?? ''], [__('payment_links.phone_label'), $maskedCustomer['phone'] ?? '']] as [$plLabel, $plValue])
                        @if ($plValue !== '')
                        <div class="flex justify-between gap-3">
                            <span class="text-teal-800/70">{{ $plLabel }}</span>
                            <b class="text-teal-800">{{ $plValue }}</b>
                        </div>
                        @endif
                    @endforeach
                    <p class="text-xs text-teal-800/70">{{ __('payment_links.booking_data_note') }}</p>
                </div>
                @endif
                @if (! $isBalance || blank($booking?->customer_email))
                <div class="mt-6 grid gap-4">
                    @unless ($isBalance)
                    <div>
                        <label for="pl-name" class="block text-xs font-bold uppercase tracking-wide text-teal-800/70 mb-1">
                            {{ __('checkout.customer_name') }} <span class="text-red-500">*</span>
                        </label>
                        <input type="text" id="pl-name" required maxlength="255"
                               value=""
                               class="w-full h-11 rounded-lg border border-teal-800/20 px-3 text-sm">
                    </div>
                    @endunless
                    <div>
                        <label for="pl-email" class="block text-xs font-bold uppercase tracking-wide text-teal-800/70 mb-1">
                            {{ __('checkout.customer_email') }} <span class="text-red-500">*</span>
                        </label>
                        <input type="email" id="pl-email" required maxlength="255"
                               value="{{ $isBalance ? '' : $link->customer_email }}"
                               class="w-full h-11 rounded-lg border border-teal-800/20 px-3 text-sm">
                    </div>
                    @unless ($isBalance)
                    <div>
                        <label for="pl-phone" class="block text-xs font-bold uppercase tracking-wide text-teal-800/70 mb-1">
                            {{ __('payment_links.phone_label') }}
                        </label>
                        <input type="tel" id="pl-phone" maxlength="20"
                               value="{{ $link->customer_phone }}"
                               class="w-full h-11 rounded-lg border border-teal-800/20 px-3 text-sm">
                    </div>
                    @endunless
                </div>
                @endif

                <p id="payment-link-msg" class="mt-4 text-sm text-red-600" style="display:none;" role="alert"></p>

                @if ($culqiEnabled ?? false)
                    {{-- Tarjeta (Culqi): mismo estilo que el checkout (public/css/checkout.css). --}}
                    <div class="co" style="background:transparent;min-height:0" id="pl-culqi-wrap">
                        <button type="button" class="co-sheet-cta" id="pl-culqi-btn" aria-live="polite">
                            <span id="pl-culqi-label">{{ __('checkout_culqi.pay_button', ['amount' => number_format((float) $link->amount, 2)]) }}</span>
                        </button>
                        <p class="co-sub" style="text-align:center">{{ __('checkout_ui.pl_card_sub') }}</p>
                        @if ($paypalOffered)
                        <p class="co-sub" style="text-align:center;margin:10px 0 0">{{ __('checkout_ui.pl_or_paypal') }}</p>
                        @endif
                    </div>
                @endif
                @if ($paypalOffered)
                <div id="paypal-buttons" class="mt-6"></div>
                @elseif (! ($culqiEnabled ?? false))
                <p class="mt-4 text-sm text-teal-800" data-no-method>{{ __('checkout_payment.no_method_available') }}</p>
                @endif
                <p class="mt-4 text-center text-[11px] text-teal-800/70">{{ __('payment_links.secure_payment') }}</p>
            </div>
        @endif
    </div>
</section>

@if ($usable)
@push('scripts')
@if ($culqiEnabled ?? false)
<link rel="stylesheet" href="{{ asset('css/checkout.css') }}?v=20261202a">
<script src="https://checkout.culqi.com/js/v4"></script>
{{-- Culqi3DS (https://docs.culqi.com/es/documentacion/culqi-3ds/v1/configuracion): autenticación 3DS + device id --}}
<script src="https://3ds.culqi.com" defer></script>
<script src="{{ asset('js/culqi-3ds.js') }}?v=20261217a" defer></script>
@endif
@if ($paypalOffered)
<script
    src="https://www.paypal.com/sdk/js?client-id={{ (\App\Models\Setting::get('paypal_client_id') ?: config('services.paypal.client_id')) }}&currency=USD&intent=capture&locale={{ $paypalLocale }}"
    data-namespace="paypal_sdk">
</script>
@endif
@php
    $plCreateUrl  = route('payment-links.paypal.create', ['code' => $link->code, 'lang' => $locale]);
    $plCaptureUrl = route('payment-links.paypal.capture', ['code' => $link->code, 'lang' => $locale]);
@endphp
<script>
(function () {
    'use strict';

    const createUrl = @json($plCreateUrl);
    const captureUrl = @json($plCaptureUrl);

    function showMsg(text, isInfo) {
        const el = document.getElementById('payment-link-msg');
        if (!el) return;
        el.textContent = text;
        el.classList.toggle('text-red-600', !isInfo);
        el.style.display = '';
    }

    // Importe que esta página muestra: el servidor solo lo COMPARA (cobra siempre el suyo).
    const shownAmountCents = {{ \App\Support\PaymentPlan::toCents($link->amount) }};

    // Respuestas tras las que volver a pulsar "pagar" podría cobrar dos veces (o el importe viejo).
    const STOP_CODES = ['payment_verifying', 'duplicate_charge', 'payment_captured_booking_pending', 'amount_changed'];
    let stopped = false;
    function stopPayment() {
        stopped = true;
        const btn = document.querySelector('.co-sheet-cta');
        if (btn) btn.disabled = true;
        const pp = document.getElementById('paypal-buttons');
        if (pp) pp.style.display = 'none';
    }

    // Reserva existente: la página no tiene los campos (usa los datos de la reserva) y no se mandan.
    function collectCustomer() {
        const out = {};
        const name = document.getElementById('pl-name');
        const email = document.getElementById('pl-email');
        const phone = document.getElementById('pl-phone');
        if (name) out.customer_name = name.value.trim();
        if (email) out.customer_email = email.value.trim();
        // Sin espacios, guiones ni paréntesis: el servidor acepta solo dígitos (con + opcional).
        if (phone) out.customer_phone = phone.value.replace(/[\s().-]/g, '');
        return out;
    }

    function validateCustomer() {
        const c = collectCustomer();
        if (c.customer_name === '' || c.customer_email === '') {
            showMsg(@json(__('ui.fix_errors')));
            return false;
        }
        return true;
    }

    async function ppCreateOrder() {
        if (!validateCustomer()) {
            return Promise.reject(new Error('validation_failed'));
        }
        const res = await fetch(createUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
            },
            body: JSON.stringify({ shown_amount_cents: shownAmountCents }),
        });
        const data = await res.json();
        if (!res.ok || !data.id) {
            if (data.code === 'amount_changed') { showMsg(data.message); stopPayment(); }
            throw new Error(data.error ?? @json(__('payment_links.js_create_failed')));
        }
        return data.id;
    }

    async function ppOnApprove(paypalData) {
        let data;
        try {
            const res = await fetch(captureUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ orderID: paypalData.orderID, ...collectCustomer() }),
            });
            data = await res.json();
        } catch (e) {
            showMsg(@json(__('payment_links.js_uncertain')));
            stopPayment();
            return;
        }

        if (data.success && data.redirect) {
            window.location.href = data.redirect;
            return;
        }

        if (STOP_CODES.includes(data.code)) {
            showMsg(data.message);
            stopPayment();
            return;
        }

        showMsg(data.error ?? data.message ?? @json(__('payment_links.js_capture_failed')));
    }

    function ppOnError(err) {
        if (stopped) return; // ya hay un mensaje más preciso en pantalla
        showMsg(@json(__('payment_links.js_paypal_error')));
        console.error('PayPal error:', err);
    }

    @if ($culqiEnabled ?? false)
    // Culqi Checkout v4: token (front) -> cargo (servidor). El monto lo fija el servidor (el del link).
    (function () {
        const btn = document.getElementById('pl-culqi-btn');
        const label = document.getElementById('pl-culqi-label');
        if (!btn) return;
        const original = label.textContent;
        const chargeUrl = @json($culqiChargeUrl);
        let busy = false;
        function setBusy(on) { busy = on; btn.disabled = on; label.textContent = on ? @json(__('checkout_culqi.processing')) : original; }

        btn.addEventListener('click', function () {
            if (busy || stopped) return;
            document.getElementById('payment-link-msg').style.display = 'none';
            if (!validateCustomer()) return;
            if (typeof window.Culqi === 'undefined') { showMsg(@json(__('checkout_culqi.script_failed'))); return; }
            Culqi.publicKey = @json($culqiPublicKey);
            Culqi.settings({ title: @json(__('checkout_culqi.checkout_title')), currency: 'USD', amount: {{ (int) round(((float) $link->amount) * 100) }} });
            Culqi.options({
                lang: @json($locale === 'en' ? 'en' : 'es'),
                installments: false,
                paymentMethods: { tarjeta: true, yape: false, bancaMovil: false, agente: false, billetera: false, cuotealo: false },
                style: { logo: @json(asset('assets/logos/logo-culqi.png')), bannerColor: '#06533e', buttonBackground: '#06533e', buttonTextColor: '#FFFFFF', priceColor: '#06533e' },
            });
            Culqi.open();
        });

        const charge3dsUrl = @json($culqiCharge3dsUrl);
        const reportUrl = @json($culqiClientErrorUrl);
        let tokenEmail = ''; // correo que el cliente escribió en la ventana de Culqi (si la página no lo trae)
        const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        const lib3ds = () => window.LVTCulqi3DS;
        function report(stage, err, attemptId) {
            lib3ds()?.report({ url: reportUrl, flow: 'link', stage: stage, code: err && err.code, message: err && err.message, attemptId: attemptId });
        }

        async function post(url, payload) {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                body: JSON.stringify(payload),
            });
            // 419: la sesión venció antes de llegar al cobro.
            if (res.status === 419) return { success: false, message: @json(__('checkout_culqi.session_expired')) };
            return await res.json();
        }

        async function charge(tokenId) {
            let data;
            try {
                // device_finger_print_id de Culqi3DS (null si no carga: se cobra igual, sin él).
                const deviceId = lib3ds() ? await lib3ds().device(@json($culqiPublicKey)) : null;
                data = await post(chargeUrl, { culqi_token: tokenId, shown_amount_cents: shownAmountCents, device_id: deviceId || undefined, ...collectCustomer() });
                if (data.code === '3ds_required') data = await threeDs(tokenId, data);
            } catch (e) {
                // Sin respuesta del servidor: el cobro pudo hacerse. Nunca "no se te ha cobrado".
                setBusy(false); showMsg(@json(__('payment_links.js_uncertain'))); stopPayment(); return;
            }
            if (data === null) return; // 3DS no completado: ya se mostró el aviso
            if (data.success && data.redirect) { window.location.href = data.redirect; return; }
            setBusy(false);
            if (STOP_CODES.includes(data.code)) { showMsg(data.message); stopPayment(); return; }
            // 422 de validación de Laravel: primer error de campo; si no, el mensaje del servidor.
            const firstError = data.errors ? Object.values(data.errors)[0]?.[0] : null;
            showMsg(firstError ?? data.message ?? data.error ?? @json(__('checkout_culqi.charge_failed')));
        }

        // El banco pide autenticar (3DS). El importe lo fija el servidor; el segundo envío referencia
        // el mismo intento y el mismo token. Devuelve la respuesta del 2.º envío, o null si no se completó.
        async function threeDs(tokenId, d) {
            if (!lib3ds()) { setBusy(false); showMsg(@json(__('checkout_culqi.three_ds_failed'))); return null; }
            showMsg(@json(__('checkout_culqi.three_ds_starting')), true);
            let p;
            try {
                p = await lib3ds().authenticate({ publicKey: @json($culqiPublicKey), tokenId: tokenId, amountCents: d.amount_cents, email: tokenEmail || collectCustomer().customer_email || '' });
            } catch (err) {
                const known = ['3ds_script', '3ds_closed', '3ds_timeout'];
                report(known.includes(err && err.code) ? err.code : '3ds_auth', err, d.attempt_id);
                setBusy(false); showMsg(@json(__('checkout_culqi.three_ds_failed'))); return null;
            }
            document.getElementById('payment-link-msg').style.display = 'none';
            return await post(charge3dsUrl, {
                culqi_token: tokenId, attempt_id: d.attempt_id,
                authentication_3DS: { eci: p.eci, xid: p.xid, cavv: p.cavv, protocolVersion: p.protocolVersion, directoryServerTransactionId: p.directoryServerTransactionId },
            });
        }

        window.culqi = function () {
            if (window.Culqi && Culqi.token) { const id = Culqi.token.id; tokenEmail = String(Culqi.token.email || ''); Culqi.close(); setBusy(true); charge(id); }
            else if (window.Culqi && Culqi.error) {
                report('token', { code: Culqi.error.code || Culqi.error.type, message: Culqi.error.user_message }, null);
                showMsg(@json(__('checkout_culqi.token_error')));
            }
        };
    })();
    @endif

    if (typeof paypal_sdk !== 'undefined') {
        paypal_sdk.Buttons({
            style: { layout: 'vertical', color: 'gold', shape: 'rect', label: 'pay' },
            createOrder: ppCreateOrder,
            onApprove: ppOnApprove,
            onError: ppOnError,
        }).render('#paypal-buttons');
    }
})();
</script>
@endpush
@endif

@endsection
