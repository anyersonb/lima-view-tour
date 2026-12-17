<?php

namespace App\Support;

use App\Models\Extra;
use App\Models\Setting;
use App\Models\Tour;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de la ficha final de tour listos para pintar (28-nov-2026). La vista NO decide nada de negocio:
 * todo lo opcional llega ya con su fallback (un tour sin campos nuevos cargados no se ve roto).
 * Contrato documentado en .claude/proyecto/inventario-ficha-final.md (sección 4).
 */
final class TourFichaData
{
    private const ANCHORS = [
        'reserva' => '#reserva',
        'itinerario' => '#itinerario',
        'incluye' => '#incluye',
        'recojo' => '#recojo',
        'preguntas' => '#preguntas',
    ];

    private const STOP_TYPES = ['transfer', 'photo', 'outside', 'walk', 'entry', 'other'];

    /**
     * @param  iterable<\App\Models\Testimonial>  $tourReviews  reseñas PUBLICADAS del tour
     * @return array<string, mixed>
     */
    public static function build(Tour $tour, string $locale, iterable $tourReviews = []): array
    {
        $pickupIncluded = ! TourFlags::has('pickup_included') || (bool) $tour->pickup_included;
        $notes = trim((string) $tour->localized('notes', $locale));
        $faqs = array_values(array_filter(
            (array) ($tour->localized('faqs', $locale) ?: []),
            fn ($f) => is_array($f) && ! empty($f['question']) && ! empty($f['answer'])
        ));
        $title = (string) ($tour->localized('title', $locale) ?: $tour->title_es);
        $waDigits = preg_replace('/\D/', '', (string) (Setting::get('whatsapp') ?: LegalInfo::phone()));
        $waText = __('ficha_final.whatsapp_text', ['tour' => $title], $locale);
        $waUrl = $waDigits ? 'https://wa.me/'.$waDigits.'?text='.rawurlencode($waText) : null;
        $hasIncludes = self::cleanList($tour->localized('includes', $locale)) !== [] || self::cleanList($tour->localized('excludes', $locale)) !== [];

        $itinerary = self::itinerary($tour, $locale);
        $pickup = self::pickup($tour, $locale, $pickupIncluded, $notes, $waUrl);
        // Secciones que de verdad se pintan: un acceso rápido nunca debe apuntar a un ancla inexistente.
        $available = array_keys(array_filter([
            'reserva' => true,
            'itinerario' => $itinerary !== [],
            'incluye' => $hasIncludes,
            'recojo' => $pickup !== null,
            'preguntas' => $faqs !== [],
        ]));

        return [
            'quick_access' => self::quickAccess($tour, $locale, $available, $pickupIncluded),
            'difficulty' => self::difficulty($tour, $locale),
            'itinerary' => $itinerary,
            'pickup' => $pickup,
            'includes' => self::cleanList($tour->localized('includes', $locale)),
            'excludes' => self::cleanList($tour->localized('excludes', $locale)),
            'recommendations' => self::lines($tour->localized('recommendations', $locale)),
            'notes' => $notes,
            'faqs' => array_map(fn ($f) => [
                'question' => (string) $f['question'],
                'answer' => (string) $f['answer'],
                'image' => ! empty($f['image']) && is_string($f['image']) ? ImagePath::url($f['image']) : null,
                'image_credit' => trim((string) ($f['image_credit'] ?? '')) ?: null,
                'image_alt' => trim((string) ($f['image_alt'] ?? '')) ?: null,
            ], $faqs),
            'reviews' => self::reviews($tour, $locale, $tourReviews),
            'whatsapp_url' => $waUrl,
            'whatsapp_text' => $waText,
            'cancellation' => [
                'free' => ! TourFlags::has('free_cancellation') || (bool) $tour->free_cancellation,
                'policy_url' => self::policyUrl($locale),
            ],
            'extras' => self::extras($tour, $locale),
        ];
    }

