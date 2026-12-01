<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Setting;
use App\Models\Tour;
use App\Support\HomeFinalSections;
use App\Support\ImageVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Sprint SEO, home (2a pasada): #11 FAQPage único generado de las FAQ visibles (sin microdata ni nodo manual),
 * #5 anchors "Ver tours en {región}", H-01/H-03/H-04 (srcset de destinos, hero, preload italic) y memo de Setting.
 */
class HomeFaqSchemaAnchorsTest extends TestCase
{
    use RefreshDatabase;

    private const MANUAL = '{"@context":"https://schema.org","@graph":['
        .'{"@type":"Organization","@id":"https://www.limaviewtours.com/#org","name":"Lima View Tours"},'
        .'{"@type":"FAQPage","@id":"https://www.limaviewtours.com/es#faq","mainEntity":[{"@type":"Question","name":"Como reservo un tour?","acceptedAnswer":{"@type":"Answer","text":"Recibiras un correo."}}]}'
        .']}';

    protected function setUp(): void
    {
        parent::setUp();

        $lima = Region::create(['name_es' => 'Lima', 'name_en' => 'Lima', 'name_pt' => 'Lima', 'slug' => 'lima', 'is_active' => true, 'order' => 1]);
        $ica = Region::create(['name_es' => 'Ica', 'name_en' => 'Ica', 'name_pt' => 'Ica', 'slug' => 'ica', 'is_active' => true, 'order' => 2]);
        foreach ([[$lima, 'lima-a'], [$ica, 'ica-a']] as [$r, $slug]) {
            Tour::factory()->create(['slug' => $slug, 'title_es' => $slug, 'title_en' => $slug, 'title_pt' => $slug, 'region_id' => $r->id, 'is_published' => true]);
        }

        Setting::set('faqs', json_encode([[
            'question_es' => '¿Cómo reservo un tour?', 'answer_es' => 'Elige tu tour, selecciona la fecha y recibirás la confirmación.',
            'question_en' => 'How do I book a tour?', 'answer_en' => 'Pick your tour & date; you will get a confirmation.',
            'question_pt' => 'Como reservo um tour?', 'answer_pt' => 'Escolha o tour e a data; você receberá a confirmação.',
        ]]));
    }

    /** @return list<array<string, mixed>> todos los nodos con @type FAQPage de todos los ld+json del HTML */
    private function faqNodes(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $nodes = [];
        foreach ($m[1] as $raw) {
            $j = json_decode($raw, true);
            $this->assertNotNull($j, 'JSON-LD inválido: '.$raw);
            foreach (isset($j['@graph']) ? $j['@graph'] : [$j] as $n) {
                if (($n['@type'] ?? null) === 'FAQPage') {
                    $nodes[] = $n;
                }
            }
        }

        return $nodes;
    }

    public function test_un_solo_faqpage_aunque_el_manual_global_y_de_home_traigan_uno(): void
    {
        foreach (['es', 'en', 'pt'] as $l) {
            Setting::set('schema_jsonld_global_'.$l, self::MANUAL);
            Setting::set('seo_page_home_schema_'.$l, self::MANUAL);
        }

        $esperado = [
            'es' => ['¿Cómo reservo un tour?', 'Elige tu tour, selecciona la fecha y recibirás la confirmación.'],
            'en' => ['How do I book a tour?', 'Pick your tour & date; you will get a confirmation.'],
            'pt' => ['Como reservo um tour?', 'Escolha o tour e a data; você receberá a confirmação.'],
        ];

        foreach ($esperado as $loc => [$q, $a]) {
            $html = $this->get("/$loc")->assertOk()->getContent();
            $faq = $this->faqNodes($html);

            $this->assertCount(1, $faq, "/$loc debe tener exactamente un FAQPage");
            $this->assertSame(url("/$loc").'#faq', $faq[0]['@id']);
            $this->assertSame($q, $faq[0]['mainEntity'][0]['name']);
            $this->assertSame($a, $faq[0]['mainEntity'][0]['acceptedAnswer']['text']);
            // Paridad con lo visible
            $this->assertStringContainsString('<span>'.e($q).'</span>', $html);
            $this->assertStringContainsString('<p>'.e($a).'</p>', $html);
            // Sin microdata FAQPage
            $this->assertStringNotContainsString('schema.org/FAQPage', preg_replace('#<script type="application/ld\+json">.*?</script>#s', '', $html));
            $this->assertStringNotContainsString('itemtype="https://schema.org/Question"', $html);
            // El resto del manual (Organization) sigue intacto
            $this->assertStringContainsString('"Organization"', $html);
            $this->assertStringNotContainsString('Recibiras', $html);
        }
    }

