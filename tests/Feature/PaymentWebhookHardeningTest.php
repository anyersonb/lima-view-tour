<?php

namespace Tests\Feature;

use App\Mail\PaymentIncidentAdmin;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Services\BalancePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesCulqiCharges;
use Tests\TestCase;

/** Pentest 16-dic-2026: H6 (autenticidad), H8 (saldo pendiente) y H10 (repeticiones) de los webhooks. */
class PaymentWebhookHardeningTest extends TestCase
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
            'services.culqi.webhook_secret' => 's3cr3t',
            'services.culqi.webhook_user' => null,
            'services.culqi.webhook_password' => null,
            'services.paypal.client_id' => 'pp',
            'services.paypal.mode' => 'sandbox',
            'services.paypal.webhook_id' => 'WH-1',
        ]);
    }

    private function booking(array $o = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['price' => 100, 'departure_time' => '09:00'])->id,
            'travel_date' => now()->addDays(10)->toDateString(), 'adults' => 2, 'children' => 0, 'unit_price' => 100, 'total_price' => 200,
            'status' => 'pending', 'payment_status' => 'pending', 'payment_method' => 'pay_later', 'payment_reference' => null,
            'payment_plan' => 'later', 'amount_paid' => 0, 'balance_due' => 200, 'customer_email' => 'ana@example.com', 'locale' => 'es',
        ], $o));
    }

    private function standalone(array $o = []): PaymentLink
    {
        return PaymentLink::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['departure_time' => '09:00'])->id, 'amount' => 150, 'locale' => 'es',
        ], $o));
    }

    private function payWithCulqi(PaymentLink $l, string $id, ?\Closure $during = null): void
    {
        Http::swap(new Factory());
        Http::fake(['api.culqi.com/v2/charges' => function ($r) use ($id, $during) {
            if ($during) {
                $during();
            }

            return Http::response($this->culqiCharge($id, ['amount' => $r['amount'], 'metadata' => $r['metadata']]), 201);
        }]);
        $this->postJson(route('payment-links.culqi.charge', ['code' => $l->code]), [
            'culqi_token' => 'tkn_x', 'customer_name' => 'Juan Pérez', 'customer_email' => 'juan@example.com',
        ])->assertOk()->assertJson(['success' => true]);
    }

    private function hook(string $type, string $id, array $charge = []): TestResponse
    {
        $this->fakeCulqiLookup($charge);

        return $this->signed(json_encode(['type' => $type, 'data' => ['id' => $id]]));
    }

    private function signed(string $body): TestResponse
    {
        return $this->raw($body, ['HTTP_X-Culqi-Signature' => hash_hmac('sha256', $body, 's3cr3t')]);
    }

    private function raw(string $body, array $server = []): TestResponse
    {
        return $this->call('POST', route('webhooks.culqi'), [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    private function paypalHook(string $capture, string $amount, ?string $order = null): TestResponse
    {
        Http::swap(new Factory());
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 't', 'expires_in' => 300]),
            '*/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS']),
        ]);

        return $this->withHeaders([
            'Paypal-Transmission-Id' => '1', 'Paypal-Transmission-Time' => now()->toIso8601String(), 'Paypal-Cert-Url' => 'https://api.paypal.com/c',
            'Paypal-Auth-Algo' => 'a', 'Paypal-Transmission-Sig' => 's',
        ])->postJson(route('webhooks.paypal'), ['event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => [
            'id' => $capture, 'amount' => ['value' => $amount, 'currency_code' => 'USD'], 'supplementary_data' => ['related_ids' => ['order_id' => $order]],
        ]]);
    }

    private function assertIncident(string $type, int $times = 1): void
    {
        $this->assertCount($times, Mail::sent(PaymentIncidentAdmin::class, fn ($m) => $m->type === $type), "avisos '$type'");
    }

    // ── H8 ──────────────────────────────────────────────────────

    /** T06: el precio sube mientras se cobra; el webhook no puede dar por pagado el resto. */
    public function test_webhook_never_marks_paid_a_booking_that_still_owes_money(): void
    {
        $b = $this->booking(['payment_plan' => null, 'balance_due' => 0]);
        $link = app(BalancePaymentService::class)->ensureLink($b);
        $this->payWithCulqi($link, 'chr_P_300', fn () => $b->fresh()->update(['total_price' => 300]));

        $this->hook('charge.creation.succeeded', 'chr_P_300')->assertOk();
        $this->assertSame('partial', $b->fresh()->payment_status);
        $this->assertEquals(100.0, (float) $b->fresh()->balance_due);
    }

    // ── H6 ──────────────────────────────────────────────────────

    public function test_the_body_is_not_trusted_the_charge_is_confirmed_with_culqi(): void
    {
        $b = $this->booking(['payment_method' => 'culqi', 'payment_reference' => 'chr_W_1', 'balance_due' => 0, 'payment_plan' => 'full']);

        foreach ([['outcome' => ['type' => 'rechazada']], ['amount_refunded' => 20000], ['amount' => 100], ['currency_code' => 'PEN']] as $api) {
            $this->hook('charge.creation.succeeded', 'chr_W_1', $api)->assertOk();
            $this->assertSame('pending', $b->fresh()->payment_status);
        }
        $this->assertIncident('amount_mismatch');

        $this->hook('charge.creation.succeeded', 'chr_W_1')->assertOk();
        $this->assertSame('paid', $b->fresh()->payment_status);

        // "Falló" sobre un cargo que Culqi dice cobrado: no se toca.
        $this->hook('charge.creation.failed', 'chr_W_1')->assertOk();
        $this->assertSame('paid', $b->fresh()->payment_status);
    }

    public function test_unknown_charges_are_ignored_and_api_failures_are_not_acknowledged(): void
    {
        $p = '{"type":"charge.succeeded","data":{"id":"chr_abc_1"}}';
        Http::fake(['*' => Http::sequence()->push(['object' => 'error'], 404)->push('', 500)]);
        $this->signed($p)->assertOk();
        $this->signed($p)->assertStatus(503);
    }

    /** T07 */
    public function test_webhook_accepts_basic_auth_or_the_signature_and_rejects_placeholders(): void
    {
        $this->fakeCulqiLookup();
        $p = '{"type":"charge.succeeded","data":{"id":"chr_abc_1"}}';
        $basic = fn (string $u, string $c) => ['HTTP_AUTHORIZATION' => 'Basic '.base64_encode("$u:$c")];

        $this->raw($p, $basic('lvt', 'clave'))->assertStatus(400); // sin configurar
        config(['services.culqi.webhook_user' => 'lvt', 'services.culqi.webhook_password' => 'clave']);
        $this->raw($p, $basic('lvt', 'clave'))->assertOk();
        $this->raw($p, $basic('lvt', 'otra'))->assertStatus(400);
        $this->raw($p, $basic('otro', 'clave'))->assertStatus(400);
        $this->raw($p)->assertStatus(400);
        $this->signed($p)->assertOk(); // la firma sigue valiendo

        config(['services.culqi.webhook_password' => 'REPLACE_ME']);
        $this->raw($p, $basic('lvt', 'REPLACE_ME'))->assertStatus(400);

        foreach (['', 'whsec_REPLACE_ME'] as $bad) {
            config(['services.culqi.webhook_secret' => $bad]);
            $this->raw($p, ['HTTP_X-Culqi-Signature' => hash_hmac('sha256', $p, $bad)])->assertStatus(400);
        }
    }

    public function test_webhook_rejects_odd_bodies_and_has_size_and_rate_limits(): void
    {
        Http::fake();
        foreach ([
            '{"type":"charge.succeeded","data":{"id":["a"]}}' => 400, '{"type":"charge.succeeded","data":{"id":"../orders"}}' => 400,
            '[]' => 200, '"x"' => 200, '{"type":["x"]}' => 200,
        ] as $body => $status) {
            $this->signed($body)->assertStatus($status);
        }
        Http::assertNothingSent();
        $this->raw(str_repeat('a', 65537))->assertStatus(413);

        $this->assertContains(429, array_map(fn () => $this->raw('{}')->status(), range(1, 70)));
    }

    // ── H2 por webhook ──────────────────────────────────────────

    public function test_paypal_webhook_with_another_capture_for_a_paid_link_warns_once(): void
    {
        $link = $this->standalone(['paypal_order_id' => 'ORD-D']);
        $this->payWithCulqi($link, 'chr_first');

        $this->paypalHook('CAP-SEGUNDA', '150.00', 'ORD-D')->assertOk();
        $this->paypalHook('CAP-SEGUNDA', '150.00', 'ORD-D')->assertOk();

        $this->assertIncident('duplicate_charge');
        $this->assertSame(1, Booking::count());
    }

    // ── H10 ─────────────────────────────────────────────────────

    public function test_a_replay_never_revives_a_refunded_or_cancelled_booking(): void
    {
        $b = $this->booking();
        $this->payWithCulqi(app(BalancePaymentService::class)->ensureLink($b), 'chr_R_1');
        $b->fresh()->update(['payment_status' => 'refunded', 'status' => 'cancelled']);

        $this->hook('charge.creation.succeeded', 'chr_R_1')->assertOk();
        $this->assertSame(['refunded', 'cancelled'], [$b->fresh()->payment_status, $b->fresh()->status]);

        $pp = $this->booking(['payment_method' => 'paypal', 'payment_reference' => 'CAP-R', 'payment_status' => 'refunded', 'status' => 'cancelled']);
        $this->paypalHook('CAP-R', '200.00')->assertOk();
        $this->assertSame(['refunded', 'cancelled'], [$pp->fresh()->payment_status, $pp->fresh()->status]);

        Mail::assertNotSent(PaymentIncidentAdmin::class);
    }

    public function test_new_money_for_a_cancelled_booking_changes_nothing_and_warns(): void
    {
        $b = $this->booking();
        $link = app(BalancePaymentService::class)->ensureLink($b);
        $link->forceFill(['status' => 'paid', 'paid_at' => now(), 'culqi_charge_id' => 'chr_C_1'])->save();
        $b->update(['status' => 'cancelled']);

        $this->hook('charge.creation.succeeded', 'chr_C_1')->assertOk();
        $this->assertSame(['pending', 'cancelled'], [$b->fresh()->payment_status, $b->fresh()->status]);
        $this->assertIncident('closed_booking_charge');
    }

    /** T08 */
    public function test_a_replay_does_not_recreate_a_deleted_booking_and_warns_once(): void
    {
        $link = $this->standalone();
        $this->payWithCulqi($link, 'chr_D_1');
        Booking::sole()->delete();
        $this->assertSame(PaymentLink::BOOKING_DELETED, $link->fresh()->status);

        $this->hook('charge.creation.succeeded', 'chr_D_1')->assertOk();
        $this->hook('charge.creation.succeeded', 'chr_D_1')->assertOk();
        $this->assertSame(0, Booking::count());
        $this->assertIncident('booking_deleted');

        // Borrada antes de este cambio (sin la marca): por antigüedad tampoco se recrea.
        $this->standalone(['status' => 'paid', 'paid_at' => now()->subDays(10), 'culqi_charge_id' => 'chr_old_1', 'buyer_name' => 'J', 'buyer_email' => 'j@example.com']);
        $this->hook('charge.creation.succeeded', 'chr_old_1')->assertOk();
        $this->assertIncident('booking_deleted', 2);

        // PayPal, mismo trato.
        $this->standalone(['status' => PaymentLink::BOOKING_DELETED, 'paypal_capture_id' => 'CAP-DEL', 'buyer_email' => 'j@example.com', 'buyer_name' => 'J']);
        $this->paypalHook('CAP-DEL', '150.00')->assertOk();
        $this->assertIncident('booking_deleted', 3);
        $this->assertSame(0, Booking::count());
    }
}
