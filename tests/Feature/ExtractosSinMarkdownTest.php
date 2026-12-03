<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Region;
use App\Models\Tour;
use App\Support\RichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** N3 (3-dic-2026): los extractos en texto plano (sheet de la home, finder) no muestran marcas markdown. */
class ExtractosSinMarkdownTest extends TestCase
{
    use RefreshDatabase;

    public function test_strip_markdown_quita_marcas_sin_perder_texto(): void
    {
        $this->assertSame('La entrada, el guía y más', RichText::stripMarkdown('**La entrada, el guía** y más'));
        $this->assertSame('Texto cortado', RichText::stripMarkdown('**Texto cortado'));
        $this->assertSame('Título uno dos', RichText::stripMarkdown("## Título\n- uno\n* dos"));
        $this->assertSame('a cursiva b', RichText::stripMarkdown('a *cursiva* b'));
        $this->assertSame('mi_variable_x', RichText::stripMarkdown('mi_variable_x'));
        $this->assertSame('ver sitio & más', RichText::stripMarkdown('ver [sitio](https://x.test) &amp; <b>más</b>'));
        $this->assertSame('', RichText::stripMarkdown(null));
    }

    public function test_sheet_y_finder_devuelven_resumen_limpio(): void
    {
        $region = Region::create(['name_es' => 'Lima', 'name_en' => 'Lima', 'slug' => 'lima', 'is_active' => true, 'order' => 1]);
        $cat = Category::create(['name_es' => 'Historia', 'name_en' => 'History', 'slug' => 'historia', 'is_active' => true, 'order' => 1]);
        $t = Tour::factory()->create([
            'title_es' => 'Tour con negritas', 'duration' => '4 horas', 'group_type' => 'Grupal',
            'region_id' => $region->id, 'category_id' => $cat->id, 'is_published' => true,
            'subtitle_es' => null,
            'description_es' => '**La entrada, el guía** y el transporte están incluidos. *Todo* listo.',
        ]);

        $d = $this->getJson('/es/api/tours/'.$t->slug.'/sheet')->assertOk()->json('data');
        $this->assertSame('La entrada, el guía y el transporte están incluidos. Todo listo.', $d['summary']);

        $f = $this->getJson('/es/api/tours/finder')->assertOk()->json('data.results');
        $this->assertNotEmpty($f);
        foreach ($f as $r) {
            $this->assertStringNotContainsString('*', (string) $r['summary']);
        }
    }
}
