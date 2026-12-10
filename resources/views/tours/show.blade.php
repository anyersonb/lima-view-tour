@extends('layouts.app')

@php
    $locale     = app()->getLocale();
    // Per-tour promises controlled from the CMS (default true = legacy behaviour).
    $pickupIncluded   = (bool) ($tour->pickup_included ?? true);
    $freeCancellation = (bool) ($tour->free_cancellation ?? true);
    $gallery    = $tour->gallery ?? [];
    $itinerary  = $tour->localized('itinerary') ?? [];
    $includes   = $tour->localized('includes') ?? [];
    $excludes   = $tour->localized('excludes') ?? [];
    $recommendations = $tour->localized('recommendations');
    $notes      = $tour->localized('notes');
    $contactPhone = \App\Models\Setting::get('contact_phone') ?: '+51 925 886 725';

    // ── Zonas de recogida (pickup) — configuración GLOBAL, igual para todos los tours ──
    $pickupEnabled  = (bool) \App\Models\Setting::get('pickup_enabled', false);
    $rawPickupZones = \App\Models\Setting::get('pickup_zones');
    $pickupZonesRaw = is_string($rawPickupZones) ? (json_decode($rawPickupZones, true) ?? []) : (is_array($rawPickupZones) ? $rawPickupZones : []);
    $pickupZones = collect($pickupZonesRaw)
        ->filter(fn ($z) => is_array($z) && isset($z['lat'], $z['lng']) && is_numeric($z['lat']) && is_numeric($z['lng']))
        ->map(fn ($z) => [
            'label'     => (string) ($z['label'] ?? ''),
            'lat'       => (float) $z['lat'],
            'lng'       => (float) $z['lng'],
            'radius_km' => (float) ($z['radius_km'] ?? 2),
            'type'      => ($z['type'] ?? 'all') === 'hotels' ? 'hotels' : 'all',
        ])
        ->values();
    $pickupMapsKey = \App\Models\Setting::get('google_maps_api_key') ?: config('services.google.maps_api_key');
    $showPickup    = $pickupIncluded && $pickupEnabled && $pickupZones->isNotEmpty() && filled($pickupMapsKey);

    // FAQs del tour: idioma actual con fallback a español; solo pares completos.
    $tourFaqs = array_values(array_filter(
        (array) ($tour->localized('faqs') ?: []),
        fn ($f) => !empty($f['question']) && !empty($f['answer'])
    ));

    $recommendationLines = $recommendations
        ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $recommendations))))
        : [__('ui.rec_sunscreen'), __('ui.rec_sunglasses_hat'), __('ui.rec_comfortable_clothes'), __('ui.rec_camera'), __('ui.rec_water'), __('ui.rec_id_document')];

    $notesText = $notes ?: __('ui.default_notes_text');

    $galleryUrls = $tour->gallery_urls;
    $totalImgs   = count($galleryUrls);
    // Imagen principal (LCP): variantes WebP si existen (ImageVariants), si no el original. Misma URL/sizes en la copia
    // móvil y la de escritorio para que el navegador descargue UNA sola.
    $heroPath    = (is_array($gallery) && ! empty($gallery[0]) && is_string($gallery[0])) ? $gallery[0] : ($tour->cover_image ?? null);
    $heroSrcset  = \App\Support\ImageVariants::srcset($heroPath);
    $heroSrc     = $heroSrcset ? (\App\Support\ImageVariants::responsive($heroPath, 960) ?: ($galleryUrls[0] ?? $tour->cover_url)) : ($galleryUrls[0] ?? $tour->cover_url);
    $heroSizes   = '(min-width: 768px) 900px, 100vw';
    $comparison  = $tour->comparisonData($locale); // bloque "convencional VS premium" (null si desactivado)

    // Idioma del tour para el badge "Guía bilingüe": si el campo trae un valor
    // bilingüe por defecto (en cualquier idioma/variante) usa el string localizado
    // (__('ui.spanish_english')); si es un valor realmente personalizado, se respeta.
    $rawTourLang   = trim((string) ($tour->language ?? ''));
    // Known languages are re-labelled in the current locale (never mixes es/pt/en
    // in one label); a value with unknown languages is respected as written.
    $tourLanguage  = ($rawTourLang === '')
        ? __('ui.spanish_english')
        : (\App\Support\TourListing::languageLabel($rawTourLang) ?? $rawTourLang);
    // Única fuente de verdad: reseñas publicadas reales (Tour::reviewStats()).
    // Sin fallback fijo — si no hay reseñas, average/total llegan null/0 y el
    // badge no se pinta (ver guards @if($tourRating !== null) más abajo).
    $reviewStats  = $tour->reviewStats();
    // number_format fija un decimal (5.0, no 5) — mismo formato que
    // <x-review-summary> en la sección "Opiniones de nuestros viajeros".
    $tourRating   = $reviewStats['average'] !== null ? number_format($reviewStats['average'], 1) : null;
    $reviewsCount = $reviewStats['total'];
    $isMostBooked = ($tour->show_best_seller ?? true) && ($tour->is_most_booked ?? $tour->is_featured ?? false);
    // Prueba social REAL (reservas confirmadas/pagadas, 30 días, cache 1 h). null = no se muestra.
    $socialProof = \App\Support\SocialProof::displayable($tour);

    // ── Variante oferta ──
    $hasOffer = $tour->price_before && (float)$tour->price_before > (float)$tour->price;
    $savings  = $hasOffer ? (float)$tour->price_before - (float)$tour->price : 0;
    $discountPct = $hasOffer ? (int) round($savings / (float)$tour->price_before * 100) : 0;

    // Si no hay itinerario en DB, se deja vacío (la sección se oculta)
    if (empty($itinerary)) {
        $itinerary = [];
    } else {
        $itinerary = array_map(function ($step) {
            if (!is_array($step)) return ['time' => '', 'title' => (string)$step, 'description' => '', 'icon' => 'van'];

            $rawTime  = trim((string)($step['time']  ?? $step['hour'] ?? $step[0] ?? ''));
            $rawTitle = trim((string)($step['title'] ?? $step[1]      ?? ''));
            $rawDesc  = trim((string)($step['description'] ?? $step['desc'] ?? $step[2] ?? ''));

            $time  = $rawTime;
            $title = $rawTitle;

            if (empty($title)) {
                // ¿rawTime es una hora? (ej. "4:00 am", "06:00", "1:00 pm")
                if (preg_match('/^\d{1,2}:\d{2}/u', $rawTime)) {
                    // Extraer solo la parte de hora (HH:MM am/pm)
                    preg_match('/^(\d{1,2}:\d{2}\s*(?:am|pm)?)/iu', $rawTime, $hm);
                    $time = trim($hm[1] ?? $rawTime);
                    // ¿Hay texto adicional tras la hora? → usarlo como título
                    $afterHour = trim(preg_replace('/^\d{1,2}:\d{2}\s*(?:am|pm)?\s*[:\-–]?\s*/iu', '', $rawTime));
                    if (!empty($afterHour) && !preg_match('/^(am|pm)$/iu', $afterHour)) {
                        $title = $afterHour;
                    }
                    // Si título sigue vacío, derivar de descripción: cortar en el primer
                    // corte natural (coma, punto, paréntesis, guion) ≤45 chars; el resto
                    // queda como descripción. Evita títulos verbosos cortados a mitad de frase.
                    if (empty($title) && !empty($rawDesc)) {
                        if (preg_match('/^(.{4,45}?)\s*[,.\(\)\-–—:]/u', $rawDesc, $fm)) {
                            $title   = trim($fm[1]);
                            $rest    = trim(mb_substr($rawDesc, mb_strlen($fm[0], 'UTF-8'), null, 'UTF-8'), " ,.-–—:()");
                            $rawDesc = ($rest !== '' && mb_strlen($rest, 'UTF-8') > 3) ? $rest : '';
                        } elseif (preg_match('/^(.{15,40})\s/u', $rawDesc, $fm)) {
                            $title = trim($fm[1]);
                        } else {
                            $title   = $rawDesc;
                            $rawDesc = '';
                        }
                    }
                } else {
                    // rawTime no es hora → es el título directamente
                    $time  = '';
                    $title = $rawTime;
                }
            }

            // Guardia final: nunca renderizar "am", "pm" o string vacío/símbolo como título
            if (preg_match('/^(am|pm|[^a-záéíóúüñA-Za-z]+)$/iu', trim((string)$title))) {
                $title = '';
            }
            // Capitalizar primera letra del título (la data viene en minúscula)
            if (!empty($title)) {
                $title = mb_strtoupper(mb_substr($title, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($title, 1, null, 'UTF-8');
            }

            // Normalizar hora a formato 24h sin am/pm (ej. "1:00 pm" → "13:00", "4:00 am" → "04:00")
            // Cada hora del texto se normaliza por separado: un rango "4:00 AM - 11:30 AM" debe
            // quedar "04:00 - 11:30", no colapsar a la hora de inicio (dos pasos a las 04:00).
            if (!empty($time) && preg_match('/^\d{1,2}:\d{2}/u', $time)) {
                $time = preg_replace_callback('/(\d{1,2}):(\d{2})\s*(am|pm)?/iu', function ($tm) {
                    $h = (int) $tm[1];
                    $mer = mb_strtolower($tm[3] ?? '');
                    if ($mer === 'pm' && $h < 12) { $h += 12; }
                    if ($mer === 'am' && $h === 12) { $h = 0; }
                    return sprintf('%02d:%02d', $h, $tm[2]);
                }, $time);
            }

            // Mapear icono por palabra clave (título + descripción)
            $iconSource   = mb_strtolower($title . ' ' . $rawDesc, 'UTF-8');
            $explicitIcon = $step['icon'] ?? '';
            if (!empty($explicitIcon) && $explicitIcon !== 'van') {
                $icon = $explicitIcon;
            } elseif (preg_match('/bote|barco|ballestas|isla|nautic|muelle|embarcac|maritim/u', $iconSource)) {
                $icon = 'boat';
            } elseif (preg_match('/almuerzo|comida|cena|restaurante|buffet|desayuno|plato|pisco|bode|vino|vitivin/u', $iconSource)) {
                $icon = 'utensils';
            } elseif (preg_match('/oasis|huacachina|palmera|lago|laguna|desierto.*agua/u', $iconSource)) {
                $icon = 'palm';
            } elseif (preg_match('/buggi|buggy|sandboard|duna|arena|desliz/u', $iconSource)) {
                $icon = 'buggy';
            } elseif (preg_match('/recojo|recoge|recog|retorno|retorn|regres|traslad|llegada.*hotel|hotel.*llegad/u', $iconSource)) {
                $icon = 'van';
            } else {
                $icon = $explicitIcon ?: 'van';
            }

            return [
                'time'        => $time,
                'title'       => $title,
                'description' => $rawDesc,
                'icon'        => $icon,
            ];
        }, $itinerary);
    }

    // ═══════ Ficha rediseñada (24-nov-2026): variables de la plantilla única ═══════
    // Tours relacionados REALES (el controlador ya prioriza misma región y completa con el resto). Sin fallback inventado.
    $relatedTours = collect($related ?? [])->where('id', '!=', $tour->id)->take(3)->values();

    $decimalComma = in_array($locale, ['es', 'pt'], true);
    $fmtRating    = fn ($n) => number_format((float) $n, 1, $decimalComma ? ',' : '.', '');
    $money        = fn ($n) => 'US$' . number_format((float) $n, ((float) $n == floor((float) $n)) ? 0 : 2, '.', ',');
    $ratingText   = $reviewStats['average'] !== null ? $fmtRating($reviewStats['average']) : null;
    $starsFilled  = $reviewStats['average'] !== null ? max(0, min(5, (int) round($reviewStats['average']))) : 0;
    $starsGlyph   = fn (int $n) => str_repeat('★', $n) . str_repeat('☆', 5 - $n);
    $reviewsLabel = $reviewsCount === 1 ? __('ficha.review_one') : __('ficha.review_other', ['count' => $reviewsCount]);

    // Listas del tour tal cual vienen del admin (string o ['label' => …]).
    $cleanList = fn ($list) => array_values(array_filter(array_map(
        fn ($i) => trim((string) (is_array($i) ? ($i['label'] ?? $i[0] ?? '') : $i)),
        is_array($list) ? $list : []
    ), fn ($t) => $t !== ''));
    $includesList = $cleanList($includes);
    $excludesList = $cleanList($excludes);
    $hasIncludes  = $includesList !== [] || $excludesList !== [];
    $recsReal     = $recommendations ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $recommendations)))) : [];
    $notesReal    = trim((string) $notes);

    // Resumen "¿Por qué reservar?": subtítulo del tour; si no hay, el arranque de la descripción. La descripción completa
    // queda en el HTML dentro de un <details> (no se pierde texto indexable respecto a la ficha anterior).
    $subtitleText = trim((string) $tour->localized('subtitle'));
    $descPlain    = trim(strip_tags((string) $tour->description));
    // Sin subtítulo: el resumen es el arranque de la descripción y "Leer la descripción completa" muestra
    // SOLO lo que sigue (antes repetía el inicio). Corte en salto de párrafo, fin de frase o espacio.
    if ($subtitleText !== '') {
        $summaryLead = $subtitleText;
        $summaryFull = ($descPlain !== '' && $descPlain !== $subtitleText) ? $descPlain : '';
    } elseif (mb_strlen($descPlain) <= 700) {
        $summaryLead = $descPlain;
        $summaryFull = '';
    } else {
        $head = mb_substr($descPlain, 0, 600);
        $cut = mb_strrpos($head, "\n");
        if ($cut === false || $cut < 200) {
            $dot = max((int) mb_strrpos($head, '. '), (int) mb_strrpos($head, '.' . "\n"));
            $cut = $dot >= 200 ? $dot + 1 : (mb_strrpos($head, ' ') ?: 600);
        }
        $summaryLead = rtrim(mb_substr($descPlain, 0, $cut));
        $summaryFull = trim(mb_substr($descPlain, $cut));
    }

    // Datos rápidos (chips): duración, recojo, idioma y los chips destacados del admin (card_chips con acento).
    $facts = [];
    $durationLabel = \App\Support\TourListing::durationLabel($tour->duration);
    if ($durationLabel) { $facts[] = ['icon' => '◷', 'text' => $durationLabel, 'href' => null]; }
    if ($pickupIncluded) { $facts[] = ['icon' => '', 'text' => __('ficha.fact_pickup'), 'href' => $hasIncludes ? '#incluye' : null]; }
    if (trim($tourLanguage) !== '') { $facts[] = ['icon' => '', 'text' => $tourLanguage, 'href' => null]; }
    $seenFacts = array_map(fn ($f) => mb_strtolower($f['text']), $facts);
    foreach ($tour->cardChips() as $chip) {
        if (! empty($chip['accent']) && ! in_array(mb_strtolower($chip['text']), $seenFacts, true)) {
            $facts[] = ['icon' => '', 'text' => $chip['text'], 'href' => null];
            $seenFacts[] = mb_strtolower($chip['text']);
        }
    }

    // Galería: principal + 2 miniaturas (como la maqueta); el visor abre todas.
    $photoAlt = function (int $i) use ($tour) {
        return $i === 0 ? $tour->title : ($tour->title . ' – ' . __('ficha.photo_n', ['n' => $i + 1]));
    };
    $galleryAlts = [];
    foreach ($galleryUrls as $gi => $gu) { $galleryAlts[] = $photoAlt($gi); }
    $minis = [];
    foreach ([1, 2] as $mi) {
        if (isset($galleryUrls[$mi])) {
            $raw  = (is_array($gallery) && isset($gallery[$mi]) && is_string($gallery[$mi])) ? $gallery[$mi] : null;
            $card = $raw ? \App\Support\ImageVariants::card($raw, '(min-width: 841px) 22vw, 30vw') : ['src' => null, 'srcset' => null, 'sizes' => null];
            $minis[$mi] = ['src' => $card['src'] ?: $galleryUrls[$mi], 'srcset' => $card['srcset'], 'sizes' => $card['sizes']];
        }
    }
    $galleryClass = count($minis) === 0 ? 'fi-gallery--solo' : (count($minis) === 1 ? 'fi-gallery--duo' : '');

    // Aviso de fecha/horario coherente con 1 o varios horarios y con mismo día. Todo viene del servidor (hora de Lima).
    $av          = $bookingAvailability ?? [];
    $slotsAll    = array_values($av['slots'] ?? []);
    $slotLabels  = $av['labels'] ?? [];
    $slotPart    = function (string $t) {
        $h = (int) substr($t, 0, 2);
        return $h < 12 ? __('ficha.slot_morning') : ($h < 18 ? __('ficha.slot_afternoon') : __('ficha.slot_evening'));
    };
    $noticeParts = [];
    if (count($slotsAll) <= 1 && \App\Support\BookingCalendar::hasOwnDepartureTime($tour)) {
        $only = $slotsAll[0] ?? $bookingDepartureTime;
        $noticeParts[] = __('ficha.notice_single_slot', ['time' => str_replace(' ', "\u{00A0}", rtrim(\App\Support\BookingCalendar::timeLabel($only), '.'))]);
    }
    $noticeParts[] = __('ficha.notice_cutoff', ['cutoff' => str_replace(' ', "\u{00A0}", \App\Support\BookingCalendar::nextDayCutoffLabel())]);
    if (! empty($av['same_day'])) {
        $noticeParts[] = __('ficha.notice_same_day', ['hours' => $av['min_hours'] ?? 4]);
    }
    $bookingNotice = implode(' ', $noticeParts);
