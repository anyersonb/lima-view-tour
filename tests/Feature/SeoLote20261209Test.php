<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Setting;
use App\Models\Tour;
use App\Support\RegionCategorySchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lote SEO 9-dic-2026: JSON-LD de categorías, buscador fuera de categorías, badge por idioma, og:image por defecto. */
class SeoLote20261209Test extends TestCase
{
    use RefreshDatabase;

    private const CONTENT_ES = '<p><strong>Tours en Lima</strong></p><p>Intro.</p>'
        . '<p><strong>Preguntas frecuentes</strong></p>'
        . '<p><strong>¿Incluye recojo?</strong><br>Sí, en Miraflores.</p>'
        . '<p><strong>¿Puedo cancelar?</strong><br>Hasta 24 horas antes.</p>';

    private function region(): Region
    {
        return Region::create([
            'slug' => 'lima', 'name_es' => 'Lima', 'name_en' => 'Lima', 'name_pt' => 'Lima',
            'is_active' => true, 'order' => 1,
            'seo_content_es' => self::CONTENT_ES,
            'seo_content_en' => '<p><strong>Does it include pickup?</strong><br>Yes.</p>',
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function graph(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $nodes = [];
        foreach ($m[1] as $json) {
            $d = json_decode($json, true);
            foreach ($d['@graph'] ?? [$d] as $n) {
                $nodes[] = $n;
            }
        }

        return $nodes;
    }

    public function test_faq_parser_takes_bold_questions_and_skips_bold_subtitles(): void
    {
        $faqs = RegionCategorySchema::faqs(self::CONTENT_ES);

        $this->assertSame([
            ['question' => '¿Incluye recojo?', 'answer' => 'Sí, en Miraflores.'],
            ['question' => '¿Puedo cancelar?', 'answer' => 'Hasta 24 horas antes.'],
        ], $faqs);
    }

    public function test_category_prints_breadcrumb_and_faqpage_in_its_language_without_search_form(): void
    {
        $this->region();

        $es = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();
        $nodes = collect($this->graph($es));
        $faq = $nodes->firstWhere('@type', 'FAQPage');
        $crumbs = $nodes->firstWhere('@type', 'BreadcrumbList');
        $this->assertSame(1, $nodes->where('@type', 'FAQPage')->count());
        $this->assertCount(2, $faq['mainEntity']);
        $this->assertSame('¿Incluye recojo?', $faq['mainEntity'][0]['name']);
        $this->assertCount(3, $crumbs['itemListElement']);
        $this->assertStringEndsWith('/es/tours/categoria/lima', $crumbs['itemListElement'][2]['item']);
        $this->assertStringNotContainsString('data-tour-search-form', $es);
        $this->assertStringNotContainsString('data-sort', $es);

        $en = $this->get('/en/tours/categoria/lima')->assertOk()->getContent();
        $faqEn = collect($this->graph($en))->firstWhere('@type', 'FAQPage');
        $this->assertSame('Does it include pickup?', $faqEn['mainEntity'][0]['name']);

        // El catálogo completo conserva su buscador y orden.
        $all = $this->get('/es/tours')->assertOk()->getContent();
        $this->assertStringContainsString('data-tour-search-form', $all);
        $this->assertStringContainsString('data-sort', $all);
    }

    public function test_badge_text_uses_locale_and_falls_back_to_spanish(): void
    {
        $t = new Tour(['badge_text' => 'Cupos limitados', 'badge_text_en' => 'Limited spots', 'badge_text_pt' => '']);

        $this->assertSame('Cupos limitados', $t->badgeText('es'));
        $this->assertSame('Limited spots', $t->badgeText('en'));
        $this->assertSame('Cupos limitados', $t->badgeText('pt'));
        $this->assertNull((new Tour())->badgeText('en'));
    }

    public function test_default_og_image_uploaded_to_public_disk_resolves_to_storage_url(): void
    {
        Setting::updateOrCreate(['key' => 'seo_og_image'], ['value' => 'seo/abc.webp', 'group' => 'seo']);
        cache()->flush();

        $html = $this->get('/es/blog')->getContent();

        $this->assertStringContainsString('<meta property="og:image" content="' . url('storage/seo/abc.webp') . '">', $html);
    }
}
