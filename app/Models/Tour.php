<?php

namespace App\Models;

use App\Models\Concerns\HasLocalizedSeoMeta;
use App\Models\Concerns\HasLocalizedSlug;
use App\Support\ImagePath;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Tour extends Model
{
    use HasFactory, HasLocalizedSeoMeta, HasLocalizedSlug, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'itinerary_es' => 'array',
        'itinerary_en' => 'array',
        'itinerary_pt' => 'array',
        'faqs_es' => 'array',
        'faqs_en' => 'array',
        'faqs_pt' => 'array',
        'includes_es' => 'array',
        'includes_en' => 'array',
        'includes_pt' => 'array',
        'excludes_es' => 'array',
        'excludes_en' => 'array',
        'excludes_pt' => 'array',
        'gallery' => 'array',
        'comparison' => 'array',
        'card_chips_es' => 'array',
        'card_chips_en' => 'array',
        'card_chips_pt' => 'array',
        'quick_access_es' => 'array',
        'quick_access_en' => 'array',
        'quick_access_pt' => 'array',
        'seo_keywords' => 'array',
        'is_featured' => 'boolean',
        'is_published' => 'boolean',
        'show_best_seller' => 'boolean',
        'show_top_rated' => 'boolean',
        'show_most_sold' => 'boolean',
        'show_in_day_trips' => 'boolean',
        'show_offer_badge' => 'boolean',
        'pickup_included' => 'boolean',
        'allows_same_day' => 'boolean',
        'departure_times' => 'array',
        'free_cancellation' => 'boolean',
        'price' => 'decimal:2',
        'price_before' => 'decimal:2',
        'rating' => 'decimal:1',
    ];

    protected static function booted(): void
    {
        // Thumbnail for the listing card whenever the cover changes. Best effort:
        // a failure here must never block saving the tour.
        static::saved(function (self $tour) {
            if (! $tour->cover_image || ! ($tour->wasRecentlyCreated || $tour->wasChanged('cover_image'))) {
                return;
            }

            try {
                \App\Support\TourThumbnail::generate($tour->cover_image);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('tour thumbnail failed', ['tour_id' => $tour->id, 'error' => $e->getMessage()]);
            }
        });

        static::creating(function (self $tour) {
            if (empty($tour->slug) && ! empty($tour->title_es)) {
                $tour->slug = static::makeUniqueSlug($tour->title_es);
            }
        });
    }

    /**
     * Slug libre a partir del título.
     *
     * Contaba con `like 'slug%'`, que también cuenta los slugs que SIEMPLEMENTE
     * empiezan igual: un título nuevo cuyo slug era prefijo de otro ya
     * publicado salía con "-2" pegado sin que existiera ningún duplicado. Así
     * quedó en producción "...huacachina-islas-ballestas-en-paracas-2".
     * Ahora solo desempata cuando el slug EXACTO ya está tomado, y sigue
     * subiendo hasta encontrar uno libre (el "-2" fijo podía chocar de nuevo).
     */
    public static function makeUniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'tour';
        $slug = $base;
        $n = 1;

        while (
            static::withTrashed()
                ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.(++$n);
        }

        return $slug;
    }

    /** Extras opcionales asignados a este tour (todos; filtrar con ->active() para la ficha). */
    public function extras(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Extra::class, 'extra_tour')->orderBy('extras.order')->orderBy('extras.id');
    }

    /** Tours que se recomiendan por correo al día siguiente de reservar este tour (venta cruzada). */
    public function recommendedTours(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        // Sin orderBy aquí: el select de Filament lo añadiría a la consulta y la columna id de la
        // tabla intermedia pisaría la del tour (opciones con valores equivocados). El orden de
        // elección se aplica con pivot->id en CrossSell.
        return $this->belongsToMany(self::class, 'tour_recommendations', 'tour_id', 'recommended_tour_id')
            ->withPivot('id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function testimonials(): HasMany
    {
        return $this->hasMany(Testimonial::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function scopePublished($query)
    {
        return $query->where('is_published', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('order')->orderByDesc('created_at');
    }

    /**
     * departure_time se guarda siempre como "HH:MM" (24 h) o NULL. Lo que no
     * se pueda leer con certeza queda NULL (=> hora por defecto de
     * config/booking.php) en vez de persistir texto libre.
     */
    public function setDepartureTimeAttribute(?string $value): void
    {
        $this->attributes['departure_time'] = \App\Support\DepartureTime::normalize($value);
    }

    /**
     * departure_times: lista de "HH:MM" normalizadas, ordenadas y sin duplicados,
     * o NULL si queda vacía (=> se usa departure_time). Lo ilegible se descarta.
     */
    public function setDepartureTimesAttribute(mixed $value): void
    {
        $list = \App\Support\DepartureTime::normalizeList($value);

        $this->attributes['departure_times'] = $list === [] ? null : json_encode($list);
    }

    /**
     * Descuento real en % (entero redondeado) o null.
     *
     * Solo existe cuando `price_before` es MAYOR que `price` y ambos son
     * positivos. Con price_before vacío, igual o menor al precio actual
     * devuelve null: la vista NO debe pintar precio tachado ni "-X%". Usar
     * este accesor (`$tour->discount_percent`) y nunca calcular el % en Blade.
     */
    public function getDiscountPercentAttribute(): ?int
    {
        $now = (float) $this->price;
        $before = (float) $this->price_before;

        if ($now <= 0 || $before <= $now) {
            return null;
        }

        $percent = (int) round((1 - $now / $before) * 100);

        return $percent >= 1 ? $percent : null;
    }

    /** true solo si hay descuento real (price_before > price). */
    public function getHasDiscountAttribute(): bool
    {
        return $this->discount_percent !== null;
    }

    public function getTitleAttribute(): string
    {
        $locale = app()->getLocale();

        return $this->{"title_{$locale}"} ?: $this->title_es;
    }

    /**
     * Título corto de la tarjeta del home (card_title_*). Idioma pedido con
     * caída a ES; null si el cliente no lo cargó (la tarjeta usa entonces el
     * título normal). Tolera que la migración aún no esté aplicada.
     */
    public function cardTitle(?string $locale = null): ?string
    {
        return $this->cardText('card_title', $locale);
    }

    /** Etiqueta de ubicación de la tarjeta ("ICA + PARACAS"); null = usar la región. */
    public function cardLocation(?string $locale = null): ?string
    {
        return $this->cardText('card_location', $locale);
    }

    /**
     * Chips curados de la tarjeta (máx. 4), ya limpios: [['text' => 'Catacumbas', 'accent' => true], ...].
     * Vacío = la tarjeta usa los chips derivados de siempre. Acepta también
     * una lista de strings (TagsInput antiguo).
     *
     * @return array<int, array{text: string, accent: bool}>
     */
    public function cardChips(?string $locale = null): array
    {
        $raw = $this->localized('card_chips', $locale);
        $out = [];

        foreach (is_array($raw) ? $raw : [] as $item) {
            $text = is_array($item) ? ($item['text'] ?? null) : $item;
            if (! is_string($text) || trim($text) === '') {
                continue;
            }
            $out[] = [
                'text' => mb_substr(trim($text), 0, 30),
                'accent' => is_array($item) && ! empty($item['accent']),
            ];
        }

        return array_slice($out, 0, 4);
    }

    private function cardText(string $field, ?string $locale): ?string
    {
        $value = $this->localized($field, $locale);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function getDescriptionAttribute(): ?string
    {
        $locale = app()->getLocale();

        return $this->{"description_{$locale}"} ?: $this->description_es;
    }

    /**
     * Translatable content with a CLEAN fallback to Spanish: the translated value
     * when it has something in it, otherwise the Spanish one.
     *
     * Reading "{field}_{locale} ?? {field}_es" is not enough: the panel stores
     * an untouched PT/EN repeater or tags field as [] and an empty textarea can
     * be '', neither is null, so the page printed an empty section instead of
     * the Spanish content while the translation is still being loaded.
     *
     * $field is the column name without the locale suffix: 'itinerary',
     * 'includes', 'excludes', 'faqs', 'recommendations', 'notes', 'subtitle'...
     */
    public function localized(string $field, ?string $locale = null): mixed
    {
        $locale ??= app()->getLocale();

        if ($locale !== 'es') {
            $value = $this->getAttribute("{$field}_{$locale}");

            if (! static::isBlankContent($value)) {
                return $value;
            }
        }

        return $this->getAttribute("{$field}_es");
    }

    /**
     * Whether the tour has its own body content (description or itinerary) in the locale.
     * Spanish is the base language and always counts. A locale without it renders the Spanish
     * body (see localized()), so SEO must not index/advertise it as a separate page.
     */
    public function hasTranslation(string $locale): bool
    {
        if ($locale === 'es') {
            return true;
        }

        return ! static::isBlankContent($this->getAttribute("description_{$locale}"))
            || ! static::isBlankContent($this->getAttribute("itinerary_{$locale}"));
    }

    /**
     * Whether the locale's page may be indexed / advertised in hreflang and the sitemap.
     * Deliberately scoped to Portuguese: an untranslated PT page is a copy of the Spanish one.
     * EN is never taken out of the index even when untranslated (traffic we cannot measure);
     * untranslated EN is tracked as a translation backlog instead.
     */
    public function isLocalePageIndexable(string $locale): bool
    {
        return $locale !== 'pt' || $this->hasTranslation('pt');
    }

    /** null, '', whitespace, [] or a list whose every cell is blank. */
    protected static function isBlankContent(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            // \s with /u also matches NBSP, which the legacy WordPress import left in some columns.
            return preg_match('/^\s*$/u', $value) === 1;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (! static::isBlankContent($item)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Texto del badge de la tarjeta en el idioma pedido. badge_text es el de ES;
     * en EN/PT usa badge_text_en / badge_text_pt y, si están vacíos, el de ES.
     */
    public function badgeText(?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $value = in_array($locale, ['en', 'pt'], true) ? trim((string) $this->getAttribute("badge_text_{$locale}")) : '';
        if ($value === '') {
            $value = trim((string) $this->badge_text);
        }

        return $value !== '' ? $value : null;
    }

    public function getCoverUrlAttribute(): string
    {
        return ImagePath::url($this->cover_image) ?? asset('assets/banners/banner-hero.jpg');
    }

    /**
     * URL absoluta de la imagen Open Graph subida por tour (panel Filament,
     * campo "seo_image", disco "public", tours/seo/). Null si el editor no
     * cargó una: layouts/app.blade.php debe caer entonces al og:image global
     * (Setting seo_og_image), no a un valor inventado aquí.
     *
     * Mismo mecanismo que cover_url/gallery_urls (ImagePath::url), que ya
     * resuelve la ruta relativa guardada en BD a URL absoluta vía
     * Storage::disk('public')->url() y es idempotente si el valor ya viene
     * con http(s).
     */
    public function getSeoImageUrlAttribute(): ?string
    {
        return ImagePath::url($this->seo_image);
    }

    public function getGalleryUrlsAttribute(): array
    {
        $g = $this->gallery ?? [];
        if (! is_array($g) || count($g) === 0) {
            return [$this->cover_url];
        }

        return array_values(array_filter(array_map(fn ($p) => ImagePath::url($p), $g)));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Agregados REALES de las reseñas publicadas de este tour (nunca
     * cableados). Contrato para la ficha de tour (secciones móvil y
     * escritorio deben consumir exactamente esto, sin recalcular nada en
     * Blade):
     *
     * [
     *   'total'        => int,
     *   'average'      => float|null,  // redondeado a 1 decimal; null si total=0
     *   'distribution' => [
     *       5 => ['count' => int, 'percent' => int],
     *       4 => ['count' => int, 'percent' => int],
     *       3 => ['count' => int, 'percent' => int],
     *       2 => ['count' => int, 'percent' => int],
     *       1 => ['count' => int, 'percent' => int],
     *   ],
     * ]
     *
     * Con 0 reseñas publicadas, 'total' => 0 y 'average' => null (NUNCA un
     * promedio inventado) — la vista debe usar eso para ocultar el bloque
     * entero. Los porcentajes se calculan con floor() por bucket, así que la
     * suma nunca pasa de 100 (puede quedar por debajo por redondeo).
     *
     * Una sola query agregada (COUNT/AVG/SUM condicional agrupado a mano),
     * sin traer filas a PHP. Se cachea de forma indefinida y se invalida sola
     * desde Testimonial::booted() en cualquier alta/edición/borrado de una
     * reseña de este tour — no hace falta limpiarla a mano.
     *
     * @return array{total: int, average: float|null, distribution: array<int, array{count: int, percent: int}>}
     */
    public function reviewStats(): array
    {
        return Cache::rememberForever("tour.review_stats.{$this->id}", function () {
            $row = $this->testimonials()
                ->published()
                ->selectRaw(
                    'COUNT(*) as total, '.
                    'AVG(rating) as avg_rating, '.
                    'SUM(CASE WHEN ROUND(rating) = 5 THEN 1 ELSE 0 END) as r5, '.
                    'SUM(CASE WHEN ROUND(rating) = 4 THEN 1 ELSE 0 END) as r4, '.
                    'SUM(CASE WHEN ROUND(rating) = 3 THEN 1 ELSE 0 END) as r3, '.
                    'SUM(CASE WHEN ROUND(rating) = 2 THEN 1 ELSE 0 END) as r2, '.
                    'SUM(CASE WHEN ROUND(rating) = 1 THEN 1 ELSE 0 END) as r1'
                )
                ->first();

            $total = (int) ($row->total ?? 0);

            if ($total === 0) {
                return [
                    'total' => 0,
                    'average' => null,
                    'distribution' => static::emptyReviewDistribution(),
                ];
            }

            $counts = [
                5 => (int) $row->r5,
                4 => (int) $row->r4,
                3 => (int) $row->r3,
                2 => (int) $row->r2,
                1 => (int) $row->r1,
            ];

            $distribution = [];
            foreach ($counts as $stars => $count) {
                $distribution[$stars] = [
                    'count' => $count,
                    // floor(), nunca round(): la suma de los 5 porcentajes jamás
                    // debe superar 100, aunque quede algún punto por debajo.
                    'percent' => (int) floor(($count / $total) * 100),
                ];
            }

            return [
                'total' => $total,
                'average' => round((float) $row->avg_rating, 1),
                'distribution' => $distribution,
            ];
        });
    }

    /**
     * Rating + count of REAL published reviews only, for cards/badges.
     * Null when the tour has none (never an invented or stored fallback; the
     * tours.rating / reviews_count columns are NOT used here).
     *
     * @return array{rating: float, count: int}|null
     */
    public function reviewSummary(): ?array
    {
        $stats = $this->reviewStats();

        if (($stats['total'] ?? 0) < 1 || $stats['average'] === null) {
            return null;
        }

        return ['rating' => (float) $stats['average'], 'count' => (int) $stats['total']];
    }

    /**
     * Guide languages of the tour, localized: "Español / Inglés" (es),
     * "Spanish / English" (en), "Espanhol / Inglês" (pt). Source: the raw
     * tours.language field, parsed by TourListing::languages(). Null when the
     * tour declares none.
     */
    public function languagesLabel(?string $locale = null): ?string
    {
        return \App\Support\TourListing::languageLabel($this->language, $locale);
    }

    /** @return array<int, array{count: int, percent: int}> */
    private static function emptyReviewDistribution(): array
    {
        return [
            5 => ['count' => 0, 'percent' => 0],
            4 => ['count' => 0, 'percent' => 0],
            3 => ['count' => 0, 'percent' => 0],
            2 => ['count' => 0, 'percent' => 0],
            1 => ['count' => 0, 'percent' => 0],
        ];
    }

    /**
     * Devuelve el contenido del bloque comparativo ya resuelto para el idioma
     * actual (con fallback a español), o null si el bloque no está activo o
     * no tiene ni una columna con ítems. Pensado para consumirse en el Blade.
     */
    public function comparisonData(?string $locale = null): ?array
    {
        $c = $this->comparison;
        if (! is_array($c) || empty($c['enabled'])) {
            return null;
        }

        $locale = $locale ?: app()->getLocale();
        // Resuelve una clave localizada con fallback: <key>_<locale> → <key>_es
        $t = function (string $key, $default = '') use ($c, $locale) {
            $val = $c["{$key}_{$locale}"] ?? null;
            if ($val === null || $val === '' || $val === []) {
                $val = $c["{$key}_es"] ?? $default;
            }

            return $val;
        };

        $conv = $t('conv', []);
        $prem = $t('prem', []);
        $conv = is_array($conv) ? array_values(array_filter($conv, fn ($i) => trim((string) $i) !== '')) : [];
        $prem = is_array($prem) ? array_values(array_filter($prem, fn ($i) => trim((string) $i) !== '')) : [];

        // Sin ítems en ninguna columna no vale la pena renderizar
        if (empty($conv) && empty($prem)) {
            return null;
        }

        return [
            'color' => in_array(($c['color'] ?? 'teal'), ['teal', 'orange'], true) ? $c['color'] : 'teal',
            'badge' => $t('badge'),
            'title' => $t('title'),
            'title_hl' => $t('title_hl'),
            'intro' => $t('intro'),
            'conv_title' => $t('conv_title'),
            'prem_title' => $t('prem_title'),
            'conv' => $conv,
            'prem' => $prem,
            'footer' => $t('footer'),
            'image' => $this->galleryUrls[0] ?? $this->cover_url,
        ];
    }
}
