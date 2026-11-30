<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Support\HeicNotSupportedException;
use App\Support\ImageOptimizer;
use App\Support\SeoContentHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tests\TestCase;

/** Sprint SEO, flujo "Región": contenido SEO, og:image, alt de imagen y conversión a WebP. */
class RegionSeoContentTest extends TestCase
{
    use RefreshDatabase;

    private function region(array $o = []): Region
    {
        return Region::create(array_merge([
            'slug' => 'lima', 'name_es' => 'Lima', 'name_en' => 'Lima', 'name_pt' => 'Lima',
            'is_active' => true, 'order' => 1,
        ], $o));
    }

    public function test_seo_content_renders_in_each_locale_with_spanish_fallback(): void
    {
        $this->region([
            'seo_content_es' => '<h2>Guía ES</h2><p>Texto <strong>ES</strong></p>',
            'seo_content_en' => '<h2>Guide EN</h2><ul><li>One</li></ul>',
            // PT vacío -> cae a español
        ]);

        $es = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();
        $this->assertStringContainsString('<h2>Guía ES</h2>', $es);
        $this->assertStringContainsString('data-region-seo-content', $es);

        $en = $this->get('/en/tours/categoria/lima')->assertOk()->getContent();
        $this->assertStringContainsString('<h2>Guide EN</h2>', $en);
        $this->assertStringContainsString('<ul><li>One</li></ul>', $en);
        $this->assertStringNotContainsString('Guía ES', $en);

        $pt = $this->get('/pt/tours/categoria/lima')->assertOk()->getContent();
        $this->assertStringContainsString('<h2>Guía ES</h2>', $pt);
    }

    public function test_seo_content_goes_below_the_cards_and_keeps_a_single_h1(): void
    {
        $this->region(['seo_content_es' => '<h1>No debe ser H1</h1><p>Hola</p>']);

        $html = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertGreaterThan(strpos($html, 'data-tour-empty'), strpos($html, 'data-region-seo-content'));
        $this->assertStringContainsString('<h2>No debe ser H1</h2>', $html);
    }

    public function test_seo_content_is_sanitized(): void
    {
        $this->region(['seo_content_es' => '<p onclick="x()">Hola</p><script>alert(1)</script><style>p{}</style>'
            .'<a href="javascript:alert(1)">mala</a><a href="https://ejemplo.com/x" onmouseover="y()" style="a:b">ok</a>'
            .'<a href="/es/tours">interno</a><img src=x onerror=alert(1)><iframe src="//evil"></iframe>']);

        $html = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();
        $block = substr($html, strpos($html, 'data-region-seo-content'));
        $block = substr($block, 0, strpos($block, '</section>'));

        $this->assertStringContainsString('<p>Hola</p>', $block);
        $this->assertStringNotContainsString('<script', $block);
        $this->assertStringNotContainsString('alert(1)', $block);
        $this->assertStringNotContainsString('<style', $block);
        $this->assertStringNotContainsString('onclick', $block);
        $this->assertStringNotContainsString('onerror', $block);
        $this->assertStringNotContainsString('onmouseover', $block);
        $this->assertStringNotContainsString('javascript:', $block);
        $this->assertStringNotContainsString('<img', $block);
        $this->assertStringNotContainsString('<iframe', $block);
        $this->assertStringContainsString('<a href="https://ejemplo.com/x" rel="noopener noreferrer">ok</a>', $block);
        $this->assertStringContainsString('<a href="/es/tours">interno</a>', $block);
        $this->assertStringContainsString('mala', $block);
    }

    public function test_sanitizer_maps_and_drops_tags(): void
    {
        $this->assertSame('<p>a <strong>b</strong> <em>c</em></p>', SeoContentHtml::clean('<div>a <b>b</b> <i>c</i></div>'));
        $this->assertSame('', SeoContentHtml::clean('<p><br></p>'));
        $this->assertSame('', SeoContentHtml::clean(null));
        $this->assertSame('<p>&lt;b&gt;</p>', SeoContentHtml::clean('<p>&lt;b&gt;</p>'));
        $this->assertStringNotContainsString('java', SeoContentHtml::clean('<a href=" java&#9;script:alert(1)">x</a>'));
    }

