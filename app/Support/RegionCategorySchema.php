<?php

namespace App\Support;

use App\Models\Region;

/**
 * JSON-LD de /tours/categoria/{lima|ica|cusco}: BreadcrumbList + FAQPage.
 *
 * Las preguntas salen del "Contenido SEO" de la región (Admin → Regiones,
 * ES/EN/PT con fallback a ES, el mismo HTML que se ve en la página), con el
 * formato que carga el equipo: pregunta en negrita y respuesta después del
 * salto de línea, en el mismo párrafo:
 *
 *   <p><strong>¿Pregunta?</strong><br>Respuesta…</p>
 *
 * También acepta la pregunta en negrita sola en su párrafo y la respuesta en
 * el párrafo siguiente. Un párrafo en negrita que no termina en "?" (p. ej.
 * "Preguntas frecuentes sobre…") es un subtítulo y no cuenta como pregunta.
 * Sin preguntas válidas no se imprime FAQPage (solo el BreadcrumbList).
 */
class RegionCategorySchema
{
    /** @return array<int, array{question: string, answer: string}> */
    public static function faqs(?string $html): array
    {
        $html = trim((string) $html);
        if ($html === '') {
            return [];
        }

        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"?><div id="lvt-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('lvt-root');
        if (! $root) {
            return [];
        }

        $faqs = [];
        $pendingQuestion = null;

        foreach ((new \DOMXPath($dom))->query('.//p|.//li', $root) as $p) {
            [$question, $answer] = self::splitBlock($p);

            if ($question !== null && self::isQuestion($question)) {
                if ($answer !== '') {
                    $faqs[] = ['question' => $question, 'answer' => $answer];
                    $pendingQuestion = null;
                } else {
                    $pendingQuestion = $question; // la respuesta viene en el párrafo siguiente
                }

                continue;
            }

            $text = self::clean($p->textContent);
            if ($pendingQuestion !== null && $question === null && $text !== '') {
                $faqs[] = ['question' => $pendingQuestion, 'answer' => $text];
            }
            $pendingQuestion = null;
        }

        return $faqs;
    }

    /**
     * Si el bloque empieza con <strong>/<b>, devuelve [texto en negrita, resto del bloque].
     * Si no, [null, ''].
     *
     * @return array{0: ?string, 1: string}
     */
    private static function splitBlock(\DOMNode $block): array
    {
        $first = null;
        foreach ($block->childNodes as $child) {
            if ($child instanceof \DOMText && trim($child->textContent) === '') {
                continue;
            }
            $first = $child;
            break;
        }

        if (! $first instanceof \DOMElement || ! in_array(strtolower($first->nodeName), ['strong', 'b'], true)) {
            return [null, ''];
        }

        $rest = '';
        for ($n = $first->nextSibling; $n; $n = $n->nextSibling) {
            $rest .= strtolower($n->nodeName) === 'br' ? ' ' : $n->textContent;
        }

        return [self::clean($first->textContent), self::clean($rest)];
    }

    private static function isQuestion(string $text): bool
    {
        return $text !== '' && (str_ends_with($text, '?') || str_starts_with($text, '¿'));
    }

    private static function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @return array<string, mixed> JSON-LD con @graph (BreadcrumbList y, si hay preguntas, FAQPage)
     */
    public static function build(Region $region, string $categoria, string $locale): array
    {
        $pageUrl = route('tours.category', ['locale' => $locale, 'categoria' => $categoria]);
        $toursLabel = ['es' => 'Tours', 'en' => 'Tours', 'pt' => 'Tours'][$locale] ?? 'Tours';
        $homeLabel = ['es' => 'Inicio', 'en' => 'Home', 'pt' => 'Início'][$locale] ?? 'Inicio';

        $graph = [[
            '@type' => 'BreadcrumbList',
            '@id' => $pageUrl . '#breadcrumb',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $homeLabel, 'item' => route('home', ['locale' => $locale])],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $toursLabel, 'item' => route('tours.index', ['locale' => $locale])],
                ['@type' => 'ListItem', 'position' => 3, 'name' => PageSeo::toursHeading($categoria), 'item' => $pageUrl],
            ],
        ]];

        $faqs = self::faqs($region->seo_content_html);
        if ($faqs !== []) {
            $graph[] = [
                '@type' => 'FAQPage',
                '@id' => $pageUrl . '#faq',
                'url' => $pageUrl,
                'inLanguage' => $locale,
                'mainEntity' => array_map(fn ($f) => [
                    '@type' => 'Question',
                    'name' => $f['question'],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['answer']],
                ], $faqs),
            ];
        }

        return ['@context' => 'https://schema.org', '@graph' => $graph];
    }
}
