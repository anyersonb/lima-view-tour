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
        $tour = $this->tour();
        $a = $this->mkPost();
        $b = $this->mkPost(['slug' => 'catacumbas-de-lima', 'title_es' => 'Catacumbas de Lima']);
        $c = $this->mkPost(['slug' => 'mejor-epoca-machu-picchu', 'title_es' => 'Mejor época', 'related_tour_id' => $tour->id]);
        Tour::factory()->create(['slug' => 'machu-picchu-full-day']);

        $this->artisan('lvt:blog-related-cta', ['--dry' => true])->assertSuccessful();
        $this->assertNull($a->fresh()->related_tour_id);

        $this->artisan('lvt:blog-related-cta')->assertSuccessful();
        $this->assertSame($tour->id, $a->fresh()->related_tour_id);
        $this->assertNull($b->fresh()->related_tour_id);          // su tour destino no existe en este test
        $this->assertSame($tour->id, $c->fresh()->related_tour_id); // no se pisa lo existente

        $this->artisan('lvt:blog-related-cta')->assertSuccessful(); // idempotente
        $this->assertSame($tour->id, $a->fresh()->related_tour_id);
    }
}