@endphp

@php
    // Title Case en español: capitaliza palabras significativas, deja artículos/preposiciones
    // cortas en minúscula (salvo la primera palabra). El título viene en MAYÚSCULAS desde DB.
    $titleDisplay = (function ($raw) {
        $stop = ['de','del','la','las','el','los','y','o','u','e','a','al','en','con','para','por','un','una'];
        $words = preg_split('/\s+/u', mb_strtolower(trim($raw), 'UTF-8'));
        $out = [];
        foreach ($words as $i => $w) {
            if ($w === '') continue;
            $out[] = ($i > 0 && in_array($w, $stop, true))
                ? $w
                : mb_convert_case($w, MB_CASE_TITLE, 'UTF-8');
        }
        return implode(' ', $out);
    })($tour->title);
    // Nombre corto del tour para la ventana de extras (card_title del admin; si no hay, el título normal).
    $extrasTourName = trim((string) $tour->cardTitle($locale)) ?: $titleDisplay;
@endphp
{{-- Meta título/descripción: panel Filament (SEO por idioma) con fallback al
     título/descripción autogenerados como antes. Nunca queda vacío. --}}
@section('title', $tour->metaTitle ?: ($titleDisplay . ' — ' . __('seo.site_name')))
@section('description', $tour->metaDescription ?: (__('seo.tour_description_prefix') . $titleDisplay . __('seo.tour_description_suffix')))
{{-- OJO: el valor NO puede ser null (ver misma nota en blog/show.blade.php).
     Cadena vacía = el layout cae a la imagen og por defecto global. --}}
@section('og_image', $tour->seo_image_url ?: '')

@php
    // hreflang/canonical reales: el slug puede diferir por idioma (slug_en/slug_pt).
    // Sin esto, layouts/app.blade.php asumiría el mismo slug en los 3 idiomas y
    // apuntaría a URLs inexistentes en cuanto se cargue una traducción.
    $localizedAlternates = [
        'es' => url('/es/tours/detalle/' . $tour->slugFor('es')),
        'en' => url('/en/tours/detalle/' . $tour->slugFor('en')),
        'pt' => url('/pt/tours/detalle/' . $tour->slugFor('pt')),
    ];

    // PT with no description/itinerary of its own is a copy of the Spanish body under PT
    // labels: keep it out of the index and the hreflang cluster until it gets translated
    // (switches itself off). EN is intentionally NOT covered, see Tour::isLocalePageIndexable().
    $localizedAlternates = array_filter(
        $localizedAlternates,
        fn ($href, $alt) => $tour->isLocalePageIndexable($alt),
        ARRAY_FILTER_USE_BOTH
    );
    $forceNoindex = ! $tour->isLocalePageIndexable($locale);
@endphp

@push('schema')
@php
    // Regla de convivencia (panel Filament → Tours → SEO — [idioma] → Datos
    // estructurados): si el editor cargó JSON-LD manual para este idioma (o
    // el de español como fallback), se imprime tal cual. El JSON ya se
    // valida como parseable al guardar en el form, así que no hace falta
    // re-validar aquí.
    //
    // Lote B (2026-08-31): se apagó el Product+TouristTrip automático que
    // antes se pintaba cuando este campo estaba vacío, y el FAQPage
    // automático que se generaba siempre a partir de $tourFaqs (repeater de
    // FAQs del tour). $tourFaqs sigue alimentando el acordeón visible más
    // abajo — solo se apagó su copia en JSON-LD. Con el campo vacío, la
    // ficha del tour ya no emite ningún JSON-LD.
    $customSchema = \App\Support\TourJsonLd::for($tour, $locale);
@endphp
@if ($customSchema)
<x-schema-raw :json="$customSchema" />
@endif
@endpush

@push('head')
{{-- LCP: la imagen principal de la ficha se precarga con prioridad alta (mismos srcset/sizes que el <img>). --}}
<link rel="preload" as="image" href="{{ $heroSrc }}" @if ($heroSrcset) imagesrcset="{{ $heroSrcset }}" imagesizes="{{ $heroSizes }}" @endif fetchpriority="high">
@endpush

@php
    $f = $ficha ?? [];
    $fichaExtras = array_values($f['extras'] ?? []);
@endphp

@push('head')
{{-- Ficha final (28-nov-2026): CSS plano propio, todo bajo .fx (no depende del build de Vite). Subir ?v= en cada cambio. --}}
<link rel="stylesheet" href="{{ asset('css/ficha-final.css') }}?v=20261210f">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
@endpush

