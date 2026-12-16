<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmed;
use App\Mail\PaymentIncidentAdmin;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Services\BalancePaymentService;
use App\Services\CartService;
use App\Services\CulqiReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\FakesCulqiCharges;
use Tests\TestCase;

/**
 * Pentest 16-dic, H1: si la respuesta de Culqi se pierde, el cobro pudo hacerse. Nunca se dice "no se te
 * ha cobrado" ni se permite otro cobro; se concilia y siempre hay salida.
 */
class UncertainCulqiChargeTest extends TestCase
{
    use FakesCulqiCharges;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
            'services.culqi.webhook_secret' => 'secreto',
        ]);
    }

    private function link(array $o = []): PaymentLink
    {
        return PaymentLink::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['price' => 150, 'departure_time' => '09:00'])->id, 'amount' => 150, 'locale' => 'es',
        ], $o));
    }

    private function pay(PaymentLink $l, array $b = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('payment-links.culqi.charge', ['code' => $l->code]), array_merge([
            'culqi_token' => 'tkn_x', 'customer_name' => 'Juan Pérez', 'customer_email' => 'juan@example.com',
        ], $b));
    }

    /** @var list<array> cargos que "existen" en Culqi */
    private array $ledger = [];

    /** @var list<array> cobros que mandamos (Http::recorded no guarda los que terminan en excepción) */
    private array $posted = [];

    /**
     * Culqi de mentira. $charge: 'timeout' (cobra y se pierde la respuesta), 'timeout_sin_cobro',
     * 'ok', o una respuesta HTTP. GET /charges lista $ledger.
     */
    private function culqi(mixed $charge, bool $listWorks = true, bool $listHasMetadata = true): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['api.culqi.com/*' => function ($r) use ($charge, $listWorks, $listHasMetadata) {
            if ($r->method() === 'POST') {
                $this->posted[] = $r->data();
                $made = $this->culqiCharge('chr_'.(count($this->ledger) + 1).'_test', ['amount' => $r['amount'], 'email' => $r['email'], 'metadata' => $r['metadata']]);
                if (in_array($charge, ['timeout', 'ok'], true)) {
                    array_unshift($this->ledger, $made);
                }
                if ($charge === 'ok') {
                    return Http::response($made, 201);
                }
                if (is_string($charge)) {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return $charge;
            }

            $id = basename(parse_url($r->url(), PHP_URL_PATH));
            if ($id !== 'charges') {
                $hit = collect($this->ledger)->firstWhere('id', $id);

                return $hit ? Http::response($hit) : Http::response(['object' => 'error'], 404);
            }

            return $listWorks
                ? Http::response(['data' => array_map(fn ($c) => $listHasMetadata ? $c : array_diff_key($c, ['metadata' => 1]), $this->ledger)])
                : Http::response('mantenimiento', 503);
        }]);
    }

    private function charges(): int
    {
        return count($this->posted);
    }

    // ── T01: timeout ────────────────────────────────────────────

    public function test_timeout_after_charging_never_says_not_charged_and_blocks_a_second_charge(): void
    {
        $link = $this->link();
        $this->culqi('timeout');

        $r = $this->pay($link)->assertStatus(202)->assertJson(['success' => false, 'code' => 'payment_verifying']);
        $this->assertStringNotContainsString('No se te ha cobrado', $r->json('message'));
        $this->assertStringContainsString('No vuelvas a pagar', $r->json('message'));

        $this->assertSame('verifying', $link->fresh()->status);
        $this->assertSame('juan@example.com', $link->fresh()->buyer_email);
        $attempt = PaymentAttempt::sole();
        $this->assertSame(PaymentAttempt::UNCERTAIN, $attempt->status);
        $this->assertSame($attempt->attempt_id, $this->posted[0]['metadata']['attempt_id']);
        $this->assertSame((string) $link->id, $this->posted[0]['metadata']['payment_link_id']);

        // Ni Culqi ni PayPal aceptan otro intento.
        $this->pay($link)->assertStatus(422);
        $this->postJson(route('payment-links.paypal.create', ['code' => $link->code]))->assertStatus(422);
        $this->postJson(route('payment-links.paypal.capture', ['code' => $link->code]), ['orderID' => 'O-1', 'customer_name' => 'J', 'customer_email' => 'j@example.com'])->assertStatus(422);
        $this->assertSame(1, $this->charges());

        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'uncertain_charge' && str_contains($m->bodyText, $attempt->attempt_id));
    }

    public function test_every_uncertain_answer_is_treated_as_uncertain(): void
    {
        foreach ([
            Http::response(['object' => 'error'], 500), Http::response('x', 502), Http::response('', 503),
            Http::response('<html>', 200), Http::response(['object' => 'charge'], 201), Http::response('', 408),
        ] as $i => $response) {
            $link = $this->link();
            $this->culqi($response);
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"])->pay($link)->assertStatus(202);
            $this->assertSame('verifying', $link->fresh()->status);
        }
    }

    public function test_a_certain_rejection_keeps_the_link_payable(): void
    {
        foreach ([
            402 => Http::response(['object' => 'error', 'type' => 'card_error', 'code' => 'card_declined'], 402),
            500 => Http::response(['object' => 'error', 'type' => 'invalid_request_error'], 422),
        ] as $expected => $response) {
            $link = $this->link();
            $this->culqi($response);
            $this->pay($link)->assertStatus($expected);
            $this->assertSame('pending', $link->fresh()->status);
            $this->assertNull($link->fresh()->buyer_email);
        }
        $this->assertSame(2, PaymentAttempt::where('status', PaymentAttempt::DECLINED)->count());

        // No se llegó a conectar: tampoco hubo cobro.
        $link = $this->link();
        Http::swap(new Factory());
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));
        $this->pay($link)->assertStatus(500);
        $this->assertSame('pending', $link->fresh()->status);
        Mail::assertNothingSent();
    }

    // ── Conciliación ────────────────────────────────────────────

    public function test_reconciliation_finds_the_charge_and_creates_the_booking_once(): void
    {
        $link = $this->link();
        $this->culqi('timeout', listHasMetadata: false); // el listado sin metadata obliga a consultar el cargo
        $this->pay($link)->assertStatus(202);

        $this->artisan('payments:reconcile-culqi')->assertSuccessful();
        $this->artisan('payments:reconcile-culqi')->assertSuccessful();

        $this->assertSame(1, Booking::count());
        $this->assertSame('chr_1_test', Booking::first()->payment_reference);
        $this->assertSame('paid', Booking::first()->payment_status);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(PaymentAttempt::CHARGED, PaymentAttempt::sole()->status);
        Mail::assertSent(BookingConfirmed::class, 1);
    }

    public function test_confirmed_no_charge_reopens_the_link_only_after_the_waiting_time(): void
    {
        $link = $this->link();
        $this->culqi('timeout_sin_cobro');
        $this->pay($link)->assertStatus(202);

        $this->artisan('payments:reconcile-culqi');
        $this->assertSame('verifying', $link->fresh()->status, 'demasiado pronto para descartarlo');

        // Abrir la página basta: no depende del cron.
        $this->travel(CulqiReconciliationService::RELEASE_AFTER_MINUTES + 1)->minutes();
        $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->assertSee('pl-culqi-btn', false);
        $this->assertSame('pending', $link->fresh()->status);

        $this->culqi('ok');
        $this->pay($link)->assertOk()->assertJson(['success' => true]);
        $this->assertSame(1, Booking::count());
    }

    public function test_if_culqi_cannot_be_asked_the_link_stays_blocked_whatever_the_time(): void
    {
        $link = $this->link();
        $this->culqi('timeout', listWorks: false);
        $this->pay($link)->assertStatus(202);

        $this->travel(2)->days();
        $this->artisan('payments:reconcile-culqi')->assertSuccessful();
        $this->assertSame('verifying', $link->fresh()->status);

        $html = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->getContent();
        $this->assertStringContainsString('Estamos verificando tu pago', $html);
        $this->assertStringNotContainsString('pl-culqi-btn', $html);

        // Salida manual del operador.
        $this->assertTrue(app(CulqiReconciliationService::class)->releaseLink($link->fresh(), 'manual'));
        $this->assertSame('pending', $link->fresh()->status);
    }

    public function test_a_similar_charge_without_metadata_is_never_read_as_no_charge(): void
    {
        $link = $this->link();
        $this->culqi('timeout_sin_cobro');
        $this->pay($link);
        $this->ledger = [$this->culqiCharge('chr_sin_meta', ['amount' => 15000, 'email' => 'JUAN@example.com'])];

        $this->travel(20)->minutes();
        $this->artisan('payments:reconcile-culqi');
        $this->assertSame('verifying', $link->fresh()->status);
    }

    public function test_the_webhook_also_resolves_an_uncertain_charge(): void
    {
        $link = $this->link();
        $this->culqi('timeout');
        $this->pay($link);

        $p = json_encode(['type' => 'charge.creation.succeeded', 'data' => json_encode(['id' => 'chr_1_test'])]);
        $this->call('POST', route('webhooks.culqi'), [], [], [], ['HTTP_X-Culqi-Signature' => hash_hmac('sha256', $p, 'secreto')], $p)->assertOk();

        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(1, Booking::where('payment_status', 'paid')->count());
    }

    public function test_a_booking_with_an_uncertain_charge_gets_no_second_link(): void
    {
        $b = Booking::factory()->create(['tour_id' => Tour::factory()->create(['departure_time' => '09:00'])->id, 'travel_date' => now()->addDays(9)->toDateString(),
            'total_price' => 200, 'balance_due' => 200, 'amount_paid' => 0, 'payment_plan' => 'later', 'status' => 'pending', 'payment_status' => 'pending', 'payment_method' => 'pay_later', 'customer_email' => 'ana@example.com']);
        $service = app(BalancePaymentService::class);
        $link = $service->ensureLink($b);
        $this->culqi('timeout');
        $this->pay($link)->assertStatus(202);

        $this->assertNull($service->ensureLink($b->fresh()));
        $this->assertSame(1, PaymentLink::count());

        $this->artisan('payments:reconcile-culqi');
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertSame('chr_1_test', $b->fresh()->payment_reference);
    }

    /** Producción migra desde un botón: el código nuevo puede correr antes que la tabla. */
    public function test_everything_works_without_the_attempts_table(): void
    {
        Schema::drop('payment_attempts');
        PaymentAttempt::flushAvailability();

        $link = $this->link();
        $this->culqi('timeout');
        $this->pay($link)->assertStatus(202);
        $this->assertSame('verifying', $link->fresh()->status);
        $this->artisan('payments:reconcile-culqi')->assertSuccessful();
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(1, Booking::count());

        $this->fillCart();
        $this->checkout()->assertStatus(202);
        $this->checkout()->assertStatus(409);
        PaymentAttempt::flushAvailability();
    }

    // ── Checkout normal ─────────────────────────────────────────

    private function fillCart(): void
    {
        $tour = Tour::factory()->create(['price' => 100, 'is_published' => true, 'departure_time' => '09:00']);
        app(CartService::class)->add($tour, 2, 0, now()->addDays(10)->toDateString());
    }

    private function checkout(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('checkout.culqi.charge', ['locale' => 'es']), [
            'culqi_token' => 'tkn_x', 'customer_name' => 'Ana Pérez', 'customer_email' => 'ana@example.com', 'customer_phone' => '987654321',
            'travel_date' => now()->addDays(10)->toDateString(), 'pickup_point' => 'Hotel X', 'accept_terms' => '1', 'tour_language' => 'es',
        ]);
    }

    public function test_checkout_uncertain_charge_blocks_the_session_and_warns_the_admin(): void
    {
        $this->fillCart();
        $this->culqi('timeout');

        $r = $this->checkout()->assertStatus(202)->assertJson(['code' => 'payment_verifying']);
        $this->assertStringNotContainsString('No se te ha cobrado', $r->json('message'));
        $this->checkout()->assertStatus(409)->assertJson(['code' => 'payment_pending_manual_review']);
        $this->assertSame(1, $this->charges());
        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'uncertain_charge' && str_contains($m->bodyText, 'ana@example.com'));

        // Se confirma el cobro: aviso al admin con lo comprado (no se inventa la reserva).
        $this->travel(5)->minutes();
        $this->artisan('payments:reconcile-culqi');
        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'charge_without_booking' && str_contains($m->bodyText, 'chr_1_test') && str_contains($m->bodyText, 'Hotel X'));
        $this->checkout()->assertStatus(409);
    }

    public function test_checkout_is_released_when_there_was_no_charge(): void
    {
        $this->fillCart();
        $this->culqi('timeout_sin_cobro');
        $this->checkout()->assertStatus(202);

        $this->travel(20)->minutes();
        $this->artisan('payments:reconcile-culqi');
        $this->culqi('ok');
        $this->checkout()->assertOk()->assertJson(['success' => true]);
        $this->assertSame(1, Booking::count());
        $this->assertNull(session('payment_captured_pending'));
    }
}
