<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Correos que pidieron no recibir más recomendaciones de tours (venta cruzada). */
class MarketingOptout extends Model
{
    protected $guarded = ['id'];

    public static function normalize(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    public static function has(?string $email): bool
    {
        return static::where('email', static::normalize($email))->exists();
    }

    public static function add(?string $email, string $source = 'cross_sell'): void
    {
        $email = static::normalize($email);

        if ($email !== '') {
            static::firstOrCreate(['email' => $email], ['source' => $source]);
        }
    }
}
