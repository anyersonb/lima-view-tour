@extends('layouts.app')

{{--
    CARRITO / CHECKOUT FINAL (25-nov-2026) — tal cual la maqueta Final_final_carrito aprobada por el cliente.
    Estilos: public/css/checkout-final.css (prefijo .cf-). Lógica: public/js/checkout-final.js.
    Header/footer del sitio normales (layouts.app). Decisión del cliente: SOLO pago del 100 % con tarjeta
    (Culqi); PayPal solo si el admin lo tiene encendido (Ajustes → Pagos). Cupón y modos 50 % / "pagar
    después" ya no se ofrecen en la web (el backend de saldos y links de pago sigue intacto).
    Los montos salen SIEMPRE del servidor (CheckoutPayment / CartService); el JS solo pinta y envía el modo.
--}}

@php
    // El layout imprime UN solo <meta robots> noindex (ver layouts/app.blade.php).
    $forceNoindex = true;
    $locale = app()->getLocale();

    $usd = fn ($n) => 'US$' . number_format((float) $n, 2, '.', ',');
    $dmy = function (?string $iso): string {
        if (! $iso || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return '—';
        }

        return $m[3] . '/' . $m[2] . '/' . $m[1];
    };

    $methods = $checkout['methods'];
    $hasGateway = (bool) ($methods['culqi'] || $methods['paypal']);
    $defaultMethod = $methods['culqi'] ? 'culqi' : ($methods['paypal'] ? 'paypal' : null);
    $waNumber = preg_replace('/\D/', '', (string) (\App\Models\Setting::get('whatsapp') ?: '51925886725'));

    // Idioma del tour preseleccionado: el del sitio si es es/en; si no, español.
    $defaultLang = $locale === 'en' ? 'en' : 'es';

    // Tarjetas del carrito con los números ya resueltos (precio antes / ahorro / %).
    $cards = $items->map(function ($it) {
        $pax = (int) $it['adults'] + (int) ($it['children'] ?? 0);
        $current = (float) $it['subtotal'];
        $before = (float) ($it['price_before'] ?? 0);
        $unit = (float) $it['unit_price'];
        $extrasAmt = (float) ($it['extras_total'] ?? 0);
        // El precio antes de oferta solo aplica al tour; los extras no tienen precio anterior.
        $old = ($before > $unit && $unit > 0) ? round($before * $pax + $extrasAmt, 2) : $current;
        $save = max(0, round($old - $current, 2));
        $hasOwnTime = ! empty($it['available_slots']['slots'] ?? []);

        return $it + [
            'pax' => $pax,
            'current' => $current,
            'old' => $old,
            'save' => $save,
            'pct' => ($old > 0 && $save > 0) ? (int) round($save / $old * 100) : 0,
            'time_label' => $hasOwnTime ? ($it['departure_label'] ?? null) : null,
        ];
    })->values();

    $totalOld = (float) $cards->sum('old');
    $totalSave = max(0, round($totalOld - (float) $total, 2));
    $totalPct = ($totalOld > 0 && $totalSave > 0) ? (int) round($totalSave / $totalOld * 100) : 0;
    $paxTotal = (int) $cards->sum('pax');
    $samePax = $cards->count() > 1 && $cards->every(fn ($c) => $c['pax'] === $cards->first()['pax']);
    $expWord = fn (int $n) => $n === 1 ? __('checkout_ui.cf_exp_one') : __('checkout_ui.cf_exp_many');
    $travWord = fn (int $n) => $n === 1 ? __('checkout_ui.cf_trav_one') : __('checkout_ui.cf_trav_many');
    $totalMeta = $samePax
        ? $cards->count() . ' ' . $expWord($cards->count()) . ' · ' . $cards->first()['pax'] . ' ' . $travWord($cards->first()['pax'])
        : $cards->count() . ' ' . $expWord($cards->count()) . ' · ' . $paxTotal . ' ' . $travWord($paxTotal) . ' ' . __('checkout_ui.cf_in_total');
    $fmtShort = fn ($n) => str_replace('.00', '', $usd($n));

    $recommended = $cartPage['recommended'] ?? collect();
    $details = $cartPage['details'] ?? [];
    $legalTexts = $cartPage['legal'] ?? [];

    $legal = [
        'terms' => \App\Support\LocalizedPages::url('legal.terms', $locale),
        'privacy' => \App\Support\LocalizedPages::url('legal.privacy', $locale),
        'refund' => $checkoutInfo['refund_policy_url'] ?? \App\Support\LocalizedPages::url('legal.refund', $locale),
        'complaints' => \App\Support\LocalizedPages::url('complaints', $locale),
    ];

    $factIcon = [
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    ];
    $svgFact = fn (string $k) => '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $factIcon[$k] . '</svg>';
    $placeholderImg = asset('assets/banners/Rectangle 19210.jpg');
