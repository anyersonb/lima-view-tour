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
}
