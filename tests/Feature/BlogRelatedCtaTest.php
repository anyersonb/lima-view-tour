<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Region;
use App\Models\Tour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Caja "Tour relacionado" del artículo del blog (BlogPost::relatedCta() +
 * resources/views/blog/show.blade.php) y comando lvt:blog-related-cta.
 */
class BlogRelatedCtaTest extends TestCase
{
    use RefreshDatabase;

    private function mkPost(array $o = []): BlogPost
    {
        return BlogPost::create(array_merge([
            'slug' => 'lineas-de-nazca',
            'title_es' => 'Líneas de Nazca', 'excerpt_es' => 'x', 'body_es' => '<p>Cuerpo ES</p>',
            'title_en' => 'Nazca Lines', 'excerpt_en' => 'x', 'body_en' => '<p>Body EN</p>',
            'title_pt' => 'Linhas de Nazca', 'excerpt_pt' => 'x', 'body_pt' => '<p>Corpo PT</p>',
            'is_published' => true,
        ], $o));
    }

    private function tour(array $o = []): Tour
    {
        return Tour::factory()->create(array_merge([
            'slug' => 'nazca-full-day', 'title_es' => 'Full day a las Líneas de Nazca',
            'title_en' => 'Nazca Lines Full Day', 'price' => 300,
        ], $o));
    }