@endphp

@section('title', __('checkout_ui.cf_title_seo') . ' — ' . __('seo.site_name'))
@section('description', __('checkout_ui.cf_lead'))
@section('body_class', 'lvt-page-checkout lvt-page-checkout-final')

@push('head')
<link rel="stylesheet" href="{{ asset('css/checkout-final.css') }}?v=20261204b">
@endpush

@section('content')
<div class="cf-page" id="cf-page">
<div class="cf-site">
<div class="cf-checkout">
    <h1 class="cf-headline">{{ __('checkout_ui.cf_h1') }}</h1>
    <p class="cf-lead">{{ __('checkout_ui.cf_lead') }}</p>

    {{-- Avisos del servidor (fechas vencidas, redirecciones de processPayment, validación) --}}
    @if (session('success'))<div class="cf-flash cf-flash--ok" role="status">{{ session('success') }}</div>@endif
    @if (session('error'))<div class="cf-flash cf-flash--error" role="alert">{{ session('error') }}</div>@endif
    @if ($errors->any())
        <div class="cf-flash cf-flash--error" role="alert">
            <strong>{{ __('ui.fix_errors') }}</strong>
            <ul>@foreach ($errors->all() as $msg)<li>{{ $msg }}</li>@endforeach</ul>
        </div>
    @endif

    {{-- Pago capturado con reserva pendiente / revisión manual. Persistente (PaymentLock). --}}
    <div id="cf-review" class="cf-review" role="alert" aria-live="assertive" @unless ($paymentLock ?? null) hidden @endunless>
        <b>{{ __('ui.payment_review_title') }}</b>
        <p id="cf-review-msg">{{ $paymentLock['message'] ?? '' }}</p>
        <span>{{ __('ui.payment_review_reference_label') }}</span><br>
        <code id="cf-review-ref">{{ $paymentLock['reference'] ?? '' }}</code>
        <button type="button" id="cf-review-copy">{{ __('ui.payment_review_copy') }}</button>
    </div>

    <div class="cf-layout">

        @if ($cards->isEmpty())
        {{-- ── Carrito vacío (estado de la maqueta, con recomendados reales) ── --}}
        <section class="cf-panel cf-cart-panel cf-cart-empty" id="cf-cart">
            <div class="cf-empty-cart-copy">
                <h2 id="cf-empty-title" tabindex="-1">{{ __('checkout_ui.cf_empty_title') }}</h2>
                <p>{{ __('checkout_ui.cf_empty_desc') }}</p>
            </div>
            @if ($recommended->isNotEmpty())
                <h3 class="cf-empty-recommendation-title">{{ __('checkout_ui.cf_rec_title') }}</h3>
                <div class="cf-recommendations cf-empty-recommendations">
                    @foreach ($recommended as $rt)
                        @include('checkout.partials.recommendation', ['rt' => $rt])
                    @endforeach
                </div>
            @endif
            <a class="cf-browse-tours" href="{{ route('tours.index', ['locale' => $locale]) }}">{{ __('checkout_ui.cf_view_all') }}</a>
        </section>
        @else

        {{-- ── 01 Tus experiencias ── --}}
        <section class="cf-panel cf-cart-panel" id="cf-cart" aria-labelledby="cf-h-cart">
            <div class="cf-panel-head">
                <h2 class="cf-section-title" id="cf-h-cart"><span class="cf-number">01</span> {{ __('checkout_ui.cf_sec1') }}</h2>
                <span class="cf-count">{{ $cards->count() === 1 ? __('checkout_ui.cf_count_one') : __('checkout_ui.cf_count_many', ['count' => $cards->count()]) }}</span>
            </div>
            <p class="cf-panel-intro">{{ __('checkout_ui.cf_sec1_intro') }}</p>
            <div id="cf-tour-list">
                @foreach ($cards as $i => $c)
                    @php $imgSrc = \App\Support\ImagePath::url($c['cover_image'] ?? null) ?: $placeholderImg; @endphp
                    <article class="cf-tour-item" data-row-id="{{ $c['row_id'] }}">
                        <div class="cf-tour-media">
                            <img class="cf-tour-photo" src="{{ $imgSrc }}" alt="{{ __('checkout_ui.cf_photo_alt', ['tour' => $c['title_snapshot']]) }}" width="66" height="66" @if ($i > 0) loading="lazy" @endif decoding="async">
                            <button class="cf-edit" data-cf-edit="{{ $c['row_id'] }}" type="button" aria-label="{{ __('checkout_ui.cf_edit_aria', ['tour' => $c['title_snapshot']]) }}">✎ {{ __('checkout_ui.cf_edit') }}</button>
                        </div>
                        <div class="cf-tour-body">
                            <h3 class="cf-tour-name">{{ $c['title_snapshot'] }}</h3>
                            <div class="cf-reservation-facts">
                                <span class="cf-reservation-fact"><i>{!! $svgFact('calendar') !!}</i><span><em>{{ __('checkout_ui.cf_fact_date') }}</em> <b>{{ $dmy($c['travel_date'] ?? null) }}</b></span></span>
                                <span class="cf-reservation-fact"><i>{!! $svgFact('users') !!}</i><span><em>{{ __('checkout_ui.cf_fact_pax') }}</em> <b>{{ $c['pax'] }}</b></span></span>
                                <span class="cf-reservation-fact"><i>{!! $svgFact('clock') !!}</i><span><em>{{ __('checkout_ui.cf_fact_start') }}</em> <b>{{ $c['time_label'] ?: __('checkout_ui.cf_time_tbc') }}</b></span></span>
                            </div>
                            @if (! empty($c['extras']))
                                <ul class="cf-tour-extras" aria-label="{{ __('extras.title') }}">
                                    @foreach ($c['extras'] as $x)
                                        <li class="cf-tour-extras__item"><span>+ {{ $x['name'] }} <small>({{ $x['quantity'] }} × {{ $usd($x['unit_price']) }} {{ __('extras.unit.'.$x['unit']) }})</small>@if (! empty($x['details']['direction']))<small> · {{ __('extras.direction.'.$x['details']['direction']) }} · {{ $x['details']['date'] ?? '' }} {{ $x['details']['time'] ?? '' }}</small>@endif@if (! empty($x['details']['note']))<small> · @if (! empty($x['details']['note_label'])){{ $x['details']['note_label'] }}: @endif{{ $x['details']['note'] }}</small>@endif</span> <b>{{ $usd($x['total']) }}</b></li>
                                    @endforeach
                                </ul>
                            @endif
                            <button class="cf-tour-extra" data-cf-details="{{ $c['row_id'] }}" type="button"><span class="cf-tx">{{ __('checkout_ui.cf_details') }}</span><svg class="cf-chev" viewBox="0 0 12 12" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4.5 6 7.5 9 4.5"/></svg></button>
                        </div>
                        <div class="cf-price-side">
                            @if ($c['save'] > 0)
                                <div class="cf-old-row"><span class="cf-old-price">{{ $usd($c['old']) }}</span><span class="cf-discount-pill">−{{ $c['pct'] }}%</span></div>
                                <div class="cf-save-line"><span class="cf-tag" aria-hidden="true">◆</span> {{ __('checkout_ui.cf_save', ['amount' => $usd($c['save'])]) }}</div>
                            @endif
                            <strong class="cf-final-price">{{ $usd($c['current']) }}</strong>
                            @if ($c['pax'] > 1)<span class="cf-per-person">{{ __('checkout_ui.cf_per_person', ['amount' => $usd($c['unit_price'])]) }}</span>@endif
                            <button class="cf-remove-tour" data-cf-remove="{{ $c['row_id'] }}" type="button" aria-label="{{ __('checkout_ui.cf_remove_aria', ['tour' => $c['title_snapshot']]) }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m3 0-1 13H7L6 7m4 4v5m4-5v5"/></svg>{{ __('checkout_ui.cf_remove') }}</button>
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="cf-total-card">
                <div class="cf-total-left"><div class="cf-total-icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="14" width="22" height="12" rx="2" fill="#f3e2bf"/><rect x="7" y="10.5" width="20" height="11" rx="2" fill="#f7ead0"/><rect x="9" y="7" width="20" height="11" rx="2" fill="#fffaf0"/><circle cx="19" cy="12.5" r="2.6"/><path d="M12 10v5m14-5v5"/><path d="M4 4.5v3m-1.5-1.5h3M29 23v2.6M27.7 24.3h2.6" stroke-width="1.4"/></svg></div><div><strong>{{ __('checkout_ui.cf_total_title') }}</strong><small>@foreach (explode(' · ', $totalMeta) as $k => $part)@if ($k)<span class="cf-sep"> · </span>@endif<span class="cf-nw">{{ $part }}</span>@endforeach</small></div></div>
                <div class="cf-total-right">
                    <div class="cf-total-save">{{ $totalSave > 0 ? '◆ ' . __('checkout_ui.cf_total_save', ['amount' => $fmtShort($totalSave), 'pct' => $totalPct]) : __('checkout_ui.cf_no_discount') }}</div>
                    <strong class="cf-total-number">{{ $usd($total) }}</strong>
                </div>
            </div>
            <button class="cf-inline-action" id="cf-add-tour" type="button">＋ {{ __('checkout_ui.cf_add_tour') }}</button>
        </section>

        {{-- ── 02 Tus datos y pago ── --}}
        <form id="cf-form" class="cf-form-wrap" method="POST" action="{{ route('checkout.process', ['locale' => $locale]) }}" novalidate>
            @csrf
            <section class="cf-panel" id="cf-datos" aria-labelledby="cf-h-datos">
                <div class="cf-panel-head"><h2 class="cf-section-title" id="cf-h-datos"><span class="cf-number">02</span> {{ __('checkout_ui.cf_sec2') }}</h2><span style="font-size:10px;color:#76897b">{{ __('checkout_ui.cf_only_essential') }}</span></div>
                <div class="cf-fields" data-clarity-mask="true" data-hj-suppress>
                    <div class="cf-field">
                        <label for="cf-fullname">{{ __('checkout_ui.cf_name') }}</label>
                        <input id="cf-fullname" name="customer_name" autocomplete="name" placeholder="{{ __('checkout_ui.cf_name_ph') }}" value="{{ old('customer_name') }}" required data-hj-suppress>
                        <div class="cf-field-err" id="cf-error-fullname" role="alert">{{ __('checkout_ui.cf_name_invalid') }}</div>
                    </div>
                    <div class="cf-field">
                        <label for="cf-phone">{{ __('checkout_ui.cf_phone') }}</label>
                        <div class="cf-phone-combo">
                            <x-phone-country-select id="cf-country" />
                            <input type="tel" inputmode="tel" autocomplete="tel-national" id="cf-phone" placeholder="{{ __('checkout_ui.cf_phone_ph') }}" maxlength="15" required data-hj-suppress>
                        </div>
                        <div class="cf-field-err" id="cf-error-phone" role="alert">{{ __('checkout_ui.cf_phone_invalid') }}</div>
                    </div>
                    <div class="cf-field">
                        <label id="cf-lang-label">{{ __('checkout_ui.cf_lang') }}</label>
                        <div class="cf-langs" role="group" aria-labelledby="cf-lang-label">
                            <button type="button" class="cf-lang" data-cf-lang="es" aria-pressed="{{ $defaultLang === 'es' ? 'true' : 'false' }}">{{ __('checkout_ui.cf_lang_es') }}</button>
                            <button type="button" class="cf-lang" data-cf-lang="en" aria-pressed="{{ $defaultLang === 'en' ? 'true' : 'false' }}">{{ __('checkout_ui.cf_lang_en') }}</button>
                        </div>
                        <div class="cf-field-err" id="cf-error-language" role="alert">{{ __('checkout_ui.cf_lang_invalid') }}</div>
                    </div>
                    @if ($cartHasPickup ?? true)
                    <fieldset class="cf-field cf-pickup" aria-describedby="cf-pickup-help cf-error-hotel">
                        <legend>{{ __('checkout_ui.cf_pickup') }}</legend>
                        <div>
                            <label for="cf-hotel">{{ __('checkout_ui.cf_hotel') }}</label>
                            <input id="cf-hotel" name="pickup_point" maxlength="100" placeholder="{{ __('checkout_ui.cf_hotel_ph') }}" value="{{ old('pickup_point') }}" aria-describedby="cf-hotel-help cf-error-hotel" autocomplete="off" required data-hj-suppress>
                            <p class="cf-field-help" id="cf-hotel-help">{{ __('checkout_ui.cf_hotel_help') }}</p>
                        </div>
                        <label class="cf-pickup-option">
                            <input type="checkbox" id="cf-pickup-later" name="pickup_pending" value="1" aria-labelledby="cf-pickup-later-title" aria-describedby="cf-pickup-later-description cf-pickup-help">
                            <span>
                                <strong id="cf-pickup-later-title">{{ __('checkout_ui.cf_pickup_later') }}</strong>
                                <span id="cf-pickup-later-description">{{ __('checkout_ui.cf_pickup_later_desc') }}</span>
                                <span class="cf-pickup-option-action cf-pickup-select" aria-hidden="true">{{ __('checkout_ui.cf_pickup_select') }}</span>
                                <span class="cf-pickup-option-action cf-pickup-selected" aria-hidden="true">{{ __('checkout_ui.cf_pickup_pending') }}</span>
                            </span>
                        </label>
                        <p class="cf-field-help" id="cf-pickup-help">{{ __('checkout_ui.cf_pickup_help') }}</p>
                        <div class="cf-field-err" id="cf-error-hotel" role="alert" aria-live="polite">{{ __('checkout_ui.cf_pickup_invalid') }}</div>
                    </fieldset>
                    @endif
                    <div class="cf-field">
                        <label for="cf-email">{{ __('checkout_ui.cf_email') }}</label>
                        <input type="email" name="customer_email" autocomplete="email" id="cf-email" placeholder="{{ __('checkout_ui.cf_email_ph') }}" value="{{ old('customer_email') }}" required data-hj-suppress>
                        <div class="cf-data-purpose">{{ __('checkout_ui.cf_email_purpose') }}</div>
                        <div class="cf-field-err" id="cf-error-email" role="alert">{{ __('checkout_ui.cf_email_invalid') }}</div>
                    </div>
                </div>

                <section id="cf-pago" class="cf-payment-inline" aria-labelledby="cf-h-pago">
                    <div class="cf-payment-top">
                        <h3 id="cf-h-pago">{{ __('checkout_ui.cf_pay_title') }}</h3>
                        <ul id="cf-breakdown" aria-label="{{ __('checkout_ui.cf_pay_title') }}">
                            @foreach ($cards as $c)
                                <li><div>{{ $c['title_snapshot'] }}@if ($c['pax'] > 1) <small>× {{ $c['pax'] }}</small>@endif</div><b>{{ $usd($c['current']) }}</b></li>
                            @endforeach
                        </ul>
                        <div class="cf-payment-total"><span>{{ __('checkout_ui.cf_pay_total') }}</span><strong>{{ $usd($total) }}</strong></div>
                        <div class="cf-payment-due"><span id="cf-due-label">{{ __('checkout_ui.cf_pay_today') }}</span><strong id="cf-summary-today" aria-live="polite">{{ $usd($checkout['modes']['full']['due']) }}</strong></div>
                        <div class="cf-payment-due cf-payment-balance" id="cf-balance-row" hidden><span>{{ __('checkout_ui.cf_pay_balance') }}</span><strong id="cf-summary-balance" aria-live="polite"></strong></div>
                    </div>

                    {{-- Modalidad de pago (decisión cliente 30-nov): 100% / 50% / pagar después, tal cual la maqueta.
                         Salida en < 48 h => solo 100% (lo decide el servidor: $checkout['allowed_modes']). Montos del servidor. --}}
                    @php
                        $allowedModes = $checkout['allowed_modes'];
                        $modeLabels = [
                            'full' => ['title' => __('checkout_ui.cf_paymode_full'), 'desc' => __('checkout_ui.cf_paymode_full_desc')],
                            'deposit' => ['title' => __('checkout_ui.cf_paymode_deposit'), 'desc' => __('checkout_ui.cf_paymode_pending', ['amount' => $usd($checkout['modes']['deposit']['balance'])])],
                            'later' => ['title' => __('checkout_ui.cf_paymode_later'), 'desc' => __('checkout_ui.cf_paymode_pending', ['amount' => $usd($checkout['modes']['later']['balance'])])],
                        ];
                        $showFullOnlyNotice = $checkout['full_only'] && ! \App\Support\PaymentPlan::onlyFull();
                    @endphp
                    <fieldset class="cf-paymode" id="cf-paymode">
                        <legend class="cf-paymode-title" id="cf-paymode-title">{{ count($allowedModes) > 1 ? __('checkout_ui.cf_paymode_title') : __('checkout_ui.cf_paymode_title_single') }}</legend>
                        @foreach ($allowedModes as $mode)
                            {{-- Una sola modalidad permitida (salida < 48 h o interruptor de emergencia): fila informativa, sin radio. --}}
                            <label class="cf-paymode-option">
                                @if (count($allowedModes) > 1)
                                <input type="radio" name="payment_mode" value="{{ $mode }}" @checked($mode === $checkout['default_mode'])>
                                @else
                                {{-- Modalidad única (salida < 48 h o interruptor): radio fijo SIN name, no se envía. --}}
                                <input type="radio" value="{{ $mode }}" checked disabled tabindex="-1" aria-hidden="true">
                                @endif
                                <span class="cf-paymode-dot" aria-hidden="true"></span>
                                <span><strong>{{ $modeLabels[$mode]['title'] }}</strong>@if ($mode === 'full' && count($allowedModes) > 1) <span class="cf-paymode-badge">{{ __('checkout_ui.cf_paymode_recommended') }}</span>@endif<small>{{ $modeLabels[$mode]['desc'] }}</small></span>
                                <span class="cf-paymode-amount"><strong>{{ $usd($checkout['modes'][$mode]['due']) }}</strong><small>{{ __('checkout_ui.cf_paymode_today') }}</small></span>
                            </label>
                        @endforeach
                        @if ($showFullOnlyNotice)
                            <p class="cf-paymode-notice" id="cf-paymode-notice" data-full-only-notice>{{ $checkout['full_only_notice'] }}</p>
                        @endif
                    </fieldset>
                    @if ($hasGateway)
                    <fieldset class="cf-payment-methods" id="cf-methods" @if (! ($methods['culqi'] && $methods['paypal'])) hidden @endif>
                        <legend>{{ __('checkout_ui.cf_pay_method') }}</legend>
                        @if ($methods['culqi'])
                        <label class="cf-payment-method">
                            <input type="radio" name="pay_method" value="culqi" @checked($defaultMethod === 'culqi')>
                            <span class="cf-method-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18m-14 5h4"/></svg></span>
                            <span>{{ __('checkout_ui.cf_method_card') }}</span>
                        </label>
                        @endif
                        @if ($methods['paypal'])
                        <label class="cf-payment-method">
                            <input type="radio" name="pay_method" value="paypal" @checked($defaultMethod === 'paypal')>
                            <span class="cf-method-icon cf-method-icon--paypal" aria-hidden="true">P</span>
                            <span>{{ __('checkout_ui.cf_method_paypal') }}</span>
                        </label>
                        @endif
                    </fieldset>

                    <div class="cf-terms-wrap">
                        <label class="cf-terms">
                            <input type="checkbox" name="accept_terms" value="1" id="cf-terms" required>
                            <span>{{ __('checkout_ui.cf_terms_a') }} <button type="button" class="cf-linkbtn" id="cf-terms-link">{{ __('checkout_ui.cf_terms_link') }}</button>.</span>
                        </label>
                        <div class="cf-field-err" id="cf-error-terms" role="alert">{{ __('checkout_ui.cf_terms_invalid') }}</div>
                    </div>

                    <div id="cf-paypal-box" class="cf-paypal-box" hidden></div>
                    <button type="submit" class="cf-cta cf-pay-now" id="cf-pay-now" @disabled($paymentLock ?? false)>{{ __('checkout_ui.cf_pay_cta', ['amount' => $usd($checkout['modes']['full']['due'])]) }}</button>
                    @else
                    <p class="cf-payment-status" data-no-gateway>{{ __('checkout_ui.cf_no_gateway') }} @if ($waNumber)<a href="https://wa.me/{{ $waNumber }}" rel="noopener" target="_blank">WhatsApp</a>@endif</p>
                    @endif
                    <p class="cf-payment-status" id="cf-status" role="status" aria-live="polite"></p>
                </section>
            </section>
        </form>
        @endif
    </div>
