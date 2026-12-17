<?php

namespace App\Services;

use App\Exceptions\CartConversionException;
use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\Tour;
use App\Support\TourLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Convertir en reserva" y "Cerrar sin crear reserva" de un carrito abandonado (panel).
 *
 * Reglas:
 *  - Todo sale del carrito guardado en la base de datos: la URL solo dice QUÉ carrito y QUÉ tour.
 *  - Abrir el formulario no cambia nada; el carrito pasa a "converted" SOLO cuando la reserva se guarda.
 *  - Un carrito con varios tours se convierte de a un tour; queda activo hasta que todos tengan reserva.
 *  - El carrito se bloquea (lockForUpdate) al guardar: dos clics o dos operadores no crean dos reservas del
 *    mismo tour del carrito.
 *  - Nada de esto crea cobros ni links de pago.
 */
class AbandonedCartConversionService
{
    /** ¿Se puede convertir (migración corrida)? */
    public function available(): bool
    {
        return AbandonedCart::hasConversionColumns();
    }

    /**
     * Comprueba que ese tour del carrito se pueda convertir ahora.
     *
     * @throws CartConversionException
     */
    public function assertConvertible(AbandonedCart $cart, string $rowKey): void
    {
        if (! $this->available()) {
            throw new CartConversionException('Falta aplicar una actualización de la base de datos para convertir carritos. Avisa al equipo técnico.');
        }

        if ($cart->isConverted() && ! $cart->canConvert()) {
            throw new CartConversionException('Este carrito ya se convirtió en reserva.');
        }

        if (! array_key_exists($rowKey, $cart->rows())) {
            throw new CartConversionException('Ese tour ya no está en el carrito.');
        }

        if (array_key_exists($rowKey, $cart->convertedRows())) {
            throw new CartConversionException('Ese tour del carrito ya tiene una reserva.');
        }
    }

    /**
     * Carga el carrito BLOQUEADO (usar dentro de una transacción) y comprueba que siga convertible.
     *
     * @throws CartConversionException
     */
    public function lockConvertible(int $cartId, string $rowKey): AbandonedCart
    {
        $cart = AbandonedCart::query()->whereKey($cartId)->lockForUpdate()->first();

        if (! $cart) {
            throw new CartConversionException('El carrito ya no existe.');
        }

        $this->assertConvertible($cart, $rowKey);

        return $cart;
    }

