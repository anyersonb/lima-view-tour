@extends('layouts.app')

@php
    $forceNoindex = true;
    $locale = app()->getLocale();
    $L = fn (string $es, string $en, string $pt): string => match ($locale) { 'en' => $en, 'pt' => $pt, default => $es };
@endphp

@section('title', $L('Recomendaciones por correo', 'Email recommendations', 'Recomendações por e-mail') . ' — ' . __('seo.site_name'))
@section('description', '')
@section('body_class', 'lvt-page-checkout lvt-page-tracking')

@push('head')
<link rel="stylesheet" href="{{ asset('css/checkout-final.css') }}?v=20261204b">
<link rel="stylesheet" href="{{ asset('css/tracking.css') }}?v=20261221a">
@endpush

@section('content')
<div class="cf-page tk-page">
<div class="cf-site">
<div class="cf-checkout tk-wrap" data-cross-sell-unsubscribe>
    @if ($done)
        <h1 class="cf-headline">{{ $L('Listo, no te enviaremos más recomendaciones', 'Done, we will not send you more recommendations', 'Pronto, não enviaremos mais recomendações') }}</h1>
        <p class="cf-lead">{{ $L('Seguirás recibiendo los correos de tus reservas (confirmación, pagos y datos del tour).', 'You will still receive emails about your bookings (confirmation, payments and tour details).', 'Você continuará recebendo os e-mails das suas reservas (confirmação, pagamentos e dados do passeio).') }}</p>
        <section class="cf-panel">
            <a class="tk-btn" href="{{ url('/'.$locale) }}">{{ $L('Ir a la web', 'Go to the website', 'Ir para o site') }}</a>
        </section>
    @else
        <h1 class="cf-headline">{{ $L('¿Dejar de recibir recomendaciones de tours?', 'Stop receiving tour recommendations?', 'Deixar de receber recomendações de passeios?') }}</h1>
        <p class="cf-lead">{{ $L('Solo dejaremos de enviarte sugerencias de tours. Los correos de tus reservas te seguirán llegando.', 'We will only stop sending tour suggestions. Emails about your bookings will keep arriving.', 'Só deixaremos de enviar sugestões de passeios. Os e-mails das suas reservas continuarão chegando.') }}</p>
        <section class="cf-panel">
            <form method="POST" action="{{ $action }}">
                @csrf
                <button type="submit" class="tk-btn" data-unsubscribe-confirm>{{ $L('Sí, no quiero recibirlas', 'Yes, stop sending them', 'Sim, não quero recebê-las') }}</button>
            </form>
        </section>
    @endif
</div>
</div>
</div>
@endsection
