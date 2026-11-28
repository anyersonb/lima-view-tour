<?php

namespace Tests\Feature;

use App\Models\Tour;
use App\Support\TourFichaData;
use App\Support\TourJsonLd;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA ficha final 28-nov-2026: F1 (accesos rápidos a anclas inexistentes) y F2 (** en el JSON-LD de FAQ). */
class FichaQuickAccessAndJsonLdTest extends TestCase
{
    use RefreshDatabase;

    public function test_pickup_quick_access_is_not_emitted_when_the_pickup_section_does_not_render(): void
    {
        // Recojo incluido pero sin textos, notas ni zonas: la tarjeta #recojo no se pinta.
        $tour = Tour::factory()->create(['is_published' => true, 'pickup_included' => true]);

        $ficha = TourFichaData::build($tour->fresh(), 'es');

        $this->assertNull($ficha['pickup']);
        foreach ($ficha['quick_access'] as $chip) {
            $this->assertNotSame('#recojo', $chip['anchor']);
        }
    }

    public function test_manual_quick_access_pointing_to_a_missing_section_falls_back_to_the_booking_card(): void
    {
        $tour = Tour::factory()->create([
            'is_published' => true,
            'pickup_included' => true,
            'quick_access_es' => [['label' => 'Preguntas', 'detail' => 'Ver', 'target' => 'preguntas']],
        ]);

        $ficha = TourFichaData::build($tour->fresh(), 'es');

        $this->assertSame('#reserva', $ficha['quick_access'][0]['anchor']);
    }

    public function test_faq_jsonld_strips_bold_markers(): void
    {
        $tour = Tour::factory()->create([
            'is_published' => true,
            'faqs_es' => [['question' => '¿Dónde nos vemos?', 'answer' => 'Debajo de **El Beso**, en el Parque del Amor.']],
        ]);

        $json = json_encode(TourJsonLd::faqPage($tour->fresh(), 'es'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('Debajo de El Beso', $json);
        $this->assertStringNotContainsString('**', $json);
    }
}
