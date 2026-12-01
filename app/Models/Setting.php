<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Dos claves: 'settings.all' la usa Setting::get() y 'settings.all_view'
        // el View composer de AppViewServiceProvider. Ambas son rememberForever,
        // así que olvidar solo una dejaba el front sirviendo valores viejos
        // (se notaba al editar metas o textos y no ver el cambio hasta un
        // cache:clear manual).
        $clear = function (): void {
            static::flushMemo();
            Cache::forget('settings.all');
            Cache::forget('settings.all_view');
        };
        static::saved($clear);
        static::deleted($clear);
    }

    /**
     * Memo por request de 'settings.all': evita leer y deserializar el array completo del cache (driver file)
     * en cada una de las ~55 llamadas a get() de un render. Solo en peticiones web (o tests): en consola
     * (queue workers, schedule) un proceso largo no debe quedarse con valores viejos. Se invalida junto con
     * el cache al guardar/borrar un Setting y se ata a la instancia de la app (cada test arranca limpio).
     *
     * @var array<string, mixed>|null
     */
    private static ?array $memo = null;

    private static ?\WeakReference $memoApp = null;

    public static function flushMemo(): void
    {
        self::$memo = null;
        self::$memoApp = null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $app = app();
        $canMemo = ! $app->runningInConsole() || $app->runningUnitTests();

        if ($canMemo && self::$memo !== null && self::$memoApp?->get() === $app) {
            return self::$memo[$key] ?? $default;
        }

        $all = Cache::rememberForever('settings.all', function () {
            return static::all()->mapWithKeys(fn ($s) => [$s->key => static::castValue($s->value, $s->type)])->all();
        });

        if ($canMemo) {
            self::$memo = $all;
            self::$memoApp = \WeakReference::create($app);
        }

        return $all[$key] ?? $default;
    }

    /**
     * Reads a locale-suffixed setting ("{$prefix}_{$locale}") with fallback
     * to the Spanish variant, mirroring the locale → es cascade used across
     * the site's localized SEO fields (see
     * App\Models\Concerns\HasLocalizedSeoMeta::schemaJsonLd() and
     * App\Support\PageSeo::value()). Returns null — never an empty/whitespace
     * string — when nothing is configured for either locale, so the caller
     * can tell "not configured" apart from "configured as blank".
     */
    public static function getLocalized(string $prefix, ?string $locale = null): ?string
    {
        $locale = $locale ?: app()->getLocale();

        foreach (array_unique([$locale, 'es']) as $candidate) {
            $value = static::get("{$prefix}_{$candidate}");

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    public static function set(string $key, mixed $value, string $type = 'string', string $group = 'general'): self
    {
        $stored = is_array($value) || is_object($value) ? json_encode($value) : (string) $value;

        return static::updateOrCreate(['key' => $key], ['value' => $stored, 'type' => $type, 'group' => $group]);
    }

    /**
     * Datos del sello "Recomendado en Tripadvisor" (Configuración → APIs),
     * cargados a mano mientras la Content API de Tripadvisor no tiene key
     * aprobada. Null cuando el % de recomendación no está configurado — la
     * vista debe preguntar por el sello con esta ÚNICA llamada
     * (`if ($stamp = Setting::tripadvisorStamp())`) y nunca pintar un
     * porcentaje inventado.
     *
     * @return array{percent: int, count: int|null, updated_at: \Illuminate\Support\Carbon|null}|null
     */
    public static function tripadvisorStamp(): ?array
    {
        $percent = static::get('tripadvisor_recommend_percent');

        if ($percent === null || trim((string) $percent) === '') {
            return null;
        }

        $count = static::get('tripadvisor_reviews_count');
        $updatedAt = static::get('tripadvisor_stats_updated_at');

        return [
            'percent' => (int) $percent,
            'count' => ($count !== null && trim((string) $count) !== '') ? (int) $count : null,
            'updated_at' => ($updatedAt && trim((string) $updatedAt) !== '')
                ? \Illuminate\Support\Carbon::parse($updatedAt)
                : null,
        ];
    }

    protected static function castValue(?string $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            'float' => (float) $value,
            'array', 'json' => $value ? json_decode($value, true) : [],
            default => $value,
        };
    }
}
