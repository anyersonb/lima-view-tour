<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\PaymentLink;
use App\Support\BookingCalendar;
use App\Models\BlockedDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Núcleo común (PayPal, Culqi y los webhooks) de "un link SUELTO ya cobrado
 * crea su reserva UNA sola vez".
 *
 * Toma el lock de la fila del link (el mismo que usan los dos flujos síncronos
 * y los webhooks) y, ya con el lock:
 *  - si el link tiene booking_id, reutiliza esa reserva;
 *  - si ya existe una Booking con esta misma referencia de cobro (captura/cargo),
 *    la enlaza al link y la reutiliza (red de seguridad N-1);
 *  - si no, crea la reserva con el mismo contrato de datos del checkout.
 *
 * Nunca notifica: el correo se manda FUERA del lock (un SMTP lento no debe
 * retener la transacción), por el llamador, solo si 'created' es true.
 */
class PaymentLinkBookingService
{
    public function __construct(private readonly BookingCreationService $bookingCreator) {}

    /**
     * ¿La fecha fija del link todavía se puede reservar? Se consulta ANTES de cobrar.
     * Los links del operador están exentos del corte diario (decide el operador): solo se rechaza
     * una salida que ya ocurrió (reloj de Lima, hora del tour) o un día bloqueado.
     */
    public static function dateIsBookable(PaymentLink $link): bool
    {
        if (! $link->travel_date) {
            return true;
        }

        $travelDate = $link->travel_date->toDateString();

        return BookingCalendar::isUpcoming($travelDate, $link->tour)
            && ! BlockedDate::isBlocked($travelDate, $link->tour_id);
    }

    /**
     * @param  array{customer_name: string, customer_email: string, customer_phone?: ?string}  $customer
     * @return array{booking: Booking, created: bool, duplicate?: bool, bookings?: Collection, customer?: array}
     */
    public function createForPaidLink(int $linkId, string $reference, array $customer, string $locale): array
    {
        return DB::transaction(function () use ($linkId, $reference, $customer, $locale) {
            $fresh = PaymentLink::where('id', $linkId)->lockForUpdate()->first();

            if ($fresh->booking_id && ($existing = Booking::find($fresh->booking_id))) {
                // Otro cobro distinto del que pagó la reserva: dinero de más, hay que devolverlo.
                $duplicate = (string) $existing->payment_reference !== $reference;

                if ($duplicate) {
                    DB::afterCommit(fn () => app(PaymentAlertService::class)->duplicateCharge($existing, $reference, (float) $fresh->amount, $fresh));
                }

                return ['booking' => $existing, 'created' => false, 'duplicate' => $duplicate];
            }

            $existingBooking = Booking::where('payment_reference', $reference)->first();

            if ($existingBooking) {
                $fresh->forceFill(['booking_id' => $existingBooking->id])->save();

                return ['booking' => $existingBooking, 'created' => false];
            }

            $item = [
                'tour_id' => $fresh->tour_id,
                'title_snapshot' => $fresh->tour?->title_es ?? __('payment_links.generic_tour_name'),
                'travel_date' => $fresh->travel_date?->toDateString(),
                'adults' => $fresh->adults,
                'children' => $fresh->children,
                // El link tiene un monto plano (no precio-por-persona), así que unit_price es una
                // derivada informativa, repartiendo el total entre los pasajeros.
                'unit_price' => round(((float) $fresh->amount) / max(1, $fresh->total_pax), 2),
                'subtotal' => (float) $fresh->amount,
            ];

            $customer = [
                'customer_name' => $customer['customer_name'],
                'customer_email' => $customer['customer_email'],
                'customer_phone' => $customer['customer_phone'] ?? null,
                'travel_date' => $item['travel_date'],
                'pickup_point' => null,
                'pickup_detail' => null,
            ];

            $bookings = $this->bookingCreator->createBookings(
                collect([$item]), $customer, 'payment_link', $reference, true, $locale
            );

            $newBooking = $bookings->first();

            $fresh->forceFill(['booking_id' => $newBooking->id])->save();

            return ['booking' => $newBooking, 'created' => true, 'bookings' => $bookings, 'customer' => $customer];
        });
    }
}
