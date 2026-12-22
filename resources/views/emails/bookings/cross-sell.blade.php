@php
    $L = fn (string $es, string $en, string $pt): string => match ($locale) {
        'en' => $en,
        'pt' => $pt,
        default => $es,
    };
    $first        = $bookings->first();
    $contactPhone = \App\Models\Setting::get('contact_phone') ?: '+51 925 886 725';
    $wa           = preg_replace('/\D/', '', \App\Models\Setting::get('whatsapp') ?: $contactPhone);
    $contactEmail = \App\Models\Setting::get('contact_email') ?: 'limaviewtours@gmail.com';
    $fallbackImg  = asset('assets/banners/banner-hero.jpg');
    $bookedTitles = $bookings->map(fn ($b) => ($b->tour?->{'title_'.$locale} ?: null) ?? ($b->tour_title_snapshot ?: $b->tour?->title_es))->filter()->unique()->implode(', ');
    $waText       = $L(
        'Hola, vi los tours recomendados de Lima View Tours y quiero más información.',
        "Hi, I saw the recommended tours from Lima View Tours and I'd like more information.",
        'Olá, vi os passeios recomendados da Lima View Tours e quero mais informações.'
    );
    $waUrl = 'https://wa.me/'.$wa.'?text='.rawurlencode($waText);
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $L('Más experiencias para tu viaje', 'More experiences for your trip', 'Mais experiências para a sua viagem') }} — Lima View Tours</title>
</head>
<body style="margin:0;padding:0;background:#e9edf1;font-family:Arial,Helvetica,sans-serif;color:#0d2f3b;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">
    {{ $L('Tours elegidos para complementar tu viaje', 'Tours picked to complete your trip', 'Passeios escolhidos para completar a sua viagem') }}
