<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\PaymentLink;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reserva duplicada (21-dic-2026, caso LVT-3WRUJ9PX / LVT-HIJPZIC8): el operador crea la reserva a mano
 * (sin pagar), el cliente entra a la web y vuelve a comprar el mismo tour, misma fecha, y paga. Quedaban
 * dos reservas: la pagada y la del operador "sin pagar", con su link de pago activo (riesgo de cobro doble).
 *
 * Cuando entra una reserva PAGADA (total o adelanto), las reservas anteriores del MISMO correo, MISMO tour
 * y MISMA fecha que siguen sin pagar (sin ningún cobro ni referencia de pago) se anulan solas, con una nota,
 * y sus links de pago pendientes se cancelan. Nunca toca una reserva con algo cobrado ni un link en
 * verificación de cobro. Nunca lanza: un fallo aquí no puede tumbar un pago ya hecho.
 */
class DuplicateBookingResolver
{
    /**
     * @param  Collection<int, Booking>  $newBookings
     * @return array<int, string> referencias anuladas
     */
    public function supersede(Collection $newBookings): array
    {
        $cancelled = [];

        try {
            foreach ($newBookings as $new) {
                if (! $new instanceof Booking || ! in_array($new->payment_status, ['paid', 'partial'], true)) {
                    continue;
                }

                $email = mb_strtolower(trim((string) $new->customer_email));
                if ($email === '' || ! $new->tour_id || ! $new->travel_date) {
                    continue;
                }

                $candidates = Booking::query()
                    ->where('id', '<>', $new->id)
                    ->where('id', '<', $new->id)
                    ->where('tour_id', $new->tour_id)
                    ->whereDate('travel_date', $new->travel_date->toDateString())
                    ->whereRaw('LOWER(TRIM(customer_email)) = ?', [$email])
                    ->where('payment_status', 'pending')
                    ->whereNotIn('status', ['cancelled', 'completed'])
                    ->where(fn ($q) => $q->whereNull('payment_reference')->orWhere('payment_reference', ''))
                    ->where(fn ($q) => $q->whereNull('amount_paid')->orWhere('amount_paid', '<=', 0))
                    ->get();

                foreach ($candidates as $old) {
                    $done = DB::transaction(function () use ($old, $new): bool {
                        $fresh = Booking::query()->lockForUpdate()->find($old->id);

                        if (! $fresh || $fresh->payment_status !== 'pending' || in_array($fresh->status, ['cancelled', 'completed'], true)
                            || trim((string) $fresh->payment_reference) !== '' || (float) $fresh->amount_paid > 0) {
                            return false;
                        }

                        // Un intento de cobro en curso sobre su link: no se toca (lo resuelve el operador).
                        if (PaymentLink::verifyingForBooking($fresh->id)) {
                            return false;
                        }

                        PaymentLink::query()
                            ->where('booking_id', $fresh->id)
                            ->where('status', 'pending')
                            ->update(['status' => 'cancelled']);

                        $note = 'Anulada automáticamente: el cliente pagó el mismo tour y fecha en la reserva '.$new->reference.'.';
                        $fresh->forceFill([
                            'status' => 'cancelled',
                            'notes' => trim(((string) $fresh->notes !== '' ? $fresh->notes."\n" : '').$note),
                        ])->save();

                        return true;
                    });

                    if ($done) {
                        $cancelled[] = $old->reference;
                        Log::warning('booking.duplicate_superseded', [
                            'cancelled' => $old->reference,
                            'paid' => $new->reference,
                        ]);
                    }
                }
            }
        } catch (Throwable $e) {
            Log::error('booking.duplicate_supersede_failed', ['error' => $e->getMessage()]);
        }

        return $cancelled;
    }
}
