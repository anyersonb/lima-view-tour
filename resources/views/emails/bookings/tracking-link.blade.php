@php
    $contactPhone = \App\Models\Setting::get('contact_phone') ?: '+51 925 886 725';
    $contactEmail = \App\Models\Setting::get('contact_email') ?: 'reservas@limaviewtours.com';
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ __('tracking.recover_mail_subject', [], $locale) }}</title>
</head>
<body style="margin:0;padding:0;background:#e9edf1;font-family:Arial,Helvetica,sans-serif;color:#0d2f3b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9edf1;padding:22px 10px;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:100%;background:#fffdf9;border-radius:18px;overflow:hidden;border:1px solid #eee3d4;">
    <tr><td style="background-color:#0a4a4d;padding:22px;text-align:center;">
        <img src="{{ asset('assets/logos/logo-gold.png') }}" alt="Lima View Tours" width="200" height="80" style="width:200px;height:auto;display:inline-block;border:0;">
    </td></tr>
    <tr><td style="padding:26px 28px 6px;">
        <h1 style="font-family:Georgia,serif;font-size:24px;line-height:1.2;margin:0 0 8px;color:#092f35;">{{ __('tracking.recover_mail_title', [], $locale) }}</h1>
        <p style="margin:0;color:#5f6f78;font-size:15px;line-height:1.55;">{{ __('tracking.recover_mail_text', ['reference' => $booking->reference], $locale) }}</p>
    </td></tr>
    @include('emails.partials.tracking-button', ['trackingUrl' => $trackingUrl, 'locale' => $locale])
    <tr><td style="padding:16px 28px 24px;font-size:12px;color:#8a9ea5;line-height:1.5;">{{ __('tracking.recover_mail_ignore', [], $locale) }}</td></tr>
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
