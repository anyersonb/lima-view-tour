@extends('layouts.app')

{{-- 404 genérico del seguimiento: idéntico para token inexistente, malformado o rotado. --}}
@php
    $forceNoindex = true;
    $trackingPage = true;
    $locale = app()->getLocale();
@endphp

@section('title', __('tracking.not_found_title') . ' — ' . __('seo.site_name'))
@section('description', __('tracking.not_found_text'))
@section('body_class', 'lvt-page-checkout lvt-page-tracking')

@push('head')
<link rel="stylesheet" href="{{ asset('css/checkout-final.css') }}?v=20261204a">
<link rel="stylesheet" href="{{ asset('css/tracking.css') }}?v=20261128e">
@endpush

@section('content')
<div class="cf-page tk-page">
<div class="cf-site">
<div class="cf-checkout tk-wrap">
    <h1 class="cf-headline">{{ __('tracking.not_found_title') }}</h1>
    <p class="cf-lead">{{ __('tracking.not_found_text') }}</p>
    <section class="cf-panel">
        <a class="tk-btn" href="{{ route('tracking.recover', ['locale' => $locale]) }}">{{ __('tracking.recover_title') }}</a>
        <p><a class="tk-link" href="{{ route('home', ['locale' => $locale]) }}">{{ __('tracking.back_home') }}</a></p>
    </section>
</div>
</div>
</div>
@endsection
