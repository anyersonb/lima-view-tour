<?php

namespace App\Support;

use App\Models\BlogPost;
use App\Models\Region;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;

/**
 * Secciones del home FINAL (diseño aprobado 20-nov): "Elige tu experiencia",
 * "Explora Perú por destinos", banda de confianza y reseñas con filtros.
 *
 * Misma regla que HomeSections: todo dato es REAL (BD/admin); null o lista
 * vacía = la vista OCULTA la sección o el ítem. Nunca valores de relleno.
 * Contrato: contrato-datos.md, sección "FINAL HOME".
 */
class HomeFinalSections
{
    /** Máximo de tours en "Elige tu experiencia". */
    public const PICK_MAX = 4;

    /** Máximo de destinos y de enlaces a tours por destino. */
    public const DESTINATIONS_MAX = 3;

    public const DESTINATION_TOURS_MAX = 3;

    /** Máximo de fotos por reseña. */
    public const REVIEW_PHOTOS_MAX = 4;

    public const PLATFORMS = ['google', 'tripadvisor', 'viator', 'web'];

    // ─── "Elige tu experiencia" ──────────────────────────────────────────

    /** Setting con los tours elegidos a mano para "Elige tu experiencia" (Ajustes -> Home). */
    public const PICK_SETTING = 'home_featured_tours';

    /** Setting con los artículos elegidos para "Guías para planear tu viaje". */
    public const GUIDES_SETTING = 'home_guides_posts';

    /** Máximo de tarjetas en "Guías para planear tu viaje". */
    public const GUIDES_MAX = 6;

    /** Orden del reparto automático de "Elige tu experiencia": uno por destino. */
    public const PICK_BUCKETS = ['lima', 'ica', 'nazca', 'cusco'];

    /**
     * Tours de "Elige tu experiencia" (máx. 4):
     *  1) los que el cliente eligió en Ajustes -> Home ("Tours destacados de la home"), en ese orden
     *     (solo publicados; si ninguno sigue publicado se pasa al automático);
     *  2) automático: UN tour por destino (Lima, Ica/Paracas, Nazca, Cusco/Machu Picchu), ver autoPickTours().
     * Sin ningún tour publicado = null (la vista oculta la sección).
     *
     * @return array<int, array<string, mixed>>|null
     */
    public static function pickTours(?string $locale = null): ?array
    {
        $locale = self::locale($locale);

        $tours = self::configuredTours();
        if ($tours->isEmpty()) {
            $tours = self::autoPickTours();
        }

        if ($tours->isEmpty()) {
            return null;
        }

        return $tours->map(fn (Tour $t) => self::pickCard($t, $locale))->values()->all();
    }

    /**
     * Ids guardados en un Setting de lista ordenada (JSON). Acepta [3, 5] o [{"tour_id": 3}, ...] (repetidor del
     * admin). Descarta todo lo que no sea un entero positivo (en producción hay estados crudos de formulario
     * guardados como arrays), sin repetidos y respetando el orden.
     *
     * @return array<int, int>
     */
    public static function settingIds(string $key, string $field, int $max): array
    {
        $raw = Setting::get($key);
        $rows = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $v = is_array($row) ? ($row[$field] ?? null) : $row;
            if (! is_scalar($v) || ! preg_match('/^\d+$/', (string) $v) || (int) $v < 1) {
                continue;
            }
            $ids[(int) $v] = (int) $v;
        }

