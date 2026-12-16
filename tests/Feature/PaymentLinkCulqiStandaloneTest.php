<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmed;
use App\Mail\BookingNotificationAdmin;
use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Setting;
use App\Models\Tour;
use App\Services\BookingCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesCulqiCharges;
use Tests\TestCase;

/**
 * Links de pago SUELTOS (los que crea el operador en "Links de pago") pagados con tarjeta (Culqi):
 * antes solo se podían pagar con PayPal. Mismo contrato que el flujo PayPal: monto SIEMPRE del
 * link, constancia durable del cobro, fecha no reservable rechazada ANTES de cobrar, una sola
 * reserva, y webhook de respaldo.
 */
class PaymentLinkCulqiStandaloneTest extends TestCase
{
    use FakesCulqiCharges;
    use RefreshDatabase;

    private string $webhookSecret = 'test_webhook_secret_for_phpunit';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
            'services.culqi.webhook_secret' => $this->webhookSecret,
            'services.paypal.client_id' => 'paypal-client-id',
            'services.paypal.mode' => 'sandbox',
        ]);
    }

    private function link(array $overrides = []): PaymentLink
    {
        return PaymentLink::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['price' => 150, 'is_published' => true, 'departure_time' => '09:00'])->id,
            'amount' => 150.00,
            'adults' => 2,
            'children' => 0,
            'locale' => 'es',
        ], $overrides));
    }

    private function fakeCulqiApproved(string $id = 'chr_link_ok'): void
    {
        Http::fake([
            'api.culqi.com/v2/charges' => Http::response([
                'object' => 'charge',
                'id' => $id,
                'outcome' => ['type' => 'venta_exitosa'],
            ], 201),
        ]);
    }

    private function pay(PaymentLink $link, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), array_merge([
            'culqi_token' => 'tkn_test_link',
            'customer_name' => 'Juan Pérez',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
        ], $body));
    }

    // ── Pago correcto ───────────────────────────────────────────

    public function test_standalone_link_is_paid_by_card_and_creates_one_confirmed_booking(): void
    {
        Mail::fake();
        $link = $this->link();
        $this->fakeCulqiApproved('chr_link_1');

        $this->pay($link)->assertOk()->assertJson(['success' => true])->assertJsonStructure(['redirect']);

        $this->assertSame(1, Booking::count());
        $booking = Booking::first();
        $this->assertSame('confirmed', $booking->status);
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('payment_link', $booking->payment_method);
        $this->assertSame('chr_link_1', $booking->payment_reference);
        $this->assertEquals(150.00, (float) $booking->total_price);
        $this->assertSame('juan@example.com', $booking->customer_email);
        $this->assertSame('Juan Pérez', $booking->customer_name);

        $link->refresh();
        $this->assertSame('paid', $link->status);
        $this->assertSame('chr_link_1', $link->culqi_charge_id);
        $this->assertSame($booking->id, $link->booking_id);
        $this->assertSame('juan@example.com', $link->buyer_email);
        $this->assertNotNull($link->paid_at);

        Mail::assertSent(BookingConfirmed::class, fn ($m) => $m->hasTo('juan@example.com'));
        Mail::assertSent(BookingNotificationAdmin::class);

        // Sesión lista para la página de gracias.
        $this->assertNotEmpty(session('last_bookings'));
        $this->assertTrue(session('conversion_pending'));
    }

    public function test_amount_always_comes_from_the_link_never_from_the_request(): void
    {
        Mail::fake();
        $link = $this->link(['amount' => 150.00]);
        $this->fakeCulqiApproved();

        $this->pay($link, ['amount' => 1, 'amount_cents' => 100, 'currency_code' => 'PEN', 'total' => 1])->assertOk();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/charges')
            && $r['amount'] === 15000
            && $r['currency_code'] === 'USD'
            && $r['email'] === 'juan@example.com'
            && $r['metadata']['kind'] === 'payment_link');
        $this->assertEquals(150.00, (float) Booking::first()->total_price);
    }

    // ── Validación de servidor ──────────────────────────────────

    public function test_buyer_name_email_and_phone_are_validated_on_the_server_before_charging(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake();

        $this->pay($link, ['customer_name' => ''])->assertStatus(422)->assertJsonValidationErrors('customer_name');
        $this->pay($link, ['customer_email' => 'no-es-correo'])->assertStatus(422)->assertJsonValidationErrors('customer_email');
        $this->pay($link, ['customer_phone' => '12ab'])->assertStatus(422)->assertJsonValidationErrors('customer_phone');
        $this->pay($link, ['customer_email' => ''])->assertStatus(422);
        $this->pay($link, ['culqi_token' => 'bad token <script>'])->assertStatus(422)->assertJsonValidationErrors('culqi_token');

        Http::assertNothingSent();
        $this->assertSame(0, Booking::count());
        $this->assertSame('pending', $link->fresh()->status);
    }

    public function test_unknown_code_is_404_and_nothing_is_charged(): void
    {
        Http::fake();

        $this->postJson(route('payment-links.culqi.charge', ['code' => str_repeat('x', 40)]), ['culqi_token' => 'tkn_x'])->assertStatus(404);

        Http::assertNothingSent();
    }

    // ── Rechazo y duplicados ────────────────────────────────────

    public function test_declined_card_leaves_the_link_open_and_creates_nothing(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake([
            'api.culqi.com/v2/charges' => Http::response([
                'object' => 'error', 'type' => 'card_error', 'code' => 'card_declined',
                'decline_code' => 'insufficient_funds', 'user_message' => 'sin fondos',
            ], 400),
        ]);

        $this->pay($link)->assertStatus(402)->assertJson(['code' => 'card_declined']);

        $this->assertSame(0, Booking::count());
        $link->refresh();
        $this->assertSame('pending', $link->status);
        $this->assertNull($link->culqi_charge_id);
        Mail::assertNothingSent();
    }

    public function test_double_submit_charges_once_and_creates_one_booking(): void
    {
        Mail::fake();
        $link = $this->link();
        $this->fakeCulqiApproved();

        $this->pay($link)->assertOk();
        $this->pay($link, ['culqi_token' => 'tkn_second'])->assertStatus(422);

        Http::assertSentCount(1);
        $this->assertSame(1, Booking::count());
    }

    public function test_a_charge_already_in_flight_blocks_a_parallel_one(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake();
        $lock = \Illuminate\Support\Facades\Cache::lock($link->chargeLockKey(), 90);
        $this->assertTrue($lock->get());

        $this->pay($link)->assertStatus(409);

        Http::assertNothingSent();
        $lock->release();
    }

    // ── Fecha no reservable ─────────────────────────────────────

    public function test_a_past_departure_is_rejected_before_charging(): void
    {
        Mail::fake();
        $link = $this->link(['travel_date' => now()->subDays(2)->toDateString()]);
        Http::fake();

        $this->pay($link)->assertStatus(422)->assertJson(['message' => __('booking.date_outdated')]);

        Http::assertNothingSent();
        $this->assertSame(0, Booking::count());
        $this->assertSame('pending', $link->fresh()->status);
    }

    public function test_a_blocked_date_is_rejected_before_charging(): void
    {
        Mail::fake();
        $date = now()->addDays(5)->toDateString();
        $link = $this->link(['travel_date' => $date]);
        BlockedDate::create(['weekday' => \Illuminate\Support\Carbon::parse($date)->dayOfWeek, 'tour_id' => $link->tour_id, 'reason' => 'Cerrado']);
        Http::fake();

        $this->pay($link)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(0, Booking::count());
    }

    public function test_a_future_date_is_booked_with_that_date(): void
    {
        Mail::fake();
        $date = now()->addDays(6)->toDateString();
        $link = $this->link(['travel_date' => $date]);
        $this->fakeCulqiApproved();

        $this->pay($link)->assertOk();

        $this->assertSame($date, Booking::first()->travel_date->toDateString());
    }

    // ── PayPal oculto / respaldo ────────────────────────────────

    public function test_with_card_active_paypal_is_hidden_when_the_admin_hides_it(): void
    {
        Setting::set('paypal_visible', '0');
        $link = $this->link();

        $page = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk();
        $page->assertSee('pl-culqi-btn', false);
        $page->assertDontSee('id="paypal-buttons"', false);

        // El servidor también rechaza crear la orden (no solo se esconde el botón).
        Http::fake();
        $this->postJson(route('payment-links.paypal.create', ['code' => $link->code]))->assertStatus(403)->assertJson(['code' => 'paypal_disabled']);
        Http::assertNothingSent();
    }

    public function test_with_card_active_paypal_shows_when_the_admin_has_it_visible(): void
    {
        Setting::set('paypal_visible', '1');
        $link = $this->link();

        $page = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk();
        $page->assertSee('pl-culqi-btn', false);
        $page->assertSee('id="paypal-buttons"', false);
    }

    public function test_when_card_is_off_the_paypal_fallback_is_kept_even_if_hidden(): void
    {
        config(['services.culqi.enabled' => false]);
        Setting::set('paypal_visible', '0');
        $link = $this->link();

        $page = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk();
        $page->assertDontSee('pl-culqi-btn', false);
        $page->assertSee('id="paypal-buttons"', false);

        // Y sin tarjeta no se puede pagar por Culqi.
        Http::fake();
        $this->pay($link)->assertStatus(503);
        Http::assertNothingSent();
    }

    // ── Cobrado pero sin reserva + webhook de respaldo ──────────

    public function test_charged_but_booking_creation_failing_leaves_a_durable_trace_and_the_webhook_completes_it_once(): void
    {
        Mail::fake();
        $link = $this->link();
        $this->fakeCulqiApproved('chr_orphan_1');

        // La creación de la reserva revienta DESPUÉS del cobro.
        $this->app->bind(BookingCreationService::class, fn () => new class extends BookingCreationService {
            public function createBookings(...$args): \Illuminate\Support\Collection
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->pay($link)->assertOk()->assertJson(['success' => false, 'code' => 'payment_captured_booking_pending', 'reference' => 'chr_orphan_1']);

        $link->refresh();
        $this->assertSame('paid', $link->status);
        $this->assertSame('chr_orphan_1', $link->culqi_charge_id);
        $this->assertSame('juan@example.com', $link->buyer_email);
        $this->assertSame('Juan Pérez', $link->buyer_name);
        $this->assertNull($link->booking_id);
        $this->assertSame(0, Booking::count());

        // El comprador no puede volver a pagar.
        Http::fake();
        $this->pay($link)->assertStatus(422);
        Http::assertNothingSent();

        // Vuelve el servicio normal y llega el webhook de Culqi: completa la reserva.
        $this->app->forgetInstance(BookingCreationService::class);
        $this->app->bind(BookingCreationService::class, fn () => new BookingCreationService());

        $payload = json_encode(['type' => 'charge.creation.succeeded', 'data' => ['id' => 'chr_orphan_1'], 'object' => 'event']);
        $this->webhook($payload)->assertOk();

        $this->assertSame(1, Booking::count());
        $booking = Booking::first();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('chr_orphan_1', $booking->payment_reference);
        $this->assertSame('juan@example.com', $booking->customer_email);
        $this->assertSame($booking->id, $link->fresh()->booking_id);
        Mail::assertSent(BookingConfirmed::class, 1);

        // El mismo webhook otra vez (Culqi reintenta): no duplica.
        $this->webhook($payload)->assertOk();
        $this->assertSame(1, Booking::count());
        Mail::assertSent(BookingConfirmed::class, 1);
    }

    public function test_webhook_does_not_duplicate_a_booking_the_sync_flow_already_created(): void
    {
        Mail::fake();
        $link = $this->link();
        $this->fakeCulqiApproved('chr_dup_1');
        $this->pay($link)->assertOk();

        $this->webhook(json_encode(['type' => 'charge.succeeded', 'data' => ['id' => 'chr_dup_1']]))->assertOk();

        $this->assertSame(1, Booking::count());
    }

    public function test_webhook_without_buyer_data_does_not_invent_a_booking(): void
    {
        $link = $this->link(['status' => 'paid', 'paid_at' => now(), 'culqi_charge_id' => 'chr_nobuyer']);

        $this->webhook(json_encode(['type' => 'charge.creation.succeeded', 'data' => ['id' => 'chr_nobuyer']]))->assertOk();

        $this->assertSame(0, Booking::count());
        $this->assertNull($link->fresh()->booking_id);
    }

    private function webhook(string $payload): \Illuminate\Testing\TestResponse
    {
        $this->fakeCulqiLookup();

        return $this->call('POST', route('webhooks.culqi'), [], [], [], [
            'HTTP_X-Culqi-Signature' => hash_hmac('sha256', $payload, $this->webhookSecret),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }
}
