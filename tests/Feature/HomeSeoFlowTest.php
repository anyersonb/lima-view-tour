<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Region;
use App\Models\Setting;
use App\Models\Testimonial;
use App\Models\Tour;
use App\Support\HomeFinalSections;
use App\Support\HomeSearchChips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sprint SEO, flujo HOME: #2 tours destacados (1 por destino / configurable), #3 texto SEO, #4 guías del blog,
 * #7 alt de todas las imágenes, #8 chips con filtro real, #9 "Ver opiniones" a la ficha (#resenas).
 */
class HomeSeoFlowTest extends TestCase
{
    use RefreshDatabase;

    private Region $lima;

    private Region $ica;

    private Region $cusco;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lima = Region::create(['name_es' => 'Lima', 'name_en' => 'Lima', 'slug' => 'lima', 'is_active' => true, 'order' => 1]);
        $this->ica = Region::create(['name_es' => 'Ica', 'name_en' => 'Ica', 'slug' => 'ica', 'is_active' => true, 'order' => 2]);
        $this->cusco = Region::create(['name_es' => 'Cusco', 'name_en' => 'Cusco', 'slug' => 'cusco', 'is_active' => true, 'order' => 3]);
    }

    private function tour(string $slug, string $title, ?Region $region, array $o = []): Tour
    {
        return Tour::factory()->create(array_merge([
            'slug' => $slug, 'title_es' => $title, 'title_en' => $title.' EN', 'title_pt' => $title.' PT',
            'region_id' => $region?->id, 'is_published' => true, 'is_featured' => false, 'duration' => 'Full Day',
        ], $o));
    }

    /** El catálogo real: Lima x2, Ica x1, Nazca x2 (región Ica), Machu Picchu x1. */
    private function catalogo(): array
    {
        return [
            'lima_a' => $this->tour('lima-ancestral', 'Full Day Lima Ancestral', $this->lima, ['is_featured' => true]),
            'lima_b' => $this->tour('city-tour-lima', 'City Tour Lima', $this->lima),
            'ica' => $this->tour('huacachina-paracas', 'Oasis de Huacachina + Islas Ballestas', $this->ica, ['is_featured' => true]),
            'nazca_combo' => $this->tour('nazca-huacachina-2-dias', 'Líneas de Nazca + Huacachina', $this->ica, ['is_featured' => true]),
            'nazca' => $this->tour('nazca-full-day', 'Full day a las Líneas de Nazca', $this->ica),
            'machu' => $this->tour('machu-picchu-full-day', 'Machu Picchu Full Day', $this->cusco, ['is_featured' => true]),
        ];
    }

    // ─── #2 Tours destacados ─────────────────────────────────────────────

    public function test_automatico_elige_uno_por_destino_en_orden(): void
    {
        $t = $this->catalogo();

        $slugs = array_column(HomeFinalSections::pickTours('es'), 'slug');

        $this->assertSame([
            'lima-ancestral',          // Lima
            'huacachina-paracas',      // Ica / Paracas (no el de Nazca)
            'nazca-full-day',          // Nazca (el específico, no el combo con Huacachina)
            'machu-picchu-full-day',   // Cusco / Machu Picchu
        ], $slugs);
        $this->assertNotContains($t['lima_b']->slug, $slugs);
    }

    public function test_automatico_detecta_machu_picchu_y_nazca_sin_region_propia(): void
    {
        $this->tour('lima-ancestral', 'Lima Ancestral', $this->lima);
        $this->tour('paracas-clasico', 'Paracas Clásico', $this->ica);
        $this->tour('sobrevuelo-nazca', 'Sobrevuelo Nazca', null);
        $this->tour('machu-picchu-tren', 'Machu Picchu en tren', null);

        $this->assertSame(
            ['lima-ancestral', 'paracas-clasico', 'sobrevuelo-nazca', 'machu-picchu-tren'],
            array_column(HomeFinalSections::pickTours('es'), 'slug')
        );
    }

    public function test_automatico_rellena_con_otros_si_falta_un_destino(): void
    {
        $this->tour('lima-a', 'Lima A', $this->lima);
        $this->tour('lima-b', 'Lima B', $this->lima);
        $this->tour('paracas', 'Paracas', $this->ica);
        $this->tour('lima-c', 'Lima C', $this->lima);
        $this->tour('lima-d', 'Lima D', $this->lima);

        $slugs = array_column(HomeFinalSections::pickTours('es'), 'slug');
        $this->assertCount(4, $slugs);
        $this->assertSame('lima-a', $slugs[0]);
        $this->assertSame('paracas', $slugs[1]);
        $this->assertSame(count($slugs), count(array_unique($slugs)));
    }

    public function test_sin_tours_publicados_oculta_la_seccion(): void
    {
        $this->tour('borrador', 'Borrador', $this->lima, ['is_published' => false]);

        $this->assertNull(HomeFinalSections::pickTours('es'));
        $this->get('/es')->assertOk()->assertDontSee('id="elige"', false);
    }

    public function test_configurable_respeta_orden_publicados_y_descarta_basura(): void
    {
        $t = $this->catalogo();
        $draft = $this->tour('borrador', 'Borrador', $this->lima, ['is_published' => false]);

        Setting::set('home_featured_tours', json_encode([
            ['tour_id' => $t['machu']->id],
            ['tour_id' => $draft->id],                  // no publicado: se omite
            ['tour_id' => ['uuid' => []]],               // estado crudo de formulario: se omite
            ['tour_id' => $t['lima_b']->id],
            $t['machu']->id,                              // repetido: se omite
            ['tour_id' => 'abc'],
            ['tour_id' => $t['nazca']->id],
        ]));

        $this->assertSame(
            ['machu-picchu-full-day', 'city-tour-lima', 'nazca-full-day'],
            array_column(HomeFinalSections::pickTours('es'), 'slug')
        );

        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'City Tour Lima'), strpos($html, 'Machu Picchu Full Day'));
    }

    public function test_configurable_con_todos_no_publicados_vuelve_al_automatico(): void
    {
        $this->catalogo();
        $draft = $this->tour('borrador', 'Borrador', $this->lima, ['is_published' => false]);
        Setting::set('home_featured_tours', json_encode([['tour_id' => $draft->id]]));

        $this->assertCount(4, HomeFinalSections::pickTours('es'));
    }

    // ─── #3 Texto SEO ────────────────────────────────────────────────────

    public function test_texto_seo_vacio_no_renderiza_nada(): void
    {
        $this->catalogo();
        Setting::set('home_seo_title_es', 'Titulo que no debe salir');
        Setting::set('home_seo_text_es', '<p><br></p>');

        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringNotContainsString('fh-seotext', $html);
        $this->assertStringNotContainsString('Titulo que no debe salir', $html);
    }

    public function test_texto_seo_se_muestra_sanitizado_con_h2_real(): void
    {
        $this->catalogo();
        Setting::set('home_seo_title_es', 'Tours en Perú con agencia local');
        Setting::set('home_seo_text_es', '<h3>Lima</h3><p>Texto <strong>útil</strong> y <a href="https://example.com" onclick="x()">enlace</a>.</p>'
            .'<script>alert(1)</script><p><a href="javascript:alert(2)">malo</a></p><ul><li>Uno</li></ul><img src=x onerror=alert(3)>');

        $html = $this->get('/es')->assertOk()->getContent();

        $this->assertStringContainsString('<h2 class="fh-seotext__title">Tours en Perú con agencia local</h2>', $html);
        $this->assertStringContainsString('<h3>Lima</h3>', $html);
        $this->assertStringContainsString('<strong>útil</strong>', $html);
        $this->assertStringContainsString('<ul><li>Uno</li></ul>', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringNotContainsString('javascript:alert', $html);
        $this->assertStringNotContainsString('onclick="x()"', $html);
        $this->assertStringNotContainsString('onerror=alert(3)', $html);

        // Otro idioma sin texto cargado: no se renderiza el de español.
        $en = $this->get('/en')->assertOk()->getContent();
        $this->assertStringNotContainsString('fh-seotext', $en);
        $this->assertStringNotContainsString('Tours en Perú con agencia local', $en);
    }

    public function test_texto_seo_sin_titulo_no_pinta_h2_vacio(): void
    {
        $this->catalogo();
        Setting::set('home_seo_text_es', '<p>Solo texto.</p>');

        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringContainsString('fh-seotext__body', $html);
        $this->assertStringNotContainsString('fh-seotext__title', $html);
    }

    // ─── #4 Guías del blog ───────────────────────────────────────────────

    private function blogPost(string $slug, string $title, array $o = []): BlogPost
    {
        return BlogPost::create(array_merge([
            'slug' => $slug, 'title_es' => $title, 'excerpt_es' => 'Extracto de '.$title, 'body_es' => '<p>Cuerpo de '.$title.'</p>',
            'is_published' => true, 'published_at' => now()->subDay(),
        ], $o));
    }

    public function test_guias_sin_articulos_no_renderiza_la_seccion(): void
    {
        $this->catalogo();

        $this->assertNull(HomeFinalSections::guides('es'));
        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="guides-title"', $html);
        $this->assertStringNotContainsString('fh-guides', $html);
    }

    public function test_guias_automaticas_por_titulo_y_antes_del_faq(): void
    {
        $this->catalogo();
        $this->blogPost('peru-en-7-dias', 'Perú en 7 días: itinerario ideal');
        $this->blogPost('que-conocer-gustos', 'Qué conocer en Perú según tus gustos', ['cover_image' => 'blog/x.jpg']);
        $this->blogPost('cuanto-cuesta', 'Cuánto cuesta viajar a Perú');
        $this->blogPost('es-seguro', '¿Es seguro viajar a Perú?');
        $this->blogPost('otro', 'Otro artículo cualquiera');
        $this->blogPost('borrador-7', 'Perú en 7 días borrador', ['is_published' => false]);

        $guides = HomeFinalSections::guides('es');
        $this->assertCount(4, $guides);
        $this->assertSame('Perú en 7 días: itinerario ideal', $guides[0]['title']);

        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringContainsString('<h2 id="guides-title" class="fh-h2">Guías para planear tu viaje a Perú</h2>', $html);
        $this->assertStringContainsString('/es/blog/peru-en-7-dias', $html);
        $this->assertStringNotContainsString('Otro artículo cualquiera', $html);
        $this->assertLessThan(strpos($html, 'id="faq-title"'), strpos($html, 'id="guides-title"'));
        // Con portada: alt = título del artículo, lazy y con dimensiones.
        $this->assertMatchesRegularExpression('/<img src="[^"]*storage\/blog\/x\.jpg" alt="Qué conocer en Perú según tus gustos"[^>]*loading="lazy"[^>]*width="640" height="360"/', $html);
    }

    public function test_guias_configuradas_respetan_orden_titulo_editable_y_maximo_seis(): void
    {
        $this->catalogo();
        $ids = [];
        foreach (range(1, 8) as $i) {
            $ids[] = $this->blogPost("art-{$i}", "Artículo {$i}")->id;
        }
        Setting::set('home_guides_title_es', 'Lecturas para tu viaje');
        Setting::set('home_guides_posts', json_encode(array_map(fn ($id) => ['post_id' => $id], array_reverse($ids))));

        $guides = HomeFinalSections::guides('es');
        $this->assertCount(6, $guides);
        $this->assertSame('Artículo 8', $guides[0]['title']);

        $this->get('/es')->assertOk()->assertSee('Lecturas para tu viaje');
    }

    public function test_guias_en_otro_idioma_solo_con_traduccion(): void
    {
        $this->catalogo();
        $this->blogPost('peru-en-7-dias', 'Perú en 7 días');
        $this->assertNotNull(HomeFinalSections::guides('es'));
        $this->assertNull(HomeFinalSections::guides('en'));

        $this->blogPost('peru-7-days', 'Perú en 7 días (otro)', ['title_en' => 'Peru in 7 days', 'body_en' => '<p>Body</p>', 'slug_en' => 'peru-in-7-days']);
        $en = HomeFinalSections::guides('en');
        $this->assertSame('Peru in 7 days', $en[0]['title']);
        $this->assertStringContainsString('/en/blog/peru-in-7-days', $en[0]['url']);
    }

    // ─── #7 Alt en todas las imágenes de la home ─────────────────────────

    private function homeConDatos(): void
    {
        $this->catalogo();
        $this->ica->update(['hero_image' => 'regions/ica.jpg']);
        $this->lima->update(['hero_image' => 'regions/lima.jpg']);
        $this->cusco->update(['hero_image' => 'regions/cusco.jpg']);
        Tour::query()->update(['cover_image' => 'tours/cover.jpg']);
        Setting::set('home_star_tour_id', (string) Tour::where('slug', 'machu-picchu-full-day')->value('id'));
        Testimonial::create([
            'name' => 'Ana Pérez', 'quote_es' => 'Muy bien todo el tour', 'rating' => 5, 'is_active' => true,
            'status' => 'approved', 'is_featured' => true, 'source' => 'Google', 'avatar' => 'avatars/ana.jpg',
        ]);
        $this->blogPost('peru-en-7-dias', 'Perú en 7 días', ['cover_image' => 'blog/a.jpg']);
    }

    /** @return array<int, string> las etiquetas <img> del HTML */
    private function imgTags(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $m);

        return $m[0];
    }

    public function test_ninguna_imagen_de_la_home_sin_alt_en_es_en_pt(): void
    {
        $this->homeConDatos();

        foreach (['es', 'en', 'pt'] as $loc) {
            $html = $this->get("/{$loc}")->assertOk()->getContent();
            // Se ignora el contenido de <script>/<template> (plantillas Alpine con :alt dinámico).
            $visible = preg_replace('#<(script|template)\b.*?</\1>#is', '', $html);
            $imgs = $this->imgTags($visible);
            $this->assertNotEmpty($imgs, "la home {$loc} debería tener imágenes");

            foreach ($imgs as $tag) {
                $this->assertMatchesRegularExpression('/\salt="[^"]*\S[^"]*"/', $tag, "[{$loc}] <img> sin alt o con alt vacío: {$tag}");
            }
        }
    }

    public function test_alt_del_hero_por_idioma_y_editable(): void
    {
        $this->homeConDatos();

        $this->assertStringContainsString('alt="Tours en Perú con Lima View Tours"', $this->get('/es')->getContent());
        $this->assertStringContainsString('alt="Tours in Peru with Lima View Tours"', $this->get('/en')->getContent());
        $this->assertStringContainsString('alt="Tours no Peru com Lima View Tours"', $this->get('/pt')->getContent());

        Setting::set('home_hero_alt_es', 'Vista de Machu Picchu al amanecer');
        $this->assertStringContainsString('alt="Vista de Machu Picchu al amanecer"', $this->get('/es')->getContent());
    }

    public function test_alt_de_destinos_resenas_y_tour_estrella(): void
    {
        $this->homeConDatos();
        $this->cusco->update(['image_alt_es' => 'Machu Picchu entre nubes']);
        $html = $this->get('/es')->getContent();

        $this->assertStringContainsString('alt="Tours en Lima"', $html);                 // fallback automático
        $this->assertStringContainsString('alt="Machu Picchu entre nubes"', $html);      // alt editado
        $this->assertStringContainsString('alt="Machu Picchu Full Day"', $html);         // tarjeta / tour estrella
        $this->assertStringContainsString('alt="Foto de Ana Pérez"', $html);             // avatar de reseña
    }

    // ─── #8 Chips del buscador ───────────────────────────────────────────

    public function test_chips_apuntan_a_filtros_reales_que_filtran_el_catalogo(): void
    {
        $cultural = Category::create(['name_es' => 'Tours Culturales', 'name_en' => 'Cultural Tours', 'slug' => 'cultural', 'is_active' => true, 'order' => 1]);
        $aventura = Category::create(['name_es' => 'Tours de Aventura', 'name_en' => 'Adventure Tours', 'slug' => 'aventura', 'is_active' => true, 'order' => 2]);
        $this->tour('corto-cultural', 'Corto Cultural', $this->lima, ['duration' => '4 horas', 'category_id' => $cultural->id]);
        $this->tour('dia-aventura', 'Día Aventura', $this->ica, ['duration' => 'Full Day', 'category_id' => $aventura->id]);

        $chips = collect(HomeSearchChips::all('es'))->keyBy('key');
        $this->assertStringEndsWith('/es/tours?duracion=medio-dia', $chips['duracion:medio-dia']['url']);
        $this->assertStringEndsWith('/es/tours?duracion=1-dia', $chips['duracion:1-dia']['url']);
        $this->assertStringEndsWith('/es/tours?experiencia=cultural', $chips['categoria:cultural']['url']);
        $this->assertStringEndsWith('/es/tours?experiencia=aventura', $chips['categoria:aventura']['url']);

        // El catálogo filtra de verdad con cada chip.
        $titles = fn (string $qs) => $this->get('/es/tours?'.$qs)->assertOk()->viewData('tours')->pluck('title_es')->all();
        $this->assertSame(['Corto Cultural'], $titles('duracion=medio-dia'));
        $this->assertSame(['Día Aventura'], $titles('duracion=1-dia'));
        $this->assertSame(['Corto Cultural'], $titles('experiencia=cultural'));
        $this->assertSame(['Día Aventura'], $titles('experiencia=aventura'));

        // La home pinta esos mismos enlaces.
        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringContainsString('/es/tours?duracion=medio-dia" class="fh-chip', $html);
        $this->assertStringContainsString('/es/tours?experiencia=aventura" class="fh-chip', $html);
    }

    public function test_canonical_del_catalogo_filtrado_es_la_url_limpia_y_sin_noindex(): void
    {
        $this->tour('corto', 'Corto', $this->lima, ['duration' => '4 horas']);

        $html = $this->get('/es/tours?duracion=medio-dia&utm_source=x')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="http://[^"/]+/es/tours">#', $html);
        $this->assertStringNotContainsString('noindex', $html);
    }

    // ─── #9 "Ver opiniones" ──────────────────────────────────────────────

    public function test_ver_opiniones_de_la_tarjeta_va_a_la_ficha_resenas(): void
    {
        $tour = $this->tour('machu-picchu-full-day', 'Machu Picchu Full Day', $this->cusco, ['is_featured' => true]);
        Testimonial::create([
            'name' => 'Luis', 'quote_es' => 'Excelente experiencia', 'rating' => 5, 'is_active' => true,
            'status' => 'approved', 'tour_id' => $tour->id, 'source' => 'web',
        ]);

        foreach (['es', 'en', 'pt'] as $loc) {
            $html = $this->get("/{$loc}")->assertOk()->getContent();
            $this->assertStringContainsString("/{$loc}/tours/detalle/machu-picchu-full-day#resenas\" class=\"fh-card__opin\"", $html, $loc);
            $this->assertStringNotContainsString('href="#opiniones" class="fh-card__opin"', $html);
        }

        // La ficha tiene el ancla destino.
        $this->assertStringContainsString('id="resenas"', file_get_contents(resource_path('views/tours/show.blade.php')));
    }
}
