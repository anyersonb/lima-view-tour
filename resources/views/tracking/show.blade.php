@extends('layouts.app')

{{--
    Seguimiento de la compra (27-nov-2026): /{locale}/mi-reserva/{token}. Sin login; la URL es la credencial.
    Vista funcional básica (maquetación la pulirá). Estilo: public/css/checkout-final.css (.cf-*) + public/css/tracking.css (.tk-*).
    TODO texto dinámico va con {{ }} (escapado). Nada de {!! !!}.
--}}

@php
    $forceNoindex = true;
    $trackingPage = true;   // el layout no envía este URL (con token) a analítica de terceros
    $locale = app()->getLocale();
    $usd = fn ($n) => ($currency === 'USD' ? 'US$' : $currency . ' ') . number_format((float) $n, 2, '.', ',');
    $dateLocale = in_array($locale, ['en', 'pt'], true) ? $locale : 'es';
    $fmtDate = fn ($d) => $d ? $d->copy()->locale($dateLocale)->translatedFormat('l d M Y') : __('tracking.date_tbd');
    $fmtAt = fn ($d) => $d ? $d->copy()->setTimezone(\App\Support\BookingCalendar::timezone())->locale($dateLocale)->translatedFormat('d M Y, H:i') : null;
    $refs = $items->map(fn ($i) => $i['booking']->reference)->implode(', ');
    $waText = rawurlencode(__('tracking.whatsapp_text', ['reference' => $refs]));
    $firstName = \Illuminate\Support\Str::of((string) $first->customer_name)->before(' ')->toString();
    $multi = $items->count() > 1;
    $overall = $items->first();
    $trackUrl = route('tracking.show', ['locale' => $locale, 'token' => $token]);
@endphp

@section('title', __('tracking.page_title') . ' — ' . __('seo.site_name'))
@section('description', __('tracking.lead'))
@section('body_class', 'lvt-page-checkout lvt-page-tracking')

@push('head')
<link rel="stylesheet" href="{{ asset('css/checkout-final.css') }}?v=20261125b">
<link rel="stylesheet" href="{{ asset('css/tracking.css') }}?v=20261127a">
@endpush

