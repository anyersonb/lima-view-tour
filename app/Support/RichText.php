<?php

namespace App\Support;

/**
 * Texto enriquecido SEGURO para los textos que escribe el equipo en el admin (28-nov-2026).
 * Se escapa TODO con e() y solo después se convierten dos marcas propias:
 *   - **texto**  -> <strong>texto</strong>
 *   - la frase "consúltanos por WhatsApp" (y variantes ES/EN/PT) -> enlace al WhatsApp de la empresa.
 * Nunca se emite HTML crudo del admin. El resultado es seguro para imprimir con {!! !!}.
 */
final class RichText
{
    private const WA_PATTERN = '/((?:cons[uú]ltanos|consulta|escr[ií]benos|ask us|contact us|message us|consulte-nos|fale conosco|escreva)[^.,;<]{0,24}?WhatsApp)/iu';

    public static function html(?string $text, ?string $whatsappUrl = null, bool $linkWhatsapp = true): string
    {
        $esc = e((string) $text);

        // Negritas: se parte por **...** sin cruzar saltos de línea.
        $esc = preg_replace('/\*\*(?=\S)([^\r\n]*?\S)\*\*/u', '<strong>$1</strong>', $esc) ?? $esc;

        if ($linkWhatsapp && $whatsappUrl) {
            // Solo fuera de etiquetas ya creadas: la frase no puede contener '<' (ver patrón).
            $esc = preg_replace(
                self::WA_PATTERN,
                '<a href="'.e($whatsappUrl).'" target="_blank" rel="noopener noreferrer">$1</a>',
                $esc,
                1
            ) ?? $esc;
        }

        // Una marca ** sin pareja (p. ej. texto recortado) no debe verse suelta.
        $esc = str_replace('**', '', $esc);

        return nl2br($esc);
    }

    /** Texto plano sin las marcas ** (para meta/alt/aria). */
    public static function plain(?string $text): string
    {
        return str_replace('**', '', (string) $text);
    }

    /**
     * Texto plano para extractos (sheet, finder, llms.txt): sin HTML, sin marcas markdown
     * (**, *, _, #, viñetas, `código`, [txt](url)) y con espacios colapsados. No pierde texto.
     */
    public static function stripMarkdown(?string $text): string
    {
        $t = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\[([^\]\r\n]+)\]\((?:[^)\s]*)\)/u', '$1', $t) ?? $t;
        $t = preg_replace('/^[ \t]*(?:#{1,6}[ \t]+|>[ \t]?|[-*+•][ \t]+|\d+[.)][ \t]+)/mu', '', $t) ?? $t;
        $t = preg_replace('/(\*{1,3}|(?<![\p{L}\p{N}])_{1,3}|~~|`)(?=\S)([^\r\n]*?\S)\1(?![\p{L}\p{N}])/u', '$2', $t) ?? $t;
        $t = preg_replace('/\*+|(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])|`/u', '', $t) ?? $t;

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }
}