</div>
</div>
</div>

{{-- Contenido de las ventanas (sheets). Todo renderizado en servidor con datos reales; el JS solo lo copia. --}}
@foreach ($cards as $c)
    @php $d = $details[$c['row_id']] ?? ['city' => null, 'includes' => [], 'excludes' => [], 'schedule' => [], 'cancellation' => null]; @endphp
    <template id="cf-tpl-details-{{ $c['row_id'] }}">
        <p><b>{{ $c['title_snapshot'] }}</b>@if (filled($d['city'] ?? null)) · {{ $d['city'] }}@endif</p>
        <div class="cf-info-list">
            @if (! empty($d['includes']))
                <div class="cf-info-row"><strong>✓ {{ __('checkout_ui.cf_includes') }}</strong>@foreach ($d['includes'] as $v)<div>• {{ $v }}</div>@endforeach</div>
            @endif
            @if (! empty($d['excludes']))
                <div class="cf-info-row"><strong>◌ {{ __('checkout_ui.cf_excludes') }}</strong>@foreach ($d['excludes'] as $v)<div>• {{ $v }}</div>@endforeach</div>
            @endif
            @if (! empty($d['schedule']))
                <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_schedule') }}</strong>@foreach ($d['schedule'] as $v)<div>{{ $v }}</div>@endforeach</div>
            @endif
            @if (filled($d['cancellation'] ?? null))
                <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_cancellation') }}</strong>{{ $d['cancellation'] }}</div>
            @endif
            @if (empty($d['includes']) && empty($d['excludes']) && empty($d['schedule']) && blank($d['cancellation'] ?? null))
                <div class="cf-info-row">{{ __('checkout_ui.cf_sheet_no_details') }}</div>
            @endif
        </div>
        <button class="cf-solid-btn" style="width:100%;margin-top:10px" data-cf-close type="button">{{ __('checkout_ui.cf_understood') }}</button>
    </template>