    /**
     * Datos para precargar el formulario de reserva + avisos para el operador.
     *
     * @return array{state: array<string, mixed>, notices: list<array{type: string, title: string, body: string}>}
     */
    public function prefill(AbandonedCart $cart, string $rowKey): array
    {
        $this->assertConvertible($cart, $rowKey);

        $item = $cart->rows()[$rowKey];
        $notices = [];

        $tour = ! empty($item['tour_id']) ? Tour::query()->find($item['tour_id']) : null;
        $locale = in_array($cart->locale, ['es', 'en', 'pt'], true) ? $cart->locale : 'es';
        $adults = (int) ($item['adults'] ?? 1);
        $children = (int) ($item['children'] ?? 0);
        $unit = round((float) ($item['unit_price'] ?? 0), 2);
        $extras = $this->extrasOf($item);
        $extrasTotal = $this->extrasTotal($extras);

        $state = [
            'customer_name' => $cart->name,
            'customer_email' => $cart->email,
            'customer_phone' => $cart->effective_phone,
            'locale' => $locale,
            'use_custom_tour' => $tour === null,
            'tour_id' => $tour?->id,
            'tour_title_snapshot' => $tour?->title_es ?: (string) ($item['title_snapshot'] ?? ''),
            'travel_date' => $item['travel_date'] ?? null,
            'departure_slot' => $item['departure_slot'] ?? null,
            'adults' => $adults,
            'children' => $children,
            'unit_price' => number_format($unit, 2, '.', ''),
            'extras_total' => number_format($extrasTotal, 2, '.', ''),
            'discount_amount' => 0,
            'total_price' => number_format($this->total($unit, $adults + $children, null, 0, $extrasTotal), 2, '.', ''),
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'pay_later',
            'currency' => 'USD',
        ];

        if (TourLanguage::hasColumn()) {
            $state['tour_language'] = TourLanguage::resolve(null, $locale);
        }

        if ($tour === null) {
            $state['custom_tour_details'] = 'Tour que el cliente tenía en el carrito y que ya no está en el catálogo. Revisa el nombre, el precio y los detalles antes de guardar.';
            $notices[] = [
                'type' => 'warning',
                'title' => 'Ese tour ya no está en el catálogo',
                'body' => 'Lo dejamos como tour personalizado con el nombre y el precio que tenía el carrito. Revísalos antes de guardar.',
            ];
        } elseif (abs((float) $tour->price - $unit) > 0.004) {
            $notices[] = [
                'type' => 'warning',
                'title' => 'El precio del tour cambió',
                'body' => 'El cliente lo vio a US$'.number_format($unit, 2).' por persona y hoy cuesta US$'.number_format((float) $tour->price, 2).'. Usamos el precio que vio el cliente; cámbialo si corresponde.',
            ];
        }

        if ($extras !== []) {
            $names = collect($extras)->map(fn (array $e) => ($e['name'] ?? 'Extra').' (US$'.number_format((float) ($e['total'] ?? 0), 2).')')->implode(', ');

            if ($this->extrasColumns()) {
                $notices[] = [
                    'type' => 'info',
                    'title' => 'El carrito traía extras',
                    'body' => "Se guardarán con la reserva y ya están sumados al total: {$names}. Si cambias el número de pasajeros, el importe de los extras no se recalcula.",
                ];
            } else {
                $state['notes'] = 'Extras que el cliente tenía en el carrito (no se pudieron guardar como extras): '.$names.'.';
                $notices[] = [
                    'type' => 'warning',
                    'title' => 'No se pueden guardar los extras',
                    'body' => "El carrito traía extras ({$names}) pero falta una actualización de la base de datos para guardarlos. Los anotamos en las notas y NO están sumados al total: súmalos a mano si corresponde.",
                ];
            }
        }

        if ((float) $cart->subtotal > 0 && (float) $cart->total + 0.004 < (float) $cart->subtotal) {
            $notices[] = [
                'type' => 'warning',
                'title' => 'El carrito tenía un descuento',
                'body' => 'El cliente tenía'.($cart->coupon_code ? " el cupón {$cart->coupon_code}" : ' un descuento').' (US$'.number_format((float) $cart->subtotal - (float) $cart->total, 2).' en todo el carrito). No lo aplicamos solo: si corresponde, usa "Oferta / descuento especial".',
            ];
        }

        $others = count($cart->pendingRows()) - 1;
        if ($others > 0) {
            $notices[] = [
                'type' => 'info',
                'title' => "El carrito tiene {$others} tour(s) más",
                'body' => 'Esta reserva es solo de este tour. Vuelve al carrito para crear la reserva de los demás.',
            ];
        }

        if (blank($cart->email)) {
            $notices[] = [
                'type' => 'warning',
                'title' => 'El carrito no tiene correo',
                'body' => 'Pídele el correo al cliente y escríbelo antes de guardar.',
            ];
        }

        return ['state' => $state, 'notices' => $notices];
    }