@push('scripts')
{{-- Fechas bloqueadas, primer día reservable y horarios: todo calculado en el servidor (hora de Lima). --}}
<script>
    window.LVT_BLOCKED_DATES    = @json($blockedDates ?? []);
    window.LVT_BLOCKED_WEEKDAYS = @json($blockedWeekdays ?? []);
    window.LVT_MIN_DATE = @json($bookingMinDate);
    window.LVT_BOOKING = @json(($bookingAvailability ?? []) + [
        'lima_offset_min' => \Carbon\Carbon::now(\App\Support\BookingCalendar::timezone())->utcOffset(),
        'server_now_ms' => (int) round(microtime(true) * 1000),
    ]);
    // Extras activos del tour ($ficha['extras']); [] = el tour no ofrece extras. El servidor recalcula el precio siempre.
    window.LVT_EXTRAS = @json($fichaExtras, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    window.LVT_PRICE = {{ (float) $tour->price }};
</script>

<script>
    document.addEventListener('alpine:init', () => {
        Alpine.store('booking', {
            adults: 1,
            children: 0,
            date: '',   // vacía a propósito: la persona elige la fecha (ver historial 2026-08-27)
            slot: '',   // "HH:MM"; vacío si el tour tiene un solo horario
            cfg: window.LVT_BOOKING || {},
            price: window.LVT_PRICE || 0,
            maxPax: 15,
            catalog: window.LVT_EXTRAS || [],
            extras: {}, // id -> { selected, direction, date, time, qty, note }
            pax() { return (parseInt(this.adults, 10) || 0) + (parseInt(this.children, 10) || 0); },
            slotList() {
                var c = this.cfg;
                if (!c.slots || !c.slots.length) return [];
                return (this.date && this.date === c.today) ? (c.today_slots || []) : c.slots;
            },
            slotsAll() { return (this.cfg.slots || []); },
            slotEnabled(s) { return this.slotList().indexOf(s) !== -1; },
            label(s) { return (this.cfg.labels || {})[s] || s; },
            ensureSlot() {
                var l = this.slotList();
                if (l.indexOf(this.slot) === -1) this.slot = (l.length === 1) ? l[0] : '';
            },
            sameDayNow() { return !!this.cfg.same_day && !!this.date && this.date === this.cfg.today; },
            noSlotsToday() { return this.slotsAll().length > 1 && !!this.date && this.slotList().length === 0; },
            // Total en vivo: SOLO ayuda visual. El precio real lo recalcula el servidor (ExtraPricing).
            // Cantidad de un extra por unidad: entera, de 1 hasta adultos + niños (el servidor la valida igual).
            extraQty(e, x) {
                x = x || this.extras[e.id] || {};
                var q = parseInt(x.qty, 10) || 1;
                return Math.max(1, Math.min(q, Math.max(1, this.pax())));
            },
            extraCost(e, x) {
                var p = Number(e.price) || 0;
                if (e.unit === 'per_item') return p * this.extraQty(e, x);
                if (e.unit === 'per_vehicle') return p;
                if (e.unit === 'per_adult') return p * (parseInt(this.adults, 10) || 0);
                return p * this.pax();
            },
            selectedExtras() { var s = this; return this.catalog.filter(function (e) { return s.extras[e.id] && s.extras[e.id].selected; }); },
            extrasTotal() { var s = this; return this.selectedExtras().reduce(function (a, e) { return a + s.extraCost(e); }, 0); },
            total() { return this.pax() * this.price + this.extrasTotal(); },
            money(n) { return 'US$' + (Number(n) || 0).toFixed(2); }
        });

        // Ventana de extras: edita un borrador y solo "Guardar selección" lo pasa al store.
        Alpine.data('lvtExtras', () => ({
            draft: {},
            err: '',
            init() { this.draft = this.blank(); },
            blank() {
                var st = Alpine.store('booking');
                var d = {};
                st.catalog.forEach(function (e) {
                    var cur = st.extras[e.id];
                    d[e.id] = cur ? Object.assign({}, cur) : {
                        selected: false,
                        direction: (e.directions && e.directions[0]) ? e.directions[0].value : '',
                        date: st.date || '',
                        time: '',
                        qty: 1,
                        note: ''
                    };
                });
                return d;
            },
            openDlg() {
                this.draft = this.blank();
                this.err = '';
                this.$refs.dlg.showModal();
            },
            closeDlg() { this.$refs.dlg.close(); },
            qtyStep(e, delta) {
                var st = Alpine.store('booking'), x = this.draft[e.id];
                x.qty = Math.max(1, Math.min(st.extraQty(e, x) + delta, Math.max(1, st.pax())));
            },
            draftTotal() {
                var st = Alpine.store('booking'), d = this.draft;
                return st.catalog.reduce(function (a, e) { return a + ((d[e.id] && d[e.id].selected) ? st.extraCost(e, d[e.id]) : 0); }, 0);
            },
            save() {
                var st = Alpine.store('booking'), d = this.draft, ok = true;
                st.catalog.forEach(function (e) {
                    var x = d[e.id];
                    if (x && x.selected && e.requires_transfer && (!x.date || !x.time || !x.direction)) ok = false;
                    if (x && x.selected && e.requires_note && !String(x.note || '').trim()) ok = false;
                    if (x && x.selected && e.per_item) x.qty = st.extraQty(e, x);
                });
                if (!ok) { this.err = @json(__('ficha_final.extras.incomplete')); return; }
                var next = {};
                st.catalog.forEach(function (e) { if (d[e.id] && d[e.id].selected) next[e.id] = Object.assign({}, d[e.id]); });
                st.extras = next;
                this.err = '';
                this.closeDlg();
            }
        }));
    });
</script>
@endpush

@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.js" crossorigin="anonymous" referrerpolicy="no-referrer" defer></script>
@php
    $fpLocale = match(app()->getLocale()) { 'pt' => 'pt', 'en' => 'en', default => 'es' };
@endphp
@if($fpLocale !== 'en')
<script src="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/l10n/{{ $fpLocale }}.min.js" crossorigin="anonymous" referrerpolicy="no-referrer" defer></script>
@endif
<script>
(function () {
    function initFlatpickr() {
        if (typeof flatpickr === 'undefined') {
            setTimeout(initFlatpickr, 80);
            return;
        }

        var MSG = {
            notice:  @json($bookingNotice),
            early:   @json(__('ui.date_unavailable_early')),
            blocked: @json(__('ui.date_unavailable_blocked')),
            first:   @json(__('ui.date_first_available'))
        };

        var blockedDates    = window.LVT_BLOCKED_DATES    || [];
        var blockedWeekdays = window.LVT_BLOCKED_WEEKDAYS || [];
        var minDate = window.LVT_MIN_DATE || null;

        @if($fpLocale !== 'en')
        var locale = flatpickr.l10ns['{{ $fpLocale }}'] || flatpickr.l10ns.default;
        @else
        var locale = flatpickr.l10ns.default;
        @endif

        function syncTravelDate(dateStr) {
            if (!dateStr) return;
            if (typeof Alpine !== 'undefined' && Alpine.store('booking')) {
                Alpine.store('booking').date = dateStr;
            }
            document.querySelectorAll('input[name="travel_date"]').forEach(function (h) {
                h.value = dateStr;
            });
        }

        var config = {
            minDate:    minDate,
            dateFormat: 'Y-m-d',
            altInput:   true,
            altFormat:  @json(__('ficha.date_alt_format')),
            // "date has-date": mismo campo que el diseño (altura 44px, 16px, icono de calendario a la derecha).
            altInputClass: 'date has-date lvt-date-input',
            locale:     locale,
            disableMobile: true,
            disable: [
                ...blockedDates,
                function (date) { return blockedWeekdays.includes(date.getDay()); }
            ],
            onChange: function (selectedDates, dateStr) { syncTravelDate(dateStr); },
            onValueUpdate: function (selectedDates, dateStr, fp) { lowerAlt(fp); },
            onReady: function (selectedDates, dateStr, fp) {
                var orig = fp.input, alt = fp.altInput;
                if (alt) {
                    alt.id = orig.id; orig.removeAttribute('id');
                    var desc = orig.getAttribute('aria-describedby');
                    if (desc) alt.setAttribute('aria-describedby', desc);
                    alt.setAttribute('data-booking-date-alt', '');
                    alt.setAttribute('autocomplete', 'off');
                    alt._flatpickr = fp;
                }
                lowerAlt(fp);
                buildCalendarFooter(fp);
            }
        };

        function isBlocked(date) {
            var y = date.getFullYear(), m = String(date.getMonth() + 1).padStart(2, '0'), d = String(date.getDate()).padStart(2, '0');
            return blockedDates.includes(y + '-' + m + '-' + d) || blockedWeekdays.includes(date.getDay());
        }

        function lowerAlt(fp) {
            if (fp && fp.altInput && /^(es|pt)/.test(document.documentElement.lang || '')) {
                fp.altInput.value = fp.altInput.value.toLocaleLowerCase(document.documentElement.lang);
            }
        }

        function parseYmd(str) {
            var p = String(str).split('-');
            return new Date(+p[0], +p[1] - 1, +p[2]);
        }

        function firstAvailable() {
            var d = minDate ? parseYmd(minDate) : new Date();
            for (var i = 0; i < 400 && isBlocked(d); i++) d.setDate(d.getDate() + 1);
            return d;
        }

        function buildCalendarFooter(fp) {
            var foot = document.createElement('div');
            foot.className = 'lvt-fp-foot';
            var notice = document.createElement('p');
            notice.className = 'lvt-fp-foot__notice';
            notice.textContent = MSG.notice;
            var warn = document.createElement('p');
            warn.className = 'lvt-fp-foot__warn';
            warn.setAttribute('role', 'status');
            warn.setAttribute('aria-live', 'polite');
            warn.hidden = true;
            foot.appendChild(warn);
            foot.appendChild(notice);
            fp.calendarContainer.appendChild(foot);

            fp.calendarContainer.addEventListener('click', function (e) {
                var day = e.target.closest ? e.target.closest('.flatpickr-day.flatpickr-disabled') : null;
                if (!day || !day.dateObj) { warn.hidden = true; return; }
                var first = flatpickr.formatDate(firstAvailable(), 'l j F', locale);
                var early = minDate && day.dateObj < parseYmd(minDate);
                warn.textContent = (early ? MSG.early : MSG.blocked) + ' ' + MSG.first.replace(':date', first);
                warn.hidden = false;
            }, true);
        }

        document.querySelectorAll('[data-booking-date]').forEach(function (el) {
            var initialDate = (typeof Alpine !== 'undefined') ? Alpine.store('booking').date : el.value;
            if (initialDate) { config.defaultDate = initialDate; } else { delete config.defaultDate; }
            var fpi = flatpickr(el, config); fpi = Array.isArray(fpi) ? fpi[0] : fpi;
            // B3: en escritorio el calendario mide lo mismo que el campo de fecha
            fpi.config.onOpen.push(function () {
                var f = fpi.altInput || fpi.input, c = fpi.calendarContainer;
                if (!f || !c) return;
                if (window.innerWidth >= 768) { c.classList.add('lvt-fp-fit'); c.style.width = Math.round(f.getBoundingClientRect().width) + 'px'; }
                else { c.classList.remove('lvt-fp-fit'); c.style.width = ''; }
            });
        });
    }

    function lvtMsg(box, flag, text, afterEl) {
        if (!box) return;
        var old = box.querySelector('[' + flag + ']');
        if (old) { old.textContent = text; return; }
        var msg = document.createElement('p');
        msg.setAttribute(flag, '');
        msg.setAttribute('role', 'alert');
        msg.className = 'fi-error';
        msg.textContent = text;
        if (afterEl && afterEl.parentNode === box) { afterEl.insertAdjacentElement('afterend', msg); }
        else { box.appendChild(msg); }
    }

    function lvtCsrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.getAttribute('content') : '';
    }

    function guardEmptyDate() {
        var form = document.getElementById('form-reservar');
        if (!form) return;
        var I18N = window.LVT_FICHA || {};
        var btn = document.getElementById('fi-add');
        var errBox = document.getElementById('fi-book-error');

        function showBookError(text) {
            if (!errBox) return;
            errBox.textContent = text;
            errBox.hidden = !text;
        }

        form.addEventListener('submit', function (e) {
            var store = (typeof Alpine !== 'undefined' && Alpine.store) ? Alpine.store('booking') : null;
            var chosen = store ? store.date : '';

            // 1) fecha
            if (!chosen) {
                e.preventDefault();
                var visible = [...document.querySelectorAll('[data-booking-date], [data-booking-date-alt]')]
                    .find(function (el) { return el.offsetParent !== null; });
                if (!visible) return;
                visible.scrollIntoView({ block: 'center', behavior: 'smooth' });
                var box = visible.closest('[data-date-field]') || visible.parentElement;
                lvtMsg(box, 'data-date-required', @json(__('cart.validation.date_required')), box.querySelector('label'));
                if (visible._flatpickr) { visible._flatpickr.open(); }
                return;
            }

            // 2) horario
            var needSlot = store && store.slotsAll().length > 1 && !store.slot;
            if (needSlot) {
                e.preventDefault();
                var picker = document.querySelector('[data-slot-picker]');
                if (picker) {
                    picker.scrollIntoView({ block: 'center', behavior: 'smooth' });
                    lvtMsg(picker, 'data-slot-required', I18N.slot_required || '', picker.querySelector('[role="group"]'));
                    var first = picker.querySelector('button:not(:disabled)');
                    if (first) { first.focus({ preventScroll: true }); }
                }
                return;
            }

            // 3) enviar por fetch (sin recargar); el servidor valida igual que siempre.
            if (!window.fetch || !window.FormData) return;
            e.preventDefault();
            showBookError('');
            window.__lvtCartOpener = e.submitter || btn || document.activeElement;
            var label = btn ? btn.querySelector('.fi-cta__label') : null;
            var labelText = label ? label.textContent : '';
            if (btn) { btn.disabled = true; if (label) { label.textContent = I18N.adding || labelText; } }

            fetch(form.action, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': lvtCsrf() },
                body: new FormData(form),
                credentials: 'same-origin'
            }).then(function (res) {
                return res.json().catch(function () { return null; }).then(function (data) { return { res: res, data: data }; });
            }).then(function (r) {
                if (btn) { btn.disabled = false; if (label) { label.textContent = labelText; } }
                if (r.res.ok && r.data && r.data.success) {
                    if (typeof window.lvtTrack === 'function' && window.__lvtTourItem) {
                        var qty = store ? store.pax() || 1 : 1;
                        window.lvtTrack('add_to_cart', {
                            currency: 'USD',
                            value: store ? store.total() : window.__lvtTourItem.price * qty,
                            items: [Object.assign({}, window.__lvtTourItem, { quantity: qty })]
                        }, { fb: 'AddToCart' });
                    }
                    // Directo al checkout (pedido del cliente 8-dic): sin cajón intermedio.
                    if (btn) { btn.disabled = true; if (label) { label.textContent = I18N.adding || labelText; } }
                    window.location.href = (r.data.cart && r.data.cart.cart_url) || @json(route('cart.index', ['locale' => $locale]));
                    return;
                }
                if (r.res.status === 422) {
                    var msgs = [];
                    if (r.data && r.data.errors) { Object.keys(r.data.errors).forEach(function (k) { msgs = msgs.concat(r.data.errors[k]); }); }
                    else if (r.data && r.data.message) { msgs.push(r.data.message); }
                    showBookError(msgs.join(' ') || I18N.add_error);
                    return;
                }
                form.submit();
            }).catch(function () {
                if (btn) { btn.disabled = false; if (label) { label.textContent = labelText; } }
                form.submit();
            });
        });

        document.addEventListener('change', function (e) {
            if (e.target.hasAttribute && e.target.hasAttribute('data-booking-date')) {
                document.querySelectorAll('[data-date-required]').forEach(function (n) { n.remove(); });
                showBookError('');
            }
        });
        document.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('[data-slot-picker] button')) {
                document.querySelectorAll('[data-slot-required]').forEach(function (n) { n.remove(); });
            }
        });
    }

    function revealServerDateError() {
        var err = [...document.querySelectorAll('[data-date-server-error]')]
            .find(function (n) { return n.offsetParent !== null; });
        if (!err) return;
        err.style.scrollMarginTop = '80px';
        err.scrollIntoView({ block: 'center', behavior: 'instant' });
    }

    document.addEventListener('DOMContentLoaded', function () {
        guardEmptyDate();
        revealServerDateError();
        if (typeof Alpine !== 'undefined') { initFlatpickr(); }
        else { document.addEventListener('alpine:init', initFlatpickr); }
    });
}());
</script>
@endpush

