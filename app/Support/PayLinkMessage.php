<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\PaymentLink;

/**
 * Mensaje de WhatsApp para enviarle al cliente el link de pago de su reserva
 * (acción "Enviar link por WhatsApp" del panel). Idioma = el de la reserva.
 */
final class PayLinkMessage
{
    /** Teléfono en formato wa.me (solo dígitos, con código de país) o null si no sirve. */
    public static function phoneDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        if ($digits === '' || $digits === null) {
            return null;
        }

        // Celular peruano guardado sin código de país (9 dígitos que empiezan en 9).
        if (strlen($digits) === 9 && $digits[0] === '9') {
            $digits = '51'.$digits;
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /** URL pública del link con el idioma de la reserva. */
    public static function linkUrl(Booking $booking, PaymentLink $link): string
    {
        return $link->url.'?lang='.BookingTracking::urlLocale($booking->locale);
    }

    public static function text(Booking $booking, PaymentLink $link): string
    {
        $locale = BookingTracking::urlLocale($booking->locale);
        $name = trim((string) strtok((string) $booking->customer_name, ' ')) ?: '';
        $amount = 'US$'.number_format((float) $link->amount, 2);
        $url = self::linkUrl($booking, $link);
        $tour = (string) $booking->tour_title_snapshot;
        $date = $booking->travel_date ? $booking->travel_date->copy()->locale($locale)->isoFormat('D MMM YYYY') : null;
        $detail = trim($tour.($date ? ' · '.$date : ''), ' ·');

        return match ($locale) {
            'en' => "Hi {$name}! This is Lima View Tours. Here is the secure link to pay for your booking {$booking->reference} ({$detail}) by card, {$amount}:\n{$url}",
            'pt' => "Olá {$name}! Aqui é a Lima View Tours. Este é o link seguro para pagar a sua reserva {$booking->reference} ({$detail}) com cartão, {$amount}:\n{$url}",
            default => "Hola {$name}, te escribimos de Lima View Tours. Aquí tienes el link seguro para pagar tu reserva {$booking->reference} ({$detail}) con tarjeta, {$amount}:\n{$url}",
        };
    }

    /** https://wa.me/<tel>?text=... o null si la reserva no tiene un teléfono usable. */
    public static function whatsappUrl(Booking $booking, PaymentLink $link): ?string
    {
        $phone = self::phoneDigits($booking->customer_phone);

        return $phone === null ? null : 'https://wa.me/'.$phone.'?text='.rawurlencode(self::text($booking, $link));
    }
}