    public function test_empty_seo_content_renders_nothing(): void
    {
        $this->region(['seo_content_es' => '<p></p>']);

        $html = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-region-seo-content', $html);
        $this->assertStringNotContainsString('seo-content.css', $html);

        // /tours (sin categoría) tampoco imprime nada.
        $this->assertStringNotContainsString('data-region-seo-content', $this->get('/es/tours')->assertOk()->getContent());
    }

    public function test_og_and_twitter_image_use_region_seo_image_absolute(): void
    {
        $this->region(['seo_image' => 'regions/seo/lima.webp']);

        $html = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();

        $expected = asset('storage/regions/seo/lima.webp');
        $this->assertStringContainsString('<meta property="og:image" content="'.$expected.'">', $html);
        $this->assertStringContainsString('<meta name="twitter:image" content="'.$expected.'">', $html);
        $this->assertStringStartsWith('http', $expected);
    }

    public function test_og_image_falls_back_to_generic_without_seo_image(): void
    {
        $this->region();

        $html = $this->get('/es/tours/categoria/lima')->assertOk()->getContent();

        $this->assertStringContainsString('<meta property="og:image" content="'.asset('assets/banners/banner-hero.jpg').'">', $html);
    }

    public function test_image_alt_uses_custom_value_or_generates_per_locale(): void
    {
        $r = $this->region(['image_alt_es' => 'Tours en Lima – Plaza Mayor y Catedral de Lima']);

        app()->setLocale('es');
        $this->assertSame('Tours en Lima – Plaza Mayor y Catedral de Lima', $r->image_alt);

        // Sin alt en EN/PT: se genera en el idioma de la visita, no se usa el español.
        app()->setLocale('en');
        $this->assertSame('Tours in Lima', $r->image_alt);
        app()->setLocale('pt');
        $this->assertSame('Tours em Lima', $r->image_alt);

        $r2 = $this->region(['slug' => 'ica', 'name_es' => 'Ica', 'name_en' => 'Ica', 'name_pt' => 'Ica']);
        app()->setLocale('es');
        $this->assertSame('Tours en Ica', $r2->image_alt);
    }

    // ── Conversión a WebP ─────────────────────────────────────────────────

    private function temp(string $bytes, string $name = 't.bin'): TemporaryUploadedFile
    {
        Storage::disk('local')->put('livewire-tmp/'.$name, $bytes);

        return new TemporaryUploadedFile($name, 'local');
    }

    public function test_large_image_is_converted_to_webp_within_1600px_long_side(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD con WebP requerido.');
        }
        Storage::fake('public');
        Storage::fake('local');

        $img = imagecreatetruecolor(2400, 3200); // vertical: el lado largo manda
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $path = ImageOptimizer::store($this->temp($bytes, 'big.jpg'), 'regions/hero', 1600, 82, 'public', 1600);

        $this->assertStringEndsWith('.webp', $path);
        [$w, $h, $type] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame(IMAGETYPE_WEBP, $type);
        $this->assertLessThanOrEqual(1600, max($w, $h));
        $this->assertSame(1600, $h);
    }

    public function test_heic_upload_is_rejected_with_clear_message(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);

        try {
            ImageOptimizer::store($this->temp($heic, 'iphone.heic'), 'regions/hero', 1600, 82, 'public', 1600);
            $this->fail('Debió rechazar el HEIC.');
        } catch (HeicNotSupportedException $e) {
            $this->assertStringContainsString('HEIC', $e->getMessage());
            $this->assertStringContainsString('JPG', $e->getMessage());
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