@if ($showPickup)
@push('scripts')
{{-- Zonas de recogida (opcional: Ajustes). Solo lat/lng/radio/tipo salen al navegador. --}}
<script>
    window.LVT_PICKUP_ZONES = @json($pickupZones);
</script>
<script>
(function () {
    function renderPickupMaps() {
        var zones = window.LVT_PICKUP_ZONES || [];
        var el = document.getElementById('fi-pickup-map');
        if (!el) return;
        var map = new google.maps.Map(el, { center: { lat: -12.09, lng: -77.03 }, zoom: 12 });
        var bounds = new google.maps.LatLngBounds();
        var any = false;
        zones.forEach(function (zone) {
            var center = { lat: zone.lat, lng: zone.lng };
            any = true;
            bounds.extend(center);
            new google.maps.Marker({ position: center, map: map, title: zone.label || '' });
            new google.maps.Circle({ map: map, center: center, radius: (zone.radius_km || 2) * 1000, strokeColor: '#d96b33', strokeOpacity: 0.8, strokeWeight: 1.5, fillColor: '#d96b33', fillOpacity: 0.12 });
        });
        if (any) map.fitBounds(bounds);
    }
    window.__lvtPickupMapsReady = renderPickupMaps;
    if (window.google && window.google.maps) { renderPickupMaps(); return; }
    if (!document.getElementById('lvt-gmaps-sdk')) {
        var s = document.createElement('script');
        s.id = 'lvt-gmaps-sdk';
        s.src = 'https://maps.googleapis.com/maps/api/js?key={{ $pickupMapsKey }}&loading=async&callback=__lvtPickupMapsReady';
        s.async = true; s.defer = true;
        document.head.appendChild(s);
    } else {
        document.getElementById('lvt-gmaps-sdk').addEventListener('load', renderPickupMaps);
    }
}());
</script>
@endpush
@endif

@push('scripts')
{{-- Textos para JS, cajón del carrito y analítica (view_item; add_to_cart se dispara al añadir por fetch). --}}
<script>
    window.LVT_FICHA = {
        slot_required: @json(__('ficha.slot_required')),
        add_error: @json(__('ficha.add_error')),
        adding: @json(__('ficha.adding'))
    };
    window.__lvtTourItem = {
        item_id: @json((string) $tour->id),
        item_name: @json($titleDisplay),
        price: {{ (float) $tour->price }},
        quantity: 1
    };

    document.addEventListener('alpine:init', function () {
        Alpine.data('lvtCartDrawer', function () {
            var URLS = {
                summary: @json(route('cart.summary', ['locale' => $locale])),
                update: @json(route('cart.update', ['locale' => $locale, 'rowId' => '__ROW__'])),
                clear: @json(route('cart.clear', ['locale' => $locale])),
                cart: @json(route('cart.index', ['locale' => $locale]))
            };
            var TXT = {
                travelers: @json(__('ficha.cart_travelers')),
                adults_children: @json(__('ficha_final.cart.adults_children')),
                no_date: @json(__('ficha.cart_no_date')),
                change_slot: @json(__('ficha.cart_slot_change')),
                error: @json(__('ficha.cart_error'))
            };
            function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }

            return {
                open: false,
                confirming: false,
                err: '',
                opener: null,
                cart: { items: [], total: 0, count: 0, cart_url: URLS.cart },
                i18n: TXT,
                init: function () {
                    var self = this;
                    var hb = document.querySelector('.site-header__cart-btn');
                    if (hb) {
                        hb.addEventListener('click', function (e) {
                            if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
                            e.preventDefault();
                            self.opener = hb;
                            self.load();
                        });
                    }
                    document.addEventListener('keydown', function (e) {
                        if (!self.open || e.key !== 'Tab') return;
                        var f = self.$refs.panel.querySelectorAll('button:not(:disabled), a[href], select');
                        if (!f.length) return;
                        var first = f[0], last = f[f.length - 1];
                        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                    });
                },
                money: function (n) { return 'US$' + (Number(n) || 0).toFixed(2); },
                paxText: function (row) {
                    if (Number(row.children) > 0) {
                        return TXT.adults_children.replace(':adults', row.adults).replace(':children', row.children);
                    }
                    return TXT.travelers.replace(':count', row.quantity);
                },
                extraDetail: function (x) {
                    var d = x.details || {};
                    var per = (x.unit === 'per_item' && Number(x.quantity) > 0 && Number(x.unit_price) > 0)
                        ? (x.quantity + ' × US$' + Number(x.unit_price).toFixed(2)) : '';
                    return [per, d.direction_label, d.date, d.time, d.note ? ((d.note_label ? d.note_label + ': ' : '') + d.note) : ''].filter(Boolean).join(' · ');
                },
                show: function (cart) {
                    if (cart) this.cart = cart;
                    var ae = document.activeElement;
                    var pick = this.opener || window.__lvtCartOpener || ((ae && ae !== document.body) ? ae : null) || document.getElementById('fi-add');
                    window.__lvtCartOpener = null;
                    this.opener = pick;
                    this.err = ''; this.confirming = false;
                    this.open = true; document.documentElement.classList.add('fi-modal');
                    var sbw = window.innerWidth - document.documentElement.clientWidth; document.body.style.overflow = 'hidden'; if (sbw > 0) { document.body.style.paddingRight = sbw + 'px'; document.documentElement.style.setProperty('--lvt-sbw', sbw + 'px'); }
                    var self = this;
                    this.$nextTick(function () { if (self.$refs.closeBtn) self.$refs.closeBtn.focus(); });
                },
                close: function () {
                    this.open = false; document.documentElement.classList.remove('fi-modal');
                    document.body.style.overflow = ''; document.body.style.paddingRight = ''; document.documentElement.style.removeProperty('--lvt-sbw');
                    var op = this.opener;
                    if (!op || !op.isConnected || op.offsetParent === null) { op = document.getElementById('fi-add') || document.querySelector('.site-header__cart-btn'); }
                    if (op && op.focus) { op.focus(); }
                    this.opener = null; this.confirming = false;
                },
                load: function () {
                    var self = this;
                    fetch(URLS.summary, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) { self.show(d.cart); })
                        .catch(function () { window.location.href = URLS.cart; });
                },
                send: function (method, url, body) {
                    var self = this;
                    self.err = '';
                    var headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' };
                    if (body) headers['Content-Type'] = 'application/json';
                    return fetch(url, { method: method, headers: headers, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' })
                        .then(function (r) { return r.json().catch(function () { return null; }).then(function (d) { return { ok: r.ok, data: d }; }); })
                        .then(function (r) {
                            if (!r.ok || !r.data || r.data.success === false) {
                                var m = r.data && r.data.errors ? [].concat.apply([], Object.keys(r.data.errors).map(function (k) { return r.data.errors[k]; })).join(' ') : (r.data && r.data.message);
                                self.err = m || TXT.error;
                                return null;
                            }
                            return r.data;
                        })
                        .catch(function () { self.err = TXT.error; return null; });
                },
                changeSlot: function (row, value) {
                    var self = this;
                    this.send('PATCH', URLS.update.replace('__ROW__', encodeURIComponent(row.row_id)), {
                        adults: row.adults, children: row.children, departure_slot: value
                    }).then(function (d) {
                        if (d && d.cart) { self.cart = d.cart; }
                        else { self.cart = Object.assign({}, self.cart, { items: self.cart.items.slice() }); }
                    });
                },
                askClear: function () {
                    var self = this;
                    this.confirming = true;
                    setTimeout(function () { var b = self.$root.querySelector('[data-cancel-clear]'); if (b) b.focus(); }, 30);
                },
                cancelClear: function () {
                    var self = this;
                    this.confirming = false;
                    this.$nextTick(function () { var b = self.$root.querySelector('[data-clear-btn]'); if (b) b.focus(); });
                },
                clearCart: function () {
                    var self = this;
                    this.confirming = false;
                    this.send('DELETE', URLS.clear).then(function (d) {
                        if (d) {
                            self.cart = { items: [], total: 0, count: 0, cart_url: URLS.cart };
                            var counter = document.querySelector('.site-header__badge');
                            if (counter) counter.textContent = '0';
                            self.$nextTick(function () { if (self.$refs.closeBtn) self.$refs.closeBtn.focus(); });
                        }
                    });
                }
            };
        });
    });

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof window.lvtTrack === 'function') {
            window.lvtTrack('view_item', {
                currency: 'USD',
                value: window.__lvtTourItem.price,
                items: [window.__lvtTourItem]
            }, { fb: 'ViewContent' });
        }
    });
</script>
@endpush