@endforeach

<template id="cf-tpl-add">
    <div class="cf-recommendations">
        @forelse ($recommended as $rt)
            @include('checkout.partials.recommendation', ['rt' => $rt])
        @empty
            <p>{{ __('checkout_ui.cf_no_recs') }}</p>
        @endforelse
    </div>
    <a class="cf-browse-tours" href="{{ route('tours.index', ['locale' => $locale]) }}" target="_blank" rel="noopener">{{ __('checkout_ui.cf_view_all') }}</a>
</template>

<template id="cf-tpl-conditions">
    <div class="cf-info-list">
        <div class="cf-info-row cf-info-row--highlight"><strong>{{ __('checkout_ui.cf_cond_cancel') }}</strong>{{ filled($legalTexts['cancellation'] ?? null) ? $legalTexts['cancellation'] : __('checkout_payment.cancellation_full') }}</div>
        <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_cond_pickup') }}</strong>{{ __('checkout_ui.cf_cond_pickup_body') }}</div>
        @foreach (['full', 'deposit', 'later'] as $condMode)
            <div class="cf-info-row" data-cf-cond-mode="{{ $condMode }}"><strong>{{ __('checkout_ui.cf_cond_pay') }}</strong>{{ __('checkout_ui.cf_cond_pay_body_' . $condMode) }}</div>
        @endforeach
        <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_cond_suspend') }}</strong>{{ __('legal.refund_s4_body') }}</div>
        <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_cond_howto') }}</strong>{{ __('legal.refund_s5_body', ['email' => \App\Support\LegalInfo::email(), 'phone' => \App\Support\LegalInfo::phone()]) }}</div>
        @if (filled($legalTexts['refund_days'] ?? null))
            <div class="cf-info-row"><strong>{{ __('checkout_ui.cf_cond_refund') }}</strong>{{ __('checkout_ui.cf_cond_refund_body', ['days' => $legalTexts['refund_days']]) }}</div>
        @endif
        <div class="cf-info-row cf-info-links">
            <a href="{{ $legal['terms'] }}" target="_blank" rel="noopener">{{ __('checkout_ui.conditions_links_terms') }}</a>
            <a href="{{ $legal['privacy'] }}" target="_blank" rel="noopener">{{ __('checkout_ui.conditions_links_privacy') }}</a>
            <a href="{{ $legal['refund'] }}" target="_blank" rel="noopener">{{ __('checkout_ui.conditions_links_refund') }}</a>
            <a href="{{ $legal['complaints'] }}" target="_blank" rel="noopener">{{ __('checkout_ui.conditions_links_complaints') }}</a>
        </div>
    </div>
    <button type="button" class="cf-solid-btn" data-cf-close>{{ __('checkout_ui.cf_cond_back') }}</button>
