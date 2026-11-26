{{--
    Tarjeta de tour recomendado del carrito (maqueta Final_final_carrito): foto, nombre, destino · duración · precio
    y "Ver fechas" (abre "Configura tu tour"). Datos REALES del tour; sin tours cargados no se pinta nada.
    Variable: $rt (App\Models\Tour).
--}}
@php
    $rtLocale = app()->getLocale();
    $rtImg = \App\Support\TourThumbnail::url($rt->cover_image) ?: (\App\Support\ImagePath::url($rt->cover_image) ?: asset('assets/banners/Rectangle 19210.jpg'));
    $rtRegion = $rt->region ? ($rt->region->{'name_' . $rtLocale} ?: $rt->region->name_es) : null;
    $rtMeta = collect([$rt->cardLocation($rtLocale) ?: $rtRegion, \App\Support\TourListing::durationLabel($rt->duration)])->filter()->implode(' · ');
    $rtPrice = 'US$' . number_format((float) $rt->price, 2, '.', ',');
@endphp
<article class="cf-recommendation">
    <img src="{{ $rtImg }}" alt="" loading="lazy" decoding="async" width="94" height="90">
    <div>
        <h3>{{ $rt->title }}</h3>
        <p>{{ __('checkout_ui.cf_rec_meta', ['meta' => $rtMeta !== '' ? $rtMeta : __('checkout_ui.cf_sheet_add'), 'price' => $rtPrice]) }}</p>
        <button type="button" class="cf-solid-btn" data-cf-recommend="{{ $rt->id }}">{{ __('checkout_ui.cf_see_dates') }}</button>
    </div>
</article>