        return array_slice(array_values($ids), 0, $max);
    }

    /** @return EloquentCollection<int, Tour> */
    private static function configuredTours(): EloquentCollection
    {
        $ids = self::settingIds(self::PICK_SETTING, 'tour_id', self::PICK_MAX);
        if ($ids === []) {
            return new EloquentCollection;
        }

        $byId = Tour::published()->with(['region', 'category'])->whereIn('id', $ids)->get()->keyBy('id');

        return new EloquentCollection(array_values(array_filter(array_map(fn (int $id) => $byId[$id] ?? null, $ids))));
    }

    /**
     * Reparto automático (campo vacío): 1 Lima, 1 Ica/Paracas, 1 Nazca, 1 Cusco/Machu Picchu, en ese orden.
     * El destino sale de la región del tour y, para Nazca y Machu Picchu (pueden no tener región propia: los de
     * Nazca cuelgan de la región Ica), de palabras del slug/título. Dentro de cada destino manda el orden de
     * "Más comprados" (destacados primero, featured_order, order); en Nazca se prefiere el tour sin otros destinos
     * en el slug (el específico, no el combo con Huacachina). Si algún destino no tiene tours, se completa hasta
     * 4 con otros publicados.
     *
     * @return EloquentCollection<int, Tour>
     */
    public static function autoPickTours(): EloquentCollection
    {
        $all = Tour::published()->with(['region', 'category'])
            ->orderByDesc('is_featured')
            ->orderByRaw('featured_order IS NULL')
            ->orderBy('featured_order')
            ->ordered()
            ->orderBy('id')
            ->limit(300)
            ->get();

        $buckets = array_fill_keys(self::PICK_BUCKETS, []);
        foreach ($all as $t) {
            $b = self::destinationBucket($t);
            if ($b !== null) {
                $buckets[$b][] = $t;
            }
        }
        // Nazca "puro": primero el tour sin otros destinos en el slug (no el combo con Huacachina/Paracas/Ballestas).
        $mixed = fn (Tour $t): int => preg_match('/huacachina|paracas|ballestas|-ica(-|$)/', (string) $t->slug) === 1 ? 1 : 0;
        usort($buckets['nazca'], fn (Tour $x, Tour $y) => $mixed($x) <=> $mixed($y));

        $picked = [];
        foreach (self::PICK_BUCKETS as $b) {
            if ($buckets[$b] !== []) {
                $picked[] = $buckets[$b][0];
            }
        }

        $ids = array_map(fn (Tour $t) => $t->getKey(), $picked);
        foreach ($all as $t) {
            if (count($picked) >= self::PICK_MAX) {
                break;
            }
            if (! in_array($t->getKey(), $ids, true)) {
                $picked[] = $t;
                $ids[] = $t->getKey();
            }
        }

        return new EloquentCollection(array_slice($picked, 0, self::PICK_MAX));
    }

    /** Destino de un tour para el reparto automático: lima | ica | nazca | cusco | null. */
    public static function destinationBucket(Tour $t): ?string
    {
        $text = Str::lower(Str::ascii(trim($t->slug.' '.$t->title_es)));
        $region = Str::lower(Str::ascii((string) ($t->region->slug ?? $t->region->name_es ?? '')));

        if ($region === 'lima') {
            return 'lima';
        }
        if ($region === 'cusco') {
            return 'cusco';
        }
        if (preg_match('/nazca|nasca/', $text)) {
            return 'nazca';
        }
        if ($region === 'ica') {
            return 'ica';
        }
        if (preg_match('/machu|cusco|cuzco|valle sagrado/', $text)) {
            return 'cusco';
        }
        if (preg_match('/paracas|huacachina|ballestas|\bica\b/', $text)) {
            return 'ica';
        }
        if (preg_match('/\blima\b/', $text)) {
            return 'lima';
        }

        return null;
    }

    // ─── Texto SEO y guías del blog ──────────────────────────────────────

    /**
     * Bloque de texto SEO bajo "Tours por destino" (Ajustes -> Home). Solo el idioma activo (un texto en español
     * bajo /en sería contenido en otro idioma). Sin texto visible = null: la vista no imprime NADA.
     * El HTML pasa por la lista blanca de SeoContentHtml (h2, h3, h4, p, ul, ol, li, a, strong, em, br).
     *
     * @return array{title: ?string, html: string}|null
     */
    public static function seoText(?string $locale = null): ?array
    {
        $locale = self::locale($locale);
        $raw = Setting::get('home_seo_text_'.$locale);
        $html = SeoContentHtml::clean(is_string($raw) ? $raw : '');
        if ($html === '') {
            return null;
        }

        $title = Setting::get('home_seo_title_'.$locale);
        $title = is_string($title) ? trim(strip_tags($title)) : '';

        return ['title' => $title !== '' ? $title : null, 'html' => $html];
    }

    /**
     * Artículos de "Guías para planear tu viaje a Perú": los elegidos en Ajustes -> Home (máx. 6, en orden) o, si
     * no hay ninguno, los 4 iniciales buscados por título (Perú en 7 días, Qué conocer según tus gustos, Cuánto
     * cuesta viajar, ¿Es seguro viajar?). Solo publicados y con contenido en el idioma activo. Ninguno = null
     * (la vista oculta la sección).
     *
     * @return array<int, array{title: string, excerpt: string, url: string, image: ?string, width: int, height: int}>|null
     */
    public static function guides(?string $locale = null): ?array
    {
        $locale = self::locale($locale);
        $base = fn () => BlogPost::published()->availableIn($locale);

        $posts = collect();
        $ids = self::settingIds(self::GUIDES_SETTING, 'post_id', self::GUIDES_MAX);
        if ($ids !== []) {
            $byId = $base()->whereIn('id', $ids)->get()->keyBy('id');
            $posts = collect($ids)->map(fn (int $id) => $byId[$id] ?? null)->filter();
        }

        if ($posts->isEmpty()) {
            $candidates = $base()->orderByDesc('published_at')->limit(300)->get();
            $patterns = [
                '/peru.{0,12}7 dias|7 dias.{0,12}peru|7 days.{0,12}peru|peru.{0,12}7 days/',
                '/que conocer.{0,30}gustos|segun tus gustos|according to your (tastes|interests)|what to see.{0,30}(tastes|interests)|de acordo com (seus|os seus) gostos/',
                '/cuanto cuesta.{0,20}viajar|how much (does it cost|is it).{0,25}(travel|trip)|quanto custa.{0,20}viajar/',
                '/seguro.{0,12}viajar|viajar.{0,12}seguro|is it safe.{0,20}(travel|visit)|safe to travel|e seguro.{0,12}viajar/',
            ];
            foreach ($patterns as $re) {
                $hit = $candidates->first(function (BlogPost $p) use ($re, $locale) {
                    $hay = Str::lower(Str::ascii(trim($p->{"title_{$locale}"}.' '.$p->title_es.' '.$p->slug)));

                    return preg_match($re, $hay) === 1;
                });
                if ($hit && ! $posts->contains('id', $hit->id)) {
                    $posts->push($hit);
                }
            }
        }

        if ($posts->isEmpty()) {
            return null;
        }

        return $posts->take(self::GUIDES_MAX)->map(function (BlogPost $p) use ($locale): array {
            $excerpt = trim(strip_tags((string) $p->{"excerpt_{$locale}"}));
            if ($excerpt === '') {
                $excerpt = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $p->{"body_{$locale}"}))) ?? '');
            }
            $cover = trim((string) $p->cover_image);

            return [
                'title' => trim((string) $p->{"title_{$locale}"}),
                'excerpt' => Str::limit($excerpt, 140),
                'url' => route('blog.show', ['locale' => $locale, 'slug' => $p->slugFor($locale)]),
                'image' => $cover !== '' ? asset('storage/'.ltrim($cover, '/')) : null,
                'width' => 640,
                'height' => 360,
            ];
        })->values()->all();
    }

    /**
     * @return array{
     *   id: int, region: ?string, region_slug: ?string, title: string, url: string,
     *   dates_url: string, dates_url_desktop: string, image: string, badge: ?string,
     *   rating: ?array{rating: float, count: int}, chips: array<int, array{type: string, label: string}>,
     *   price: float, currency: string, price_before: ?float, discount_percent: ?int
     * }
     */
    public static function pickCard(Tour $t, string $locale): array
    {
        $url = HomeSections::tourUrl($t, $locale);
        $badge = (string) $t->badgeText($locale);

        // Chips curados del cliente (máx. 4, el marcado "acento" va en naranja);
        // sin ninguno, los derivados de siempre (duración, idioma, recojo...).
        $chips = [];
        foreach ($t->cardChips($locale) as $c) {
            $chips[] = ['type' => 'custom', 'label' => $c['text'], 'accent' => $c['accent']];
        }
        $curated = $chips !== [];

        if (! $curated) {
            if ($label = TourListing::durationLabel($t->duration, $locale)) {
                $chips[] = ['type' => 'duration', 'label' => $label];
            }
            if ($label = $t->languagesLabel($locale)) {
                $chips[] = ['type' => 'language', 'label' => $label];
            }
            if ($t->pickup_included) {
                $chips[] = ['type' => 'pickup', 'label' => __('ui.chip_pickup', [], $locale)];
            }
            if ($t->free_cancellation) {
                $chips[] = ['type' => 'cancellation', 'label' => __('ui.chip_free_cancellation', [], $locale)];
            }
        }
        $modality = TourListing::modality($t->group_type, $locale);
        if (! $curated && $modality) {
            $chips[] = ['type' => 'group', 'label' => $modality['label']];
        }

        $regionName = $t->region ? (string) ($t->region->{"name_{$locale}"} ?: $t->region->name_es) : null;
        $discount = $t->discount_percent;
        $private = ($modality['slug'] ?? null) === 'private';

        return [
            'id' => $t->getKey(),
            'slug' => $t->slugFor($locale),
            'region' => $regionName,
            'region_slug' => $t->region ? (string) $t->region->slug : null,
            // Etiqueta de ubicación propia de la tarjeta ("ICA + PARACAS"); sin ella, la región.
            'location' => $t->cardLocation($locale) ?? $regionName,
            'title' => $t->title,
            // Título corto de la tarjeta; sin él, el título normal del tour.
            'card_title' => $t->cardTitle($locale) ?? $t->title,
            'modality' => $modality['slug'] ?? null,
            // Etiqueta de precio del diseño: now = "AHORA · P/P" (hay descuento),
            // regular = "TARIFA REGULAR / DESDE · P/P", private = "TARIFA PRIVADA / DESDE · GRUPO".
            'price_kind' => $discount !== null ? 'now' : ($private ? 'private' : 'regular'),
            'price_unit' => $private ? 'group' : 'pp',
            'sheet_url' => route('api.tours.sheet', ['locale' => $locale, 'slug' => $t->slugFor($locale)]),
            'url' => $url,
            // En la ficha hay dos selectores de fecha (móvil y escritorio) con id distinto.
            'dates_url' => $url.'#seccion-reserva',
            'dates_url_desktop' => $url.'#seccion-reserva-desktop',
            'image' => $t->cover_url,
            'badge' => $badge !== '' ? $badge : null,
            'rating' => $t->reviewSummary(),
            'chips' => $chips,
            'price' => (float) $t->price,
            'currency' => (string) ($t->currency ?: 'USD'),
            'price_before' => $t->discount_percent !== null ? (float) $t->price_before : null,
            'discount_percent' => $t->discount_percent,
        ];
    }

    // ─── Ventanas (sheets): URLs y sugerencias ───────────────────────────

    /** Máximo de sugerencias del buscador en ventana. */
    public const SUGGESTIONS_MAX = 6;

    /**
     * Todo lo que el front necesita para abrir las ventanas sin hardcodear
     * rutas: endpoints JSON, plantilla de la ficha (`__SLUG__`), WhatsApp
     * oficial con mensaje genérico y sugerencias reales (regiones y
     * categorías con tours: son buscables por ?q=).
     *
     * @param  array<string, mixed>|null  $search  TourSearch::options() ya calculado
     * @return array{
     *   finder_url: string, reviews_url: string, sheet_url_template: string, cart_url: string,
     *   whatsapp_url: ?string, suggestions: array<int, array{label: string, q: string}>
     * }
     */
    public static function api(?string $locale = null, ?array $search = null): array
    {
        $locale = self::locale($locale);
        $search ??= TourSearch::options($locale);

        $suggestions = [];
        foreach (array_merge($search['destinations'] ?? [], $search['experiences'] ?? []) as $o) {
            $label = trim((string) ($o['label'] ?? ''));
            if ($label !== '' && ! in_array($label, array_column($suggestions, 'label'), true)) {
                $suggestions[] = ['label' => $label, 'q' => $label];
            }
        }

        return [
            'finder_url' => route('api.tours.finder', ['locale' => $locale]),
            'reviews_url' => route('api.reviews', ['locale' => $locale]),
            'sheet_url_template' => route('api.tours.sheet', ['locale' => $locale, 'slug' => '__SLUG__']),
            'cart_url' => route('cart.index', ['locale' => $locale]),
            'whatsapp_url' => TourSheet::whatsappUrl(__('ui.home_whatsapp_text', [], $locale)),
            'suggestions' => array_slice($suggestions, 0, self::SUGGESTIONS_MAX),
        ];
    }
    // ─── "Explora Perú por destinos" ─────────────────────────────────────

    /**
     * Regiones activas con >= 1 tour publicado, por Region.order; la primera
     * es la grande (`featured` = true). Máx. 3. Lista vacía = ocultar.
     *
     * @return array<int, array{
     *   slug: string, name: string, eyebrow: ?string, description: ?string, image: ?string,
     *   url: string, tours_count: int, featured: bool, tours: array<int, array{title: string, url: string}>
     * }>
     */
    public static function destinations(?string $locale = null): array
    {
        $locale = self::locale($locale);

        $regions = Region::active()->orderBy('order')->orderBy('id')
            ->with(['tours' => fn ($q) => $q->published()->ordered()])
            ->get()
            ->filter(fn (Region $r) => $r->tours->isNotEmpty() && (string) $r->slug !== '')
            ->take(self::DESTINATIONS_MAX)
            ->values();

        return $regions->map(function (Region $r, int $i) use ($locale): array {
            $text = static function (string $field) use ($r, $locale): ?string {
                $v = trim((string) ($r->{"{$field}_{$locale}"} ?: $r->{"{$field}_es"}));

                return $v !== '' ? $v : null;
            };

            // Ruta guardada de la imagen: la del admin (salvo HEIC) o, si no hay, la portada del 1er tour de la región.
            $storedImage = preg_match('/\.(heic|heif)$/i', (string) $r->hero_image) ? null : ($r->hero_image ?: null);
            $storedImage ??= $r->tours->pluck('cover_image')->filter()->first();
            $storedImage = $storedImage ? (string) $storedImage : null;

            return [
                'slug' => (string) $r->slug,
                'name' => (string) ($r->{"name_{$locale}"} ?: $r->name_es),
                'eyebrow' => $text('eyebrow'),
                'description' => $text('description'),
                'image' => (preg_match('/\.(heic|heif)$/i', (string) $r->hero_image) ? null : ImagePath::url($r->hero_image))
                    ?? $r->tours->map(fn (Tour $t) => ImagePath::url($t->cover_image))->filter()->first(), // HEIC/sin foto → portada real del 1er tour de la región
                // Variantes WebP 480/960(/1440) que EXISTAN en disco (la tarjeta grande admite 1440); null = <img> sin srcset (original).
                'image_srcset' => ImageVariants::srcset($storedImage, $i === 0 ? null : [480, 960]),
                'image_alt' => $r->image_alt,
                'url' => route('tours.category', ['locale' => $locale, 'categoria' => $r->slug]),
                'tours_count' => $r->tours->count(),
                'featured' => $i === 0,
                'tours' => $r->tours->take(self::DESTINATION_TOURS_MAX)->map(fn (Tour $t) => [
                    'title' => $t->title,
                    'url' => HomeSections::tourUrl($t, $locale),
                ])->all(),
            ];
        })->all();
    }

    // ─── Banda de confianza ──────────────────────────────────────────────

    /**
     * Hasta 4 ítems en el orden del diseño: cancelación, años, viajeros,
     * valoración. Solo los que el admin cargó. Null si no hay ninguno.
     *
     * `detail` = texto de la ventana del ítem (Ajustes → Home → "Banda de confianza — ventanas");
     * null = el ítem NO es clicable.
     *
     * @return array{items: array<int, array{key: string, value: string, label: ?string, source: ?string, detail: ?string}>}|null
     */
    public static function trust(?string $locale = null): ?array
    {
        $locale = self::locale($locale);
        $stats = HomeSections::stats($locale);
        $items = [];

        if ($c = self::cancellation($locale)) {
            $items[] = ['key' => 'cancellation', 'value' => $c['title'], 'label' => $c['text'], 'source' => null, 'detail' => self::trustDetail('cancel', $locale)];
        }
        foreach (['years', 'travelers', 'rating'] as $key) {
            if ($stats[$key]['value'] !== null) {
                $items[] = [
                    'key' => $key,
                    'value' => $stats[$key]['value'],
                    'label' => $stats[$key]['label'],
                    'source' => $stats[$key]['source'] ?? null,
                    'detail' => self::trustDetail($key, $locale),
                ];
            }
        }

        // Pago flexible (pedido del cliente): se comunica ANTES del checkout. Título vacío = ítem oculto.
        $payTitle = Setting::getLocalized('home_trust_pay_title', $locale);
        if ($payTitle !== null) {
            $items[] = [
                'key' => 'pay',
                'value' => $payTitle,
                'label' => null,
                'source' => null,
                // Detalle vacío = texto traducido por defecto con las 3 opciones (el ítem siempre abre su ventana).
                'detail' => Setting::getLocalized('home_trust_pay_detail', $locale) ?? __('ui.trust_pay_detail_default', [], $locale),
            ];
        }

        return $items === [] ? null : ['items' => $items];
    }

    /** Claves de ítem con ventana de detalle (cancel = cancelación). */
    public const TRUST_DETAIL_KEYS = ['cancel', 'years', 'travelers', 'rating'];

    /** Texto de la ventana de un ítem de la banda (idioma → ES). Null = sin ventana. */
    public static function trustDetail(string $key, ?string $locale = null): ?string
    {
        if (! in_array($key, self::TRUST_DETAIL_KEYS, true)) {
            return null;
        }

        return Setting::getLocalized('home_trust_detail_'.$key, self::locale($locale));
    }

    /**
     * Cancelación para la banda. Orden: ajustes cortos por idioma
     * (`home_trust_cancel_title_*` / `home_trust_cancel_text_*`) y, si no hay,
     * el "Resumen de cancelación" de Datos legales (recortado). Nada cargado = null.
     *
     * @return array{title: string, text: ?string}|null
     */
    public static function cancellation(?string $locale = null): ?array
    {
        $locale = self::locale($locale);
        $title = Setting::getLocalized('home_trust_cancel_title', $locale);
        $text = Setting::getLocalized('home_trust_cancel_text', $locale);

        if ($title !== null) {
            return ['title' => $title, 'text' => $text];
        }
        if ($text !== null) {
            return ['title' => __('ui.trust_cancellation_generic', [], $locale), 'text' => $text];
        }

        $summary = Setting::getLocalized('legal_cancellation_summary', $locale);

        return $summary !== null
            ? ['title' => __('ui.trust_cancellation_generic', [], $locale), 'text' => Str::limit(preg_replace('/\s+/u', ' ', $summary) ?? $summary, 90)]
            : null;
    }

    // ─── Reseñas: tarjetas + filtros ─────────────────────────────────────

    /** google | tripadvisor | viator | web (cualquier otro origen = web). */
    public static function platformKey(?string $source): string
    {
        $s = strtolower(trim((string) $source));

        return match (true) {
            str_contains($s, 'google') => 'google',
            str_contains($s, 'tripadvisor') => 'tripadvisor',
            str_contains($s, 'viator') => 'viator',
            default => 'web',
        };
    }

    public static function platformLabel(string $key, ?string $locale = null): string
    {
        return match ($key) {
            'google' => 'Google',
            'tripadvisor' => 'Tripadvisor',
            'viator' => 'Viator',
            default => __('ui.review_platform_web', [], self::locale($locale)),
        };
    }

    /**
     * Tarjetas de reseña normalizadas + datos de los filtros, calculados SOLO
     * sobre las tarjetas que el home muestra (así ningún filtro devuelve vacío).
     * Acepta modelos Testimonial (CMS) y objetos de las APIs (Google/Tripadvisor).
     * Los Testimonial deben venir ya filtrados con published().
     *
     * @param  iterable<int, mixed>  $items
     * @return array{
     *   cards: array<int, array<string, mixed>>,
     *   platforms: array<int, array{key: string, label: string, count: int}>,
     *   destinations: array<int, array{slug: string, name: string, count: int}>,
     *   photos_count: int,
     *   show_platform_filter: bool, show_destination_filter: bool, show_photos_filter: bool
     * }|null  null = 0 tarjetas
     */
    public static function reviews(iterable $items, ?string $locale = null): ?array
    {
        $locale = self::locale($locale);
        $items = collect($items)->values();

        if ($items->isEmpty()) {
            return null;
        }

        $models = new EloquentCollection($items->filter(fn ($i) => $i instanceof Testimonial)->all());
        $models->loadMissing('tour.region');
        $regions = HomeSections::activeRegionsById();

        $cards = $items->map(function ($r) use ($locale, $regions): array {
            $isModel = $r instanceof Testimonial;
            $tour = $isModel ? $r->tour : null;
            $tour = $tour && $tour->is_published ? $tour : null;
            $region = $tour && $tour->region_id ? $regions->get($tour->region_id) : null;
            $photos = $isModel ? array_slice($r->photo_urls, 0, self::REVIEW_PHOTOS_MAX) : [];
            // Fotos con tamaños para el lightbox: miniatura (480) y grande (1440); sin variantes, el original.
            $photoItems = [];
            if ($isModel) {
                foreach (array_slice(array_values(array_filter((array) ($r->photos ?? []), 'is_string')), 0, self::REVIEW_PHOTOS_MAX) as $path) {
                    $full = ImageVariants::responsive($path, 1440);
                    if ($full) {
                        $photoItems[] = ['thumb' => ImageVariants::responsive($path, 480) ?: $full, 'full' => $full];
                    }
                }
            }
            $platform = self::platformKey($isModel ? $r->source : data_get($r, 'source'));
            $avatar = data_get($r, 'avatar');
            $country = trim((string) data_get($r, 'country'));
            $title = $isModel ? $r->title : null;

            return [
                'id' => $isModel ? $r->getKey() : null,
                'name' => (string) data_get($r, 'name'),
                'country' => $country !== '' ? $country : null,
                'rating' => (float) data_get($r, 'rating', 0),
                'title' => $title !== null && trim($title) !== '' ? trim($title) : null,
                'quote' => (string) ($isModel ? $r->quote : data_get($r, 'quote')),
                'date' => $isModel ? $r->display_date : null,
                'date_iso' => $isModel && $r->display_date ? $r->display_date->format('Y-m-d') : null,
                'traveler_type' => $isModel && $r->traveler_type ? (string) $r->traveler_type : null,
                'tour' => $tour ? ['title' => $tour->title, 'url' => HomeSections::tourUrl($tour, $locale)] : null,
                'platform' => $platform,
                'platform_label' => self::platformLabel($platform, $locale),
                'destination' => $region ? (string) $region->slug : null,
                'destination_name' => $region ? (string) ($region->{"name_{$locale}"} ?: $region->name_es) : null,
                'photos' => $photos,
                'photo_items' => $photoItems,
                'has_photos' => $photos !== [],
                'avatar_url' => is_string($avatar) && trim($avatar) !== '' ? ImagePath::url(trim($avatar)) : null,
            ];
        });

        $platforms = [];
        foreach (self::PLATFORMS as $key) {
            $count = $cards->where('platform', $key)->count();
            if ($count > 0) {
                $platforms[] = ['key' => $key, 'label' => self::platformLabel($key, $locale), 'count' => $count];
            }
        }

        $destinations = [];
        foreach ($regions->sortBy('order') as $region) {
            $count = $cards->where('destination', (string) $region->slug)->count();
            if ($count > 0) {
                $destinations[] = [
                    'slug' => (string) $region->slug,
                    'name' => (string) ($region->{"name_{$locale}"} ?: $region->name_es),
                    'count' => $count,
                ];
            }
        }

        $photosCount = $cards->where('has_photos', true)->count();

        return [
            'cards' => $cards->all(),
            'platforms' => $platforms,
            'destinations' => $destinations,
            'photos_count' => $photosCount,
            'show_platform_filter' => count($platforms) >= 2,
            'show_destination_filter' => count($destinations) >= 2,
            'show_photos_filter' => $photosCount > 0,
        ];
    }

    private static function locale(?string $locale): string
    {
        $locale ??= app()->getLocale();

        return in_array($locale, ['es', 'en', 'pt'], true) ? $locale : 'es';
    }
}
