<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\Tour;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Carrito/checkout final (maqueta Final_final_carrito, 25-nov-2026): solo pago del 100 %,
 * "recojo pendiente de coordinar", validación de servidor y datos reales en las ventanas.
 */
class CheckoutFinalTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALE = 'es';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'booking.only_full_payment' => true,
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
        ]);
    }

    private function addTour(array $attrs = []): Tour
    {
        $tour = Tour::factory()->create($attrs + ['price' => 100.00, 'is_published' => true]);
        app(CartService::class)->add($tour, 2, 0, now()->addDays(10)->format('Y-m-d'));

        return $tour;
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'culqi_token' => 'tkn_test_abc123',
            'customer_name' => 'Juan Pérez',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
            'accept_terms' => '1',
            'pickup_point' => 'Hotel Miraflores, Av. Larco 123',
            'pickup_pending' => 0,
            'tour_language' => 'en',
        ], $o);
    }

    private function fakeApproved(): void
    {
        Http::fake(['api.culqi.com/v2/charges' => Http::response([
            'object' => 'charge', 'id' => 'chr_final_ok', 'currency_code' => 'USD',
            'outcome' => ['type' => 'venta_exitosa', 'code' => 'AUT0000'],
        ], 201)]);
    }

    private function charge(array $o = [])
    {
        return $this->postJson(route('checkout.culqi.charge', ['locale' => self::LOCALE]), $this->payload($o));
    }

    public function test_page_renders_full_header_only_card_and_no_deposit_or_later_or_apple_pay(): void
    {
        $this->addTour();
        $html = $this->get(route('cart.index', ['locale' => self::LOCALE]))->assertOk()->getContent();

        $this->assertStringContainsString('class="site-header"', $html);
        $this->assertStringContainsString('checkout-final.css', $html);
        $this->assertStringContainsString('Tarjeta de crédito o débito', $html);
        $this->assertStringNotContainsString('Apple Pay', $html);
        $this->assertStringNotContainsString('name="payment_mode"', $html);
        $this->assertStringNotContainsString('50%', $html);
        $this->assertStringNotContainsString('VISTA PREVIA', $html);
        $this->assertStringContainsString('US$200.00', $html);
    }

    public function test_discount_only_shows_when_price_before_is_higher(): void
    {
        $this->addTour(['price' => 100.00, 'price_before' => 125.00]);
        $html = $this->get(route('cart.index', ['locale' => self::LOCALE]))->getContent();
        $this->assertStringContainsString('cf-discount-pill', $html);
        $this->assertStringContainsString('−20%', $html);

        app(CartService::class)->clear();
        $this->addTour(['price' => 100.00, 'price_before' => null]);
        $html = $this->get(route('cart.index', ['locale' => self::LOCALE]))->getContent();
        $this->assertStringNotContainsString('class="cf-discount-pill"', $html);
        $this->assertStringNotContainsString('class="cf-old-price"', $html);
    }

    public function test_empty_cart_shows_recommended_real_tours(): void
    {
        Tour::factory()->create(['title_es' => 'Tour Real Uno', 'is_published' => true]);
        $html = $this->get(route('cart.index', ['locale' => self::LOCALE]))->assertOk()->getContent();
        $this->assertStringContainsString('Tu carrito está vacío', $html);
        $this->assertStringContainsString('Tour Real Uno', $html);
    }

    public function test_deposit_request_is_charged_as_full(): void
    {
        Mail::fake();
        $this->addTour();
        $this->fakeApproved();

        $this->charge(['payment_mode' => 'deposit'])->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/charges') && $r['amount'] === 20000);
        $b = Booking::where('payment_reference', 'chr_final_ok')->firstOrFail();
        $this->assertSame('paid', $b->payment_status);
        $this->assertSame('en', $b->tour_language);
        Mail::assertSent(BookingConfirmed::class);
    }

    public function test_pay_later_is_rejected_on_the_web(): void
    {
        $this->addTour();
        $this->post(route('checkout.process', ['locale' => self::LOCALE]), [
            'payment_mode' => 'later', 'customer_name' => 'Juan Pérez', 'customer_email' => 'j@example.com',
            'customer_phone' => '+51987654321', 'accept_terms' => '1',
        ])->assertSessionHas('error');
        $this->assertSame(0, Booking::count());
    }

    public function test_pickup_pending_is_stored_as_coordinate_later(): void
    {
        Mail::fake();
        $this->addTour();
        $this->fakeApproved();

        $this->charge(['pickup_point' => '', 'pickup_pending' => 1])->assertOk();

        $this->assertSame('Recojo pendiente de coordinar', Booking::firstOrFail()->pickup_point);
    }

    public function test_server_requires_pickup_or_checkbox_and_full_name(): void
    {
        $this->addTour();

        $this->charge(['pickup_point' => '', 'pickup_pending' => 0])
            ->assertStatus(422)->assertJsonValidationErrors(['pickup_point']);
        $this->charge(['customer_name' => 'Juan'])
            ->assertStatus(422)->assertJsonValidationErrors(['customer_name']);
    }
}