    /** Extras ACTIVOS asignados al tour. [] si no hay (o si la migración no corrió). */
    public static function extras(Tour $tour, string $locale): array
    {
        if (! Schema::hasTable('extras') || ! Schema::hasTable('extra_tour')) {
            return [];
        }

        return $tour->extras()->where('extras.is_active', true)->get()->map(fn (Extra $e) => [
            'id' => $e->id,
            'name' => $e->localized('name', $locale) ?? '',
            'description' => $e->localized('description', $locale),
            'tag' => $e->localized('tag', $locale),
            'price' => (float) $e->price,
            'unit' => $e->unit,
            'unit_label' => __('extras.unit.'.$e->unit, [], $locale),
            'requires_transfer' => (bool) $e->requires_transfer_details,
            'per_item' => $e->unit === Extra::UNIT_ITEM,
            'requires_note' => (bool) $e->requires_note,
            'note_label' => $e->requires_note ? $e->localized('note_label', $locale) : null,
            'note_max' => Extra::NOTE_MAX,
            'directions' => $e->requires_transfer_details
                ? array_map(fn (string $d) => ['value' => $d, 'label' => __('extras.direction.'.$d, [], $locale)], Extra::DIRECTIONS)
                : [],
        ])->values()->all();
    }

    // ───────────────────────── accesos rápidos ─────────────────────────

    /** @param  list<string>  $available  claves de ANCHORS cuya sección existe en la página */
    private static function quickAccess(Tour $tour, string $locale, array $available, bool $pickupIncluded): array
    {
        $rows = $tour->localized('quick_access', $locale);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $label = is_array($r) ? trim((string) ($r['label'] ?? '')) : '';
            if ($label === '') {
                continue;
            }
            $target = isset(self::ANCHORS[$r['target'] ?? '']) ? $r['target'] : 'itinerario';
            if (! in_array($target, $available, true)) {
                $target = 'reserva'; // la sección elegida no existe en este tour: lleva a la reserva
            }
            $out[] = [
                'label' => $label,
                'detail' => trim((string) ($r['detail'] ?? '')) ?: null,
                'target' => $target,
                'anchor' => self::ANCHORS[$target],
            ];
            if (count($out) === 3) {
                break;
            }
        }
        if ($out !== []) {
            return $out;
        }

        // Fallback: duración, recojo e idioma / tipo de grupo, como la ficha anterior.
        $fallback = [];
        if ($pickupIncluded) {
            // El recojo incluido es una promesa real: el chip se mantiene; si la tarjeta #recojo no se pinta
            // (sin textos ni notas), lleva a la reserva en vez de a un ancla inexistente.
            $hasPickupCard = in_array('recojo', $available, true);
            $fallback[] = ['label' => __('ficha_final.quick.pickup', [], $locale), 'detail' => $hasPickupCard ? __('ficha_final.quick.pickup_detail', [], $locale) : null, 'target' => $hasPickupCard ? 'recojo' : 'reserva'];
        }
        $duration = TourListing::durationLabel($tour->duration, $locale);
        if ($duration) {
            $fallback[] = ['label' => $duration, 'detail' => __('ficha_final.quick.duration_detail', [], $locale), 'target' => 'reserva'];
        }
        $lang = TourListing::languageLabel($tour->language, $locale) ?: trim((string) $tour->language);
        if ($lang !== '') {
            $fallback[] = ['label' => $lang, 'detail' => TourListing::groupTypeLabel($tour->group_type, $locale), 'target' => 'reserva'];
        }

