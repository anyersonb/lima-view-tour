<?php

namespace App\Services;

use App\Exceptions\CartConversionException;
use App\Models\AbandonedCart;
use App\Models\Customer;
use App\Models\Tour;
use App\Support\BookingCalendar;
use Illuminate\Support\Facades\DB;

/**
 * Edición a mano de un carrito abandonado (panel).
 *
 * Reglas:
 *  - Solo se tocan los tours SIN reserva; los que ya la tienen se conservan tal cual.
 *  - El precio nunca sale del formulario: el cliente puede pagar este carrito desde su enlace. Un tour que ya
 *    estaba mantiene el precio que vio el cliente; uno nuevo o cambiado usa el del catálogo.
 *  - Un tour que no se cambió se guarda idéntico (extras incluidos).
 *  - Guardar no envía correos ni crea reservas o cobros, y no mueve la fecha de "última actividad".
 */
class AbandonedCartEditor
{
    public function __construct(private readonly CartService $cart) {}

    /** Huella de lo que se abrió en pantalla: si cambia antes de guardar, alguien (o el cliente) lo modificó. */
    public function fingerprint(AbandonedCart $cart): string
    {
        return md5(json_encode([
            $cart->status, $cart->name, $cart->email, $cart->phone, $cart->locale,
            $cart->items, $cart->converted_rows, $cart->booking_id,
        ]));
    }

    /** @return list<array<string, mixed>> filas para el formulario (solo tours sin reserva) */
    public function formRows(AbandonedCart $cart): array
    {
        $existing = Tour::query()->whereKey(array_filter(array_column($cart->pendingRows(), 'tour_id')))->pluck('id')->all();

        return array_values(array_map(fn (string $key, array $i): array => [
            'key' => $key,
            'missing_tour' => in_array((int) ($i['tour_id'] ?? 0), $existing, true) ? null : (string) ($i['title_snapshot'] ?? 'Tour'),
            'tour_id' => in_array((int) ($i['tour_id'] ?? 0), $existing, true) ? (int) $i['tour_id'] : null,
            'travel_date' => ($i['travel_date'] ?? null) ?: null,
            'departure_slot' => ($i['departure_slot'] ?? null) ?: null,
            'adults' => (int) ($i['adults'] ?? 1),
            'children' => (int) ($i['children'] ?? 0),
        ], array_map('strval', array_keys($cart->pendingRows())), $cart->pendingRows()));
    }

    /**
     * @param  array<string, mixed>  $data  name, email, phone, locale y rows
     *
     * @throws CartConversionException
     */
    public function save(int $cartId, array $data, string $fingerprint): AbandonedCart
    {
        return DB::transaction(function () use ($cartId, $data, $fingerprint): AbandonedCart {
            $cart = AbandonedCart::query()->whereKey($cartId)->lockForUpdate()->first();

            if (! $cart) {
                throw new CartConversionException('El carrito ya no existe.');
            }
            if (! $cart->canConvert()) {
                throw new CartConversionException('Este carrito ya tiene su reserva. Los cambios se hacen en la reserva.');
            }
            if ($this->fingerprint($cart) !== $fingerprint) {
                throw new CartConversionException('El carrito cambió mientras lo editabas (el cliente u otra persona). Recarga la página y vuelve a hacer los cambios.');
            }

            $items = $this->buildItems($cart, array_values((array) ($data['rows'] ?? [])));
            $email = trim((string) ($data['email'] ?? '')) ?: null;

            // Otro correo = otro cliente: el perfil enlazado (y su teléfono) ya no corresponde.
            if (mb_strtolower((string) $email) !== mb_strtolower((string) $cart->email)) {
                $cart->customer_id = $email ? Customer::query()->where('email', $email)->value('id') : null;
            }

            if ($items !== null) {
                $discount = max(0, round((float) $cart->subtotal - (float) $cart->total, 2));
                $subtotal = round((float) array_sum(array_column($items, 'subtotal')), 2);
                $cart->items = $items;
                $cart->subtotal = $subtotal;
                $cart->total = max(0, round($subtotal - $discount, 2));
            }

            $cart->email = $email;
            $cart->name = trim((string) ($data['name'] ?? '')) ?: null;
            $cart->phone = trim((string) ($data['phone'] ?? '')) ?: null;
            $cart->locale = in_array($data['locale'] ?? null, ['es', 'en', 'pt'], true) ? $data['locale'] : $cart->locale;
            $cart->save();

            return $cart;
        });
    }