@section('content')
<div class="cf-page tk-page" id="tk-page">
<div class="cf-site">
<div class="cf-checkout tk-wrap">

    <h1 class="cf-headline">{{ __('tracking.hello', ['name' => $firstName]) }}</h1>
    <p class="cf-lead">{{ __('tracking.lead') }}</p>

    @if (session('tracking_status'))
        <div class="tk-alert tk-alert--ok" role="status">{{ session('tracking_status') }}</div>
    @endif
    @if (session('tracking_error'))
        <div class="tk-alert tk-alert--err" role="alert">{{ session('tracking_error') }}</div>
    @endif

    {{-- Resumen de la compra --}}
    <section class="cf-panel tk-summary" aria-label="{{ __('tracking.purchase_total') }}">
        <div class="tk-row">
            <span>{{ $multi ? __('tracking.bookings_count', ['count' => $items->count()]) : __('tracking.booking_count_one') }}</span>
            <span class="tk-muted">{{ __('tracking.holder') }}: {{ $maskedEmail }}@if ($maskedPhone) · {{ $maskedPhone }}@endif</span>
        </div>
        <div class="cf-total-card">
            <div class="cf-total-left"><div><strong>{{ __('tracking.purchase_total') }}</strong>
                <small>{{ __('tracking.paid') }}: {{ $usd($grandPaid) }}@if ($grandBalance > 0) · {{ __('tracking.balance') }}: {{ $usd($grandBalance) }}@endif</small></div></div>
            <div class="cf-total-right"><span class="cf-total-number">{{ $usd($grandTotal) }}</span></div>
        </div>
        <p class="tk-muted tk-small">{{ __('tracking.holder_masked_note') }}</p>
    </section>

    {{-- Un bloque por reserva --}}
    @foreach ($items as $it)
        @php
            /** @var \App\Models\Booking $b */
            $b = $it['booking'];
            $tl = $it['timeline'];
            $tour = $b->tour;
            $pax = (int) $b->adults + (int) $b->children;
            $payKey = match ($b->payment_status) { 'paid' => 'paid', 'partial' => 'partial', 'pending' => 'pending', default => 'other' };
        @endphp
        <article class="cf-panel tk-booking" id="reserva-{{ $b->reference }}">
            <div class="cf-panel-head">
                <h2 class="cf-section-title">{{ $b->tour_title_snapshot }}</h2>
                <span class="cf-count">{{ $b->reference }}</span>
            </div>

            {{-- Estado actual --}}
            <div class="tk-now tk-now--{{ $tl['now'] }}" role="status">
                <strong>{{ __('tracking.status_title') }}</strong>
                <span>{{ __('tracking.now_' . $tl['now']) }}</span>
            </div>

            @if ($b->public_note)
                <div class="tk-note"><strong>{{ __('tracking.public_note') }}</strong><p>{{ $b->public_note }}</p></div>
            @endif

            {{-- Línea de tiempo --}}
            <h3 class="tk-h3">{{ __('tracking.timeline') }}</h3>
            <ol class="tk-timeline">
                @foreach ($tl['steps'] as $step)
                    <li class="tk-step tk-step--{{ $step['state'] }}@if ($step['key'] === 'cancelled') tk-step--cancel @endif">
                        <span class="tk-dot" aria-hidden="true"></span>
                        <div>
                            <strong>{{ __('tracking.step_' . $step['key']) }}</strong>
                            <span class="tk-state">
                                {{ __('tracking.step_' . $step['state'] . '_state') }}@if ($step['at']) · {{ $fmtAt($step['at']) }}@endif
                            </span>
                            @if ($step['key'] === 'logistics' && $step['state'] !== 'done')
                                <small>{{ __('tracking.step_logistics_wait') }}</small>
                            @endif
                            @if ($step['key'] === 'cancelled')
                                <small>{{ $b->isDepositRefundable() ? __('tracking.cancel_refundable') : __('tracking.cancel_not_refundable') }}</small>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>

            {{-- Resumen --}}
            <h3 class="tk-h3">{{ __('tracking.summary') }}</h3>
            <dl class="tk-dl">
                <div><dt>{{ __('tracking.date') }}</dt><dd>{{ $fmtDate($b->travel_date) }}</dd></div>
                <div><dt>{{ __('tracking.time') }}</dt><dd>{{ $it['timeKnown'] ? $b->departureTimeLabel($locale) : __('tracking.time_tbd') }}</dd></div>
                <div><dt>{{ __('tracking.passengers') }}</dt><dd>{{ __('tracking.adults', ['count' => $b->adults]) }}@if ($b->children > 0) · {{ __('tracking.children', ['count' => $b->children]) }}@endif</dd></div>
                @if ($b->tour_language_label)
                    <div><dt>{{ __('tracking.tour_language') }}</dt><dd>{{ $b->tour_language_label }}</dd></div>
                @endif
                <div><dt>{{ __('tracking.pickup') }}</dt>
                    <dd>
                        @if (! $it['hasPickup'])
                            {{ __('tracking.pickup_none') }}
                        @elseif ($it['pickupPending'])
                            {{ __('tracking.pickup_pending') }}
                        @else
                            {{ $b->pickup_point }}@if ($b->pickup_detail)<br><span class="tk-muted">{{ $b->pickup_detail }}</span>@endif
                        @endif
                    </dd></div>
            </dl>

            {{-- Montos --}}
            <h3 class="tk-h3">{{ __('tracking.money') }}</h3>
            <dl class="tk-dl">
                <div><dt>{{ __('tracking.price_per_person') }}</dt><dd>{{ $usd($b->unit_price) }}</dd></div>
                @if ($b->hasDiscount())
                    <div><dt>{{ __('tracking.discount') }}</dt><dd>− {{ $usd($b->discount_amount) }}</dd></div>
                @endif
                <div><dt>{{ __('tracking.total') }} ({{ $pax }})</dt><dd><strong>{{ $usd($b->total_price) }}</strong></dd></div>
                <div><dt>{{ __('tracking.paid') }}</dt><dd>{{ $usd($b->amount_paid ?? 0) }} <span class="tk-chip">{{ __('tracking.payment_status_' . $payKey) }}</span></dd></div>
                @if ((float) $b->balance_due > 0)
                    <div><dt>{{ __('tracking.balance') }}</dt><dd>{{ $usd($b->balance_due) }}</dd></div>
                @endif
            </dl>
            @if ($it['balanceLink'])
                <a class="cf-btn tk-btn" href="{{ $it['balanceLink']->url }}">{{ __('tracking.pay_balance') }} · {{ $usd($it['balanceLink']->amount) }}</a>
            @endif

            {{-- Recojo editable por el turista --}}
            @if ($it['canEditPickup'])
                <form class="tk-form" method="POST" action="{{ route('tracking.pickup', ['locale' => $locale, 'token' => $token, 'reference' => $b->reference]) }}">
                    @csrf
                    <h3 class="tk-h3">{{ __('tracking.pickup_form_title') }}</h3>
                    <p class="tk-muted tk-small">{{ __('tracking.pickup_form_help', ['hours' => $pickupMinHours]) }}</p>
                    @if (! $it['pickupPending'] && $b->logistics_confirmed_at === null && $b->pickup_customer_updated_at)
                        <p class="tk-small">{{ __('tracking.pickup_waiting_confirm') }}</p>
                    @endif
                    <div class="cf-field">
                        <label for="pp-{{ $loop->index }}">{{ __('tracking.pickup_point') }}</label>
                        <input id="pp-{{ $loop->index }}" type="text" name="pickup_point" maxlength="100" required autocomplete="off" value="{{ $it['pickupPending'] ? '' : $b->pickup_point }}">
                    </div>
                    <div class="cf-field">
                        <label for="pd-{{ $loop->index }}">{{ __('tracking.pickup_detail') }}</label>
                        <input id="pd-{{ $loop->index }}" type="text" name="pickup_detail" maxlength="255" autocomplete="off" value="{{ $b->pickup_detail }}">
                    </div>
                    <button type="submit" class="cf-btn tk-btn">{{ __('tracking.pickup_save') }}</button>
                </form>
            @elseif ($it['hasPickup'] && $it['pickupPending'] && $b->status !== 'cancelled' && $tl['now'] !== 'completed')
                <p class="tk-muted tk-small">{{ __('tracking.pickup_locked') }}</p>
            @endif

            {{-- Acciones por reserva --}}
            @if ($b->travel_date && $b->status !== 'cancelled')
                <a class="tk-link" href="{{ route('tracking.ics', ['locale' => $locale, 'token' => $token, 'reference' => $b->reference]) }}">{{ __('tracking.calendar') }}</a>
            @endif
        </article>
    @endforeach

    {{-- Acciones generales --}}
    <section class="cf-panel tk-actions">
        <h2 class="cf-section-title">{{ __('tracking.actions') }}</h2>
        <div class="tk-btnrow">
            <a class="cf-btn tk-btn tk-btn--wa" href="https://wa.me/{{ $waNumber }}?text={{ $waText }}" target="_blank" rel="noopener noreferrer">{{ __('tracking.whatsapp') }}</a>
            <button type="button" class="cf-btn tk-btn tk-btn--ghost" data-tk-print>{{ __('tracking.print') }}</button>
        </div>
        <p class="tk-muted tk-small">{{ __('tracking.print_note') }}</p>
        <p class="tk-muted tk-small">{{ __('tracking.policy') }}</p>
        <p><a class="tk-link" href="{{ route('home', ['locale' => $locale]) }}">{{ __('tracking.back_home') }}</a></p>
    </section>

</div>
</div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/tracking.js') }}?v=20261127a" defer></script>
@endpush
