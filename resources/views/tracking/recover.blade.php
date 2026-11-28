@extends('layouts.app')

{{-- Formulario "Perdí mi enlace": responde siempre igual (sin enumerar reservas). --}}
@php
    $forceNoindex = true;
    $trackingPage = true;
    $locale = app()->getLocale();
@endphp

@section('title', __('tracking.recover_title') . ' — ' . __('seo.site_name'))
@section('description', __('tracking.recover_help'))
@section('body_class', 'lvt-page-checkout lvt-page-tracking')

@push('head')
<link rel="stylesheet" href="{{ asset('css/checkout-final.css') }}?v=20261125b">
<link rel="stylesheet" href="{{ asset('css/tracking.css') }}?v=20261127a">
@endpush

@section('content')
<div class="cf-page tk-page">
<div class="cf-site">
<div class="cf-checkout tk-wrap">
    <h1 class="cf-headline">{{ __('tracking.recover_title') }}</h1>
    <p class="cf-lead">{{ __('tracking.recover_help') }}</p>

    @if (session('tracking_recover_done'))
        <div class="tk-alert tk-alert--ok" role="status">{{ __('tracking.recover_done') }}</div>
    @endif

    <section class="cf-panel">
        <form class="tk-form" method="POST" action="{{ route('tracking.recover.send', ['locale' => $locale]) }}" novalidate>
            @csrf
            <div class="cf-field">
                <label for="tk-ref">{{ __('tracking.recover_reference') }}</label>
                <input id="tk-ref" type="text" name="reference" value="{{ old('reference') }}" maxlength="32" required autocomplete="off" autocapitalize="characters">
                @error('reference') <p class="tk-error">{{ $message }}</p> @enderror
            </div>
            <div class="cf-field">
                <label for="tk-email">{{ __('tracking.recover_email') }}</label>
                <input id="tk-email" type="email" name="email" value="{{ old('email') }}" maxlength="190" required autocomplete="email">
                @error('email') <p class="tk-error">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="cf-btn tk-btn">{{ __('tracking.recover_submit') }}</button>
        </form>
    </section>
    <p><a class="tk-link" href="{{ route('home', ['locale' => $locale]) }}">{{ __('tracking.back_home') }}</a></p>
</div>
</div>
</div>
@endsection
