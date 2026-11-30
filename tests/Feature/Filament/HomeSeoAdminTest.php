<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Models\BlogPost;
use App\Models\Region;
use App\Models\Tour;
use App\Models\User;
use App\Support\HomeFinalSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ajustes -> Home: tours destacados, texto SEO, guías del blog y alt del hero se guardan y se reflejan en el front.
 */
class HomeSeoAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_campos_existen_guardan_y_se_reflejan_en_los_datos_del_front(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        app()->setLocale('es');

        $lima = Region::create(['name_es' => 'Lima', 'slug' => 'lima', 'is_active' => true, 'order' => 1]);
        $a = Tour::factory()->create(['title_es' => 'Tour A', 'region_id' => $lima->id, 'is_published' => true]);
        $b = Tour::factory()->create(['title_es' => 'Tour B', 'region_id' => $lima->id, 'is_published' => true]);
        $post = BlogPost::create(['slug' => 'guia', 'title_es' => 'Guía uno', 'excerpt_es' => 'x', 'body_es' => '<p>x</p>', 'is_published' => true]);

        $c = Livewire::test(Settings::class)->assertOk();
        foreach (['home_featured_tours', 'home_guides_posts', 'home_guides_title_es', 'home_seo_title_es', 'home_seo_text_es', 'home_seo_text_en', 'home_seo_text_pt', 'home_hero_alt_es'] as $f) {
            $c->assertFormFieldExists($f);
        }

        $c->fillForm([
            'home_featured_tours' => [['tour_id' => $b->id], ['tour_id' => $a->id]],
            'home_guides_posts' => [['post_id' => $post->id]],
            'home_seo_title_es' => 'Título SEO',
            'home_seo_text_es' => '<p>Texto SEO.</p>',
        ])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['Tour B', 'Tour A'], array_column(HomeFinalSections::pickTours('es'), 'title'));
        $this->assertSame('Guía uno', HomeFinalSections::guides('es')[0]['title']);
        $this->assertSame('Título SEO', HomeFinalSections::seoText('es')['title']);

        // Vuelve a abrirse con lo guardado (el repetidor se rehidrata).
        Livewire::test(Settings::class)->assertFormSet(['home_seo_title_es' => 'Título SEO']);
    }
}
