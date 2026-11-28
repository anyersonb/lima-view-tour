@php
    $contactPhone = \App\Models\Setting::get('contact_phone') ?: '+51 925 886 725';
    $contactEmail = \App\Models\Setting::get('contact_email') ?: 'reservas@limaviewtours.com';
    $wa = preg_replace('/\D/', '', \App\Models\Setting::get('whatsapp') ?: $contactPhone);
    $dateLocale = in_array($locale, ['en', 'pt'], true) ? $locale : 'es';
    $date = $booking->travel_date ? $booking->travel_date->copy()->locale($dateLocale)->isoFormat('dddd D MMM YYYY') : __('tracking.date_tbd', [], $locale);
    $pickupPending = \App\Support\BookingTracking::pickupPending($booking);
    $hasPickup = \App\Support\BookingTracking::tourHasPickup($booking);
    $row = 'padding:10px 0;border-top:1px solid #ece6dc;';
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ __('tracking.logistics_mail_subject', ['reference' => $booking->reference], $locale) }}</title>
</head>
<body style="margin:0;padding:0;background:#e9edf1;font-family:Arial,Helvetica,sans-serif;color:#0d2f3b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9edf1;padding:22px 10px;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:100%;background:#fffdf9;border-radius:18px;overflow:hidden;border:1px solid #eee3d4;">
    <tr><td style="background-color:#0a4a4d;padding:22px;text-align:center;">
        <img src="{{ asset('assets/logos/logo-gold.png') }}" alt="Lima View Tours" width="200" height="80" style="width:200px;height:auto;display:inline-block;border:0;">
    </td></tr>
    <tr><td style="padding:26px 28px 6px;">
        <span style="display:inline-block;background:#f6eee3;color:#9a631e;border-radius:999px;padding:6px 12px;font-weight:bold;font-size:11px;letter-spacing:.5px;">{{ __('tracking.logistics_mail_badge', [], $locale) }}</span>
        <h1 style="font-family:Georgia,serif;font-size:24px;line-height:1.2;margin:12px 0 8px;color:#092f35;">{{ __('tracking.logistics_mail_title', ['name' => \Illuminate\Support\Str::of((string) $booking->customer_name)->before(' ')->toString()], $locale) }}</h1>
        <p style="margin:0;color:#5f6f78;font-size:15px;line-height:1.55;">{{ __('tracking.logistics_mail_text', [], $locale) }}</p>
    </td></tr>
    <tr><td style="padding:16px 28px 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ece6dc;border-radius:16px;font-size:14px;color:#153d46;">
            <tr><td colspan="2" style="padding:14px 16px;font-family:Georgia,serif;font-size:17px;color:#0b3035;">{{ $booking->tour_title_snapshot }}<div style="margin-top:4px;font-family:Arial,sans-serif;font-size:13px;color:#0b7c56;font-weight:bold;">{{ __('tracking.reference', [], $locale) }}: {{ $booking->reference }}</div></td></tr>
            <tr><td style="{{ $row }}padding-left:16px;color:#71808a;">{{ __('tracking.date', [], $locale) }}</td><td align="right" style="{{ $row }}padding-right:16px;font-weight:bold;">{{ $date }}</td></tr>
            <tr><td style="{{ $row }}padding-left:16px;color:#71808a;">{{ __('tracking.time', [], $locale) }}</td><td align="right" style="{{ $row }}padding-right:16px;font-weight:bold;">{{ $booking->departureTimeLabel($dateLocale) }}</td></tr>
            @if ($hasPickup && ! $pickupPending)
            <tr><td style="{{ $row }}padding-left:16px;color:#71808a;">{{ __('tracking.pickup', [], $locale) }}</td><td align="right" style="{{ $row }}padding-right:16px;font-weight:bold;">{{ $booking->pickup_point }}@if ($booking->pickup_detail)<br><span style="font-weight:normal;color:#71808a;font-size:12px;">{{ $booking->pickup_detail }}</span>@endif</td></tr>
            @endif
            @if ($booking->public_note)
            <tr><td colspan="2" style="{{ $row }}padding-left:16px;padding-right:16px;color:#344b52;line-height:1.5;"><b>{{ __('tracking.public_note', [], $locale) }}:</b> {{ $booking->public_note }}</td></tr>
            @endif
        </table>
    </td></tr>
    @include('emails.partials.tracking-button', ['trackingUrl' => $trackingUrl, 'locale' => $locale])
    <tr><td style="padding:18px 28px 24px;">
        <p style="margin:0 0 12px;font-size:13px;color:#5f6f78;line-height:1.5;">{{ __('tracking.logistics_mail_footer', [], $locale) }}</p>
        <a href="https://wa.me/{{ $wa }}" style="display:block;text-align:center;background:#dd8523;color:#fff;text-decoration:none;border-radius:999px;padding:14px;font-weight:bold;font-size:14px;">{{ __('tracking.whatsapp', [], $locale) }}</a>
    </td></tr>
    <tr><td style="background:#073b3d;color:#fff;padding:18px;text-align:center;font-size:13px;">
        <a href="{{ url('/') }}" style="color:#fff;text-decoration:none;">limaviewtours.com</a>
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactEmail }}
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactPhone }}
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