    /**
     * Ítems completos del carrito, o null si ningún tour cambió.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>|null
     */
    private function buildItems(AbandonedCart $cart, array $rows): ?array
    {
        $pending = $cart->pendingRows();
        $result = array_intersect_key($cart->rows(), $cart->convertedRows());
        $seen = [];
        $changed = false;

        if ($rows === []) {
            throw new CartConversionException('El carrito debe tener al menos un tour sin reserva.');
        }

        foreach ($rows as $row) {
            $key = (string) ($row['key'] ?? '');
            $original = $key !== '' && ! isset($seen[$key]) ? ($pending[$key] ?? null) : null;
            if ($original !== null) {
                $seen[$key] = true;
            }

            $item = $this->buildItem($cart, $row, $original);
            $newKey = $item === $original ? $key : AbandonedCart::rowKey($item);

            if (isset($result[$newKey])) {
                throw new CartConversionException('«'.($item['title_snapshot'] ?? 'Tour').'» está repetido con la misma fecha y horario. Junta los pasajeros en uno solo.');
            }

            $changed = $changed || $item !== $original;
            $result[$newKey] = $item;
        }

        return $changed || count($seen) !== count($pending) ? array_values($result) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>|null  $original
     * @return array<string, mixed>
     */
    private function buildItem(AbandonedCart $cart, array $row, ?array $original): array
    {
        $tour = ! empty($row['tour_id']) ? Tour::query()->find((int) $row['tour_id']) : null;
        $adults = (int) ($row['adults'] ?? 0);
        $children = (int) ($row['children'] ?? 0);
        $date = ! empty($row['travel_date']) ? substr((string) $row['travel_date'], 0, 10) : '';

        if ($tour === null && $original === null) {
            throw new CartConversionException('Elige el tour en cada fila.');
        }

        $title = $tour?->title_es ?? (string) ($original['title_snapshot'] ?? 'Tour');

        if ($adults < 1 || $children < 0 || $adults + $children > CartService::MAX_PAX_PER_ROW) {
            throw new CartConversionException("«{$title}»: debe haber al menos 1 adulto y como máximo ".CartService::MAX_PAX_PER_ROW.' personas.');
        }

        $sameTour = $original !== null && ($tour === null || (int) ($original['tour_id'] ?? 0) === $tour->id);
        $sameDate = $original !== null && $date === (string) ($original['travel_date'] ?? '');
        $oldSlot = ($original['departure_slot'] ?? null) ?: null;
        // Tour con un solo horario: el formulario no lo pregunta, se asigna solo.
        $slot = $tour === null ? $oldSlot : BookingCalendar::resolveSlot($tour, ($row['departure_slot'] ?? null) ?: null);
        $asked = $tour !== null && BookingCalendar::hasMultipleSlots($tour);
        $sameSlot = $sameTour && (! $asked || (($row['departure_slot'] ?? null) ?: null) === $oldSlot);

        if ($sameTour && $sameDate && $sameSlot && $adults === (int) ($original['adults'] ?? 0) && $children === (int) ($original['children'] ?? 0)) {
            return $original;
        }

        if ($date === '') {
            throw new CartConversionException("«{$title}»: elige la fecha del tour.");
        }
        if (! $sameDate && $date < BookingCalendar::today()->toDateString()) {
            throw new CartConversionException("«{$title}»: la fecha no puede ser pasada.");
        }
        if ($asked && $slot === null) {
            throw new CartConversionException("«{$title}»: elige el horario de salida.");
        }

        if ($sameTour) {
            $item = $original;
        } else {
            $item = [
                'tour_id' => $tour->id,
                'title_snapshot' => $tour->{'title_'.$cart->locale} ?: $tour->title_es,
                'cover_image' => $tour->cover_image,
                'duration' => $tour->duration,
                'language' => $tour->language,
                'group_type' => $tour->group_type,
                'unit_price' => (float) $tour->price,
                'extras' => [],
                'extras_total' => 0.0,
            ];
        }

        $item['adults'] = $adults;
        $item['children'] = $children;
        $item['travel_date'] = $date;
        $item['departure_slot'] = $slot;
        $item['row_id'] = $this->cart->buildRowId((int) ($item['tour_id'] ?? 0), $date, $slot);

        // Con tour en catálogo, los extras por persona se recalculan; sin él, se respeta su importe.
        return $tour !== null
            ? $this->cart->withTotals($item, null, true)
            : $this->cart->withTotals($item, (float) ($item['extras_total'] ?? 0));
    }
}
