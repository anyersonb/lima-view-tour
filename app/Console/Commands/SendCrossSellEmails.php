<?php

namespace App\Console\Commands;

use App\Mail\CrossSellRecommendations;
use App\Models\Booking;
use App\Models\MarketingOptout;
use App\Support\CrossSell;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Venta cruzada: a las 13:00 de Lima, correo con tours recomendados a quien reservó ayer
 * (pagado o con adelanto). Ver App\Support\CrossSell para las reglas.
 */
class SendCrossSellEmails extends Command
{
    protected $signature = 'bookings:send-cross-sell
                            {--dry : Muestra qué se enviaría sin enviar correos ni tocar la BD}';

    protected $description = 'Envía el correo de tours recomendados (venta cruzada) a las reservas pagadas de ayer';

    public function handle(): int
    {
        if (! config('crosssell.enabled', true)) {
            $this->info('Venta cruzada desactivada (crosssell.enabled = false).');

            return self::SUCCESS;
        }

        if (! CrossSell::ready()) {
            $this->warn('Faltan las tablas de venta cruzada (correr las migraciones).');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry');
        $bookings = CrossSell::dueBookings()->limit(300)->get();

        if ($bookings->isEmpty()) {
            $this->info('No hay reservas para recomendar tours.');

            return self::SUCCESS;
        }

        // Un correo por cliente (si reservó varios tours, las recomendaciones se juntan).
        $groups = $bookings->groupBy(fn (Booking $b) => MarketingOptout::normalize($b->customer_email));
        $sent = 0;

        foreach ($groups as $email => $group) {
            $refs = $group->pluck('reference')->implode(', ');

            if (MarketingOptout::has($email)) {
                if (! $dry) {
                    $this->mark($group, 'baja');
                }
                $this->line("{$refs}: se dio de baja, no se envía.");

                continue;
            }

            $tours = CrossSell::toursFor($group);

            if ($tours->isEmpty()) {
                // Sin tours para recomendar: no se marca, por si el admin los elige hoy.
                $this->line("{$refs}: su tour no tiene tours para recomendar.");

                continue;
            }

            if ($dry) {
                $this->line("[dry] {$email} · {$refs} · ".$tours->map(fn ($t) => $t->title_es)->implode(' / '));

                continue;
            }

            // Reclamo atómico: solo quien logra marcar la reserva la envía (evita duplicados).
            $claimed = $group->filter(fn (Booking $b) => Booking::whereKey($b->id)
                ->whereNull('cross_sell_sent_at')
                ->update(['cross_sell_sent_at' => now()]) === 1)->values();

            if ($claimed->isEmpty()) {
                continue;
            }

            try {
                Mail::to($claimed->first()->customer_email)->send(new CrossSellRecommendations($claimed, $tours));
                $sent++;
                Log::info('booking.cross_sell.sent', ['bookings' => $claimed->pluck('reference')->all(), 'tours' => $tours->pluck('id')->all()]);
            } catch (Throwable $e) {
                // Se libera la marca para reintentar mañana (dentro de la ventana de 2 días).
                Booking::whereIn('id', $claimed->pluck('id'))->update(['cross_sell_sent_at' => null]);
                Log::warning('booking.cross_sell.failed', ['bookings' => $claimed->pluck('reference')->all(), 'message' => $e->getMessage()]);
                $this->error("{$refs}: falló el envío (ver log).");
            }
        }

        $this->info($dry ? 'Simulación terminada.' : "Correos de recomendaciones enviados: {$sent}.");

        return self::SUCCESS;
    }

    /** Marca como resueltas sin enviar (el cliente se dio de baja): el panel lo muestra así. */
    private function mark($group, string $why): void
    {
        Booking::whereIn('id', $group->pluck('id'))->whereNull('cross_sell_sent_at')->update(['cross_sell_sent_at' => now()]);
    }
}