        return array_map(fn (array $f) => $f + ['anchor' => self::ANCHORS[$f['target']]], array_slice($fallback, 0, 3));
    }

    // ───────────────────────── dificultad ─────────────────────────

    private static function difficulty(Tour $tour, string $locale): ?array
    {
        $level = $tour->getAttribute('difficulty_level');
        $level = in_array($level, ['low', 'medium', 'high'], true) ? $level : null;
        $text = trim((string) $tour->localized('difficulty_text', $locale));

        if ($level === null && $text === '') {
            return null;
        }

        return [
            'level' => $level,
            'label' => $level ? __('ficha_final.difficulty.'.$level, [], $locale) : null,
            'text' => $text !== '' ? $text : null,
        ];
    }

    // ───────────────────────── itinerario ─────────────────────────

    /** @return list<array<string, mixed>> */
    private static function itinerary(Tour $tour, string $locale): array
    {
        $steps = $tour->localized('itinerary', $locale);
        $out = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            $n = self::normalizeStep($step, $locale);
            if ($n['title'] === '' && $n['short'] === '') {
                continue;
            }
            $out[] = ['n' => count($out) + 1] + $n;
        }

        return $out;
    }

    /** Acepta los formatos históricos del itinerario (string, [hora, título, texto], hora+texto sin título...). */
    private static function normalizeStep(mixed $step, string $locale): array
    {
        if (! is_array($step)) {
            return ['time' => '', 'title' => trim((string) $step), 'short' => '', 'type' => null, 'type_label' => null, 'detail' => null];
        }

        $time = trim((string) ($step['time'] ?? $step['hour'] ?? $step[0] ?? ''));
        $title = trim((string) ($step['title'] ?? $step[1] ?? ''));
        $desc = trim((string) ($step['description'] ?? $step['desc'] ?? $step[2] ?? ''));

        if ($title === '') {
            if (preg_match('/^\d{1,2}:\d{2}/u', $time)) {
                $after = trim((string) preg_replace('/^\d{1,2}:\d{2}\s*(?:am|pm)?\s*[:\-–]?\s*/iu', '', $time));
                if ($after !== '' && ! preg_match('/^(am|pm)$/iu', $after)) {
                    $title = $after;
                }
                if (preg_match('/^(\d{1,2}:\d{2}\s*(?:am|pm)?)/iu', $time, $hm)) {
                    $time = trim($hm[1]);
                }
                if ($title === '' && $desc !== '') {
                    if (preg_match('/^(.{4,45}?)\s*[,.\(\)\-–—:]/u', $desc, $fm)) {
                        $title = trim($fm[1]);
                        $rest = trim(mb_substr($desc, mb_strlen($fm[0])), " ,.-–—:()");
                        $desc = mb_strlen($rest) > 3 ? $rest : '';
                    } else {
                        $title = $desc;
                        $desc = '';
                    }
                }
            } else {
                $title = $time;
                $time = '';
            }
        }
        if ($title !== '') {
            $title = mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1);
        }

        $type = isset($step['type']) && in_array($step['type'], self::STOP_TYPES, true) ? $step['type'] : null;
        $label = trim((string) ($step['type_label'] ?? ''));
        if ($label === '' && $type !== null) {
            $label = (string) __('ficha_final.stop_type.'.$type, [], $locale);
        }
        $detail = trim((string) ($step['detail'] ?? ''));

        return [
            'time' => $time,
            'title' => $title,
            'short' => $desc,
            'type' => $type,
            'type_label' => $label !== '' ? $label : null,
            'detail' => $detail !== '' ? $detail : null,
        ];
    }

    // ───────────────────────── recojo y retorno ─────────────────────────

    /**
     * Tarjeta "Recojo y retorno". null = sin tarjeta (tour sin recojo, o sin ningún texto que mostrar).
     * Estructurado (campos nuevos) o, mientras no estén cargados, las "Notas importantes" actuales DENTRO de la
     * tarjeta (fallback_notes) — el texto que el cliente ya cargó sigue saliendo.
     */
    private static function pickup(Tour $tour, string $locale, bool $included, string $notes, ?string $waUrl): ?array
    {
        if (! $included) {
            return null;
        }

        $zoneIn = trim((string) $tour->localized('pickup_zone_included', $locale));
        $zoneOut = trim((string) $tour->localized('pickup_zone_outside', $locale));
        $confirm = trim((string) $tour->localized('pickup_confirmation', $locale));
        $structured = $zoneIn !== '' || $zoneOut !== '' || $confirm !== '';

        if (! $structured && $notes === '') {
            return null;
        }

        $times = self::departureTimesText($tour, $locale);
        $paragraphs = [];
        if ($structured) {
            if ($zoneIn !== '') {
                [$zoneHeading, $zoneText] = self::zoneHeading($tour, $locale, $zoneIn);
                $paragraphs[] = ['key' => 'zone_included', 'heading' => $zoneHeading, 'text' => $zoneText];
            }
            if ($zoneOut !== '') {
                $paragraphs[] = ['key' => 'zone_outside', 'heading' => __('ficha_final.pickup.zone_outside', [], $locale), 'text' => $zoneOut];
            }
            if ($times !== null) {
                $paragraphs[] = ['key' => 'departures', 'heading' => __('ficha_final.pickup.departures', [], $locale), 'text' => $times];
            }
            if ($confirm !== '') {
                $paragraphs[] = ['key' => 'confirmation', 'heading' => __('ficha_final.pickup.confirmation', [], $locale), 'text' => $confirm];
            }
        } else {
            $paragraphs[] = ['key' => 'notes', 'heading' => null, 'text' => $notes];
            if ($times !== null) {
                $paragraphs[] = ['key' => 'departures', 'heading' => __('ficha_final.pickup.departures', [], $locale), 'text' => $times];
            }
        }

        $url = trim((string) $tour->getAttribute('pickup_maps_url'));
        $url = preg_match('#^https?://#i', $url) === 1 ? $url : null;
        $label = trim((string) $tour->localized('pickup_maps_label', $locale));

        return [
            'structured' => $structured,
            'title' => __('ficha_final.pickup.title', [], $locale),
            'paragraphs' => $paragraphs,
            'zone_included' => $zoneIn ?: null,
            'outside_zone' => $zoneOut ?: null,
            'departure_times_text' => $times,
            'confirmation' => $confirm ?: null,
            'maps_url' => $url,
            'maps_label' => $url ? ($label !== '' ? $label : __('ficha_final.pickup.maps_default', [], $locale)) : null,
            'fallback_notes' => $structured ? null : $notes,
            'whatsapp_url' => $waUrl,
            'zones' => self::pickupZones(),
        ];
    }

    /**
     * Encabezado en negrita del primer párrafo de recojo: el nombre de la zona ("Miraflores y San Isidro").
     * 1) campo administrable pickup_zone_name_{locale}; 2) primera frase corta (<= 40 caracteres, termina en punto)
     * del texto de "Zona incluida"; 3) etiqueta genérica como último recurso. Devuelve [encabezado sin punto final, texto restante].
     *
     * @return array{0: string, 1: string}
     */
    public static function zoneHeading(Tour $tour, string $locale, string $text): array
    {
        $name = trim((string) $tour->localized('pickup_zone_name', $locale));
        if ($name !== '') {
            $name = rtrim($name, ". ");
            // Si el texto ya abre con ese mismo nombre, se quita para no repetirlo.
            $rest = preg_replace('/^'.preg_quote($name, '/').'[.]?\s*/iu', '', $text) ?? $text;

            return [$name, trim($rest) !== '' ? trim($rest) : $text];
        }

        if (preg_match('/^(.{3,40}?)[.]\s+(.+)$/us', $text, $m) && ! str_contains($m[1], '.')) {
            return [trim($m[1]), trim($m[2])];
        }

        return [(string) __('ficha_final.pickup.zone_included', [], $locale), $text];
    }

    private static function departureTimesText(Tour $tour, string $locale): ?string
    {
        $slots = BookingCalendar::slots($tour);
        if ($slots === [] || ! BookingCalendar::hasOwnDepartureTime($tour)) {
            return null;
        }
        $labels = array_map(fn (string $t) => BookingCalendar::timeLabel($t, $locale), $slots);
        $and = (string) __('ficha_final.pickup.and', [], $locale);
        $joined = count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).$and.end($labels) : $labels[0];

        return (string) __('ficha_final.pickup.times_line', ['times' => $joined], $locale);
    }

    /** Zonas de recojo del Setting global (mapa de la ficha anterior). */
    private static function pickupZones(): array
    {
        if (! (bool) Setting::get('pickup_enabled', false)) {
            return [];
        }
        $raw = Setting::get('pickup_zones');
        $zones = is_string($raw) ? (json_decode($raw, true) ?? []) : (is_array($raw) ? $raw : []);

        return collect($zones)
            ->filter(fn ($z) => is_array($z) && isset($z['lat'], $z['lng']) && is_numeric($z['lat']) && is_numeric($z['lng']))
            ->map(fn ($z) => [
                'label' => (string) ($z['label'] ?? ''),
                'lat' => (float) $z['lat'],
                'lng' => (float) $z['lng'],
                'radius_km' => (float) ($z['radius_km'] ?? 2),
            ])->values()->all();
    }

    // ───────────────────────── reseñas ─────────────────────────

    private static function reviews(Tour $tour, string $locale, iterable $tourReviews): array
    {
        $stats = $tour->reviewStats();
        $tour->loadMissing('region');
        $destination = $tour->region ? (string) ($tour->region->{"name_{$locale}"} ?: $tour->region->name_es) : null;

        $items = [];
        $platforms = [];
        $destinations = [];
        $hasPhotos = false;
        foreach ($tourReviews as $r) {
            $photos = $r->photo_urls;
            $source = trim((string) $r->source);
            $tags = array_values(array_filter([$source !== '' ? $source : null, $destination, $photos !== [] ? 'photos' : null]));
            $date = $r->display_date;
            $items[] = [
                'name' => (string) $r->name,
                'rating' => (int) round((float) $r->rating),
                'title' => $r->title,
                'tour_title' => (string) ($tour->localized('title', $locale) ?: $tour->title_es),
                'date_label' => $date ? $date->locale($locale)->isoFormat('MMMM YYYY') : null,
                'text' => (string) $r->quote,
                'photos' => $photos,
                'avatar' => $r->avatar ? ImagePath::url($r->avatar) : null,
                'source' => $source !== '' ? $source : null,
                'destination' => $destination,
                'tags' => $tags,
            ];
            if ($source !== '') {
                $platforms[$source] = true;
            }
            if ($destination) {
                $destinations[$destination] = true;
            }
            $hasPhotos = $hasPhotos || $photos !== [];
        }

        return [
            'total' => (int) $stats['total'],
            'average' => $stats['average'],
            'distribution' => $stats['distribution'],
            'filters' => [
                'platforms' => array_keys($platforms),
                // Todas las reseñas son de este tour: el filtro por destino solo tiene sentido con 2 o más.
                'destinations' => count($destinations) > 1 ? array_keys($destinations) : [],
                'has_photos' => $hasPhotos,
            ],
            'items' => $items,
        ];
    }

    // ───────────────────────── utilidades ─────────────────────────

    private static function policyUrl(string $locale): ?string
    {
        try {
            return route('legal.refund', ['locale' => $locale]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Lista del admin (string o ['label' => …]) sin vacíos. */
    private static function cleanList(mixed $list): array
    {
        return array_values(array_filter(array_map(
            fn ($i) => trim((string) (is_array($i) ? ($i['label'] ?? $i[0] ?? '') : $i)),
            is_array($list) ? $list : []
        ), fn ($t) => $t !== ''));
    }

    private static function lines(mixed $text): array
    {
        return $text ? array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $text)))) : [];
    }
}
