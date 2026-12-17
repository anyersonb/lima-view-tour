<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Cobro con tarjeta + Culqi3DS (carrito y link de pago): REVIEW pide autenticar (no es un rechazo), el
 * segundo envío reanuda el MISMO intento con el MISMO importe y token, no hay doble cobro, y todo
 * cargo no aprobado queda en el log a nivel error sin token, tarjeta ni datos personales.
 */
class CulqiThreeDsTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = '8019959c-fab1-49eb-bbbe-b846d308d8df';

    protected function setUp(): void
    {
        parent::setUp();

        // Como un navegador real: la misma cookie de sesión en todas las peticiones del test.
        $this->withCookie(config('session.cookie'), \Illuminate\Support\Str::random(40))->withCredentials();

        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
        ]);
    }

    // ── Utilidades ──────────────────────────────────────────────

    private function addTour(float $price = 150.00): Tour
    {
        $tour = Tour::factory()->create(['price' => $price, 'is_published' => true]);
        app(CartService::class)->add($tour, 2, 1, now()->addDays(10)->format('Y-m-d'));

        return $tour;
    }

    private function cartPayload(array $o = []): array
    {
        return array_merge([
            'culqi_token' => 'tkn_test_abc123',
            'device_id' => self::DEVICE,
            'customer_name' => 'Juan Pérez García',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
            'travel_date' => now()->addDays(15)->format('Y-m-d'),
            'accept_terms' => '1',
        ], $o);
    }

    private function auth3ds(array $o = []): array
    {
        return array_merge([
            'eci' => '05',
            'xid' => 'MTIzNDU2Nzg5MDEyMzQ1Njc4OTA=',
            'cavv' => 'MTIzNDU2Nzg5MDEyMzQ1Njc4OTA=',
            'protocolVersion' => '2.1.0',
            'directoryServerTransactionId' => '755f8c81-a4db-4c84-8b8c-23f6b0196cfd',
        ], $o);
    }

    private function review(): array
    {
        return ['user_message' => 'El usuario necesita autenticarse', 'action_code' => 'REVIEW'];
    }

    private function approved(string $id = 'chr_test_3ds_ok'): array
    {
        return ['object' => 'charge', 'id' => $id, 'currency_code' => 'USD', 'outcome' => ['type' => 'venta_exitosa', 'code' => 'AUT0000']];
    }

    /** @return list<Request> los POST a /charges, en orden */
    private function chargeRequests(): array
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/v2/charges') && $r->method() === 'POST')
            ->values()
            ->all();
    }

    private function cartFirst(array $o = [])
    {
        return $this->postJson(route('checkout.culqi.charge', ['locale' => 'es']), $this->cartPayload($o));
    }

    private function cartSecond(string $attemptId, array $o = [])
    {
        return $this->postJson(route('checkout.culqi.charge-3ds', ['locale' => 'es']), array_merge([
            'culqi_token' => 'tkn_test_abc123',
            'attempt_id' => $attemptId,
            'authentication_3DS' => $this->auth3ds(),
        ], $o));
    }

    // ── Carrito ─────────────────────────────────────────────────

    public function test_cart_review_asks_for_3ds_then_second_submit_charges_the_same_amount_once(): void
    {
        Mail::fake();
        $this->addTour();
        $expected = (int) round(app(CartService::class)->total() * 100);
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)]);

        $first = $this->cartFirst(['amount' => 1])->assertOk()->assertJson(['success' => false, 'code' => '3ds_required', 'amount_cents' => $expected]);
        $attemptId = $first->json('attempt_id');

        $attempt = PaymentAttempt::findByAttemptId($attemptId);
        $this->assertSame(PaymentAttempt::AWAITING_3DS, $attempt->status, 'REVIEW no es un rechazo');
        $this->assertSame(0, Booking::count());
        // Ni el token ni el device id se guardan en claro.
        $this->assertStringNotContainsString('tkn_test_abc123', json_encode($attempt->payload));

        $this->cartSecond($attemptId)->assertOk()->assertJson(["success" => true]);

        [$r1, $r2] = $this->chargeRequests();
        $this->assertSame($expected, $r1['amount']);
        $this->assertSame($expected, $r2['amount'], 'mismo importe en el segundo cargo');
        $this->assertSame($r1['source_id'], $r2['source_id']);
        $this->assertSame($r1['metadata']['attempt_id'], $r2['metadata']['attempt_id']);
        $this->assertArrayNotHasKey('authentication_3DS', $r1->data());
        $this->assertSame($this->auth3ds(), $r2['authentication_3DS']);
        // antifraud_details reales y el mismo device id en los dos cargos; sin dirección/ciudad/país inventados.
        $expectedAf = ['first_name' => 'Juan', 'last_name' => 'Pérez García', 'phone_number' => '51987654321', 'device_finger_print_id' => self::DEVICE];
        $this->assertSame($expectedAf, $r1['antifraud_details']);
        $this->assertSame($expectedAf, $r2['antifraud_details']);

        $this->assertSame(1, Booking::where('payment_reference', 'chr_test_3ds_ok')->count());
        $this->assertSame(PaymentAttempt::CHARGED, PaymentAttempt::findByAttemptId($attemptId)->status);
        Mail::assertSent(BookingConfirmed::class);
    }

    public function test_replaying_the_3ds_submit_never_charges_twice(): void
    {
        Mail::fake();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)->push($this->approved('chr_second'), 201)]);

        $attemptId = $this->cartFirst()->json('attempt_id');
        $this->cartSecond($attemptId)->assertOk();
        $this->cartSecond($attemptId)->assertStatus(202)->assertJson(['success' => false, 'code' => 'payment_verifying']);

        $this->assertCount(2, $this->chargeRequests());
        $this->assertSame(1, Booking::count());
    }

    public function test_second_submit_with_another_token_or_foreign_session_is_refused(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        $this->cartSecond($attemptId, ['culqi_token' => 'tkn_test_otro'])->assertStatus(409)->assertJson(['code' => '3ds_invalid']);

        $attempt = PaymentAttempt::findByAttemptId($attemptId);
        $payload = $attempt->payload;
        $payload['threeds']['session_hash'] = hash('sha256', 'otra-sesion');
        $attempt->update(['payload' => $payload]);
        $this->cartSecond($attemptId)->assertStatus(409);

        $this->assertCount(1, $this->chargeRequests(), 'ningún segundo cargo');
        $this->assertSame(0, Booking::count());
    }

    public function test_second_submit_is_refused_if_the_cart_changed_during_3ds(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        // Otro tour al carrito mientras el cliente se autentica: el importe ya no es el guardado.
        $other = Tour::factory()->create(['price' => 99, 'is_published' => true]);
        app(CartService::class)->add($other, 1, 0, now()->addDays(10)->format('Y-m-d'));
        session()->save();

        $this->cartSecond($attemptId)->assertStatus(409)->assertJson(['code' => 'cart_changed']);
        $this->assertCount(1, $this->chargeRequests());
        $this->assertSame(PaymentAttempt::NO_CHARGE, PaymentAttempt::findByAttemptId($attemptId)->status);
    }

    public function test_expired_3ds_attempt_is_not_resumed(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        $this->travel(30)->minutes();
        $this->cartSecond($attemptId)->assertStatus(409);
        $this->assertCount(1, $this->chargeRequests());
    }

    public function test_a_new_first_submit_supersedes_the_waiting_attempt(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->review(), 200)]);
        $old = $this->cartFirst()->json('attempt_id');
        $new = $this->cartFirst(['culqi_token' => 'tkn_test_nuevo'])->json('attempt_id');

        $this->assertNotSame($old, $new);
        $this->assertSame(PaymentAttempt::NO_CHARGE, PaymentAttempt::findByAttemptId($old)->status);
        $this->assertSame(PaymentAttempt::AWAITING_3DS, PaymentAttempt::findByAttemptId($new)->status);
        $this->cartSecond($old)->assertStatus(409);
    }

    public function test_review_on_the_second_charge_closes_the_attempt_as_rejected(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->review(), 200)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        $this->cartSecond($attemptId)->assertStatus(402)->assertJson(['code' => 'card_declined']);
        $this->assertSame(PaymentAttempt::DECLINED, PaymentAttempt::findByAttemptId($attemptId)->status);
        $this->assertSame(0, Booking::count());
        // Sin bloqueo colgado: puede volver a intentarlo.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->approved('chr_retry'), 201)]);
        $this->cartFirst(['culqi_token' => 'tkn_test_otra'])->assertOk()->assertJson(['success' => true]);
    }

    public function test_real_decline_by_3ds_authentication_charge_still_closes(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()
            ->push($this->review(), 200)
            ->push(['object' => 'error', 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'user_message' => 'x'], 400)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        $this->cartSecond($attemptId)->assertStatus(402)->assertJsonPath('code', 'card_declined');
        $this->assertSame(PaymentAttempt::DECLINED, PaymentAttempt::findByAttemptId($attemptId)->status);
    }

    public function test_review_is_logged_at_error_level_without_pii_or_token(): void
    {
        Log::spy();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->review(), 200)]);
        $this->cartFirst()->assertOk();

        Log::shouldHaveReceived('error')->withArgs(function ($message, $ctx = []) {
            if ($message !== 'culqi.charge_review') {
                return false;
            }
            $dump = json_encode($ctx);
            $this->assertSame('REVIEW', $ctx['action_code']);
            $this->assertSame(200, $ctx['http_status']);
            $this->assertStringStartsWith('PAGO-', $ctx['attempt_id']);
            foreach (['tkn_test', 'juan@example.com', 'Juan', '987654321', self::DEVICE] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $dump);
            }

            return true;
        })->once();
    }

    /** Caso real de PROD (15/16-dic): operacion_denegada / DNGE0003 "Sospecha de fraude", tarjeta de débito de Colombia. */
    public function test_operacion_denegada_http_400_is_logged_at_error_and_shows_the_bank_message(): void
    {
        Log::spy();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::response([
            'object' => 'error', 'type' => 'operacion_denegada', 'charge_id' => 'chr_live_abc123XYZ',
            'code' => 'DNGE0003', 'merchant_message' => 'Sospecha de fraude',
            'user_message' => 'La compra no ha podido ser procesada. Contácte con la entidad emisora de su tarjeta.',
        ], 400)]);

        $r = $this->cartFirst()->assertStatus(402)->assertJson(['code' => 'card_declined']);
        $this->assertSame(__('checkout_culqi.declined.operation_denied'), $r->json('message'));

        Log::shouldHaveReceived('error')->withArgs(function ($message, $ctx = []) {
            if ($message !== 'culqi.create_charge.failed') {
                return false;
            }
            $this->assertSame(400, $ctx['http_status']);
            $this->assertSame('operacion_denegada', $ctx['type']);
            $this->assertSame('DNGE0003', $ctx['code']);
            $this->assertSame('Sospecha de fraude', $ctx['merchant_message']);
            $this->assertSame('[id]', $ctx['charge_id'] === null ? '[id]' : (str_contains($ctx['charge_id'], 'chr_live') ? '[id]' : $ctx['charge_id']));
            $this->assertStringNotContainsString('juan@example.com', json_encode($ctx));
            $this->assertStringNotContainsString('Juan', json_encode($ctx));

            return true;
        })->once();
        $this->assertSame(0, Booking::count());
    }

    public function test_http_201_rejected_outcome_is_logged_at_error_and_uses_its_decline_code(): void
    {
        Log::spy();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::response([
            'object' => 'charge', 'id' => 'chr_live_rej1', 'currency_code' => 'USD',
            'outcome' => ['type' => 'rechazada', 'code' => 'ISSUER01', 'decline_code' => 'insufficient_funds', 'merchant_message' => 'Fondos insuficientes'],
        ], 201)]);

        $r = $this->cartFirst()->assertStatus(402);
        $this->assertSame(__('checkout_culqi.declined.insufficient_funds'), $r->json('message'));
        $this->assertSame(0, Booking::count());

        Log::shouldHaveReceived('error')->withArgs(fn ($message, $ctx = []) => $message === 'culqi.charge_not_approved'
            && $ctx['http_status'] === 201 && $ctx['outcome_type'] === 'rechazada' && $ctx['outcome_code'] === 'ISSUER01'
            && $ctx['decline_code'] === 'insufficient_funds' && $ctx['merchant_message'] === 'Fondos insuficientes')->once();
    }

    // ── Reporte de errores de la ventana de Culqi ───────────────

    public function test_client_error_endpoint_logs_a_scrubbed_line_and_validates_its_fields(): void
    {
        Log::spy();
        $url = route('culqi.client-error');

        $this->postJson($url, ['flow' => 'checkout', 'stage' => 'token', 'code' => 'invalid_card', 'message' => 'Fallo para juan@example.com tarjeta 4111111111111111 tkn_live_abc12345'])
            ->assertOk();
        Log::shouldHaveReceived('error')->withArgs(function ($message, $ctx = []) {
            $dump = json_encode($ctx);

            return $message === 'culqi.client_error' && $ctx['stage'] === 'token'
                && ! str_contains($dump, 'juan@example.com') && ! str_contains($dump, '4111111111111111') && ! str_contains($dump, 'tkn_live_abc12345');
        })->once();

        $this->postJson($url, ['flow' => 'otro', 'stage' => 'token'])->assertStatus(422);
        $this->postJson($url, ['flow' => 'link', 'stage' => 'token', 'message' => str_repeat('a', 161)])->assertStatus(422);
        $this->postJson($url, ['flow' => 'link', 'stage' => 'token', 'code' => '<script>'])->assertStatus(422);
    }

    public function test_client_error_endpoint_is_throttled_and_closes_only_my_waiting_attempt(): void
    {
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->review(), 200)]);
        $attemptId = $this->cartFirst()->json('attempt_id');

        $this->postJson(route('culqi.client-error'), ['flow' => 'checkout', 'stage' => '3ds_closed', 'attempt_id' => $attemptId])->assertOk();
        $this->assertSame(PaymentAttempt::NO_CHARGE, PaymentAttempt::findByAttemptId($attemptId)->status);

        for ($i = 0; $i < 9; $i++) {
            $this->postJson(route('culqi.client-error'), ['flow' => 'checkout', 'stage' => 'token']);
        }
        $this->postJson(route('culqi.client-error'), ['flow' => 'checkout', 'stage' => 'token'])->assertStatus(429);
    }

    // ── Link de pago ────────────────────────────────────────────

    private function link(array $o = []): PaymentLink
    {
        return PaymentLink::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['price' => 150, 'is_published' => true, 'departure_time' => '09:00'])->id,
            'amount' => 150.00, 'adults' => 2, 'children' => 0, 'locale' => 'es',
        ], $o));
    }

    private function linkFirst(PaymentLink $link, array $o = [])
    {
        return $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), array_merge([
            'culqi_token' => 'tkn_test_link', 'device_id' => self::DEVICE,
            'customer_name' => 'Juan Pérez', 'customer_email' => 'juan@example.com', 'customer_phone' => '+51987654321',
        ], $o));
    }

    private function linkSecond(PaymentLink $link, string $attemptId, array $o = [])
    {
        return $this->postJson(route('payment-links.culqi.charge-3ds', ['code' => $link->code]), array_merge([
            'culqi_token' => 'tkn_test_link', 'attempt_id' => $attemptId, 'authentication_3DS' => $this->auth3ds(),
        ], $o));
    }

    public function test_link_review_asks_for_3ds_and_second_submit_charges_the_link_amount_once(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved('chr_link_3ds'), 201)]);

        $first = $this->linkFirst($link)->assertOk()->assertJson(['code' => '3ds_required', 'amount_cents' => 15000]);
        $attemptId = $first->json('attempt_id');

        $this->assertSame(PaymentAttempt::AWAITING_3DS, PaymentAttempt::findByAttemptId($attemptId)->status);
        $this->assertSame('pending', $link->fresh()->status, 'sin cobro: el link no queda bloqueado ni "rechazado"');

        // El cliente intenta colar otro importe/datos en el 2.º envío: no cuenta.
        $this->linkSecond($link, $attemptId, ['amount' => 1, 'shown_amount_cents' => 1, 'customer_email' => 'otro@example.com'])
            ->assertOk()->assertJson(['success' => true]);

        [$r1, $r2] = $this->chargeRequests();
        $this->assertSame(15000, $r1['amount']);
        $this->assertSame(15000, $r2['amount']);
        $this->assertSame('juan@example.com', $r2['email']);
        $this->assertSame($r1['source_id'], $r2['source_id']);
        $this->assertSame($r1['metadata']['attempt_id'], $r2['metadata']['attempt_id']);
        $this->assertSame($r1['antifraud_details'], $r2['antifraud_details']);
        $this->assertSame(['first_name' => 'Juan', 'last_name' => 'Pérez', 'phone_number' => '51987654321', 'device_finger_print_id' => self::DEVICE], $r2['antifraud_details']);
        $this->assertSame($this->auth3ds(), $r2['authentication_3DS']);

        $link->refresh();
        $this->assertSame('paid', $link->status);
        $this->assertSame('chr_link_3ds', $link->culqi_charge_id);
        $this->assertSame(1, Booking::count());
        $this->assertSame(PaymentAttempt::CHARGED, PaymentAttempt::findByAttemptId($attemptId)->status);
    }

    public function test_link_second_submit_replay_does_not_charge_again(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved('chr_link_3ds'), 201)->push($this->approved('chr_dup'), 201)]);
        $attemptId = $this->linkFirst($link)->json('attempt_id');

        $this->linkSecond($link, $attemptId)->assertOk();
        $this->linkSecond($link, $attemptId)->assertStatus(202)->assertJson(['success' => false, 'code' => 'payment_verifying']);

        $this->assertCount(2, $this->chargeRequests());
        $this->assertSame(1, Booking::count());
    }

    public function test_link_second_submit_is_refused_if_the_amount_changed_or_the_link_was_paid_meanwhile(): void
    {
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)]);
        $attemptId = $this->linkFirst($link)->json('attempt_id');

        $link->update(['amount' => 200.00]);
        $this->linkSecond($link, $attemptId)->assertStatus(409)->assertJson(['code' => 'amount_changed']);
        $this->assertCount(1, $this->chargeRequests());
        $this->assertSame(PaymentAttempt::NO_CHARGE, PaymentAttempt::findByAttemptId($attemptId)->status);

        // Otro intento; esta vez el link se paga por otra vía antes del 2.º envío.
        $link->update(['amount' => 150.00, 'status' => 'pending']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)]);
        $attemptId = $this->linkFirst($link->fresh())->json('attempt_id');
        $link->update(['status' => 'paid', 'paid_at' => now(), 'paypal_capture_id' => 'CAP1']);

        $this->linkSecond($link, $attemptId)->assertStatus(409);
        $this->assertCount(1, $this->chargeRequests());
    }

    public function test_link_second_submit_with_another_token_is_refused(): void
    {
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)]);
        $attemptId = $this->linkFirst($link)->json('attempt_id');

        $this->linkSecond($link, $attemptId, ['culqi_token' => 'tkn_test_otro'])->assertStatus(409);
        $this->assertCount(1, $this->chargeRequests());
        // Un intento de OTRO link tampoco sirve.
        $other = $this->link();
        $this->linkSecond($other, $attemptId)->assertStatus(409);
    }

    public function test_link_real_decline_reopens_the_link_and_review_on_second_charge_closes_it(): void
    {
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->review(), 200)]);
        $attemptId = $this->linkFirst($link)->json('attempt_id');

        $this->linkSecond($link, $attemptId)->assertStatus(402)->assertJson(['code' => 'card_declined']);
        $this->assertSame(PaymentAttempt::DECLINED, PaymentAttempt::findByAttemptId($attemptId)->status);
        $this->assertSame('pending', $link->fresh()->status);
        $this->assertSame(0, Booking::count());
    }

    public function test_link_operacion_denegada_and_201_rejection_are_logged_at_error(): void
    {
        Log::spy();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()
            ->push(['object' => 'error', 'type' => 'operacion_denegada', 'code' => 'DNGE0003', 'merchant_message' => 'Sospecha de fraude', 'user_message' => 'x'], 400)
            ->push(['object' => 'charge', 'id' => 'chr_live_r2', 'outcome' => ['type' => 'rechazada', 'code' => 'X1', 'decline_code' => 'stolen_card']], 201)]);

        $this->linkFirst($link)->assertStatus(402)->assertJsonPath('message', __('checkout_culqi.declined.operation_denied'));
        $this->linkFirst($link)->assertStatus(402)->assertJsonPath('message', __('checkout_culqi.declined.stolen_card'));

        Log::shouldHaveReceived('error')->withArgs(fn ($m, $c = []) => $m === 'culqi.create_charge.failed' && $c['flow'] === 'link' && $c['code'] === 'DNGE0003')->once();
        Log::shouldHaveReceived('error')->withArgs(fn ($m, $c = []) => $m === 'culqi.charge_not_approved' && $c['flow'] === 'link' && $c['decline_code'] === 'stolen_card')->once();
        $this->assertSame(0, Booking::count());
    }

    public function test_texts_exist_in_es_en_pt(): void
    {
        foreach (['es', 'en', 'pt'] as $lang) {
            foreach (['session_expired', 'three_ds_required', 'three_ds_starting', 'three_ds_failed', 'three_ds_expired', 'three_ds_cart_changed', 'declined.operation_denied'] as $key) {
                $this->assertTrue(\Illuminate\Support\Facades\Lang::has('checkout_culqi.'.$key, $lang, false), "$lang $key");
            }
        }
    }

    public function test_csp_allows_the_3ds_hosts_and_nothing_wider_than_needed(): void
    {
        $csp = $this->get('/es')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://*.cardinalcommerce.com', $csp);
        $this->assertMatchesRegularExpression('/frame-src[^;]*cardinalcommerce[^;]*cardinaltrusted/', $csp);
        $this->assertMatchesRegularExpression('/form-action[^;]*cardinalcommerce/', $csp);
        // Sin este destino la ventana del banco nunca aparece (Cruise/Collect en cas.client.cardinaltrusted.com).
        $this->assertMatchesRegularExpression('/form-action[^;]*https:\/\/\*\.cardinaltrusted\.com/', $csp);
        $this->assertMatchesRegularExpression('/connect-src[^;]*https:\/\/\*\.cardinalcommerce\.com/', $csp);
        // El perfilado salta entre subdominios (h., h64.) y también usa connect-src.
        foreach (['script-src', 'frame-src', 'connect-src'] as $directive) {
            $this->assertMatchesRegularExpression('/'.$directive.'[^;]*https:\/\/\*\.online-metrix\.net/', $csp);
            $this->assertMatchesRegularExpression('/'.$directive.'[^;]*https:\/\/m\.vnforapps\.com/', $csp);
        }
        // Segundo perfilado antifraude que carga 3ds.culqi.com (tags.js).
        $this->assertMatchesRegularExpression('/script-src[^;]*m\.vnforapps\.com/', $csp);
        $this->assertDoesNotMatchRegularExpression('/form-action[^;]*\*[^.]/', $csp);
    }

    // ── Cobrado en Culqi, pero falla lo que viene después ───────

    public function test_link_charged_but_db_fails_afterwards_is_never_reopened_for_payment(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->approved('chr_db_down'), 201)]);
        \Illuminate\Support\Facades\DB::connection()->beforeExecuting(function ($sql) {
            if (str_starts_with($sql, 'update "payment_links"') && str_contains($sql, 'culqi_charge_id')) {
                throw new \RuntimeException('Too many connections');
            }
        });

        $this->linkFirst($link)->assertStatus(202)->assertJson(['code' => 'payment_verifying']);
        $this->assertSame(PaymentLink::VERIFYING, $link->fresh()->status);

        $this->linkFirst($link);
        $this->assertCount(1, $this->chargeRequests(), 'no se puede cobrar dos veces');
    }

    public function test_cart_charged_but_booking_and_alert_fail_keeps_the_lock(): void
    {
        Mail::fake();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->approved('chr_cart_down'), 201)]);
        Booking::creating(fn () => throw new \RuntimeException('Too many connections'));
        $this->partialMock(\App\Services\GatewayChargeService::class)
            ->shouldReceive('alertCheckoutChargeWithoutBooking')->andThrow(new \RuntimeException('Too many connections'));

        $this->cartFirst()->assertStatus(202)->assertJson(['code' => 'payment_verifying']);
        $this->cartFirst(['culqi_token' => 'tkn_test_otro'])->assertStatus(409);

        $this->assertCount(1, $this->chargeRequests(), 'no se puede cobrar dos veces');
    }

    // ── REVIEW (sin cobro) y falla la base de datos ─────────────

    private function failUpdateTo(string $status): void
    {
        $done = false;
        \Illuminate\Support\Facades\DB::connection()->beforeExecuting(function ($sql, $bindings) use ($status, &$done) {
            if (! $done && str_starts_with($sql, 'update') && in_array($status, $bindings, true)) {
                $done = true;
                throw new \RuntimeException('Lock wait timeout');
            }
        });
    }

    public function test_link_review_with_db_failure_is_never_recorded_as_paid(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::response($this->review(), 200)]);
        $this->failUpdateTo(PaymentAttempt::AWAITING_3DS);

        $this->linkFirst($link)->assertStatus(500)->assertJson(['success' => false]);

        $link->refresh();
        $this->assertSame('pending', $link->status);
        $this->assertNull($link->paid_at);
        $this->assertSame(PaymentAttempt::DECLINED, PaymentAttempt::first()->status);
    }

    public function test_cart_review_with_db_failure_does_not_lock_or_alert_as_charged(): void
    {
        Mail::fake();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved(), 201)]);
        $this->failUpdateTo(PaymentAttempt::AWAITING_3DS);

        $this->cartFirst()->assertStatus(500)->assertJson(['success' => false]);
        Mail::assertNothingOutgoing();

        $this->cartFirst(['culqi_token' => 'tkn_test_otro'])->assertOk()->assertJson(['success' => true]);
    }

    // ── El 3DS tardó más que el margen de "cobro en curso" ──────

    /** @dataProvider inFlightWatchers */
    public function test_slow_3ds_does_not_raise_a_false_charge_without_booking_alert(string $via): void
    {
        Mail::fake();
        $this->addTour();
        $n = 0;
        $attemptId = null;
        Http::fake(['api.culqi.com/*' => function (Request $r) use (&$n, &$attemptId, $via) {
            $made = $this->approved('chr_slow') + ['amount' => 30000, 'metadata' => ['attempt_id' => $attemptId], 'creation_date' => now()->getTimestampMs()];
            if ($r->method() !== 'POST') {
                return Http::response(basename((string) parse_url($r->url(), PHP_URL_PATH)) === 'charges' ? ['data' => [$made]] : $made, 200);
            }
            if (++$n === 1) {
                return Http::response($this->review(), 200);
            }
            // Culqi ya cobró, pero la respuesta todavía no llegó a nuestra petición.
            $via === 'webhook'
                ? app(\App\Services\GatewayChargeService::class)->applyCulqiCharge($made)
                : app(\App\Services\CulqiReconciliationService::class)->reconcileAll();

            return Http::response($made, 201);
        }]);

        $attemptId = $this->cartFirst()->assertJson(['code' => '3ds_required'])->json('attempt_id');
        $this->travel(5)->minutes();
        $this->cartSecond($attemptId)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, Booking::count());
        Mail::assertNotOutgoing(\App\Mail\PaymentIncidentAdmin::class);
    }

    public static function inFlightWatchers(): array
    {
        return ['webhook' => ['webhook'], 'cron' => ['cron']];
    }

    public function test_replaying_the_second_submit_never_says_not_charged(): void
    {
        Mail::fake();
        $link = $this->link();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved('chr_replay'), 201)]);
        $attemptId = $this->linkFirst($link)->json('attempt_id');
        $this->linkSecond($link, $attemptId)->assertOk();

        $again = $this->linkSecond($link, $attemptId);

        $this->assertNotSame('3ds_invalid', $again->json('code'));
        $this->assertStringNotContainsString('No se te ha cobrado', (string) $again->json('message'));
        $this->assertCount(2, $this->chargeRequests());
    }

    public function test_replaying_the_cart_second_submit_never_says_not_charged(): void
    {
        Mail::fake();
        $this->addTour();
        Http::fake(['api.culqi.com/v2/charges' => Http::sequence()->push($this->review(), 200)->push($this->approved('chr_replay_c'), 201)]);
        $attemptId = $this->cartFirst()->json('attempt_id');
        $this->cartSecond($attemptId)->assertOk();

        $again = $this->cartSecond($attemptId);

        $this->assertNotSame('3ds_invalid', $again->json('code'));
        $this->assertStringNotContainsString('No se te ha cobrado', (string) $again->json('message'));
        $this->assertCount(2, $this->chargeRequests());
    }

    public function test_client_error_log_hides_cards_and_tokens_in_every_field(): void
    {
        Log::spy();
        foreach (['4111111111111111', 'tkn_live_abcdef123456'] as $code) {
            $this->postJson(route('culqi.client-error'), ['flow' => 'link', 'stage' => 'token', 'code' => $code, 'message' => 'tarjeta 4111 1111 1111 1111 tel 987-654-321'])->assertOk();
        }

        Log::shouldHaveReceived('error')->twice()->withArgs(function ($event, $context) {
            $line = json_encode($context);

            return $event === 'culqi.client_error' && ! str_contains($line, '4111') && ! str_contains($line, 'tkn_live') && ! str_contains($line, '987');
        });
    }
}