    /**
     * Completa los datos que NO deben venir del formulario: extras y total. Los extras salen del carrito
     * guardado (nunca de la petición) y el total se recalcula aquí.
     *
     * @param  array<string, mixed>  $data  datos validados del formulario
     * @return array<string, mixed>
     */
    public function serverSideFields(AbandonedCart $cart, string $rowKey, array $data): array
    {
        $item = $cart->rows()[$rowKey] ?? [];
        $extras = $this->extrasOf($item);
        $extrasTotal = 0.0;

        if ($this->extrasColumns()) {
            $extrasTotal = $this->extrasTotal($extras);
            if ($extras !== []) {
                $data['extras'] = array_values($extras);
            }
            $data['extras_total'] = number_format($extrasTotal, 2, '.', '');
        } else {
            unset($data['extras_total']);
        }

        $pax = max(0, (int) ($data['adults'] ?? 0)) + max(0, (int) ($data['children'] ?? 0));
        $type = in_array($data['discount_type'] ?? null, ['percent', 'fixed'], true) ? $data['discount_type'] : null;
        $gross = round((float) ($data['unit_price'] ?? 0) * $pax, 2);
        $discount = $this->discount($gross, $type, (float) ($data['discount_value'] ?? 0));

        $data['discount_amount'] = number_format($discount, 2, '.', '');
        $data['total_price'] = number_format($this->total((float) ($data['unit_price'] ?? 0), $pax, $type, (float) ($data['discount_value'] ?? 0), $extrasTotal), 2, '.', '');

        return $data;
    }

    /**
     * Registra que ese tour del carrito ya tiene reserva. Llamar DENTRO de la transacción en la que se
     * creó la reserva, con el carrito devuelto por lockConvertible().
     */
    public function recordConversion(AbandonedCart $cart, string $rowKey, Booking $booking): void
    {
        $rows = $cart->convertedRows();
        $rows[$rowKey] = $booking->id;

        $cart->converted_rows = $rows;

        if (! $cart->booking_id) {
            $cart->booking_id = $booking->id;
        }

        // Cuando TODOS los tours tienen reserva, el carrito se cierra.
        if (array_diff_key($cart->rows(), $rows) === []) {
            $cart->status = 'converted';
            $cart->converted_at ??= now(); // si ya se había cerrado a mano, se respeta esa fecha
            $cart->converted_via = 'panel';
        }

        $cart->save();
    }

    /**
     * "Cerrar sin crear reserva": cierra el carrito sin crear reserva ni cobro; opcionalmente lo enlaza a una
     * reserva que ya existe. Si no se enlaza ninguna, después todavía se puede convertir.
     *
     * @return bool false si el carrito ya estaba convertido (no se toca nada)
     */
    public function markSold(int $cartId, ?int $bookingId = null): bool
    {
        return DB::transaction(function () use ($cartId, $bookingId): bool {
            $cart = AbandonedCart::query()->whereKey($cartId)->lockForUpdate()->first();

            if (! $cart || $cart->isConverted()) {
                return false;
            }

            if ($bookingId !== null && ! Booking::query()->whereKey($bookingId)->exists()) {
                throw new CartConversionException('Esa reserva ya no existe.');
            }

            $cart->status = 'converted';
            $cart->converted_at = now();

            if ($this->available()) {
                $cart->converted_via = 'manual_sale';
                if ($bookingId !== null) {
                    $cart->booking_id = $bookingId;
                }
            }

            $cart->save();

            return true;
        });
    }

    private function extrasColumns(): bool
    {
        return Schema::hasColumn('bookings', 'extras') && Schema::hasColumn('bookings', 'extras_total');
    }

    /** @return list<array<string, mixed>> */
    private function extrasOf(array $item): array
    {
        return array_values(array_filter((array) ($item['extras'] ?? []), 'is_array'));
    }

    private function extrasTotal(array $extras): float
    {
        return round((float) array_sum(array_map(fn (array $e) => (float) ($e['total'] ?? 0), $extras)), 2);
    }

    private function discount(float $gross, ?string $type, float $value): float
    {
        return match ($type) {
            'percent' => round($gross * min(max($value, 0), 100) / 100, 2),
            'fixed' => min(round(max($value, 0), 2), $gross),
            default => 0.0,
        };
    }

    /** Misma cuenta que el formulario de reserva: (precio × pasajeros) − descuento + extras. */
    private function total(float $unit, int $pax, ?string $type, float $value, float $extrasTotal): float
    {
        $gross = round($unit * max(0, $pax), 2);

        return max(0, round($gross - $this->discount($gross, $type, $value) + max(0, $extrasTotal), 2));
    }
}