    public function test_el_filtro_solo_aplica_a_la_home_otras_paginas_conservan_su_faqpage_manual(): void
    {
        Setting::set('schema_jsonld_global_es', self::MANUAL);

        $html = $this->get('/es/tours')->assertOk()->getContent();

        $this->assertCount(1, $this->faqNodes($html));
        $this->assertStringContainsString('Recibiras', $html);
    }

    public function test_anchors_ver_tours_en_region_en_las_tarjetas_de_destino(): void
    {
        $es = $this->get('/es')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/es/tours/categoria/lima" class="fh-dcard__cta[^"]*"[^>]*>\s*Ver tours en Lima#', $es);
        $this->assertMatchesRegularExpression('#<a href="[^"]*/es/tours/categoria/ica" class="fh-dcard__cta"[^>]*><u>Ver tours en Ica</u>#', $es);
        $this->assertStringNotContainsString('<span class="fh-dcard__cta', $es);
        $this->assertStringNotContainsString('Explorar Lima', $es);

        $this->assertStringContainsString('View tours in Ica', $this->get('/en')->getContent());
        $this->assertStringContainsString('Ver tours em Ica', $this->get('/pt')->getContent());
    }

    public function test_destinos_srcset_solo_con_variantes_existentes(): void
    {
        Storage::fake('public');
        Region::where('slug', 'lima')->update(['hero_image' => 'regions/lima.jpg']);
        Storage::disk('public')->put('regions/lima.jpg', 'x');
        ImageVariants::flush();

        $this->assertNull(HomeFinalSections::destinations('es')[0]['image_srcset']);

        foreach ([480, 960, 1440] as $w) {
            Storage::disk('public')->put('regions/lima-w'.$w.'.webp', 'x');
        }
        ImageVariants::flush();

        $d = HomeFinalSections::destinations('es');
        $this->assertSame('/storage/regions/lima-w480.webp 480w, /storage/regions/lima-w960.webp 960w, /storage/regions/lima-w1440.webp 1440w', $d[0]['image_srcset']);

        $html = $this->get('/es')->assertOk()->getContent();
        $this->assertStringContainsString('srcset="/storage/regions/lima-w480.webp 480w', $html);
        $this->assertStringContainsString('sizes="(min-width:768px) 56vw, 100vw"', $html);
    }

    public function test_hero_preload_e_img_comparten_sizes_y_preload_de_raleway_italic(): void
    {
        $html = $this->get('/es')->assertOk()->getContent();

        $this->assertStringContainsString('fonts/raleway-italic.woff2', $html);
        $this->assertMatchesRegularExpression('#class="fh-hero__bg">\s*<img[^>]*width="500" height="691"#', $html);
        // Sin imagen personalizada no hay srcset; con ella el preload y el <img> usan el mismo $heroSizes.
        preg_match_all('#sizes="\(min-width:1024px\) 480px, 60vw"#', $html, $m);
        $this->assertTrue(count($m[0]) === 0 || count($m[0]) === 2);
    }

    public function test_setting_get_memoizado_se_invalida_al_guardar(): void
    {
        Setting::set('clave_memo', 'uno');
        $this->assertSame('uno', Setting::get('clave_memo'));

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        Setting::get('clave_memo');
        Setting::get('otra');
        $this->assertSame(0, $queries, 'la 2a lectura no debe tocar BD');

        Setting::set('clave_memo', 'dos');
        $this->assertSame('dos', Setting::get('clave_memo'));
    }
}