@push('scripts')
{{-- Interacciones de la ficha final (JS plano): galería/lightbox, "Leer más", itinerario completo, filtros de reseñas, barra móvil. --}}
<script>
(function () {
    function $(id) { return document.getElementById(id); }

    document.addEventListener('DOMContentLoaded', function () {
        // ── Galería: la foto grande cambia con las miniaturas; "Ver las N fotos" abre la ventana ──
        var photos = (window.__lvtGallery || []).map(function (src, i) { return { src: src, alt: (window.__lvtAlts || [])[i] || '' }; });
        var heroImg = $('mainPhoto'), heroSrc0 = heroImg ? heroImg.getAttribute('src') : '', heroSet0 = heroImg ? heroImg.getAttribute('srcset') : null;
        var cur = 0;
        var modal = $('photoModal');
        var counterTpl = @json(__('ficha_final.photo_counter'));
        function fmtCounter(n) { return counterTpl.replace(':current', n + 1).replace(':total', photos.length); }
        function show(n) {
            if (!photos.length) return;
            cur = (n + photos.length) % photos.length;
            if (heroImg) {
                if (cur === 0) { heroImg.src = heroSrc0; if (heroSet0) heroImg.setAttribute('srcset', heroSet0); }
                else { heroImg.removeAttribute('srcset'); heroImg.src = photos[cur].src; }
                heroImg.alt = photos[cur].alt;
            }
            var cnt = $('photoCount'); if (cnt) cnt.textContent = fmtCounter(cur);
            document.querySelectorAll('.fx [data-image]').forEach(function (b) { b.classList.toggle('active', Number(b.dataset.image) === cur); });
        }
        function fillModal() {
            var big = $('largePhoto'); if (!big || !photos.length) return;
            big.src = photos[cur].src; big.alt = photos[cur].alt;
            var cap = $('photoCaption'); if (cap) cap.textContent = fmtCounter(cur) + (photos[cur].alt ? ' · ' + photos[cur].alt : '');
        }
        function step(d) { show(cur + d); fillModal(); }
        document.querySelectorAll('.fx [data-image]').forEach(function (b) { b.addEventListener('click', function () { show(Number(b.dataset.image)); }); });
        var hero = $('heroPhoto');
        if (hero && modal) {
            hero.addEventListener('click', function () { modal.showModal(); fillModal(); });
            $('photoClose').addEventListener('click', function () { modal.close(); });
            modal.addEventListener('click', function (e) { if (e.target === modal) modal.close(); });
            var pv = $('photoPrev'), nx = $('photoNext');
            if (pv) pv.addEventListener('click', function () { step(-1); });
            if (nx) nx.addEventListener('click', function () { step(1); });
            modal.addEventListener('keydown', function (e) {
                var d = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
                if (d) { e.preventDefault(); step(d); }
            });
        }

        // ── "Leer más" por parada ──
        var tr = { more: @json(__('ficha_final.itinerary.read_more')), less: @json(__('ficha_final.itinerary.read_less')) };
        document.querySelectorAll('.fx .timeline button.stop-reading').forEach(function (button) {
            var detail = $(button.getAttribute('aria-controls'));
            var label = button.querySelector('.stop-reading-text');
            if (!detail) return;
            button.addEventListener('click', function () {
                var expanded = detail.hidden;
                detail.hidden = !expanded;
                button.setAttribute('aria-expanded', String(expanded));
                label.textContent = expanded ? tr.less : tr.more;
                if (!expanded && button.getBoundingClientRect().top < 0) button.scrollIntoView({ block: 'nearest' });
            });
        });

        // ── Ver itinerario completo ──
        var moreBtn = $('moreStops');
        if (moreBtn) {
            var labels = { full: @json(__('ficha_final.itinerary.full')), less: @json(__('ficha_final.itinerary.less')) };
            moreBtn.addEventListener('click', function () {
                var expand = moreBtn.getAttribute('aria-expanded') === 'false';
                document.querySelectorAll('.fx [data-extra-stop]').forEach(function (s) { s.hidden = !expand; });
                moreBtn.setAttribute('aria-expanded', String(expand));
                moreBtn.textContent = expand ? labels.less : labels.full;
                if (!expand && moreBtn.getBoundingClientRect().top < 0) moreBtn.scrollIntoView({ block: 'center' });
            });
        }

        // ── Leer la descripción completa: muestra solo la continuación; el botón queda al final ──
        var sumBtn = $('summaryMore');
        if (sumBtn) {
            sumBtn.addEventListener('click', function () {
                var rest = $('summaryRest');
                var expand = sumBtn.getAttribute('aria-expanded') === 'false';
                rest.hidden = !expand;
                sumBtn.setAttribute('aria-expanded', String(expand));
                sumBtn.textContent = expand ? sumBtn.dataset.less : sumBtn.dataset.more;
                if (!expand && sumBtn.getBoundingClientRect().top < 0) sumBtn.scrollIntoView({ block: 'center' });
            });
        }

        // ── Reseñas: filtros + foto ampliada ──
        var filters = document.querySelectorAll('.fx [data-ref-filter]');
        var cards = Array.prototype.slice.call(document.querySelectorAll('.fx [data-review-tags]'));
        var emptyMsg = $('refReviewEmpty');
        filters.forEach(function (button) {
            button.addEventListener('click', function () {
                var f = button.dataset.refFilter;
                cards.forEach(function (c) { c.hidden = f !== '*' && c.dataset.reviewTags.split('|').indexOf(f) === -1; });
                if (emptyMsg) emptyMsg.hidden = cards.some(function (c) { return !c.hidden; });
                filters.forEach(function (i) { i.setAttribute('aria-pressed', String(i === button)); });
            });
        });
        var rd = $('refPhotoDialog');
        if (rd) {
            rd.querySelector('button').addEventListener('click', function () { rd.close(); });
            rd.addEventListener('click', function (e) { if (e.target === rd) rd.close(); });
            document.querySelectorAll('.fx [data-ref-photo]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var ph = button.querySelector('img'), pr = rd.querySelector('img');
                    pr.src = button.dataset.full || ph.src; pr.alt = ph.alt;
                    rd.showModal();
                });
            });
        }

        // ── Barra fija móvil: "Ver fechas" lleva a la tarjeta de reserva y se oculta cuando ya está a la vista ──
        var bar = document.querySelector('.fx .sticky'), target = $('reserva');
        if (bar && target) {
            var mq = window.matchMedia('(max-width: 740px)');
            document.documentElement.classList.add('has-resbar');
            var syncH = function (on) {
                document.documentElement.style.setProperty('--sticky-bar-h', (on && mq.matches) ? bar.offsetHeight + 'px' : '0px');
            };
            var setOn = function (on) { bar.classList.toggle('is-off', !on); bar.setAttribute('aria-hidden', on ? 'false' : 'true'); syncH(on); };
            setOn(true);
            if ('IntersectionObserver' in window) {
                new IntersectionObserver(function (entries) {
                    var e = entries[0];
                    setOn(!(e.intersectionRect.height > window.innerHeight * 0.45));
                }, { threshold: [0, 0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9, 1] }).observe(target);
            }
            mq.addEventListener('change', function () { syncH(!bar.classList.contains('is-off')); });
            $('stickyCTA').addEventListener('click', function () {
                var header = document.querySelector('.site-header');
                var hh = header && getComputedStyle(header).position !== 'static' ? header.offsetHeight : 0;
                var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                window.scrollTo({ top: target.getBoundingClientRect().top + window.scrollY - hh - 8, behavior: reduce ? 'auto' : 'smooth' });
                setTimeout(function () { var d = target.querySelector('[data-booking-date-alt], [data-booking-date]:not([type=hidden])'); if (d) d.focus({ preventScroll: true }); }, reduce ? 0 : 600);
            });
        }
    });
}());
</script>
@endpush

@section('content')
@php
    // ── Variables de la ficha final ($f = contrato de datos App\Support\TourFichaData) ──
    $ico = [
        'pin'     => '<path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/>',
        'ticket'  => '<path d="M4 6h16v4a2 2 0 0 0 0 4v4H4v-4a2 2 0 0 0 0-4Z"/><path d="M13 7v2m0 2v2m0 2v2"/>',
        'clock'   => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7v5l3 2"/>',
        'route'   => '<circle cx="5" cy="6" r="2"/><circle cx="19" cy="18" r="2"/><path d="M7 6h9a3 3 0 0 1 0 6H8a3 3 0 0 0 0 6h9"/>',
        'help'    => '<circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.5a2.5 2.5 0 1 1 3.4 2.3c-.7.3-1 .8-1 1.5M12 16.5v.01"/>',
    ];
    $quickIcon = ['recojo' => 'pin', 'incluye' => 'ticket', 'reserva' => 'clock', 'itinerario' => 'route', 'preguntas' => 'help'];
    $quick     = array_values($f['quick_access'] ?? []);
    $diff      = $f['difficulty'] ?? null;
    $stops     = array_values($f['itinerary'] ?? []);
    $pk        = $f['pickup'] ?? null;
    $incs      = array_values($f['includes'] ?? []);
    $excs      = array_values($f['excludes'] ?? []);
    $faqs      = array_values($f['faqs'] ?? []);
    $rv        = $f['reviews'] ?? ['total' => 0, 'items' => [], 'filters' => []];
    $waUrl     = $f['whatsapp_url'] ?? null;
    $cancel    = $f['cancellation'] ?? ['free' => false, 'policy_url' => null];
    $extrasCat = $fichaExtras;
    $regionName = $tour->region ? ($tour->region->{'name_' . $locale} ?: $tour->region->name_es) : null;
    $regionSlug = $tour->region?->slug;
    $catUrl = in_array($regionSlug, ['lima', 'ica', 'cusco'], true)
        ? route('tours.category', ['locale' => $locale, 'categoria' => $regionSlug])
        : route('tours.index', ['locale' => $locale]);
    // Línea bajo el precio: primeros ítems de "Incluye" mientras quepan en una línea.
    $incParts = [];
    foreach ($incs as $ii) {
        // La línea ya antepone "Incluye:"; si el ítem del admin empieza igual ("Incluye guía…"), se quita el prefijo.
        $ii = trim((string) preg_replace('/^\s*(?:incluye|includes?|inclui)\s*[:\-–]?\s+/iu', '', (string) $ii));
        if ($ii === '') { continue; }
        if ($incParts && mb_strlen(implode(', ', array_merge($incParts, [$ii])), 'UTF-8') > 56) { break; }
        $incParts[] = $ii;
    }
    $incLine = $incParts ? \Illuminate\Support\Str::limit(implode(', ', $incParts), 60) : '';
    $dailyOk = empty($blockedWeekdays ?? []);

    // H1: las dos últimas palabras no se parten (evita una palabra huérfana en la última línea).
    $tWords = preg_split('/\s+/u', trim($titleDisplay));
    $tTail = ''; $tHead = $titleDisplay;
    if (count($tWords) >= 3) {
        $last2 = implode(' ', array_slice($tWords, -2));
        if (mb_strlen($last2, 'UTF-8') <= 24) { $tTail = $last2; $tHead = implode(' ', array_slice($tWords, 0, -2)); }
    }

    $nPhotos = count($galleryUrls);
    $galleryMods = $nPhotos <= 1 ? ' gallery--solo' : ($nPhotos === 2 ? ' gallery--duo' : '');

    // Texto enriquecido SEGURO del admin: se escapa todo y solo se aplican **negritas** y el enlace de WhatsApp (App\Support\RichText).
    $rich   = fn (?string $text, bool $wa = true) => \App\Support\RichText::html($text, $waUrl ?? null, $wa);
    $linkWa = fn (string $text, ?string $url) => \App\Support\RichText::html($text, $url);
    // Subtítulo de "Más experiencias": texto propio del idioma (Ajustes) o el estándar de la traducción.
    $relSubtitle = trim((string) \App\Models\Setting::get('related_tours_subtitle_' . $locale)) ?: __('ficha_final.related.subtitle');
    $starLabel = fn (int $n) => $n === 1 ? __('ficha_final.reviews.star_1') : __('ficha_final.reviews.stars_n', ['n' => $n]);
    $reviewCountLabel = $reviewsCount === 1 ? __('ficha_final.rating_link') : __('ficha_final.rating_link_plural');
