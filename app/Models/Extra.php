<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Servicio opcional que se suma a una reserva (traslado, almuerzo, taller...).
 * Se asigna por tour (pivote extra_tour). El precio SIEMPRE se calcula en servidor
 * con App\Support\ExtraPricing; la reserva guarda un snapshot (no depende de este precio después).
 */
class Extra extends Model
{
    public const UNIT_PERSON = 'per_person';

    public const UNIT_ADULT = 'per_adult';

    public const UNIT_VEHICLE = 'per_vehicle';

    /** Por unidad: el cliente elige la cantidad (zapatos, bastones...), de 1 hasta adultos + niños. */
    public const UNIT_ITEM = 'per_item';

    public const UNITS = [self::UNIT_PERSON, self::UNIT_ADULT, self::UNIT_VEHICLE, self::UNIT_ITEM];

    /** Largo máximo del dato libre que escribe el cliente. */
    public const NOTE_MAX = 120;

    public const DIRECTIONS = ['hotel_airport', 'airport_hotel'];

    protected $guarded = ['id'];

    protected $casts = [
        'price' => 'decimal:2',
        'requires_transfer_details' => 'boolean',
        'requires_note' => 'boolean',
        'is_active' => 'boolean',
        'order' => 'integer',
    ];

    public function tours(): BelongsToMany
    {
        return $this->belongsToMany(Tour::class, 'extra_tour');
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function scopeOrdered($q)
    {
        return $q->orderBy('order')->orderBy('id');
    }

    public function localized(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $value = $locale !== 'es' ? trim((string) $this->getAttribute("{$field}_{$locale}")) : '';

        if ($value === '') {
            $value = trim((string) $this->getAttribute("{$field}_es"));
        }

        return $value !== '' ? $value : null;
    }

    public static function unitLabels(): array
    {
        return [
            self::UNIT_PERSON => 'por persona (adultos y niños)',
            self::UNIT_ADULT => 'por adulto',
            self::UNIT_VEHICLE => 'por vehículo (precio fijo)',
            self::UNIT_ITEM => 'por unidad (el cliente elige la cantidad)',
        ];
    }
}