</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#e9edf1;padding:22px 10px;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#fffdf9;border-radius:18px;overflow:hidden;border:1px solid #eee3d4;">

    {{-- Marca --}}
    <tr><td style="background:linear-gradient(135deg,#052f32,#0a4a4d);background-color:#0a4a4d;padding:22px;text-align:center;color:#fff;">
        <img src="{{ asset('assets/logos/logo-gold.png') }}" alt="Lima View Tours" width="200" height="80" style="width:200px;height:auto;display:inline-block;border:0;">
    </td></tr>

    {{-- Hero --}}
    <tr><td style="padding:26px 28px 6px;">
        <span style="display:inline-block;background:#e3f1ea;color:#0c7354;border-radius:999px;padding:6px 12px;font-weight:bold;font-size:11px;letter-spacing:.5px;">{{ $L('RECOMENDADO PARA TI', 'RECOMMENDED FOR YOU', 'RECOMENDADO PARA VOCÊ') }}</span>
        <h1 style="font-family:Georgia,serif;font-size:26px;line-height:1.15;margin:12px 0 6px;color:#092f35;">
            {{ $L('¡Hola, ', 'Hi, ', 'Olá, ') }}{{ $first?->customer_name }}!
        </h1>
        <p style="margin:0;color:#5f6f78;font-size:15px;line-height:1.5;">
            @if ($bookedTitles !== '')
                {{ $L('Gracias por reservar', 'Thank you for booking', 'Obrigado por reservar') }} <b style="color:#0b3035;">{{ $bookedTitles }}</b>.
            @endif
            {{ $L(
                'Ya que estás por aquí, estos tours combinan muy bien con tu viaje. Son de los favoritos de nuestros pasajeros.',
                'While you are here, these tours go very well with your trip. They are among our travellers\' favourites.',
                'Já que você está por aqui, estes passeios combinam muito bem com a sua viagem. Estão entre os favoritos dos nossos passageiros.'
            ) }}
        </p>
    </td></tr>

    {{-- Tours recomendados --}}
    @foreach ($tours as $tour)
        @php
            $title    = $tour->{'title_'.$locale} ?: $tour->title_es;
            $subtitle = $tour->localized('subtitle', $locale);
            $duration = \App\Support\TourListing::durationLabel($tour->duration, $locale);
            $img      = $tour->cover_url ?: $fallbackImg;
            $url      = $tourUrl($tour);
            $price    = (float) $tour->price;
            $before   = $tour->discount_percent ? (float) $tour->price_before : null;
        @endphp
        <tr><td style="padding:18px 28px 0;" data-cross-sell-tour="{{ $tour->id }}">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #ece6dc;border-radius:16px;overflow:hidden;background:#fff;">
                <tr><td>
                    <a href="{{ $url }}" style="display:block;text-decoration:none;">
                        <img src="{{ $img }}" alt="{{ $title }}" width="544" style="width:100%;max-width:544px;height:auto;max-height:240px;object-fit:cover;display:block;border:0;">
                    </a>
                </td></tr>
                <tr><td style="padding:16px 18px 6px;">
                    <div style="font-family:Georgia,serif;font-size:19px;color:#0b3035;line-height:1.25;">{{ $title }}</div>
                    @if ($subtitle)
                        <div style="margin-top:6px;font-size:14px;color:#5f6f78;line-height:1.5;">{{ \Illuminate\Support\Str::limit(strip_tags((string) $subtitle), 140) }}</div>
                    @endif
                    @if ($duration)
                        <div style="margin-top:8px;font-size:13px;color:#71808a;">&#9201; {{ $duration }}</div>
                    @endif
                </td></tr>
                <tr><td style="padding:8px 18px 18px;">
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                        <tr>
                            <td style="vertical-align:middle;">
                                @if ($price > 0)
                                    <div style="font-size:12px;color:#71808a;">{{ $L('Desde', 'From', 'A partir de') }}</div>
                                    <div style="font-size:20px;font-weight:bold;color:#b0560d;">
                                        US${{ number_format($price, 2) }}
                                        @if ($before)
                                            <span style="font-size:13px;color:#9aa5ab;text-decoration:line-through;font-weight:normal;margin-left:4px;">US${{ number_format($before, 2) }}</span>
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td align="right" style="vertical-align:middle;">
                                <a href="{{ $url }}" data-cross-sell-cta style="display:inline-block;background:#153f32;color:#fff;text-decoration:none;border-radius:999px;padding:12px 20px;font-weight:bold;font-size:14px;white-space:nowrap;">{{ $L('Ver tour', 'View tour', 'Ver passeio') }}</a>
                            </td>
                        </tr>
                    </table>
                </td></tr>
            </table>
        </td></tr>
    @endforeach

    {{-- Ayuda --}}
    <tr><td style="padding:20px 28px 24px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#edf7f1;border:1px solid #e4eadf;border-radius:16px;">
            <tr><td style="padding:18px;text-align:center;">
                <div style="font-size:14px;color:#344b52;line-height:1.55;margin-bottom:12px;">
                    {{ $L('¿Tienes dudas o quieres armar tu itinerario? Escríbenos y te ayudamos.', 'Questions, or want help planning your itinerary? Message us and we will help.', 'Dúvidas ou quer montar o seu roteiro? Fale conosco e ajudamos você.') }}
                </div>
                <a href="{{ $waUrl }}" style="display:inline-block;background:#dd8523;color:#fff;text-decoration:none;border-radius:999px;padding:12px 22px;font-weight:bold;font-size:14px;">{{ $L('Escríbenos por WhatsApp', 'Message us on WhatsApp', 'Fale conosco no WhatsApp') }}</a>
            </td></tr>
        </table>
    </td></tr>

    {{-- Footer --}}
    <tr><td style="background:#073b3d;color:#fff;padding:18px;text-align:center;font-size:13px;">
        <a href="{{ url('/') }}" style="color:#fff;text-decoration:none;">limaviewtours.com</a>
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactEmail }}
        <span style="color:#dca03a;margin:0 10px;">|</span>{{ $contactPhone }}
    </td></tr>
    <tr><td style="padding:14px 18px;text-align:center;font-size:12px;color:#8a979e;line-height:1.5;">
        {{ $L('Te escribimos porque reservaste con nosotros.', 'You are receiving this because you booked with us.', 'Você recebe este e-mail porque reservou conosco.') }}
        <a href="{{ $unsubscribeUrl }}" data-unsubscribe style="color:#8a979e;">{{ $L('No quiero recibir más recomendaciones', 'Stop receiving recommendations', 'Não quero receber mais recomendações') }}</a>
    </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
