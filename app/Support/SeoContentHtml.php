<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Sanitizador de HTML para el "Contenido SEO" de las regiones (editor de texto del admin).
 *
 * Lista blanca estricta: h2, h3, h4, p, ul, ol, li, a, strong, em, br. Se RECONSTRUYE el HTML desde el
 * árbol DOM (nunca se imprime el original): cada texto se escapa y los atributos permitidos se reducen a
 * href (solo http/https/mailto/tel, rutas relativas o #ancla) y rel en los enlaces. Nada de script/style/on*.
 * Equivalencias: h1 -> h2 (un solo H1 por página), div -> p, b -> strong, i -> em.
 * Etiquetas fuera de la lista: se descarta la etiqueta y se conserva su texto, salvo script/style/iframe/
 * object/embed/svg/math/template/noscript, que se descartan con todo su contenido.
 */
final class SeoContentHtml
{
    private const ALLOWED = ['h2', 'h3', 'h4', 'p', 'ul', 'ol', 'li', 'a', 'strong', 'em', 'br'];

    private const MAP = ['h1' => 'h2', 'div' => 'p', 'b' => 'strong', 'i' => 'em'];

    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link'];

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $doc->getElementsByTagName('body')->item(0);
        $out = $body ? self::children($body) : '';

        // Sin texto visible (p. ej. "<p></p>" o "<p><br></p>") = vacío: no se imprime nada.
        return trim(strip_tags($out)) === '' ? '' : trim($out);
    }

    private static function children(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child);
        }

        return $out;
    }

    private static function node(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        if (! $node instanceof DOMElement) {
            return ''; // comentarios, instrucciones de proceso, etc.
        }

        $name = strtolower($node->nodeName);

        if (in_array($name, self::DROP_WITH_CONTENT, true)) {
            return '';
        }

        $name = self::MAP[$name] ?? $name;

        if (! in_array($name, self::ALLOWED, true)) {
            return self::children($node);
        }

        if ($name === 'br') {
            return '<br>';
        }

        $inner = self::children($node);

        if ($name === 'a') {
            $href = self::safeHref($node->getAttribute('href'));
            if ($href === null) {
                return $inner;
            }
            $rel = preg_match('#^(https?:)?//#i', $href) === 1 ? ' rel="noopener noreferrer"' : '';

            return '<a href="'.htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"'.$rel.'>'.$inner.'</a>';
        }

        return "<{$name}>{$inner}</{$name}>";
    }

    private static function safeHref(string $href): ?string
    {
        // Quita espacios y caracteres de control que los navegadores ignoran dentro del esquema ("java\tscript:").
        $href = trim(preg_replace('/[\x00-\x20\x7F]+/u', '', $href) ?? '');

        if ($href === '') {
            return null;
        }

        if (preg_match('#^(https?://|mailto:|tel:)#i', $href) === 1) {
            return $href;
        }

        // Relativo (/ruta, ruta, ?q, #ancla): válido solo si NO declara un esquema propio.
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $href) === 1) {
            return null;
        }

        // "//host" (protocolo relativo) se acepta como externo.
        return $href;
    }
}
