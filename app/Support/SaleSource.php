<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Origen de la venta: de dónde llegó el cliente (bookings.sale_source).
 * Las opciones viven SOLO aquí: formulario, filtro, tabla y resumen mensual leen esta clase.
 *
 * NULL = "Sin registrar" (reservas antiguas o creadas por un link de pago suelto): nunca se inventa.
 */
final class SaleSource
{
    public const META = 'meta';

    public const GOOGLE = 'google';

    public const GOOGLE_MAPS = 'google_maps';

    public const WHATSAPP = 'whatsapp';

    public const WEB_DIRECT = 'web_direct';

    public const OFFICE = 'office';

    public const REFERRAL = 'referral';

    public const OTHER = 'other';

    /** Lo que se muestra cuando la reserva no tiene origen. */
    public const UNREGISTERED_LABEL = 'Sin registrar';

    /** Valor del filtro "Sin registrar" (no es un valor guardado). */
    public const UNREGISTERED_FILTER = '__none';

    /** @return array<string, string> valor guardado => texto en el panel */
    public static function options(): array
    {
        return [
            self::META => 'Meta (Facebook / Instagram)',
            self::GOOGLE => 'Google (búsqueda / anuncios)',
            self::GOOGLE_MAPS => 'Google Maps',
            self::WHATSAPP => 'WhatsApp directo',
            self::WEB_DIRECT => 'Web directa',
            self::OFFICE => 'Oficina',
            self::REFERRAL => 'Recomendación',
            self::OTHER => 'Otro',
        ];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_keys(self::options());
    }

    public static function label(?string $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? self::UNREGISTERED_LABEL : (self::options()[$value] ?? self::UNREGISTERED_LABEL);
    }

    /** ¿Ya corrió la migración de bookings.sale_source? (deploy en dos pasos: el código no debe romper antes). */
    public static function hasColumn(): bool
    {
        static $has = null;

        // Solo `true` es estable: un `false` se reevalúa (tests / migración en caliente).
        if ($has !== true) {
            $has = Schema::hasColumn('bookings', 'sale_source');
        }

        return $has;
    }
}
