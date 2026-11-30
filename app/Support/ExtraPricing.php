<?php

namespace App\Support;

use App\Models\Extra;
use App\Models\Tour;
use Illuminate\Validation\ValidationException;

/**
 * Precio de los extras de una fila del carrito. ÚNICA fuente del cálculo: el cliente solo
 * envía qué extras quiere (id) y los datos del traslado; el precio, la unidad y el nombre
 * salen siempre de la base de datos. Todo lo que llegue en la petición es hostil.
 *
 * Unidades: per_person = (adultos + niños) × precio · per_adult = adultos × precio ·
 * per_vehicle = 1 × precio (precio fijo del servicio) · per_item = cantidad elegida (1..adultos+niños) × precio.
 * Si el extra pide un dato (requires_note) se guarda limpio en details['note'].
 */
final class ExtraPricing
{
    /** Tope de extras distintos por fila (evita sesiones/peticiones infladas). */
    public const MAX_PER_ROW = 10;

    /**
     * Normaliza lo que llega del formulario (`extras[<id>][selected|direction|date|time]` o una lista
     * de `{id, direction, date, time}`) a una lista segura de selecciones. No consulta la BD.
     *
     * @return list<array{id: int, direction: ?string, date: ?string, time: ?string}>
     */
    public static function normalizeSelection(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $out = [];
        foreach ($input as $key => $entry) {
            if (! is_array($entry)) {
                // extras[]=5 (lista simple de ids)
                $entry = ['id' => $entry];
            }
            if (array_key_exists('selected', $entry) && ! filter_var($entry['selected'], FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $id = $entry['id'] ?? $key;
            if (! is_scalar($id) || ! ctype_digit((string) $id) || (int) $id < 1) {
                continue;
            }
            $out[] = [
                'id' => (int) $id,
                'direction' => isset($entry['direction']) && is_string($entry['direction']) ? trim($entry['direction']) : null,
                'date' => isset($entry['date']) && is_string($entry['date']) ? trim($entry['date']) : null,
                'time' => isset($entry['time']) && is_string($entry['time']) ? trim($entry['time']) : null,
                // Solo per_item: cantidad (texto crudo; resolve() la valida) y dato libre del cliente.
                'qty' => isset($entry['qty']) && is_scalar($entry['qty']) ? trim((string) $entry['qty']) : null,
                'note' => isset($entry['note']) && is_string($entry['note']) ? $entry['note'] : null,
            ];
        }

        return $out;
    }

    /** Selección a partir del snapshot guardado en la fila del carrito (para recalcular al cambiar pasajeros). */
    public static function selectionFromSnapshot(?array $snapshot): array
    {
        $sel = [];
        foreach ((array) $snapshot as $row) {
            if (! is_array($row) || empty($row['id'])) {
                continue;
            }
            $d = is_array($row['details'] ?? null) ? $row['details'] : [];
            $sel[] = [
                'id' => (int) $row['id'],
                'direction' => $d['direction'] ?? null,
                'date' => $d['date'] ?? null,
                'time' => $d['time'] ?? null,
                'qty' => isset($row['quantity']) ? (string) (int) $row['quantity'] : null,
                'note' => isset($d['note']) && is_string($d['note']) ? $d['note'] : null,
            ];
        }

        return $sel;
    }

    /**
     * Calcula los extras de la fila. Con $strict = true (alta desde la ficha) un extra inválido
     * lanza ValidationException; con false (recálculo de una fila existente) se descarta en silencio.
     *
     * @param  list<array{id: int, direction: ?string, date: ?string, time: ?string}>  $selection
     * @return array{items: list<array<string, mixed>>, total: float}
     *
     * @throws ValidationException
     */
    public static function resolve(Tour $tour, array $selection, int $adults, int $children, bool $strict = true, ?string $locale = null): array
    {
        $locale ??= app()->getLocale();

        if ($selection === []) {
            return ['items' => [], 'total' => 0.0];
        }

        $seen = [];
        foreach ($selection as $s) {
            if (isset($seen[$s['id']]) && $strict) {
                throw ValidationException::withMessages(['extras' => __('extras.duplicated')]);
            }
            $seen[$s['id']] = true;
        }

        if (count($seen) > self::MAX_PER_ROW) {
            if ($strict) {
                throw ValidationException::withMessages(['extras' => __('extras.too_many')]);
            }
            $selection = array_slice($selection, 0, self::MAX_PER_ROW);
        }

        // Solo extras ACTIVOS Y ASIGNADOS a este tour.
        $allowed = $tour->extras()->where('extras.is_active', true)->get()->keyBy('id');

        $items = [];
        $total = 0.0;
        $done = [];
        foreach ($selection as $s) {
            $id = $s['id'];
            if (isset($done[$id])) {
                continue;
            }
            /** @var Extra|null $extra */
            $extra = $allowed->get($id);
            if (! $extra) {
                if ($strict) {
                    throw ValidationException::withMessages(['extras' => __('extras.unavailable')]);
                }
                continue;
            }

            $details = null;
            if ($extra->requires_transfer_details) {
                $details = self::transferDetails($s, $id, $strict);
                if ($details === null) {
                    continue;
                }
            }

            $pax = max(0, $adults + $children);
            if ($extra->unit === Extra::UNIT_ITEM) {
                $qty = self::itemQuantity($s['qty'] ?? null, $pax, $strict, $id);
                if ($qty === null) {
                    continue;
                }
            } else {
                $qty = match ($extra->unit) {
                    Extra::UNIT_ADULT => max(0, $adults),
                    Extra::UNIT_VEHICLE => 1,
                    default => $pax,
                };
            }

            if ($extra->requires_note) {
                $note = self::cleanNote($s['note'] ?? null);
                if ($note === '') {
                    if ($strict) {
                        throw ValidationException::withMessages(["extras.{$id}.note" => __('extras.note_required')]);
                    }
                    continue;
                }
                $details = ($details ?? []) + ['note' => $note];
                $label = $extra->localized('note_label', $locale);
                if ($label !== null) {
                    $details['note_label'] = $label;
                }
            }
            $unitPrice = round((float) $extra->price, 2);
            $line = round($unitPrice * $qty, 2);

            $items[] = [
                'id' => $extra->id,
                'name' => $extra->localized('name', $locale) ?? ('Extra #'.$extra->id),
                'unit' => $extra->unit,
                'unit_price' => $unitPrice,
                'quantity' => $qty,
                'total' => $line,
                'details' => $details,
            ];
            $total += $line;
            $done[$id] = true;
        }

        return ['items' => $items, 'total' => round($total, 2)];
    }

    /** Cantidad de un extra por unidad: entero 1..$max. Strict: inválida = error; no-strict: se recorta al máximo. */
    private static function itemQuantity(?string $raw, int $max, bool $strict, int $id): ?int
    {
        $valid = $raw !== null && ctype_digit($raw) && strlen($raw) <= 3 && (int) $raw >= 1;
        if ($valid && (int) $raw <= $max) {
            return (int) $raw;
        }
        if ($strict) {
            throw ValidationException::withMessages(["extras.{$id}.qty" => __('extras.qty_invalid', ['max' => $max])]);
        }

        // Recálculo (p. ej. bajaron pasajeros): se recorta; sin pasajeros no hay unidades que cobrar.
        return ($valid && $max >= 1) ? $max : null;
    }

    /** Dato libre del cliente: sin etiquetas ni caracteres de control, espacios colapsados, máx. NOTE_MAX. */
    public static function cleanNote(?string $raw): string
    {
        $t = strip_tags((string) $raw);
        $t = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $t) ?? '';
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');

        return mb_substr($t, 0, Extra::NOTE_MAX);
    }

    /**
     * @param  array{id: int, direction: ?string, date: ?string, time: ?string}  $s
     * @return array{direction: string, date: string, time: string}|null
     */
    private static function transferDetails(array $s, int $id, bool $strict): ?array
    {
        $errors = [];
        $dir = $s['direction'] ?? null;
        if (! in_array($dir, Extra::DIRECTIONS, true)) {
            $errors["extras.{$id}.direction"] = __('extras.direction_invalid');
        }

        $date = $s['date'] ?? null;
        $dateOk = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
        if ($dateOk) {
            [$y, $m, $d] = array_map('intval', explode('-', $date));
            $dateOk = checkdate($m, $d, $y) && $date >= BookingCalendar::today()->toDateString();
        }
        if (! $dateOk) {
            $errors["extras.{$id}.date"] = __('extras.date_invalid');
        }

        $time = $s['time'] ?? null;
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $errors["extras.{$id}.time"] = __('extras.time_invalid');
        }

        if ($errors !== []) {
            if ($strict) {
                throw ValidationException::withMessages($errors);
            }

            return null;
        }

        return ['direction' => $dir, 'date' => $date, 'time' => $time];
    }
}
