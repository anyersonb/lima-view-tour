<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use App\Models\Region;
use App\Models\Tour;
use Illuminate\Console\Command;

/**
 * Asigna el CTA "Tour relacionado" a los artículos objetivo del sprint SEO.
 *
 * Idempotente: solo rellena artículos que NO tienen tour ni categoría cargados
 * (nunca pisa lo que el redactor eligió en el admin). Con --dry solo lista.
 * Pensado para correr en local o, supervisado, en prod (no se ejecuta solo).
 */
class BlogRelatedCta extends Command
{
    protected $signature = 'lvt:blog-related-cta {--dry : Solo lista los cambios, no guarda nada}';

    protected $description = 'Asigna el tour/categoría relacionado (CTA) a los artículos objetivo del blog (solo campos vacíos)';

    /**
     * Mapa del item 6 de spec-seo.md (slugs REALES de prod).
     * 'slug' = slug ES exacto del artículo; 'keys' = fallback por palabras clave
     * (TODAS deben aparecer en el slug ES/EN/PT). 'to' = destinos por orden:
     * el primero que exista (el tour, además, publicado) gana; el resto es respaldo.
     */
    private const MAP = [
        'Líneas de Nazca' => ['slug' => 'lineas-de-nazca-que-son-y-como-verlas', 'keys' => ['nazca'], 'to' => [
            ['tour' => 'las-enigmaticas-lineas-de-nazca-el-oasis-de-huacachina'], ['region' => 'ica'],
        ]],
        'Desierto en Perú' => ['slug' => 'desierto-en-peru-oasis-dunas', 'keys' => ['desierto'], 'to' => [
            ['tour' => 'tour-oasis-huacachina-picnic-atardecer-buggy'], ['region' => 'ica'],
        ]],
        'Ruinas y pirámides en Lima' => ['slug' => 'ruinas-y-piramides-en-lima', 'keys' => ['ruinas', 'piramides'], 'to' => [
            ['tour' => 'excursion-al-santuario-de-pachacamac-museo-con-recojo-a-hotel'], ['region' => 'lima'],
        ]],
        'Catacumbas de Lima' => ['slug' => 'catacumbas-de-lima-convento-san-francisco', 'keys' => ['catacumbas'], 'to' => [
            ['tour' => 'city-tour-en-lima-con-visita-a-las-catacumbas'], ['region' => 'lima'],
        ]],
        'Comida típica de Lima' => ['slug' => 'comida-tipica-de-lima-que-comer', 'keys' => ['comida'], 'to' => [
            ['region' => 'lima'], ['tour' => 'full-day-lima-ancestral-colonial-y-moderna'],
        ]],
        'Cómo llegar a Huacachina' => ['slug' => 'como-llegar-a-huacachina-desde-lima', 'keys' => ['huacachina'], 'to' => [
            ['tour' => 'tour-de-dia-completo-al-oasis-de-huacachina-islas-ballestas-en-paracas-2'],
            ['tour' => 'tour-privado-huacachina-islas-ballestas-atardecer-buggy-can-am'],
        ]],
        'Mejor época para Machu Picchu' => ['slug' => 'mejor-epoca-para-visitar-machu-picchu', 'keys' => ['machu', 'epoca'], 'to' => [
            ['tour' => 'machu-picchu-2-dias-1-noches'], ['tour' => 'conoce-machu-picchu-si-no-tienes-entrada'], ['region' => 'cusco'],
        ]],
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $this->info($dry ? 'Modo --dry: no se guarda nada.' : 'Aplicando cambios.');

        $posts = BlogPost::query()->get();
        $changed = 0;

        foreach (self::MAP as $name => $row) {
            $matches = $posts->filter(fn (BlogPost $p): bool => $p->slug === $row['slug']);

            if ($matches->isEmpty()) {
                // Fallback por palabras clave en el slug ES/EN/PT.
                $matches = $posts->filter(function (BlogPost $p) use ($row): bool {
                    $slugs = strtolower(implode(' ', array_filter([$p->slug, $p->slug_en, $p->slug_pt])));

                    foreach ($row['keys'] as $k) {
                        if (! str_contains($slugs, $k)) {
                            return false;
                        }
                    }

                    return true;
                });
            }

            if ($matches->count() !== 1) {
                $this->warn("[omitido] {$name}: " . ($matches->isEmpty() ? 'no hay artículo con ese slug' : 'varios artículos coinciden (' . $matches->pluck('slug')->implode(', ') . ')'));
                continue;
            }

            /** @var BlogPost $post */
            $post = $matches->first();

            if ($post->related_tour_id || $post->related_region_id) {
                $this->line("[ya tiene CTA] {$post->slug}: no se toca");
                continue;
            }

            $target = null;
            $col = null;
            $desc = '';
            $skipped = [];

            foreach ($row['to'] as $i => $opt) {
                if (isset($opt['tour'])) {
                    $found = Tour::where('slug', $opt['tour'])->where('is_published', true)->first();
                    $label = 'tour ' . $opt['tour'];
                    $c = 'related_tour_id';
                } else {
                    $found = Region::where('slug', $opt['region'])->first();
                    $label = 'categoría ' . $opt['region'];
                    $c = 'related_region_id';
                }

                if ($found) {
                    $target = $found;
                    $col = $c;
                    $desc = $label . ($i === 0 ? ' (recomendado)' : ' (respaldo)');
                    break;
                }

                $skipped[] = $label;
            }

            if (! $target) {
                $this->warn("[omitido] {$post->slug}: ningún destino existe/publicado (" . implode(', ', $skipped) . ')');
                continue;
            }

            if ($skipped) {
                $desc .= ', porque no existe/publicado: ' . implode(', ', $skipped);
            }

            $this->info("[asignar] {$post->slug} -> {$desc}");
            $changed++;

            if (! $dry) {
                $post->{$col} = $target->id;
                $post->save();
            }
        }

        $this->line(($dry ? 'Cambios que se harían: ' : 'Artículos actualizados: ') . $changed);

        return self::SUCCESS;
    }
}
