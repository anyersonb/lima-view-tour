<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\MarketingOptout;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Venta cruzada: al día siguiente de reservar (13:00 Lima) se le envía al cliente un correo
 * con los tours que el admin eligió en "Tours para recomendar" de cada tour reservado.
 *
 * Reglas: solo reservas pagadas o con adelanto y no canceladas; una vez por reserva
 * (bookings.cross_sell_sent_at); nunca se ofrece un tour que el cliente ya reservó; solo
 * tours publicados; un correo por cliente; nada a quien se dio de baja.
 */
final class CrossSell
{
    /** Máximo de tours en un correo. */
    public const MAX_TOURS = 3;

    /** Días hacia atrás que se revisan (1 = solo ayer; 2 = ayer y anteayer, por si el cron falló un día). */
    public const LOOKBACK_DAYS = 2;

    public static function ready(): bool
    {
        static $ready = null;

        if ($ready !== true) {
            $ready = Schema::hasTable('tour_recommendations')
                && Schema::hasTable('marketing_optouts')
                && Schema::hasColumn('bookings', 'cross_sell_sent_at');
        }

        return $ready;
    }

    /** Reservas que hoy toca revisar: hechas ayer (o anteayer, si el cron falló) en hora de Lima. */
    public static function dueBookings(?Carbon $today = null): Builder
    {
        $tz = BookingCalendar::timezone();
        $today = ($today ?? BookingCalendar::today())->copy()->timezone($tz)->startOfDay();
        $from = $today->copy()->subDays(self::LOOKBACK_DAYS)->utc();
        $to = $today->copy()->utc();

        return Booking::query()
            ->with('tour')
            ->whereNull('cross_sell_sent_at')
            ->whereIn('payment_status', ['paid', 'partial'])
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('customer_email')
            ->where('customer_email', '!=', '')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderBy('id');
    }

    /**
     * Tours a recomendar para las reservas de un mismo cliente: los elegidos en cada tour
     * reservado, sin repetir, sin los que ya reservó (cualquier reserva no cancelada con ese
     * correo) y solo publicados. Como máximo MAX_TOURS.
     *
     * @param  Collection<int, Booking>  $bookings
     * @return Collection<int, Tour>
     */
    public static function toursFor(Collection $bookings): Collection
    {
        $email = MarketingOptout::normalize($bookings->first()?->customer_email);

        $alreadyBooked = Booking::query()
            ->whereRaw('LOWER(customer_email) = ?', [$email])
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('tour_id')
            ->pluck('tour_id')
            ->merge($bookings->pluck('tour_id'))
            ->filter()
            ->unique()
            ->all();

        $tourIds = $bookings->pluck('tour_id')->filter()->unique()->values();

        if ($tourIds->isEmpty()) {
            return collect();
        }

        $tours = Tour::query()
            ->whereIn('id', $tourIds)
            ->with(['recommendedTours' => fn ($q) => $q->published()])
            ->get()
            ->sortBy(fn (Tour $t) => $tourIds->search($t->id));

        return $tours
            ->flatMap(fn (Tour $t) => $t->recommendedTours->sortBy(fn (Tour $r) => $r->pivot->id))
            ->reject(fn (Tour $t) => in_array($t->id, $alreadyBooked, true))
            ->unique('id')
            ->take(self::MAX_TOURS)
            ->values();
    }

    /** Enlace a la ficha con la marca de campaña, para medir las ventas que trae el correo. */
    public static function tourUrl(Tour $tour, string $locale): string
    {
        $locale = in_array($locale, ['es', 'en', 'pt'], true) ? $locale : 'es';

        return route('tours.show', ['locale' => $locale, 'slug' => $tour->slugFor($locale)])
            .'?utm_source=email&utm_medium=email&utm_campaign=venta-cruzada';
    }
}
