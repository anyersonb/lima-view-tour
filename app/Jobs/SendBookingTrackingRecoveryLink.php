<?php

namespace App\Jobs;

use App\Mail\BookingTrackingLink;
use App\Models\Booking;
use App\Support\BookingTracking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * "Perdí mi enlace" (pentest 28-nov-2026, F4: oráculo de tiempo).
 *
 * El formulario SIEMPRE encola este trabajo, coincidan o no referencia y correo: la
 * búsqueda y el envío (DNS MX + SMTP, 1-3 s) ocurren fuera de la petición, así que el
 * tiempo de respuesta es el mismo en ambos casos sin depender del SAPI del hosting.
 * Va a la conexión `database`, cola `tracking`, que vacía schedule:run cada minuto
 * (prod no tiene worker permanente). Si la tabla `jobs` aún no existe, el controlador
 * cae al envío tras la respuesta (comportamiento anterior).
 */
class SendBookingTrackingRecoveryLink implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // Fallos de envío se registran (no se reintenta: el turista puede volver a pedirlo).
    public int $tries = 1;

    public function __construct(
        public readonly string $reference,
        public readonly string $email,
    ) {}

    public function handle(): void
    {
        $booking = Booking::query()
            ->where('reference', $this->reference)
            ->whereRaw('LOWER(customer_email) = ?', [$this->email])
            ->first();

        if ($booking === null) {
            return;
        }

        // El enlace (y el logo del correo) salen siempre de APP_URL (F1), nunca del Host de una petición.
        // En el worker es lo normal; en el envío de respaldo tras la respuesta ya no afecta a la página.
        URL::forceRootUrl(rtrim((string) config('app.url'), '/'));

        try {
            $url = BookingTracking::url($booking);

            if ($url === null) {
                return;
            }

            $booking->loadMissing('tour');
            Mail::to($booking->customer_email)->send(new BookingTrackingLink($booking, $url));
        } catch (\Throwable $e) {
            Log::warning('booking_tracking.recover_mail_failed', ['booking' => $booking->reference, 'message' => $e->getMessage()]);
        }
    }
}