    public function test_muestra_caja_con_tour_precio_y_boton(): void
    {
        $tour = $this->tour();
        $this->mkPost(['related_tour_id' => $tour->id]);

        $html = $this->get('/es/blog/lineas-de-nazca')->assertOk()->getContent();

        $this->assertStringContainsString('blog-cta', $html);
        $this->assertStringContainsString('css/blog-cta.css', $html);
        $this->assertStringContainsString('Desde <strong>US$300</strong>', $html);
        $this->assertStringContainsString('href="' . route('tours.show', ['locale' => 'es', 'slug' => 'nazca-full-day']) . '"', $html);
        $this->assertStringContainsString('>Ver tour</a>', $html);
        $this->assertMatchesRegularExpression('/<img[^>]+alt="Full day a las Líneas de Nazca"/', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_muestra_caja_con_categoria_lima_ica_cusco(): void
    {
        $region = Region::create(['slug' => 'ica', 'name_es' => 'Ica', 'name_en' => 'Ica', 'is_active' => true]);
        $this->mkPost(['related_region_id' => $region->id]);

        $html = $this->get('/es/blog/lineas-de-nazca')->assertOk()->getContent();

        $this->assertStringContainsString('href="' . route('tours.category', ['locale' => 'es', 'categoria' => 'ica']) . '"', $html);
        $this->assertStringContainsString('Ver tours en Ica', $html);
    }

    public function test_categoria_sin_ruta_propia_usa_tours_index_destino(): void
    {
        $region = Region::create(['slug' => 'arequipa', 'name_es' => 'Arequipa', 'is_active' => true]);
        $this->mkPost(['related_region_id' => $region->id]);

        $html = $this->get('/es/blog/lineas-de-nazca')->assertOk()->getContent();

        $this->assertStringContainsString('destino=arequipa', $html);
    }

    public function test_sin_relacion_no_renderiza_caja(): void
    {
        $this->mkPost();

        $html = $this->get('/es/blog/lineas-de-nazca')->assertOk()->getContent();

        $this->assertStringNotContainsString('blog-cta', $html);
    }

    public function test_tour_despublicado_o_borrado_no_renderiza_caja(): void
    {
        $tour = $this->tour();
        $this->mkPost(['related_tour_id' => $tour->id]);

        $tour->update(['is_published' => false]);
        $this->get('/es/blog/lineas-de-nazca')->assertOk()->assertDontSee('blog-cta', false);

        $tour->delete();
        $this->get('/es/blog/lineas-de-nazca')->assertOk()->assertDontSee('blog-cta', false);
    }

    public function test_idiomas_en_y_pt(): void
    {
        $tour = $this->tour();
        $this->mkPost(['related_tour_id' => $tour->id, 'cta_label_pt' => 'Quero este tour']);

        $en = $this->get('/en/blog/lineas-de-nazca');
        // slug ES bajo /en: sin slug_en propio no hay redirect, se sirve directo.
        $en->assertOk();
        $this->assertStringContainsString('From <strong>US$300</strong>', $en->getContent());
        $this->assertStringContainsString('>View tour</a>', $en->getContent());
        $this->assertStringContainsString('/en/tours/detalle/nazca-full-day', $en->getContent());
        $this->assertMatchesRegularExpression('/<img[^>]+alt="Nazca Lines Full Day"/', $en->getContent());

        $pt = $this->get('/pt/blog/lineas-de-nazca')->assertOk()->getContent();
        $this->assertStringContainsString('A partir de <strong>US$300</strong>', $pt);
        $this->assertStringContainsString('>Quero este tour</a>', $pt);
    }

    public function test_comando_asigna_solo_vacios_y_dry_no_guarda(): void
    {
        $tour = $this->tour(['slug' => 'las-enigmaticas-lineas-de-nazca-el-oasis-de-huacachina']);
        $a = $this->mkPost(['slug' => 'lineas-de-nazca-que-son-y-como-verlas']);
        $c = $this->mkPost(['slug' => 'mejor-epoca-para-visitar-machu-picchu', 'title_es' => 'Mejor época', 'related_tour_id' => $tour->id]);
        $other = Tour::factory()->create(['slug' => 'machu-picchu-2-dias-1-noches']);

        $this->artisan('lvt:blog-related-cta', ['--dry' => true])->assertSuccessful();
        $this->assertNull($a->fresh()->related_tour_id);

        $this->artisan('lvt:blog-related-cta')->assertSuccessful();
        $this->assertSame($tour->id, $a->fresh()->related_tour_id);
        $this->assertSame($tour->id, $c->fresh()->related_tour_id); // no se pisa lo existente
        $this->assertNotSame($other->id, $c->fresh()->related_tour_id);

        $this->artisan('lvt:blog-related-cta')->assertSuccessful(); // idempotente
        $this->assertSame($tour->id, $a->fresh()->related_tour_id);
    }

    public function test_comando_primario_despublicado_usa_respaldo(): void
    {
        $backup = Tour::factory()->create(['slug' => 'tour-privado-huacachina-islas-ballestas-atardecer-buggy-can-am']);
        Tour::factory()->create(['slug' => 'tour-de-dia-completo-al-oasis-de-huacachina-islas-ballestas-en-paracas-2', 'is_published' => false]);
        $p = $this->mkPost(['slug' => 'como-llegar-a-huacachina-desde-lima', 'title_es' => 'Cómo llegar a Huacachina']);

        $this->artisan('lvt:blog-related-cta')->assertSuccessful();
        $this->assertSame($backup->id, $p->fresh()->related_tour_id);
    }

    public function test_comando_categoria_y_omite_si_no_hay_destino(): void
    {
        $lima = Region::create(['slug' => 'lima', 'name_es' => 'Lima', 'is_active' => true]);
        $food = $this->mkPost(['slug' => 'comida-tipica-de-lima-que-comer', 'title_es' => 'Comida']);
        $cat = $this->mkPost(['slug' => 'catacumbas-de-lima-convento-san-francisco', 'title_es' => 'Catacumbas']);
        $nazca = $this->mkPost(['slug' => 'lineas-de-nazca-que-son-y-como-verlas']); // sin tour ni categoría ica

        $this->artisan('lvt:blog-related-cta')->assertSuccessful();

        $this->assertSame($lima->id, $food->fresh()->related_region_id);
        $this->assertNull($food->fresh()->related_tour_id);
        $this->assertSame($lima->id, $cat->fresh()->related_region_id); // primario ausente -> categoría Lima
        $this->assertNull($nazca->fresh()->related_tour_id);
        $this->assertNull($nazca->fresh()->related_region_id);
    }
}
