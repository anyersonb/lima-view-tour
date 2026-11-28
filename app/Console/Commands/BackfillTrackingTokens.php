<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Support\BookingTracking;
use Illuminate\Console\Command;

/**
 * Da token de seguimiento a las reservas anteriores a la función. Criterio de
 * compra: mismo payment_reference + mismo correo comparten token; sin
 * referencia de pago, cada reserva tiene el suyo. Idempotente (solo toca las
 * que no tienen token). Es opcional: la página también lo genera al vuelo.
 */
class BackfillTrackingTokens extends Command
{
    protected $signature = 'lvt:backfill-tracking-tokens {--dry : Solo cuenta, no escribe}';

    protected $description = 'Genera el token de seguimiento de las reservas antiguas (agrupa por payment_reference + correo).';

    public function handle(): int
    {
        if (! BookingTracking::hasColumns()) {
            $this->error('Falta correr la migración 2026_11_27_000001_add_tracking_to_bookings_table.');

            return self::FAILURE;
        }

        $pending = Booking::query()->whereNull('tracking_token')->count();
        $this->info("Reservas sin token: {$pending}");

        if ($this->option('dry') || $pending === 0) {
            return self::SUCCESS;
        }

        $done = 0;

        Booking::query()->whereNull('tracking_token')->orderBy('id')->chunkById(200, function ($rows) use (&$done) {
            foreach ($rows as $booking) {
                // Una fila ya cubierta por el token de un hermano de la compra se salta.
                if (Booking::whereKey($booking->id)->whereNull('tracking_token')->exists()) {
                    BookingTracking::ensureToken($booking);
                    $done++;
                }
            }
        });

        $this->info("Tokens asignados (filas procesadas): {$done}");

        return self::SUCCESS;
    }
}
