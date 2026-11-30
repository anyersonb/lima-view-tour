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
     * PROPUESTA, VALIDAR con el cliente/SEO (no hay spec-seo.md aún).
     * Cada fila: palabras que deben aparecer TODAS en el slug del artículo
     * (ES/EN/PT) => destino ['tour' => slug] o ['region' => slug].
     */
    private const MAP = [
        'Líneas de Nazca'              => ['keys' => ['nazca'],                  'to' => ['tour' => 'nazca-full-day']],
        'Desierto en Perú'             => ['keys' => ['desierto'],               'to' => ['region' => 'ica']],
        'Ruinas y pirámides en Lima'   => ['keys' => ['ruinas', 'piramides'],    'to' => ['tour' => 'lima-ancestral-colonial']],
        'Catacumbas de Lima'           => ['keys' => ['catacumbas'],             'to' => ['tour' => 'city-tour-lima-catacumbas']],
        'Comida típica de Lima'        => ['keys' => ['comida'],                 'to' => ['region' => 'lima']],
        'Cómo llegar a Huacachina'     => ['keys' => ['huacachina'],             'to' => ['tour' => 'huacachina-paracas-full-day']],
        'Mejor época para Machu Picchu' => ['keys' => ['machu', 'epoca'],        'to' => ['tour' => 'machu-picchu-full-day']],
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry');
        $this->info($dry ? 'Modo --dry: no se guarda nada.' : 'Aplicando cambios.');
        $this->warn('Mapa = PROPUESTA, validar antes de usar en producción.');

        $posts = BlogPost::query()->get();
        $changed = 0;

        foreach (self::MAP as $name => $row) {
            $matches = $posts->filter(function (BlogPost $p) use ($row): bool {
                $slugs = strtolower(implode(' ', array_filter([$p->slug, $p->slug_en, $p->slug_pt])));

                foreach ($row['keys'] as $k) {
                    if (! str_contains($slugs, $k)) {
                        return false;
                    }
                }

                return true;
            });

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

            if (isset($row['to']['tour'])) {
                $target = Tour::where('slug', $row['to']['tour'])->first();
                $col = 'related_tour_id';
                $desc = 'tour ' . $row['to']['tour'];
            } else {
                $target = Region::where('slug', $row['to']['region'])->first();
                $col = 'related_region_id';
                $desc = 'categoría ' . $row['to']['region'];
            }

            if (! $target) {
                $this->warn("[omitido] {$post->slug}: no existe el destino ({$desc})");
                continue;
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
