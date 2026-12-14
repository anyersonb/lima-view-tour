<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\OfferResource;
use App\Filament\Resources\TourResource\Pages\EditTour;
use App\Filament\Resources\TourResource\Pages\ListTours;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Limpieza del panel (14-dic-2026): se quitaron del formulario/tabla los controles
 * que ya no cambian nada en la web. Los valores guardados NO se borran: Settings::save
 * solo escribe lo que está en el formulario.
 */
class AdminDeadControlsRemovedTest extends TestCase
{
    use RefreshDatabase;

    private const DEAD_SETTINGS = [
        'stats_tours' => '+50',
        'home_stat_tours_label' => 'Tours únicos',
        'home_score_viator' => '4.8',
        'home_cta_sub_es' => 'Reserva ya',
        'home_sec_destinos_eyebrow_es' => 'MÁS VISITADOS',
        'home_destinos_footer_es' => 'Cierre',
        'home_sec_why_subtitle_es' => 'Subtítulo',
        'home_trust_banner_es' => 'Banner',
        'home_sec_reviews_subtitle_es' => 'Sub',
        'home_sec_faq_subtitle_es' => 'Sub',
        'home_reco_intro_es' => 'Intro',
        'home_sec_types_title_es' => 'Tipos',
        'home_sec_exp_title_es' => 'Exp',
        'home_swipe_hint_es' => 'Desliza',
        'home_destino_img_1' => 'home/destino.jpg',
        'site_tagline_es' => 'Tagline',
        'contact_phone_secondary' => '+51 999 999 999',
        'reviews_google_rating' => '4.9',
    ];

    private const DEAD_FIELDS = [
        'stats_tours', 'home_stat_tours_label', 'home_score_viator', 'home_score_tripadvisor',
        'home_cta_sub_es', 'home_sec_destinos_eyebrow_es', 'home_destinos_footer_es', 'home_destinos',
        'home_sec_why_eyebrow_es', 'home_sec_why_subtitle_es', 'home_trust_banner_es', 'home_why_items',
        'home_sec_types_title_es', 'home_tour_type_tabs', 'home_footer_features', 'home_sec_exp_title_es',
        'home_swipe_hint_es', 'home_exp_tours', 'home_sec_reviews_eyebrow_es', 'home_sec_reviews_subtitle_es',
        'home_sec_faq_subtitle_es', 'home_reco_intro_es', 'home_reco_items', 'home_destino_img_1',
        'home_tourtype_img_1', 'home_exp_img_1', 'site_tagline_es', 'site_tagline_en',
        'contact_phone_secondary', 'reviews_google_rating', 'reviews_tripadvisor_count',
    ];

    private const LIVE_FIELDS = [
        'home_featured_tours', 'home_sec_featured_title_es', 'home_sec_featured_eyebrow_es',
        'home_sec_destinos_title_es', 'home_sec_why_title_es', 'home_sec_reviews_title_es',
        'home_sec_faq_title_es', 'home_faqs', 'home_choose_items', 'home_sec_choose_title_es',
        'home_sec_cities_title_es', 'home_cta_title_es', 'home_hero_image', 'stats_rating', 'stats_years',
        'home_stat_travelers', 'home_search_chips', 'home_guides_posts', 'home_star_tour_id',
        'home_compare_tour_a', 'contact_phone', 'booking_notification_email',
    ];

    private function admin(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
    }

    public function test_settings_form_no_longer_has_dead_fields_but_keeps_live_ones(): void
    {
        $this->admin();
        $test = Livewire::test(Settings::class)->assertOk();

        foreach (self::DEAD_FIELDS as $field) {
            $test->assertFormFieldDoesNotExist($field);
        }
        foreach (self::LIVE_FIELDS as $field) {
            $test->assertFormFieldExists($field);
        }
    }

    public function test_saving_settings_does_not_erase_values_of_removed_fields(): void
    {
        $this->admin();
        foreach (self::DEAD_SETTINGS as $k => $v) {
            Setting::set($k, $v);
        }
        Setting::set('home_featured_tours', json_encode([['tour_id' => 7]]));

        Livewire::test(Settings::class)
            ->call('save')
            ->assertHasNoErrors();

        foreach (self::DEAD_SETTINGS as $k => $v) {
            $this->assertSame($v, Setting::get($k), "El valor de {$k} se perdió al guardar Ajustes.");
        }
    }

    public function test_tour_list_and_edit_load_and_save_keep_hidden_columns(): void
    {
        $this->admin();
        $tour = Tour::factory()->create([
            'is_published' => true, 'slug_en' => null, 'slug_pt' => null,
            'featured_order' => 3, 'show_most_sold' => true, 'show_top_rated' => true,
        ]);

        Livewire::test(ListTours::class)->assertOk()->assertCanSeeTableRecords([$tour]);

        Livewire::test(EditTour::class, ['record' => $tour->getKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('featured_order')
            ->assertFormFieldDoesNotExist('rating')
            ->assertFormFieldDoesNotExist('reviews_count')
            ->assertFormFieldDoesNotExist('show_most_sold')
            ->assertFormFieldDoesNotExist('show_top_rated')
            ->assertFormFieldDoesNotExist('badge_type')
            ->assertFormFieldDoesNotExist('return_time')
            ->assertFormFieldDoesNotExist('seo_keywords')
            ->assertFormFieldExists('order')
            ->assertFormFieldExists('is_featured')
            ->call('save')
            ->assertHasNoFormErrors();

        $tour->refresh();
        $this->assertSame(3, (int) $tour->featured_order);
        $this->assertTrue((bool) $tour->show_most_sold);
        $this->assertTrue((bool) $tour->show_top_rated);
    }

    public function test_offers_hidden_from_menu_and_category_icon_removed(): void
    {
        $this->admin();
        $this->assertFalse(OfferResource::shouldRegisterNavigation());

        $cat = Category::factory()->create();
        Livewire::test(CategoryResource\Pages\EditCategory::class, ['record' => $cat->getKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('icon');
    }
}
