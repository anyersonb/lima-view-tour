<?php

namespace Tests\Feature;

use App\Models\Tour;
use App\Support\RichText;
use App\Support\TourFichaData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Loop 1 del gate visual de la ficha (28-nov-2026): negritas seguras, encabezado de zona y foto de FAQ. */
class FichaRichTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_rich_text_escapes_everything_and_only_bolds_double_asterisks(): void
    {
        $html = RichText::html("<script>alert(1)</script> **El Beso** y <b>x</b>\nlínea 2", null);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('<strong>El Beso</strong>', $html);
        $this->assertStringContainsString('<br', $html);
    }

    public function test_rich_text_drops_unpaired_markers_and_links_only_the_whatsapp_phrase(): void
    {
        $html = RichText::html('Si te alojas en Barranco, consúltanos por WhatsApp si podemos. **suelto', 'https://wa.me/51900000000?text=a&b=c');

        $this->assertStringNotContainsString('**', $html);
        $this->assertStringContainsString('<a href="https://wa.me/51900000000?text=a&amp;b=c"', $html);
        $this->assertStringContainsString('>consúltanos por WhatsApp</a>', $html);
        $this->assertSame(1, substr_count($html, '<a '));
    }

    public function test_rich_text_bold_cannot_inject_attributes(): void
    {
        $html = RichText::html('**" onmouseover="x" **', 'https://wa.me/1');

        $this->assertStringNotContainsString('" onmouseover', $html);
        $this->assertStringNotContainsString('<strong" ', $html);
    }

    public function test_pickup_heading_uses_admin_name_then_first_short_sentence_then_generic_label(): void
    {
        $tour = Tour::factory()->create(['is_published' => true, 'pickup_included' => true]);

        // 1) Frase corta al inicio del texto.
        $tour->update(['pickup_zone_included_es' => 'Miraflores y San Isidro. El recojo está incluido.']);
        [$h, $t] = TourFichaData::zoneHeading($tour->fresh(), 'es', $tour->fresh()->pickup_zone_included_es);
        $this->assertSame('Miraflores y San Isidro', $h);
        $this->assertSame('El recojo está incluido.', $t);

        // 2) Campo administrable: gana y no se repite en el texto.
        $tour->update(['pickup_zone_name_es' => 'Zona turística']);
        [$h, $t] = TourFichaData::zoneHeading($tour->fresh(), 'es', 'Zona turística. Incluye hoteles.');
        $this->assertSame('Zona turística', $h);
        $this->assertSame('Incluye hoteles.', $t);

        // 3) Sin nombre y sin frase corta: etiqueta genérica.
        $tour->update(['pickup_zone_name_es' => null]);
        [$h, $t] = TourFichaData::zoneHeading($tour->fresh(), 'es', 'El recojo y retorno están incluidos para hoteles ubicados en los distritos de Miraflores y San Isidro, con salida diaria.');
        $this->assertSame('Zona incluida', $h);
    }

    public function test_faq_image_and_credit_travel_in_the_ficha_contract(): void
    {
        $tour = Tour::factory()->create(['is_published' => true]);
        $tour->update(['faqs_es' => [
            ['question' => '¿Dónde?', 'answer' => 'Aquí.', 'image' => 'tours/faq/x.webp', 'image_credit' => 'Foto de A · CC BY 2.0', 'image_alt' => 'Escultura'],
            ['question' => '¿Cuándo?', 'answer' => 'Hoy.'],
        ]]);

        $faqs = TourFichaData::build($tour->fresh(), 'es')['faqs'];

        $this->assertStringEndsWith('tours/faq/x.webp', (string) $faqs[0]['image']);
        $this->assertSame('Foto de A · CC BY 2.0', $faqs[0]['image_credit']);
        $this->assertNull($faqs[1]['image']);
        $this->assertNull($faqs[1]['image_credit']);
    }
}
