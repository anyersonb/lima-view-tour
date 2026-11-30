<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Flujo ÍNDICE (ESPASEO #10/#15): /ingresar noindex,follow y fuera del sitemap; home con rwg_token canónica limpia. */
class SeoIndiceIngresarTest extends TestCase
{
    use RefreshDatabase;

    /** @dataProvider locales */
    public function test_ingresar_es_noindex_follow(string $l): void
    {
        $r = $this->get("/{$l}/ingresar")->assertOk();
        $html = $r->getContent();
        $this->assertSame(1, preg_match_all('/<meta name="robots"/', $html));
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $html);
        $this->assertStringNotContainsString('index,follow,max-image', $html);
        $this->assertStringContainsString('noindex', $r->headers->get('X-Robots-Tag'));
    }

    public function test_sitemap_no_lista_urls_privadas(): void
    {
        $xml = $this->get('/sitemap.xml')->assertOk()->getContent();
        foreach (['ingresar', 'mi-cuenta', 'carrito', 'checkout', 'gracias', 'pagar', 'mi-reserva', 'recuperar', 'registro'] as $p) {
            $this->assertStringNotContainsString($p, $xml, "El sitemap lista /{$p}");
        }
    }

    /** @dataProvider locales */
    public function test_home_con_rwg_token_canonical_limpio_e_indexable(string $l): void
    {
        $html = $this->get("/{$l}?rwg_token=abc")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="[^"?]*/'.$l.'">#', $html);
        $this->assertStringNotContainsString('rwg_token', substr($html, 0, (int) strpos($html, '</head>')));
        $this->assertStringNotContainsString('noindex', substr($html, 0, (int) strpos($html, '</head>')));
    }

    public static function locales(): array
    {
        return [['es'], ['en'], ['pt']];
    }
}