@endphp
<script>
    window.__lvtGallery = {!! json_encode($galleryUrls, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!};
    window.__lvtAlts    = {!! json_encode($galleryAlts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!};
</script>

<div class="fx" x-data>
<div class="fx-main">

    {{-- Migas --}}
    <nav class="crumb" aria-label="Breadcrumb">
        <a href="{{ route('home', ['locale' => $locale]) }}">{{ __('ui.home') }}</a>
        <span aria-hidden="true">›</span>
        @if ($regionName)
            <a href="{{ $catUrl }}">{{ __('ficha_final.crumb_region', ['region' => $regionName]) }}</a>
        @else
            <a href="{{ $catUrl }}">Tours</a>
        @endif
        <span aria-hidden="true">›</span>
        <span aria-current="page">{{ \Illuminate\Support\Str::limit($titleDisplay, 55) }}</span>
    </nav>

    <div class="tour-top"><h1 class="tour-heading">{{ $tHead }}@if ($tTail !== '') <span>{{ $tTail }}</span>@endif</h1></div>

    <div class="hero-layout">
        <div class="visual-left">

            {{-- Galería: foto principal + 2 miniaturas --}}
            <div class="gallery{{ $galleryMods }}" role="group" aria-label="{{ __('ficha.photos_aria') }}">
                <button type="button" class="hero-photo" id="heroPhoto" aria-haspopup="dialog" aria-label="{{ $nPhotos > 1 ? __('ficha_final.open_gallery', ['n' => $nPhotos]) : __('ficha.open_photo') }}">
                    <img id="mainPhoto" src="{{ $heroSrc }}"
                         @if ($heroSrcset) srcset="{{ $heroSrcset }}" @endif
                         sizes="{{ $heroSizes }}"
                         alt="{{ $photoAlt(0) }}"
                         width="900" height="600"
                         loading="eager" fetchpriority="high" decoding="async"
                         onerror="this.onerror=null;this.removeAttribute('srcset');this.src='{{ asset('assets/banners/banner-hero.jpg') }}'">
                    @if ($nPhotos > 1)<span class="photo-counter" id="photoCount" aria-hidden="true">{{ __('ficha_final.photo_counter', ['current' => 1, 'total' => $nPhotos]) }}</span>@endif
                    <span class="photo-zoom">{{ $nPhotos > 1 ? __('ficha_final.view_n_photos', ['n' => $nPhotos]) : __('ficha_final.view_one_photo') }} ⤢</span>
                </button>
                @foreach ($minis as $mi => $m)
                <button type="button" class="mini-photo" data-image="{{ $mi }}" aria-label="{{ __('ficha.view_photo_n', ['n' => $mi + 1]) }}">
                    <img src="{{ $m['src'] }}" @if ($m['srcset']) srcset="{{ $m['srcset'] }}" sizes="{{ $m['sizes'] }}" @endif alt="{{ $photoAlt($mi) }}" width="320" height="300" loading="lazy" decoding="async">
                </button>
                @endforeach
            </div>

            @if ($tourRating !== null || count($quick) > 0)
            <div class="gallery-info">
                @if ($tourRating !== null)
                <a class="review-link rating-strip" href="#resenas">
                    <span class="stars" role="img" aria-label="{{ __('ficha.rating_stars', ['rating' => $ratingText]) }}">{{ $starsGlyph($starsFilled) }}</span><b>{{ $ratingText }}</b><span class="review-count">{{ $reviewsCount }} {{ $reviewCountLabel }}</span><span class="review-arrow" aria-hidden="true">→</span>
                </a>
                @endif
                @if (count($quick) > 0)
                <div class="tour-facts" aria-label="{{ __('ficha_final.quick_aria') }}" style="grid-template-columns:repeat({{ count($quick) }},minmax(0,1fr))">
                    @foreach ($quick as $qa)
                    <a href="{{ $qa['anchor'] }}"><strong><svg class="tour-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{!! $ico[$quickIcon[$qa['target']] ?? 'clock'] !!}</svg>{{ $qa['label'] }}</strong>@if (! empty($qa['detail']))<small>{{ $qa['detail'] }} ↘</small>@endif</a>
                    @endforeach
                </div>
                @endif
            </div>
            @endif

            {{-- ¿Por qué reservar este tour? --}}
            @if ($summaryLead !== '' || $summaryFull !== '')
            <section class="summary" aria-labelledby="why">
                <h2 id="why">{{ __('ficha.why_title') }}</h2>
                @if ($summaryLead !== '')<p>{!! $rich($summaryLead) !!}</p>@endif
                @if ($summaryFull !== '')
                <p id="summaryRest" hidden>{!! $rich($summaryFull) !!}</p>
                <button type="button" class="summary-more-btn" id="summaryMore" aria-controls="summaryRest" aria-expanded="false" data-more="{{ __('ficha.read_full') }}" data-less="{{ __('ficha.read_less') }}">{{ __('ficha.read_full') }}</button>
                @endif
                @if (count($stops) > 0 || count($faqs) > 0)
                <nav class="jump-links" aria-label="{{ __('ficha_final.jump_aria') }}">
                    @if (count($stops) > 0)<a href="#itinerario">{{ __('ficha_final.jump_itinerary') }} ↓</a>@endif
                    @if (count($faqs) > 0)<a href="#preguntas">{{ __('ficha_final.jump_faq') }} ↓</a>@endif
                </nav>
                @endif
            </section>
            @endif
        </div>

        {{-- Tarjeta de reserva --}}
        <aside class="book" id="reserva" aria-label="{{ __('ficha.book_title') }}">
            <div class="price-label">{{ __('ficha.price_label') }}</div>
            <div class="price-line">
                <strong>{{ $money($tour->price) }}</strong>
                @if ($hasOffer)
                    <s><span class="sr">{{ __('ui.price_before') }}: </span>{{ $money($tour->price_before) }}</s>
                    <span class="sale">−{{ $discountPct }}%</span>
                @endif
            </div>
            @if ($incLine !== '')<p class="rate-note">{{ __('ficha_final.book.includes_line', ['items' => $incLine]) }}</p>@endif
            @if ($dailyOk)<div class="daily-chip"><span aria-hidden="true">✓</span> {{ __('ficha_final.book.daily') }}</div>@endif

            <div class="booking-fields">
                <label class="label" for="fi-date">{{ __('ficha.date_label') }}</label>
                <div class="booking-date" data-date-field>
                    <input type="date" id="fi-date" class="date has-date"
                           data-booking-date
                           placeholder="{{ __('ficha_final.book.date_placeholder') }}"
                           x-model="$store.booking.date"
                           min="{{ $bookingMinDate }}"
                           required
                           aria-describedby="fi-date-notice">
                    <svg class="booking-date-icon" aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4m8-4v4M3 10h18"/></svg>
                </div>
                <p class="sr" id="fi-date-notice">{{ $bookingNotice }}</p>
                @error('travel_date')
                    <p class="fi-error" role="alert" data-date-server-error>{{ $message }}</p>
                @enderror

                @include('tours.partials.slot-picker', ['idSuffix' => 'd'])

                <div class="label" id="fi-pax-label">{{ __('ficha_final.book.travelers') }}</div>
                <div class="traveler-rows" role="group" aria-labelledby="fi-pax-label">
                    <div>
                        <span id="fi-adults-label">{{ __('ficha_final.book.adults') }}</span>
                        <div class="qty" role="group" aria-labelledby="fi-adults-label">
                            <button type="button" id="minus" @click="$store.booking.adults = Math.max(1, $store.booking.adults - 1)" :disabled="$store.booking.adults <= 1" aria-label="{{ __('ficha_final.book.adult_less') }}">−</button>
                            <output aria-live="polite" x-text="$store.booking.adults">1</output>
                            <button type="button" id="plus" @click="if ($store.booking.pax() < $store.booking.maxPax) $store.booking.adults++" :disabled="$store.booking.pax() >= $store.booking.maxPax" aria-label="{{ __('ficha_final.book.adult_more') }}">+</button>
                        </div>
                    </div>
                    <div>
                        <span id="fi-children-label">{{ __('ficha_final.book.children') }}</span>
                        <div class="qty" role="group" aria-labelledby="fi-children-label">
                            <button type="button" id="childMinus" @click="$store.booking.children = Math.max(0, $store.booking.children - 1)" :disabled="$store.booking.children <= 0" aria-label="{{ __('ficha_final.book.child_less') }}">−</button>
                            <output aria-live="polite" x-text="$store.booking.children">0</output>
                            <button type="button" id="childPlus" @click="if ($store.booking.pax() < $store.booking.maxPax) $store.booking.children++" :disabled="$store.booking.pax() >= $store.booking.maxPax" aria-label="{{ __('ficha_final.book.child_more') }}">+</button>
                        </div>
                    </div>
                </div>
                <p class="booking-foot" x-show="$store.booking.children > 0" x-cloak>
                    {{ __('ficha_final.book.children_note') }}
                    @if ($waUrl)<a href="{{ $waUrl }}" target="_blank" rel="noopener noreferrer">{{ __('ficha_final.book.children_wa') }} ↗</a>@endif
                </p>

                @if (count($extrasCat) > 0)
                <div class="extras-entry" x-data="lvtExtras()">
                    <button type="button" id="openExtras" aria-haspopup="dialog" @click="openDlg()">
                        <span x-text="$store.booking.selectedExtras().length ? @js(__('ficha_final.book.extras_edit', ['n' => '__N__', 'total' => '__T__'])).replace('__N__', $store.booking.selectedExtras().length).replace('__T__', $store.booking.money($store.booking.extrasTotal())) : @js(__('ficha_final.book.extras_open'))">{{ __('ficha_final.book.extras_open') }}</span>
                        <span aria-hidden="true">＋</span>
                    </button>
                    <div id="selectedExtra" x-show="$store.booking.selectedExtras().length" x-cloak><span id="extraSummary" aria-live="polite" x-text="$store.booking.selectedExtras().map(e => e.name).join(' · ')"></span></div>

                    <dialog id="extrasDialog" x-ref="dlg" aria-labelledby="extrasTitle" @click="if ($event.target === $refs.dlg) closeDlg()">
                        <form id="extrasForm" @submit.prevent="save()" novalidate>
                            <header class="extras-header"><h2 id="extrasTitle">{{ __('ficha_final.extras.title', ['tour' => $extrasTourName]) }}</h2><button type="button" id="closeExtras" @click="closeDlg()" aria-label="{{ __('ficha_final.extras.close') }}">×</button></header>
                            <div class="extras-options">
                                @foreach ($extrasCat as $ei => $ex)
                                <label class="extra-option">
                                    <input type="checkbox" id="extra-{{ $ex['id'] }}" name="extra_{{ $ex['id'] }}" x-model="draft[{{ $ex['id'] }}].selected" @if ($ex['requires_transfer']) aria-controls="transfer-{{ $ex['id'] }}" @endif>
                                    <span><b>{{ $ex['name'] }}</b>@if (! empty($ex['description']))<small>{{ $ex['description'] }}</small>@endif @if (! empty($ex['tag']))<span class="extra-chip tone-{{ $ei % 3 }}">{{ $ex['tag'] }}</span>@endif</span>
                                    <strong>{{ $money($ex['price']) }}<small>{{ $ex['per_label'] ?? $ex['unit_label'] }}</small></strong>
                                </label>
                                @if ($ex['requires_transfer'])
                                <div class="extras-card" id="transfer-{{ $ex['id'] }}" x-show="draft[{{ $ex['id'] }}] && draft[{{ $ex['id'] }}].selected" x-cloak>
                                    <label for="tr-dir-{{ $ex['id'] }}">{{ __('ficha_final.extras.direction') }}</label>
                                    <select id="tr-dir-{{ $ex['id'] }}" x-model="draft[{{ $ex['id'] }}].direction">
                                        @foreach ($ex['directions'] as $d)<option value="{{ $d['value'] }}">{{ $d['label'] }}</option>@endforeach
                                    </select>
                                    <div class="transfer-fields">
                                        <div><label for="tr-date-{{ $ex['id'] }}">{{ __('ficha_final.extras.date') }}</label><input id="tr-date-{{ $ex['id'] }}" type="date" min="{{ $bookingMinDate }}" x-model="draft[{{ $ex['id'] }}].date"></div>
                                        <div><label for="tr-time-{{ $ex['id'] }}">{{ __('ficha_final.extras.time') }}</label><input id="tr-time-{{ $ex['id'] }}" type="time" x-model="draft[{{ $ex['id'] }}].time"></div>
                                    </div>
                                </div>
                                @endif
                                @if (! empty($ex['per_item']) || ! empty($ex['requires_note']))
                                <div class="extras-card" id="detail-{{ $ex['id'] }}" x-show="draft[{{ $ex['id'] }}] && draft[{{ $ex['id'] }}].selected" x-cloak>
                                    @if (! empty($ex['per_item']))
                                    <span class="extras-card__label" id="qty-label-{{ $ex['id'] }}">{{ __('ficha_final.extras.qty') }}</span>
                                    <div class="qty" role="group" aria-labelledby="qty-label-{{ $ex['id'] }}">
                                        <button type="button" @click="qtyStep(@js($ex), -1)" :disabled="$store.booking.extraQty(@js($ex), draft[{{ $ex['id'] }}]) <= 1" aria-label="{{ __('ficha_final.extras.qty_less') }}">−</button>
                                        <output aria-live="polite" x-text="$store.booking.extraQty(@js($ex), draft[{{ $ex['id'] }}])">1</output>
                                        <button type="button" @click="qtyStep(@js($ex), 1)" :disabled="$store.booking.extraQty(@js($ex), draft[{{ $ex['id'] }}]) >= Math.max(1, $store.booking.pax())" aria-label="{{ __('ficha_final.extras.qty_more') }}">+</button>
                                    </div>
                                    @endif
                                    @if (! empty($ex['requires_note']))
                                    <label for="note-{{ $ex['id'] }}">{{ $ex['note_label'] ?: $ex['name'] }}</label>
                                    <input id="note-{{ $ex['id'] }}" type="text" maxlength="{{ $ex['note_max'] }}" autocomplete="off" placeholder="{{ __('ficha_final.extras.note_ph') }}" required x-model="draft[{{ $ex['id'] }}].note">
                                    @endif
                                </div>
                                @endif
                                @endforeach
                            </div>
                            <p class="fi-error" role="alert" x-show="err" x-text="err" x-cloak></p>
                            <div class="extras-total" aria-live="polite"><span>{{ __('ficha_final.extras.total') }}</span><strong id="extrasDraftTotal" x-text="$store.booking.money(draftTotal())">US$0.00</strong></div>
                            <button class="main-cta" type="submit" id="saveExtra">{{ __('ficha_final.extras.save') }}</button>
                        </form>
                    </dialog>
                </div>
                @endif

                <div class="payment-summary" aria-live="polite"><span>{{ __('ficha_final.book.total') }}</span><strong id="total" x-text="$store.booking.money($store.booking.total())">US${{ number_format((float) $tour->price, 2, '.', '') }}</strong></div>
                <p class="fi-error" role="alert" id="fi-book-error" hidden></p>
                <button type="submit" form="form-reservar" class="main-cta" id="fi-add" data-ga-cta="reservar" data-ga-location="ficha"><span class="fi-cta__label">{{ __('ficha_final.book.add') }}</span> <span aria-hidden="true">→</span></button>
                @if ($cancel['free'])
                <div class="cancel-note"><strong>✓ {{ __('ficha_final.book.cancel_free') }}</strong><span>{{ __('ficha_final.book.cancel_text') }}@if (! empty($cancel['policy_url'])) <a href="{{ $cancel['policy_url'] }}">{{ __('ficha_final.book.cancel_link') }} ↗</a>@endif</span></div>
                @endif
                @if ($socialProof !== null)
                <p class="booking-foot" data-ga-view="social_proof_view" data-ga-count="{{ $socialProof }}"><span aria-hidden="true">✔</span> <strong>{{ $socialProof }}</strong> {{ __('ui.travelers_booked_week') }}</p>
                @endif
            </div>
        </aside>
    </div>

    {{-- Itinerario | Qué incluye | Recojo y retorno | Reseñas | Preguntas --}}
    <div class="content-grid"><div class="content-left">

        @if (count($stops) > 0)
        <section class="section" id="itinerario" aria-labelledby="fi-itin">
            <h2 class="heading-icon" id="fi-itin"><svg class="tour-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{!! $ico['route'] !!}</svg>{{ __('ficha.itinerary_title') }}</h2>
            <p class="section-sub">{{ __('ficha_final.itinerary.sub') }}</p>
            @if ($diff && ($diff['label'] || $diff['text']))
            <div id="movilidad" class="booking-guidance">
                <div class="difficulty-heading"><strong>{{ __('ficha_final.itinerary.difficulty') }}</strong>@if ($diff['label'])<span class="difficulty-chip" data-level="{{ $diff['level'] }}">{{ $diff['label'] }}</span>@endif</div>
                @if ($diff['text'])<p class="difficulty-description">{{ $diff['text'] }}</p>@endif
            </div>
            @endif
            @foreach ([array_slice($stops, 0, 4), array_slice($stops, 4)] as $gi => $group)
            @if (count($group) > 0)
            <ol class="timeline" @if ($gi === 1) id="extraStops" start="5" hidden data-extra-stop @else id="timeline" @endif>
                @foreach ($group as $st)
                @php
                    $tone = $st['type'] ?: null;
                    $typeText = $st['type_label'] ?: ($tone && $tone !== 'other' ? __('ficha_final.stop_type.' . $tone) : '');
                    $sid = 'stop-detail-' . $st['n'];
                @endphp
                <li class="stop">
                    <span class="stop-num" aria-hidden="true">{{ $st['n'] }}</span>
                    <div>
                        <h3>@if (! empty($st['time']))<span class="stop-time">{{ $st['time'] }}</span> @endif{{ $st['title'] }}</h3>
                        @if ($typeText !== '')<span class="stop-type" data-tone="{{ $tone ?: 'other' }}">{{ $typeText }}</span>@endif
                        @if (! empty($st['short']) || ! empty($st['detail']))
                        <p>{!! $rich($st['short'], false) !!}@if (! empty($st['detail']))<span id="{{ $sid }}" class="stop-detail" hidden> {!! $rich($st['detail']) !!}</span>@endif</p>
                        @endif
                        @if (! empty($st['detail']))
                        <button type="button" class="stop-reading" aria-expanded="false" aria-controls="{{ $sid }}"><span class="stop-reading-text">{{ __('ficha_final.itinerary.read_more') }}</span><span class="stop-reading-label">{{ __('ficha_final.itinerary.read_about', ['stop' => $st['title']]) }}</span></button>
                        @endif
                    </div>
                </li>
                @endforeach
            </ol>
            @if ($gi === 1)
            <div class="itinerary-footer"><button type="button" class="text-toggle" id="moreStops" aria-controls="extraStops" aria-expanded="false">{{ __('ficha_final.itinerary.full') }}</button></div>
            @endif
            @endif
            @endforeach
        </section>
        @endif

        @php $showNotes = ($f['notes'] ?? '') !== '' && $pk === null; $recs = array_values($f['recommendations'] ?? []); @endphp
        {{-- Columna lateral (escritorio): cada tarjeta mide lo que su contenido; en móvil sigue el mismo orden. --}}
        <div class="content-side">
        @if (count($incs) > 0 || count($excs) > 0 || $showNotes)
        <section class="section" id="incluye" aria-labelledby="fi-inc">
            <h2 id="fi-inc">{{ __('ficha_final.includes.title') }}</h2>
            @if (count($incs) > 0 || count($excs) > 0)
            <div class="cols" @if (! (count($incs) > 0 && count($excs) > 0)) style="grid-template-columns:minmax(0,1fr)" @endif>
                @if (count($incs) > 0)
                <div class="included">
                    <h3>{{ __('ficha_final.includes.yes') }}</h3>
                    <p class="inclusion-note">{{ __('ficha_final.includes.yes_sub') }}</p>
                    <ul class="checks">@foreach ($incs as $it)<li><span class="check" aria-hidden="true">✓</span>{{ $it }}</li>@endforeach</ul>
                </div>
                @endif
                @if (count($excs) > 0)
                <div class="excluded">
                    <h3>{{ __('ficha_final.includes.no') }}</h3>
                    <p class="inclusion-note">{{ __('ficha_final.includes.no_sub') }}</p>
                    <ul class="checks">@foreach ($excs as $it)<li><span class="cross" aria-hidden="true">×</span>{{ $it }}</li>@endforeach</ul>
                </div>
                @endif
            </div>
            @endif
            @if ($showNotes)<div class="notes">{!! $rich($f['notes']) !!}</div>@endif
        </section>
        @endif

        @if (count($recs) > 0)
        <section class="section" id="recomendaciones" aria-labelledby="fi-recs">
            <h2 id="fi-recs">{{ __('ficha_final.includes.recommendations') }}</h2>
            <ul class="recs-list">@foreach ($recs as $rec)<li>{{ $rec }}</li>@endforeach</ul>
        </section>
        @endif

        @if ($pk || $showPickup)
        <section class="section" id="recojo" aria-labelledby="fi-pickup-title">
            <h2 class="heading-icon" id="fi-pickup-title"><svg class="tour-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{!! $ico['pin'] !!}</svg>{{ __('ficha_final.pickup.title') }}</h2>
            @if ($pk)
                @foreach ($pk['paragraphs'] as $para)
                    <p>@if (! empty($para['heading']))<strong>{{ $para['heading'] }}.</strong> @endif{!! $linkWa((string) $para['text'], $pk['whatsapp_url'] ?? $waUrl) !!}</p>
                @endforeach
                @if (! empty($pk['maps_url']))
                    <a class="text-toggle" href="{{ $pk['maps_url'] }}" target="_blank" rel="noopener noreferrer">{{ $pk['maps_label'] }} ↗</a>
                @endif
            @endif
            @if ($showPickup)
                <h3 class="pickup-zones-title">{{ __('ui.pickup_zones_title') }}</h3>
                <div id="fi-pickup-map" class="fi-map" role="region" aria-label="{{ __('ui.pickup_zones_title') }}"></div>
                <ul class="fi-zones">
                    @foreach ($pickupZones as $zone)
                        <li><b>{{ $zone['label'] }}</b> — {{ __('ui.pickup_zones_radius', ['km' => rtrim(rtrim(number_format($zone['radius_km'], 1), '0'), '.')]) }} · {{ $zone['type'] === 'hotels' ? __('ui.pickup_zones_hotels_only') : __('ui.pickup_zones_type_all') }}</li>
                    @endforeach
                </ul>
            @endif
        </section>
        @endif
        </div>{{-- /content-side --}}

        {{-- Comparativa (opcional, administrable) --}}
        @if ($comparison)
        <div class="section comparison-wrap" style="grid-column:1/-1"><x-tour-comparison :data="$comparison" variant="d" /></div>
        @endif

        {{-- Opiniones de viajeros: solo reales --}}
        <section class="section" id="resenas" aria-labelledby="reviews-title">
            <div class="ref-inner">
                <div class="ref-heading"><span aria-hidden="true" class="ref-motif"></span><h2 id="reviews-title">{{ __('ficha_final.reviews.title_a') }} <br><em>{{ __('ficha_final.reviews.title_b') }}</em></h2></div>
                @if (session('review_status'))
                    <div class="fi-rform__flash fi-rform__flash--ok" role="status">{{ session('review_status') }}</div>
                @endif
                <div class="ref-panel">
                @if ($rv['total'] > 0 && count($rv['items']) > 0)
                    <div class="ref-score">
                        <div><strong>{{ $ratingText }}</strong><span class="ref-stars" aria-hidden="true">{{ $starsGlyph($starsFilled) }}</span><small>{{ $rv['total'] === 1 ? __('ficha_final.reviews.based_on_one') : __('ficha_final.reviews.based_on', ['count' => $rv['total']]) }}</small></div>
                        <a href="{{ \App\Support\LocalizedPages::url('reviews', $locale) }}">{{ __('ficha_final.reviews.see_all') }}</a>
                    </div>
                    <div class="ref-bars" role="group" aria-label="{{ __('ficha.reviews_bars') }}">
                        @foreach ([5, 4, 3, 2, 1] as $star)
                            @php $pct = (int) ($rv['distribution'][$star]['percent'] ?? 0); @endphp
                            <div><span>{{ $starLabel($star) }}</span><meter min="0" max="100" value="{{ $pct }}" aria-label="{{ $starLabel($star) }}: {{ $pct }}%"></meter><strong>{{ $pct }}%</strong></div>
                        @endforeach
                    </div>
                    @php
                        $fPlat = array_values($rv['filters']['platforms'] ?? []);
                        $fDest = array_values($rv['filters']['destinations'] ?? []);
                        $fPhoto = (bool) ($rv['filters']['has_photos'] ?? false);
                        $hasFilters = count($fPlat) > 0 || count($fDest) > 0 || $fPhoto;
                    @endphp
                    @if ($hasFilters)
                    <div class="ref-filters" role="group" aria-label="{{ __('ficha_final.reviews.filter_aria') }}">
                        <div class="ref-filter-row">
                            <button type="button" data-ref-filter="*" aria-pressed="true">{{ __('ficha_final.reviews.all') }}</button>
                            @foreach ($fPlat as $pl)<button type="button" data-ref-filter="{{ $pl }}" aria-pressed="false">{{ $pl }}</button>@endforeach
                        </div>
                        @if (count($fDest) > 0 || $fPhoto)
                        <div class="ref-filter-row">
                            @foreach ($fDest as $de)<button type="button" data-ref-filter="{{ $de }}" aria-pressed="false">{{ $de }}</button>@endforeach
                            @if ($fPhoto)<button type="button" data-ref-filter="photos" aria-pressed="false">{{ __('ficha_final.reviews.photos') }}</button>@endif
                        </div>
                        @endif
                    </div>
                    <p id="refReviewEmpty" hidden role="status">{{ __('ficha_final.reviews.empty_filter') }}</p>
                    @endif
                    <div class="ref-cards">
                        @foreach ($rv['items'] as $ri)
                        @php
                            $rParts = preg_split('/\s+/u', trim($ri['name']) ?: 'V');
                            $rInit = mb_strtoupper(mb_substr($rParts[0], 0, 1, 'UTF-8') . (count($rParts) > 1 ? mb_substr(end($rParts), 0, 1, 'UTF-8') : ''), 'UTF-8');
                            $rMeta = implode(' · ', array_filter([$ri['tour_title'], $ri['date_label']]));
                        @endphp
                        <article class="ref-card" data-review-tags="{{ implode('|', $ri['tags']) }}">
                            @if (! empty($ri['avatar']))<img class="ref-avatar" alt="" src="{{ $ri['avatar'] }}" width="63" height="63" loading="lazy" decoding="async">@else<span class="ref-avatar ref-avatar--init" aria-hidden="true">{{ $rInit }}</span>@endif
                            <div>
                                <header><h3>{{ $ri['name'] }}</h3><span class="ref-stars" role="img" aria-label="{{ __('ficha_final.reviews.stars_aria', ['n' => $ri['rating']]) }}">{{ str_repeat('★', $ri['rating']) . str_repeat('☆', max(0, 5 - $ri['rating'])) }}</span></header>
                                @if ($rMeta !== '')<p class="ref-tour">{{ $rMeta }}</p>@endif
                                @if (! empty($ri['title']))<p><b>{{ $ri['title'] }}</b></p>@endif
                                @if ($ri['text'] !== '')<p>{{ $ri['text'] }}</p>@endif
                                @if (! empty($ri['photos']))
                                <div class="ref-photos">
                                    @foreach ($ri['photos'] as $pi => $ph)
                                    <button type="button" data-ref-photo data-full="{{ $ph }}" aria-label="{{ __('ficha_final.reviews.enlarged') }} {{ $pi + 1 }}"><img alt="{{ $ri['name'] }} · {{ $pi + 1 }}" src="{{ $ph }}" loading="lazy" decoding="async"></button>
                                    @endforeach
                                </div>
                                @endif
                            </div>
                        </article>
                        @endforeach
                    </div>
                @else
                    <p class="ref-empty">{{ __('ficha_final.reviews.empty') }}</p>
                @endif

                @if ($stamp = \App\Models\Setting::tripadvisorStamp())
                    <div class="ref-stamp"><x-tripadvisor-stamp :stamp="$stamp" variant="d" /></div>
                @endif

                {{-- Escribir una reseña (queda pendiente de aprobación) --}}
                <details class="fi-rform" x-data="{ rating: {{ (int) old('rating', 0) }} }" @if ($errors->hasAny(['rating','comment','name','email'])) open @endif>
                    <summary>✎ {{ __('ui.add_review') }}</summary>
                    <form method="POST" action="{{ route('tours.review.store', ['locale' => $locale, 'slug' => $tour->slug]) }}">
                        @csrf
                        @if ($errors->hasAny(['rating','comment','name','email']))
                            <div class="fi-rform__flash fi-rform__flash--err" role="alert">{{ $errors->first('rating') ?: $errors->first('comment') ?: $errors->first('name') ?: $errors->first('email') }}</div>
                        @endif
                        <div>
                            <span class="fi-rlabel" id="fi-rv-r">{{ __('ui.your_rating') }} *</span>
                            <div class="fi-rform__stars" role="radiogroup" aria-labelledby="fi-rv-r">
                                <template x-for="n in 5" :key="n">
                                    <button type="button" :class="n <= rating && 'is-on'" role="radio" :aria-checked="n === rating ? 'true' : 'false'" :aria-label="n + ' / 5'" @click="rating = n">★</button>
                                </template>
                            </div>
                            <input type="hidden" name="rating" :value="rating">
                        </div>
                        <div><label for="fi-rv-c">{{ __('ui.your_review') }} *</label><textarea id="fi-rv-c" name="comment" required minlength="10" maxlength="2000" rows="4">{{ old('comment') }}</textarea></div>
                        <div><label for="fi-rv-n">{{ __('ui.name') }} *</label><input id="fi-rv-n" type="text" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name"></div>
                        <div><label for="fi-rv-e">{{ __('ui.email') }} *</label><input id="fi-rv-e" type="email" name="email" value="{{ old('email') }}" required maxlength="160" autocomplete="email"><p class="fi-notice">{{ __('ui.email_not_published') }}</p></div>
                        <input type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true" class="fi-hp">
                        <button type="submit" class="fi-rform__submit">{{ __('ui.submit_review') }}</button>
                    </form>
                </details>
                </div>
            </div>
            <dialog id="refPhotoDialog" aria-label="{{ __('ficha_final.reviews.enlarged') }}"><button type="button" aria-label="{{ __('ficha_final.reviews.close') }}">×</button><img alt=""></dialog>
        </section>

        @if (count($faqs) > 0)
        <section class="section faq" id="preguntas" aria-labelledby="fi-faq">
            <h2 id="fi-faq">{{ __('ficha_final.faq.title') }}</h2>
            @foreach ($faqs as $fq)
            <details data-ga-faq="ficha"><summary>{{ $fq['question'] }}</summary><p>{!! $rich($fq['answer']) !!}</p>@if (! empty($fq['image']))<figure class="meeting-photo"><img src="{{ $fq['image'] }}" width="960" height="640" loading="lazy" decoding="async" alt="{{ $fq['image_alt'] ?? '' }}">@if (! empty($fq['image_credit']))<figcaption>{{ $fq['image_credit'] }}</figcaption>@endif</figure>@endif</details>
            @endforeach
            @if ($waUrl)
            <div class="wa-help"><span>{{ __('ficha_final.faq.more') }}</span><a class="text-toggle" href="{{ $waUrl }}" target="_blank" rel="noopener noreferrer">{{ __('ficha_final.faq.wa') }}</a></div>
            @endif
        </section>
        @endif
    </div></div>

    @if ($relatedTours->isNotEmpty())
    <section class="section" id="cruzada" aria-labelledby="fi-rel">
        <h2 id="fi-rel">{{ __('ficha_final.related.title', ['region' => $regionName ?: 'Lima']) }}</h2>
        <p class="section-sub">{{ $relSubtitle }}</p>
        <div class="related-grid">
            @foreach ($relatedTours as $rel)
                @php
                    $relHref  = route('tours.show', ['locale' => $locale, 'slug' => $rel->slugFor($locale)]);
                    $relImg   = \App\Support\ImageVariants::card($rel->cover_image ?? null, '(min-width: 741px) 30vw, 78vw');
                    $relDur   = \App\Support\TourListing::durationLabel($rel->duration ?? null);
                    $relMeta  = implode(' · ', array_filter([$relDur, $rel->category?->name]));
                    $relOffer = $rel->price_before && (float) $rel->price_before > (float) $rel->price;
                @endphp
                <article class="related-card">
                    <img src="{{ $relImg['src'] ?: $rel->cover_url }}" @if ($relImg['srcset']) srcset="{{ $relImg['srcset'] }}" sizes="{{ $relImg['sizes'] }}" @endif alt="{{ $rel->title }}" width="400" height="150" loading="lazy" decoding="async">
                    <div>
                        <h3><a href="{{ $relHref }}">{{ $rel->title }}</a></h3>
                        @if ($relMeta !== '')<p>{{ $relMeta }}</p>@endif
                        <p><strong>{{ $money($rel->price) }}</strong>@if ($relOffer) <s>{{ $money($rel->price_before) }}</s>@endif<small> {{ __('ficha.per_person') }}</small></p>
                        <a href="{{ $relHref }}" aria-label="{{ __('ficha_final.related.view') }}: {{ $rel->title }}">{{ __('ficha_final.related.view') }}</a>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
    @endif
</div>{{-- /fx-main --}}

{{-- Barra fija móvil: precio + WhatsApp + "Ver fechas" --}}
@if ((float) $tour->price > 0)
<div class="sticky" aria-hidden="false">
    <div class="sticky-price"><span class="dock-amount">{{ $money($tour->price) }}</span><small>{{ __('ficha_final.sticky.per_person') }}</small></div>
    @if ($waUrl)
    <a class="dock-wa" href="{{ $waUrl }}" target="_blank" rel="noopener noreferrer" aria-label="{{ __('ficha_final.sticky.wa') }}" data-wa-location="sticky" data-ga-cta="whatsapp" data-ga-location="sticky_whatsapp"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M4 20l1.3-4a8 8 0 1 1 3 3z"/><path stroke-linecap="round" d="M9 8c-2 1 1 7 5 7l1.4-1.4-2-1.4-1.1 1c-1.3-.6-2.4-1.7-3-3l.8-1z"/></svg></a>
    @endif
    <button type="button" id="stickyCTA" data-ga-cta="comprobar_disponibilidad" data-ga-location="sticky">{{ __('ficha_final.sticky.dates') }} <span aria-hidden="true">→</span></button>
</div>
@endif

{{-- Ventana de fotos --}}
<dialog class="photo-modal" id="photoModal" aria-label="{{ __('ficha_final.photo_modal', ['tour' => $titleDisplay]) }}">
    <button class="photo-close" id="photoClose" type="button" aria-label="{{ __('ficha.photo_close') }}">×</button>
    @if ($nPhotos > 1)
    <div class="photo-nav"><button type="button" id="photoPrev" aria-label="{{ __('ficha.photo_prev') }}">‹</button><button type="button" id="photoNext" aria-label="{{ __('ficha.photo_next') }}">›</button></div>
    @endif
    <img id="largePhoto" alt="">
    <div class="photo-caption" id="photoCaption" aria-live="polite"></div>
</dialog>

{{-- Cajón del carrito (el carrito y el checkout son los reales del sitio) --}}
<div class="overlay" id="fi-cart"
     x-data="lvtCartDrawer()"
     :class="{ 'open': open }"
     role="dialog" aria-modal="true" aria-label="{{ __('ficha.cart_title') }}"
     :aria-hidden="open ? 'false' : 'true'"
     @click.self="close()"
     @keydown.escape.window="open && (confirming ? cancelClear() : close())"
     @lvt-cart-open.window="show($event.detail)"
     x-cloak>
    <div class="drawer" x-ref="panel">
        <div class="drawer-head">
            <h2>{{ __('ficha.cart_title') }}</h2>
            <button type="button" class="close" x-ref="closeBtn" @click="close()" aria-label="{{ __('ficha.cart_close') }}">×</button>
        </div>
        <p class="section-sub drawer-sub">{{ __('ficha.cart_sub') }}</p>
        <template x-if="cart.items.length === 0"><div class="drawer-empty">{{ __('ficha.cart_empty') }}</div></template>
        <template x-for="row in cart.items" :key="row.row_id">
            <div class="cart-group">
                <div class="cart-row">
                    <div>
                        <strong x-text="row.title"></strong>
                        <small>
                            <span x-text="row.date_label || i18n.no_date"></span>
                            {{-- Lote 2 P1: con varios horarios el selector de abajo ya muestra la hora elegida: no se repite en la linea de datos. Con UN solo horario no hay selector y la hora se ve aqui. --}}
                            <template x-if="row.departure_label && !(row.available_slots && row.available_slots.length > 1)"><span> · <span x-text="row.departure_label"></span></span></template>
                            · <span x-text="paxText(row)"></span>
                        </small>
                        <template x-if="row.available_slots && row.available_slots.length > 1">
                            <label class="cart-slot">
                                <span class="cart-slot-label">{{ __('ficha.cart_slot_label') }}</span>
                                <select :aria-label="i18n.change_slot" @change="changeSlot(row, $event.target.value)">
                                    <template x-for="o in row.available_slots" :key="o.value"><option :value="o.value" :selected="o.value === row.departure_time" x-text="o.label"></option></template>
                                </select>
                            </label>
                        </template>
                    </div>
                    <b x-text="money(row.tour_subtotal !== undefined ? row.tour_subtotal : (Number(row.subtotal) - Number(row.extras_total || 0)))"></b>
                </div>
                <template x-for="(x, xi) in (row.extras || [])" :key="xi">
                    <div class="cart-row cart-row--extra">
                        <div><strong x-text="x.name"></strong><small x-show="extraDetail(x) || Number(x.quantity) > 1" x-text="extraDetail(x) || ('× ' + x.quantity)"></small></div>
                        <b x-text="money(x.total)"></b>
                    </div>
                </template>
            </div>
        </template>
        <template x-if="cart.items.length > 0">
            <div class="drawer-footer">
                <div class="total-line"><span>{{ __('ficha.cart_total') }}</span><strong x-text="money(cart.total)">US$0.00</strong></div>
                <p class="fi-error" role="alert" x-show="err" x-text="err" x-cloak></p>
                <a class="main-cta" style="text-decoration:none" :href="cart.cart_url || '{{ route('cart.index', ['locale' => $locale]) }}'">{{ __('ficha.cart_checkout') }} <span aria-hidden="true">→</span></a>
                <div class="drawer-links" x-show="!confirming">
                    <button type="button" @click="close()">{{ __('ficha.cart_continue') }}</button>
                    <button type="button" data-clear-btn @click="askClear()">{{ __('ficha.cart_clear') }}</button>
                </div>
                <div class="drawer-confirm" role="alertdialog" aria-labelledby="fi-clear-q" x-show="confirming" x-cloak>
                    <p id="fi-clear-q">{{ __('ficha.cart_clear_confirm') }}</p>
                    <div class="drawer-links">
                        <button type="button" data-cancel-clear @click="cancelClear()">{{ __('ficha.cart_clear_cancel') }}</button>
                        <button type="button" class="is-danger" @click="clearCart()">{{ __('ficha.cart_clear_yes') }}</button>
                    </div>
                </div>
            </div>
        </template>
        <template x-if="cart.items.length === 0">
            <div class="drawer-footer">
                <p class="fi-error" role="alert" x-show="err" x-text="err" x-cloak></p>
                <div class="drawer-links"><button type="button" @click="close()">{{ __('ficha.cart_continue') }}</button></div>
            </div>
        </template>
    </div>
</div>
</div>{{-- /fx --}}

{{-- Formulario real de reserva (POST al carrito); se envía por fetch y, si falla, por envío normal --}}
<form id="form-reservar" method="POST" action="{{ route('cart.store', ['locale' => $locale]) }}" hidden x-data>
    @csrf
    <input type="hidden" name="tour_id" value="{{ $tour->id }}">
    <input type="hidden" name="travel_date" :value="$store.booking.date">
    <input type="hidden" name="departure_slot" :value="$store.booking.slot">
    <input type="hidden" name="adults" :value="$store.booking.adults">
    <input type="hidden" name="children" :value="$store.booking.children">
    <template x-for="e in $store.booking.selectedExtras()" :key="e.id">
        <span>
            <input type="hidden" :name="'extras[' + e.id + '][selected]'" value="1">
            <template x-if="e.per_item">
                <input type="hidden" :name="'extras[' + e.id + '][qty]'" :value="$store.booking.extraQty(e)">
            </template>
            <template x-if="e.requires_note">
                <input type="hidden" :name="'extras[' + e.id + '][note]'" :value="$store.booking.extras[e.id].note">
            </template>
            <template x-if="e.requires_transfer">
                <span>
                    <input type="hidden" :name="'extras[' + e.id + '][direction]'" :value="$store.booking.extras[e.id].direction">
                    <input type="hidden" :name="'extras[' + e.id + '][date]'" :value="$store.booking.extras[e.id].date">
                    <input type="hidden" :name="'extras[' + e.id + '][time]'" :value="$store.booking.extras[e.id].time">
                </span>
            </template>
        </span>
    </template>
</form>

@endsection
