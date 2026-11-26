<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Tour;
use Illuminate\Support\Collection;

/**
 * Datos REALES que necesita el carrito/checkout final (resources/views/checkout.blade.php,
 * maqueta Final_final_carrito, 25-nov-2026): ventana "¿Qué incluye?" por tour, recomendados
 * y configuración de las ventanas de editar / añadir. Nada de textos de ejemplo: si un bloque
 * no tiene datos en el admin, llega vacío y la vista lo oculta.
 */
class CartPageData
{
    /** ¿Algún tour del carrito ofrece recojo? Sin columna (migración pendiente) => sí, como el default. */
    public static function cartHasPickup(Collection $items): bool
    {
        $ids = $items->pluck('tour_id')->filter()->unique()->all();
        if ($ids === [] || ! TourFlags::has('pickup_included')) {
            return true;
        }

        $tours = Tour::query()->whereIn('id', $ids)->get(['id', 'pickup_included']);

        return $tours->isEmpty() || $tours->contains(fn (Tour $t) => (bool) $t->pickup_included);
    }

    /**
     * Contenido de la ventana "¿Qué incluye?" de un tour. Cada bloque puede venir vacío.
     *
     * @return array{city: ?string, includes: list<string>, excludes: list<string>, schedule: list<string>, cancellation: ?string}
     */
    public static function details(Tour $tour, ?string $slot, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $clean = fn ($list) => array_values(array_filter(array_map(
            fn ($i) => trim((string) (is_array($i) ? ($i['label'] ?? $i[0] ?? '') : $i)),
            is_array($list) ? $list : []
        ), fn ($t) => $t !== ''));

        // Horario y recojo: horarios reales del tour + recojo + nota del admin.
        $schedule = [];
        $slots = BookingCalendar::slots($tour);
        if ($slots !== []) {
            $labels = array_map(fn (string $t) => BookingCalendar::timeLabel($t, $locale), $slots);
            $schedule[] = __('checkout_ui.cf_sheet_start', ['time' => implode(' / ', $labels)], $locale);
        }
        if ((bool) ($tour->pickup_included ?? true)) {
            $schedule[] = __('checkout_ui.cf_sheet_pickup_included', [], $locale);
        }
        $note = trim((string) $tour->localized('notes', $locale));
        if ($note !== '') {
            $schedule[] = $note;
        }

        $cancellation = null;
        if ((bool) ($tour->free_cancellation ?? true)) {
            $cancellation = __('checkout_payment.cancellation_full', [], $locale);
        }

        return [
            'city' => $tour->cardLocation($locale),
            'includes' => $clean($tour->localized('includes', $locale)),
            'excludes' => $clean($tour->localized('excludes', $locale)),
            'schedule' => $schedule,
            'cancellation' => $cancellation,
        ];
    }

    /**
     * Tours activos recomendados (máx. $limit), sin los que ya están en el carrito.
     * Prioriza los del mismo destino/región que el carrito; completa con destacados y el resto.
     * Carrito vacío => los destacados primero.
     *
     * @return Collection<int, Tour>
     */
    public static function recommended(Collection $items, int $limit = 3): Collection
    {
        $inCart = $items->pluck('tour_id')->filter()->unique()->all();
        $regionIds = $inCart === []
            ? []
            : Tour::query()->whereIn('id', $inCart)->pluck('region_id')->filter()->unique()->all();

        return Tour::published()
            ->with('region')
            ->when($inCart !== [], fn ($q) => $q->whereNotIn('id', $inCart))
            ->ordered()
            ->get()
            ->sortBy(fn (Tour $t) => [
                in_array($t->region_id, $regionIds, true) ? 0 : 1,
                $t->is_featured ? 0 : 1,
            ])
            ->take($limit)
            ->values();
    }

    /**
     * Lo que el JS necesita para abrir "Configura tu tour" / "Editar": título, precio, primer día
     * reservable, horarios reales y su disponibilidad (hoy / otros días). Todo viene del servidor.
     *
     * @return array<string, mixed>
     */
    public static function configFor(Tour $tour): array
    {
        $av = BookingCalendar::availability($tour);

        return [
            'tour_id' => $tour->id,
            'title' => $tour->title,
            'price' => (float) $tour->price,
            'min_date' => $av['min_date'],
            'max_date' => $av['max_date'],
            'today' => $av['today'],
            'slots' => array_map(fn (string $t) => ['value' => $t, 'label' => $av['labels'][$t] ?? BookingCalendar::timeLabel($t)], $av['slots']),
            'today_slots' => $av['today_slots'],
            'multiple_slots' => $av['multiple_slots'],
            'default_time' => BookingCalendar::hasOwnDepartureTime($tour) ? $av['default_time'] : null,
        ];
    }

    /** Textos legales reales de Ajustes → Datos legales para la ventana de condiciones. */
    public static function legal(?string $locale = null): array
    {
        $locale ??= app()->getLocale();

        return [
            'cancellation' => trim((string) Setting::getLocalized('legal_cancellation_summary', $locale)),
            'refund_days' => trim((string) Setting::get('legal_refund_days')),
        ];
    }
}
