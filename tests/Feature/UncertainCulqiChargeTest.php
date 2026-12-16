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

    /** @var list<array> consultas al listado */
    private array $queries = [];

    /** @var list<array> cobros que mandamos (Http::recorded no guarda los que terminan en excepción) */
    private array $posted = [];

    /**
     * Culqi de mentira. $charge: 'timeout' (cobra y se pierde la respuesta), 'timeout_sin_cobro',
     * 'ok', o una respuesta HTTP. GET /charges lista $ledger.
     */
    private function culqi(mixed $charge, bool $listWorks = true): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['api.culqi.com/*' => function ($r) use ($charge, $listWorks) {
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

            if (! $listWorks) {
                return Http::response('mantenimiento', 503);
            }

            return Http::response(['data' => $this->listLikeCulqi($r->data())]);
        }]);
    }

    /** Como la API de prueba (medido 16-dic-2026): por id alfabético, `after` repite filas, filtros reales. */
    private function listLikeCulqi(array $q): array
    {
        $this->queries[] = $q;
        $rows = collect($this->ledger)
            ->filter(fn ($c) => ! isset($q['email']) || strcasecmp($c['email'], $q['email']) === 0)
            ->filter(fn ($c) => ! isset($q['creation_date_from']) || $c['creation_date'] >= $q['creation_date_from'])
            ->sortBy('id')->values();
        $pos = isset($q['after']) ? max(0, $rows->search(fn ($c) => $c['id'] === $q['after']) - 3) : 0;

        return $rows->slice($pos, (int) $q['limit'])->values()->all();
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
        // Cargos viejos y uno rechazado del mismo correo, antes por orden alfabético.
        $this->ledger = [
            $this->culqiCharge('chr_0_viejo', ['creation_date' => now()->subMonth()->getTimestampMs()]),
            $this->culqiCharge('chr_0_rechazado', ['outcome' => ['type' => 'card_declined'], 'metadata' => ['attempt_id' => 'PAGO-OTRO']]),
        ];
        $this->culqi('timeout');
        $this->pay($link)->assertStatus(202);

        $this->artisan('payments:reconcile-culqi')->assertSuccessful();
        $this->artisan('payments:reconcile-culqi')->assertSuccessful();

        $this->assertSame(1, Booking::count());
        $this->assertSame('chr_3_test', Booking::first()->payment_reference);
        $this->assertSame('juan@example.com', $this->queries[0]['email']);
        $this->assertSame('paid', Booking::first()->payment_status);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(PaymentAttempt::CHARGED, PaymentAttempt::sole()->status);
        Mail::assertSent(BookingConfirmed::class, 1);
    }

    public function test_not_finding_the_charge_never_releases_and_warns_the_admin_once(): void
    {
        $link = $this->link();
        $this->culqi('timeout_sin_cobro');
        $this->pay($link)->assertStatus(202);

        foreach ([5, 16, 16, 24 * 60, 24 * 60 * 10] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('payments:reconcile-culqi')->assertSuccessful();
            $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->assertDontSee('pl-culqi-btn', false);
            $this->assertSame('verifying', $link->fresh()->status);
        }
        $this->pay($link)->assertStatus(422);

        $this->assertCount(1, Mail::sent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'charge_not_found'
            && str_contains($m->bodyText, 'NO significa') && str_contains($m->bodyText, 'juan@example.com')
            && str_contains($m->bodyText, 'No hubo cobro: volver a activar') && str_contains($m->bodyText, PaymentAttempt::sole()->attempt_id)));
    }

    public function test_if_culqi_cannot_be_asked_the_link_stays_blocked_and_a_person_is_warned(): void
    {
        $link = $this->link();
        $this->culqi('timeout', listWorks: false);
        $this->pay($link)->assertStatus(202);

        $this->travel(2)->days();
        $this->artisan('payments:reconcile-culqi')->assertSuccessful();
        $this->assertSame('verifying', $link->fresh()->status);
        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'charge_not_found' && str_contains($m->bodyText, 'no respondió bien'));
        $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->assertSee('Estamos verificando tu pago');
    }

    public function test_the_charge_is_found_by_date_if_the_email_filter_misses_it_and_after_repeats_rows(): void
    {
        $link = $this->link();
        $this->culqi('timeout');
        $this->pay($link);
        $this->ledger[0]['id'] = 'chr_zzz';
        $this->ledger[0]['email'] = 'normalizado@example.com';
        for ($i = 0; $i < 150; $i++) {
            $this->ledger[] = $this->culqiCharge(sprintf('chr_a_%03d', $i), ['email' => 'otro@example.com']);
        }

        $this->artisan('payments:reconcile-culqi');
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame('chr_zzz', Booking::sole()->payment_reference);
    }

    public function test_a_rejected_charge_is_only_a_hint_for_the_admin(): void
    {
        $link = $this->link();
        $this->culqi('timeout');
        $this->pay($link);
        $this->ledger[0]['outcome'] = ['type' => 'card_declined'];

        $this->travel(20)->minutes();
        $this->artisan('payments:reconcile-culqi');
        $this->assertSame('verifying', $link->fresh()->status);
        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'charge_not_found' && str_contains($m->bodyText, 'chr_1_test'));
    }

    // ── Liberado a mano y el cargo aparece después ──────────────

    private function releasedLink(array $buyer = []): PaymentLink
    {
        $link = $this->link();
        $this->culqi('timeout');
        $this->pay($link, $buyer)->assertStatus(202);
        $this->assertTrue(app(CulqiReconciliationService::class)->releaseLink($link->fresh(), 'manual'));

        return $link->fresh();
    }

    public function test_releasing_keeps_the_buyer_and_the_attempt_without_showing_them(): void
    {
        $link = $this->releasedLink(['customer_name' => 'Zoila Reservada', 'customer_email' => 'zoila@example.com', 'customer_phone' => '911222333']);

        $this->assertSame(['pending', 'Zoila Reservada', 'zoila@example.com', '911222333'], [$link->status, $link->buyer_name, $link->buyer_email, $link->buyer_phone]);
        $this->assertSame(PaymentAttempt::RELEASED, PaymentAttempt::sole()->status);
        $this->assertFalse((bool) $link->delete());

        $html = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->assertSee('pl-culqi-btn', false)->getContent();
        foreach (['Zoila', 'zoila@example.com', '911222333'] as $pii) {
            $this->assertStringNotContainsString($pii, $html);
        }
    }

    public function test_a_charge_found_after_a_manual_release_completes_the_booking(): void
    {
        foreach (['cron', 'webhook'] as $i => $via) {
            $link = $this->releasedLink(['customer_email' => "ana$i@example.com"]);
            $charge = $this->ledger[0]['id'];
            // Otra persona lo intenta después y la rechazan: no debe quedar como titular.
            $this->culqi(Http::response(['object' => 'error', 'type' => 'card_error', 'code' => 'card_declined'], 402));
            $this->pay($link, ['customer_email' => 'otra@example.com'])->assertStatus(402);

            $this->travel(2)->days();
            $via === 'cron' ? $this->artisan('payments:reconcile-culqi') : $this->webhook($charge);
            $this->artisan('payments:reconcile-culqi');

            $this->assertSame('paid', $link->fresh()->status);
            $this->assertSame([$charge, "ana$i@example.com", 'paid'], array_values(Booking::find($link->fresh()->booking_id)->only('payment_reference', 'customer_email', 'payment_status')));
            $this->assertSame($i + 1, Booking::count());
        }
        Mail::assertNotSent(PaymentIncidentAdmin::class, fn ($m) => in_array($m->type, ['booking_deleted', 'duplicate_charge', 'charge_not_found'], true));
    }

    public function test_if_it_was_paid_again_the_first_charge_is_reported_as_duplicate(): void
    {
        $link = $this->releasedLink();
        $first = $this->ledger[0]['id'];
        $this->culqi('ok');
        $this->pay($link)->assertOk()->assertJson(['success' => true]);

        $this->artisan('payments:reconcile-culqi');
        $this->webhook($first);

        $this->assertSame(1, Booking::count());
        $this->assertCount(1, Mail::sent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'duplicate_charge' && str_contains($m->bodyText, "DEVOLVER: $first")));
        $this->assertSame(0, PaymentAttempt::reconcilable()->count());
    }

    public function test_if_the_amount_changed_after_releasing_the_link_is_blocked_again(): void
    {
        $link = $this->releasedLink();
        $link->update(['amount' => 99]);
        $this->artisan('payments:reconcile-culqi');

        $this->assertSame('verifying', $link->fresh()->status);
        $this->assertSame(0, Booking::count());
        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'amount_mismatch');
    }

    private function webhook(string $chargeId): void
    {
        $p = json_encode(['type' => 'charge.creation.succeeded', 'data' => ['id' => $chargeId]]);
        $this->call('POST', route('webhooks.culqi'), [], [], [], ['HTTP_X-Culqi-Signature' => hash_hmac('sha256', $p, 'secreto')], $p)->assertOk();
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

    public function test_checkout_not_found_keeps_the_session_blocked_and_tells_the_admin_what_to_do(): void
    {
        $this->fillCart();
        $this->culqi('timeout_sin_cobro');
        $r = $this->checkout()->assertStatus(202);
        $this->assertStringContainsString('enlace de pago', $r->json('message'));
        $this->assertStringNotContainsString('minutos', $r->json('message'));

        foreach ([20, 300] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('payments:reconcile-culqi');
            $this->checkout()->assertStatus(409);
        }
        $this->assertSame(1, $this->charges());
        $this->assertCount(1, Mail::sent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'charge_not_found' && str_contains($m->bodyText, 'crea un link de pago') && str_contains($m->bodyText, 'Hotel X')));
    }

    public function test_a_link_replaced_because_the_price_changed_does_not_say_it_was_cancelled(): void
    {
        $b = Booking::factory()->create(['tour_id' => Tour::factory()->create(['departure_time' => '09:00'])->id, 'travel_date' => now()->addDays(9)->toDateString(),
            'total_price' => 200, 'balance_due' => 200, 'amount_paid' => 0, 'payment_plan' => 'later', 'status' => 'pending', 'payment_status' => 'pending', 'payment_method' => 'pay_later']);
        $service = app(BalancePaymentService::class);
        $old = $service->ensureLink($b);
        $b->update(['total_price' => 300, 'balance_due' => 300]);
        $service->ensureLink($b->fresh());

        $this->assertSame('cancelled', $old->fresh()->status);
        $this->get(route('payment-links.show', ['code' => $old->code]))->assertSee('enlace actualizado')->assertDontSee('Enlace anulado');
        $this->get(route('payment-links.show', ['code' => $this->link(['status' => 'cancelled'])->code]))->assertSee('Enlace anulado');
    }
}