</template>

<div class="cf-overlay" id="cf-overlay" role="presentation"><div class="cf-sheet" id="cf-sheet" role="dialog" aria-modal="true" aria-label="{{ __('checkout_ui.cf_sheet_details') }}"><div id="cf-sheet-body"></div></div></div>
@endsection

@php
    $paypalClientId = \App\Models\Setting::get('paypal_client_id') ?: config('services.paypal.client_id');
    $paypalLocale = ['es' => 'es_PE', 'en' => 'en_US', 'pt' => 'pt_BR'][$locale] ?? 'en_US';
    $cfg = $cartPage['configs'] ?? [];

    $jsItems = $cards->map(function ($c) use ($cfg) {
        $slot = $c['departure_slot'] ?? null;
        $conf = $cfg[$c['row_id']] ?? null;
        if (! $slot && $conf && ! empty($c['available_slots']['slots'])) {
            $slot = $c['departure_time'] ?? null;
        }

        return [
            'row_id' => $c['row_id'],
            'tour_id' => $c['tour_id'] ?? null,
            'title' => $c['title_snapshot'] ?? '',
            'date' => $c['travel_date'] ?? null,
            'pax' => $c['pax'],
            'slot' => $slot,
            'cfg' => $conf,
        ];
    })->values()->all();

    $jsRecs = [];
    foreach ($recommended as $rt) {
        $jsRecs[$rt->id] = ($cartPage['configs_recommended'][$rt->id] ?? []) + ['title' => $rt->title];
    }

    $cfConfig = [
        'locale' => $locale,
        'checkout' => $checkout,
        'items' => $jsItems,
        'recs' => $jsRecs,
        'hasPickup' => (bool) ($cartHasPickup ?? true),
        'defaultMethod' => $defaultMethod,
        'hasGateway' => $hasGateway,
        'paypal' => (bool) ($methods['paypal'] && $paypalClientId),
        'culqi' => (bool) $methods['culqi'],
        'maxPax' => 20,
        'paymentLock' => $paymentLock ?? null,
        'urls' => [
            'cartStore' => route('cart.store', ['locale' => $locale]),
            'cartUpdate' => route('cart.update', ['locale' => $locale, 'rowId' => '__ROW__']),
            'cartDestroy' => route('cart.destroy', ['locale' => $locale, 'rowId' => '__ROW__']),
            'contact' => route('cart.contact', ['locale' => $locale]),
            'tours' => route('tours.index', ['locale' => $locale]),
        ],
        'i18n' => [
            'payCta' => __('checkout_ui.cf_pay_cta', ['amount' => ':amount']),
            'payCtaDeposit' => __('checkout_ui.cf_pay_cta_deposit', ['amount' => ':amount']),
            'payCtaLater' => __('checkout_ui.cf_pay_cta_later'),
            'noneToday' => __('checkout_ui.cf_pay_none_today'),
            'payToday' => __('checkout_ui.cf_pay_today'),
            'payBusy' => __('checkout_ui.cf_pay_cta_busy'),
            'fixFields' => __('checkout_ui.cf_fix_fields'),
            'genericError' => __('checkout_ui.generic_error'),
            'saveError' => __('checkout_ui.cf_save_error'),
            'dateInvalid' => __('checkout_ui.cf_date_invalid'),
            'phoneInvalid' => __('checkout_ui.cf_phone_invalid'),
            'nameInvalid' => __('checkout_ui.cf_name_invalid'),
            'emailInvalid' => __('checkout_ui.cf_email_invalid'),
            'pickupInvalid' => __('checkout_ui.cf_pickup_invalid'),
            'termsInvalid' => __('checkout_ui.cf_terms_invalid'),
            'close' => __('checkout_ui.cf_close'),
            'sheetDetails' => __('checkout_ui.cf_sheet_details'),
            'sheetAdd' => __('checkout_ui.cf_sheet_add'),
            'cfgTitle' => __('checkout_ui.cf_cfg_title'),
            'editTitle' => __('checkout_ui.cf_edit_title'),
            'condTitle' => __('checkout_ui.cf_cond_title'),
            'cfgPrice' => __('checkout_ui.cf_cfg_price', ['title' => ':title', 'price' => ':price']),
            'date' => __('checkout_ui.cf_date'),
            'pickSlot' => __('checkout_ui.cf_pick_slot'),
            'slotNote' => __('checkout_ui.cf_slot_note'),
            'slotMorning' => __('checkout_ui.cf_slot_morning'),
            'slotAfternoon' => __('checkout_ui.cf_slot_afternoon'),
            'travelers' => __('checkout_ui.cf_travelers'),
            'minus' => __('checkout_ui.cf_minus'),
            'plus' => __('checkout_ui.cf_plus'),
            'provisional' => __('checkout_ui.cf_provisional', ['amount' => ':amount']),
            'back' => __('checkout_ui.cf_back'),
            'removeTour' => __('checkout_ui.cf_remove_tour'),
            'addCart' => __('checkout_ui.cf_add_cart'),
            'saveChanges' => __('checkout_ui.cf_save_changes'),
            'saving' => __('checkout_ui.cf_saving'),
            'copy' => __('ui.payment_review_copy'),
            'copied' => __('ui.payment_review_copied'),
            'culqiTitle' => __('checkout_culqi.checkout_title'),
            'culqiScriptFail' => __('checkout_culqi.script_failed'),
            'culqiTokenError' => __('checkout_culqi.token_error'),
            'culqiUncertain' => __('checkout_culqi.js_uncertain'),
            'sessionExpired' => __('checkout_culqi.session_expired'),
            'threeDsStarting' => __('checkout_culqi.three_ds_starting'),
            'threeDsFailed' => __('checkout_culqi.three_ds_failed'),
            'paypalError' => __('checkout_ui.paypal_error'),
            'paypalCreateFailed' => __('checkout_paypal.create_order_failed'),
            'paymentFailed' => __('booking.payment_failed'),
        ],
    ];
@endphp
@push('scripts')
@if ($cfConfig['culqi'])
{{-- Culqi Checkout v4 (https://docs.culqi.com/es/documentacion/checkout/v4) --}}
<script src="https://checkout.culqi.com/js/v4" defer></script>
{{-- Culqi3DS (https://docs.culqi.com/es/documentacion/culqi-3ds/v1/configuracion): autenticación 3DS + device id --}}
<script src="https://3ds.culqi.com" defer></script>
<script src="{{ asset('js/culqi-3ds.js') }}?v=20261217a" defer></script>
@endif
@if ($cfConfig['paypal'])
<script src="https://www.paypal.com/sdk/js?client-id={{ $paypalClientId }}&currency=USD&intent=capture&locale={{ $paypalLocale }}&components=buttons&disable-funding=card,credit,paylater" data-namespace="paypal_sdk" defer></script>
@endif
<script>window.LVT_CF = {!! json_encode($cfConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!};</script>
<script src="{{ asset('js/checkout-final.js') }}?v=20261216c" defer></script>
@endpush
