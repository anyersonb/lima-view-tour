{{-- Botón "Ver mi reserva" para correos. Requiere $trackingUrl y $locale. Es una FILA de tabla (<tr>). --}}
@if (! empty($trackingUrl))
    <tr><td style="padding:18px 28px 0;">
        <a href="{{ $trackingUrl }}" style="display:block;text-align:center;background:#0b4b4d;color:#fff;text-decoration:none;border-radius:999px;padding:15px;font-weight:bold;font-size:15px;">{{ __('tracking.mail_track_button', [], $locale) }}</a>
        <p style="margin:10px 0 0;text-align:center;font-size:12px;color:#71808a;line-height:1.5;">
            {{ __('tracking.mail_track_hint', [], $locale) }} {{ __('tracking.mail_track_keep', [], $locale) }}
        </p>
    </td></tr>
@endif
