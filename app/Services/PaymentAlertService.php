<?php

namespace App\Services;

use App\Mail\PaymentIncidentAdmin;
use App\Models\Booking;
use App\Models\PaymentLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Avisos al equipo cuando un cobro necesita a una persona. Siempre deja log `critical` (el LOG_LEVEL
 * de producción es error) y manda UN correo por incidente: repetir el webhook o el cron no repite el
 * correo. Nunca lanza.
 */
class PaymentAlertService
{
    public function __construct(private readonly BookingNotifier $notifier) {}

    /** Se cobró dos veces lo mismo: hay que devolver el segundo cobro. */
    public function duplicateCharge(?Booking $booking, string $newReference, float $amount, ?PaymentLink $link = null): void
    {
        $gateway = self::gatewayName($newReference);
        $known = $booking ? array_unique(array_filter([$booking->payment_reference, $booking->balance_payment_reference ?? null])) : [];
        $previous = $known !== []
            ? implode(' / ', array_map(fn ($r) => $r.' ('.self::gatewayName((string) $r).')', $known))
            : 'sin referencia de pasarela (marcada como pagada a mano: '.($booking?->payment_method ?: 'sin método').')';

        // Rastro visible en el panel (la nota del link es interna, nunca se muestra al cliente).
        if ($link && ! str_contains((string) $link->note, $newReference)) {
            try {
                PaymentLink::whereKey($link->id)->update(['note' => trim($link->note."\nCOBRO DUPLICADO: devolver ".$newReference)]);
            } catch (\Throwable $e) {
                Log::warning('payment_alert.note_failed', ['payment_link_id' => $link->id, 'message' => $e->getMessage()]);
            }
        }

        $this->send('duplicate_charge', 'duplicate:'.$newReference,
            '[URGENTE] Cobro duplicado: hay que devolver US$'.number_format($amount, 2),
            'La reserva '.($booking?->reference ?? '(sin reserva)').' ('.($booking?->customer_name ?? '').") YA estaba pagada y entró un segundo cobro.\n\n"
            ."Cobro que vale: {$previous}\n"
            ."Cobro a DEVOLVER: {$newReference} ({$gateway}), US$".number_format($amount, 2)."\n\n"
            ."Qué hacer: entra al panel de {$gateway}, busca ese cobro y devuélvelo completo. Al cliente ya se le dijo que se lo devolveremos.\n"
            .'La reserva no cambió: sigue pagada.',
            ['booking' => $booking?->reference, 'new_reference' => $newReference, 'recorded' => array_values($known), 'amount' => $amount, 'payment_link_id' => $link?->id]);
    }

    /**
     * No se sabe si Culqi cobró. $what = "link de pago abc…" | "compra en la web".
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $buyer
     */
    public function uncertainCharge(string $key, string $what, float $amount, array $buyer, string $detail = '', ?PaymentLink $link = null): void
    {
        $this->send('uncertain_charge', 'uncertain:'.$key,
            '[Revisar] No sabemos si se cobró una tarjeta: US$'.number_format($amount, 2),
            "Se cortó la respuesta de Culqi mientras se cobraba: puede que el dinero SÍ haya entrado.\n\n"
            ."Qué se pagaba: {$what}\n"
            .'Importe: US$'.number_format($amount, 2)."\n"
            .'Cliente: '.self::person($buyer['name'] ?? null, $buyer['email'] ?? null, $buyer['phone'] ?? null)."\n"
            ."Código del intento (sale en los datos del cobro en Culqi): {$key}\n"
            .($detail !== '' ? $detail."\n" : '')
            ."\nEl sistema lo está buscando en Culqi y, en cuanto lo sepa, lo resuelve o te avisa. NO le pidas al cliente que vuelva a pagar hasta entonces.\n"
            .($link ? 'Si quieres resolverlo ya: panel > Links de pago > este link ("Verificando cobro") > "Revisar cobro en Culqi".' : 'Si quieres comprobarlo ya, busca el importe y el correo del cliente en tu panel de Culqi.'),
            ['attempt' => $key, 'payment_link_id' => $link?->id, 'amount' => $amount]);
    }

    /** Aviso libre (cobro sin reserva, reserva cancelada que recibe dinero, etc.). */
    public function notify(string $type, string $key, string $subject, string $body, array $context = [], string $level = 'critical'): void
    {
        $this->send($type, $type.':'.$key, $subject, $body, $context, $level);
    }

    public static function gatewayName(string $reference): string
    {
        return str_starts_with($reference, 'chr_') ? 'Culqi' : 'PayPal';
    }

    public static function person(?string ...$parts): string
    {
        return implode(' · ', array_filter($parts)) ?: '(sin datos)';
    }

    private function send(string $type, string $key, string $subject, string $body, array $context, string $level = 'critical'): void
    {
        $cacheKey = 'payment-alert:'.sha1($key);

        try {
            if (! Cache::add($cacheKey, 1, now()->addDays(60))) {
                return;
            }
        } catch (\Throwable $e) {
            // Sin caché es mejor repetir un aviso que perderlo.
        }

        Log::log($level, 'payment.incident.'.$type, $context);

        try {
            $recipients = $this->notifier->adminRecipients();

            if ($recipients !== []) {
                // Saltos de línea fuera del asunto (llevan datos del cliente).
                Mail::to($recipients)->send(new PaymentIncidentAdmin($type, preg_replace('/\s+/', ' ', $subject).' — Lima View Tours', $body));
            }
        } catch (\Throwable $e) {
            Cache::forget($cacheKey); // que el próximo intento (webhook/cron) lo vuelva a mandar
            Log::error('payment.incident.email_failed', ['type' => $type, 'message' => $e->getMessage()]);
        }
    }
}
