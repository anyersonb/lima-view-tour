<?php

namespace Tests\Feature;

use App\Models\Region;
use App\Models\Tour;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Auditoría pixel-perfect PROD (2-dic-2026): términos por modo de pago, relacionados por región,
 * CSP form-action del Pixel de Facebook y aviso de salida solo con horario propio.
 */
class PixelPerfectLogicTest extends TestCase
{
    use RefreshDatabase;

    public function test_terms_window_has_one_payment_row_per_mode_plus_suspension_and_howto(): void
    {
        $tour = Tour::factory()->create(['price' => 100.00, 'is_published' => true]);
        app(CartService::class)->add($tour, 2, 0, now()->addDays(10)->format('Y-m-d'));

        $html = $this->get(route('cart.index', ['locale' => 'es']))->assertOk()->getContent();

        foreach (['full', 'deposit', 'later'] as $mode) {
            $this->assertStringContainsString('data-cf-cond-mode="'.$mode.'"', $html);
        }
        $this->assertStringContainsString('Pagas el 50 % hoy como adelanto', $html);
        $this->assertStringContainsString('Si Lima View Tours suspende la salida', $html);
        $this->assertStringContainsString('Cómo solicitar un cambio o reembolso', $html);
    }

    public function test_terms_keys_exist_in_all_locales(): void
    {
        foreach (['es', 'en', 'pt'] as $l) {
            foreach (['cf_cond_pay_body_full', 'cf_cond_pay_body_deposit', 'cf_cond_pay_body_later', 'cf_cond_suspend', 'cf_cond_howto'] as $k) {
                $this->assertNotSame('checkout_ui.'.$k, __('checkout_ui.'.$k, [], $l), "$l/$k");
            }
        }
    }

    public function test_related_tours_prefer_same_region_and_only_then_fill_with_others(): void
    {
        $lima = Region::create(['slug' => 'lima', 'name_es' => 'Lima', 'is_active' => true]);
        $cusco = Region::create(['slug' => 'cusco', 'name_es' => 'Cusco', 'is_active' => true]);
        $main = Tour::factory()->create(['region_id' => $lima->id, 'is_published' => true]);
        $sameA = Tour::factory()->create(['region_id' => $lima->id, 'is_published' => true, 'title_es' => 'LimaRelA']);
        $sameB = Tour::factory()->create(['region_id' => $lima->id, 'is_published' => true, 'title_es' => 'LimaRelB']);
        Tour::factory()->create(['region_id' => $cusco->id, 'is_published' => true, 'title_es' => 'CuscoRelX']);

        $related = $this->get(route('tours.show', ['locale' => 'es', 'slug' => $main->slug]))->assertOk()->viewData('related');

        $ids = $related->pluck('id')->all();
        $this->assertSame([$sameA->id, $sameB->id], array_slice($ids, 0, 2));
        $this->assertNotContains($main->id, $ids);
        $this->assertSame('CuscoRelX', $related->last()->title_es);
    }

    public function test_csp_form_action_allows_facebook_pixel_only(): void
    {
        $csp = (string) $this->get(route('home', ['locale' => 'es']))->headers->get('Content-Security-Policy');
        preg_match("/form-action ([^;]+)/", $csp, $m);
        $this->assertStringContainsString('https://www.facebook.com', $m[1] ?? '');
        $this->assertStringNotContainsString('*.facebook.com', $m[1] ?? '');
    }

    public function test_single_slot_notice_not_shown_when_tour_has_no_own_departure_time(): void
    {
        $tour = Tour::factory()->create(['is_published' => true, 'departure_time' => null, 'departure_times' => null]);
        $html = $this->get(route('tours.show', ['locale' => 'es', 'slug' => $tour->slug]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Salida a las', $html);
    }

    public function test_includes_line_drops_duplicated_prefix(): void
    {
        $tour = Tour::factory()->create(['is_published' => true, 'includes_es' => ['Incluye guía oficial', 'Transporte']]);
        $html = $this->get(route('tours.show', ['locale' => 'es', 'slug' => $tour->slug]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Incluye: Incluye', $html);
        $this->assertStringContainsString('Incluye: guía oficial', $html);
    }
}
