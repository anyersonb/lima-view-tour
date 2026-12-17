<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\PaymentLinkResource\Pages\ListPaymentLinks;
use App\Mail\BookingPaymentReminder;
use App\Mail\PaymentIncidentAdmin;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Setting;
use App\Models\Tour;
use App\Models\User;
use App\Services\BalancePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\FakesCulqiCharges;
use Tests\TestCase;

/** Pentest 16-dic-2026: H2 (doble cobro), H3 (importe), H4/H7 (panel), H5 (privacidad). */
class PaymentHardeningTest extends TestCase
{
    use FakesCulqiCharges;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Setting::set('paypal_visible', '1');
        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
            'services.culqi.webhook_secret' => 's3cr3t',
            'services.paypal.client_id' => 'pp',
            'services.paypal.mode' => 'sandbox',
        ]);
    }

    private function booking(array $o = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['price' => 100, 'departure_time' => '09:00'])->id,
            'travel_date' => now()->addDays(10)->toDateString(), 'adults' => 2, 'children' => 0, 'unit_price' => 100, 'total_price' => 200,
            'status' => 'pending', 'payment_status' => 'pending', 'payment_method' => 'pay_later', 'payment_reference' => null,
            'payment_plan' => 'later', 'amount_paid' => 0, 'balance_due' => 200,
            'customer_name' => 'Ana Quispe', 'customer_email' => 'ana@example.com', 'customer_phone' => '987654321', 'locale' => 'es',
        ], $o));
    }

    private function balanceLink(Booking $b): PaymentLink
    {
        return app(BalancePaymentService::class)->ensureLink($b->fresh());
    }

    private function standalone(array $o = []): PaymentLink
    {
        return PaymentLink::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['departure_time' => '09:00'])->id, 'amount' => 150, 'locale' => 'es',
        ], $o));
    }

    private function pay(PaymentLink $l, array $b = []): TestResponse
    {
        return $this->postJson(route('payment-links.culqi.charge', ['code' => $l->code]), array_merge([
            'culqi_token' => 'tkn_x', 'customer_name' => 'Juan Pérez', 'customer_email' => 'juan@example.com',
        ], $b));
    }

    private function approve(string $id, ?\Closure $during = null): void
    {
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['api.culqi.com/v2/charges' => function ($r) use ($id, $during) {
            if ($during) {
                $during($r);
            }

            return Http::response($this->culqiCharge($id, ['amount' => $r['amount'], 'metadata' => $r['metadata']]), 201);
        }]);
    }

    private function hook(string $chargeId): TestResponse
    {
        $this->fakeCulqiLookup();
        $p = json_encode(['type' => 'charge.creation.succeeded', 'data' => ['id' => $chargeId]]);

        return $this->call('POST', route('webhooks.culqi'), [], [], [], ['HTTP_X-Culqi-Signature' => hash_hmac('sha256', $p, 's3cr3t')], $p);
    }

    private function capturePaypal(PaymentLink $l, string $order): TestResponse
    {
        return $this->postJson(route('payment-links.paypal.capture', ['code' => $l->code]), [
            'orderID' => $order, 'customer_name' => 'J', 'customer_email' => 'j@example.com',
        ]);
    }

    private function assertIncident(string $type, int $times = 1): void
    {
        $this->assertCount($times, Mail::sent(PaymentIncidentAdmin::class, fn ($m) => $m->type === $type), "avisos '$type'");
    }

    // ── H2: segundo cobro ───────────────────────────────────────

    /** T02: la reserva se marca pagada en efectivo mientras el cliente paga con tarjeta. */
    public function test_a_charge_over_an_already_paid_booking_warns_the_admin_and_the_customer(): void
    {
        $b = $this->booking();
        $link = $this->balanceLink($b);
        $this->approve('chr_dup_1', fn () => app(BalancePaymentService::class)->settle($b->fresh(), 'cash', 'EFECTIVO-1', 200));

        $r = $this->pay($link)->assertOk()->assertJson(['success' => false, 'code' => 'duplicate_charge', 'reference' => 'chr_dup_1']);
        $this->assertStringContainsString('devolveremos', $r->json('message'));
        $this->assertNull(session('last_bookings'));

        Mail::assertSent(PaymentIncidentAdmin::class, fn ($m) => $m->type === 'duplicate_charge'
            && str_contains($m->bodyText, 'chr_dup_1') && str_contains($m->bodyText, 'EFECTIVO-1') && str_contains($m->subjectLine, 'devolver'));
        $this->assertSame('EFECTIVO-1', $b->fresh()->payment_reference);
        $this->assertEquals(200.0, (float) $b->fresh()->amount_paid);
        $this->assertStringContainsString('chr_dup_1', $link->fresh()->note);

        // El webhook del mismo cobro no repite el aviso.
        $this->hook('chr_dup_1')->assertOk();
        $this->assertIncident('duplicate_charge');
    }

    public function test_replaying_the_same_reference_is_silent(): void
    {
        $b = $this->booking();
        $link = $this->balanceLink($b);
        $this->approve('chr_same');
        $this->pay($link)->assertOk()->assertJson(['success' => true]);

        $this->hook('chr_same')->assertOk();
        $this->assertFalse(app(BalancePaymentService::class)->settle($b->fresh(), 'culqi', 'chr_same', 200, $link->fresh()));
        Mail::assertNotSent(PaymentIncidentAdmin::class);
    }

    /** T03: PayPal y Culqi a la vez sobre el mismo link (suelto y de reserva). */
    public function test_paypal_cannot_capture_while_a_card_charge_is_in_flight(): void
    {
        foreach (['standalone', 'balance'] as $kind) {
            $link = $kind === 'balance' ? $this->balanceLink($this->booking()) : $this->standalone();
            $link->forceFill(['paypal_order_id' => 'ORD-'.$kind])->save();
            $status = null;
            $this->approve('chr_race_'.$kind, function () use ($link, $kind, &$status) {
                $status = $this->capturePaypal($link, 'ORD-'.$kind)->status();
            });

            $this->pay($link)->assertOk()->assertJson(['success' => true]);
            $this->assertSame(409, $status);
            $this->assertNull($link->fresh()->paypal_capture_id);
        }
        Mail::assertNotSent(PaymentIncidentAdmin::class);
    }

    public function test_culqi_cannot_charge_while_paypal_is_capturing(): void
    {
        $link = $this->standalone();
        $link->forceFill(['paypal_order_id' => 'ORD-9'])->save();
        $status = null;
        Http::fake(function ($r) use ($link, &$status) {
            $money = ['value' => '150.00', 'currency_code' => 'USD'];
            if (str_contains($r->url(), 'oauth2')) {
                return Http::response(['access_token' => 't', 'expires_in' => 300]);
            }
            if (str_contains($r->url(), '/capture')) {
                $status = $this->pay($link)->status();

                return Http::response(['id' => 'ORD-9', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['id' => 'CAP-9', 'status' => 'COMPLETED', 'amount' => $money]]]]]]);
            }

            return Http::response(['id' => 'ORD-9', 'status' => 'APPROVED', 'purchase_units' => [['amount' => $money]]]);
        });

        $this->capturePaypal($link, 'ORD-9')->assertOk()->assertJson(['success' => true]);
        $this->assertSame(409, $status);
        $this->assertSame(1, Booking::count());
    }

    /** T04: dos links de la misma reserva. */
    public function test_a_second_link_of_the_same_booking_is_not_created_nor_charged_meanwhile(): void
    {
        $b = $this->booking();
        $a = $this->balanceLink($b);
        $other = PaymentLink::factory()->create(['purpose' => 'balance', 'booking_id' => $b->id, 'amount' => 200, 'tour_id' => $b->tour_id]);
        $inside = [];
        $this->approve('chr_A', function () use ($b, $other, &$inside) {
            $inside = [app(BalancePaymentService::class)->ensureLink($b->fresh())?->id, $this->pay($other)->status()];
        });

        $this->pay($a)->assertOk()->assertJson(['success' => true]);
        $this->assertNull($inside[0]);
        $this->assertContains($inside[1], [409, 422]);
        $this->assertSame('cancelled', $other->fresh()->status);
    }

    // ── H3: importe mostrado ────────────────────────────────────

    /** T05 */
    public function test_if_the_operator_changed_the_amount_nothing_is_charged_until_reload(): void
    {
        $link = $this->standalone(['amount' => 100]);
        $this->get(route('payment-links.show', ['code' => $link->code]))->assertSee('shownAmountCents = 10000', false);
        $link->update(['amount' => 250]);
        Http::fake();

        $this->pay($link, ['shown_amount_cents' => 10000])->assertStatus(409)->assertJson(['code' => 'amount_changed']);
        $this->postJson(route('payment-links.paypal.create', ['code' => $link->code]), ['shown_amount_cents' => 10000])->assertStatus(409);
        $this->pay($link, ['shown_amount_cents' => ['x']])->assertStatus(409);
        Http::assertNothingSent();

        // El importe enviado solo se compara: se cobra el de la BD.
        $this->approve('chr_ok');
        $this->pay($link, ['shown_amount_cents' => 25000])->assertOk();
        Http::assertSent(fn ($r) => $r['amount'] === 25000);
    }

    public function test_the_amount_cannot_be_edited_once_the_charge_started(): void
    {
        $link = $this->standalone();
        $stale = PaymentLink::find($link->id);
        $link->update(['status' => PaymentLink::VERIFYING]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $stale->update(['amount' => 999]);
    }

    // ── H4 y H7: panel ──────────────────────────────────────────

    private function editForm(Booking $b): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs(User::factory()->create());

        return Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()]);
    }

    public function test_raising_the_price_of_a_pending_booking_updates_what_its_link_charges(): void
    {
        $b = $this->booking();
        $old = $this->balanceLink($b);
        $this->editForm($b)->set('data.total_price', 300)->call('save')->assertHasNoErrors();

        $this->assertEquals(300.0, (float) $b->fresh()->balance_due);
        $link = $this->balanceLink($b);
        $this->assertEquals(300.0, (float) $link->amount);
        $this->assertSame('cancelled', $old->fresh()->status);

        $this->approve('chr_300');
        $this->pay($link)->assertOk();
        $this->assertEquals(300.0, (float) $b->fresh()->amount_paid);
        $this->assertSame('paid', $b->fresh()->payment_status);
    }

    public function test_the_checkout_coupon_is_kept_the_deposit_balance_follows_and_unrelated_edits_change_nothing(): void
    {
        // Checkout con cupón: total bruto 200, por cobrar 180.
        $coupon = $this->booking(['balance_due' => 180]);
        $this->editForm($coupon)->set('data.total_price', 300)->call('save');
        $this->assertEquals(280.0, (float) $coupon->fresh()->balance_due);

        $notes = $this->booking(['balance_due' => 180]);
        $this->editForm($notes)->set('data.notes', 'silla de bebé')->call('save');
        $this->assertSame('silla de bebé', $notes->fresh()->notes);
        $this->assertEquals(180.0, (float) $notes->fresh()->balance_due);

        $partial = $this->booking(['payment_status' => 'partial', 'status' => 'confirmed', 'payment_plan' => 'deposit', 'payment_method' => 'culqi',
            'payment_reference' => 'chr_d', 'amount_paid' => 100, 'balance_due' => 100]);
        $this->editForm($partial)->set('data.total_price', 300)->call('save');
        $this->assertEquals(200.0, (float) $partial->fresh()->balance_due);
        $this->assertEquals(100.0, (float) $partial->fresh()->amount_paid);
    }

    /** M-3: cambiar de IP no da intentos infinitos de tarjeta sobre el mismo link. */
    public function test_card_attempts_are_limited_per_link_even_from_different_ips(): void
    {
        $link = $this->standalone();
        $other = $this->standalone();
        Http::swap(new Factory());
        Http::fake(['api.culqi.com/*' => Http::response(['object' => 'error', 'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'user_message' => 'x'], 402)]);

        foreach (range(1, 10) as $i) {
            $this->assertNotSame(429, $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])->pay($link)->status(), "intento $i");
        }

        $sent = count(Http::recorded());
        $r = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])->withHeader('Accept-Language', 'es')->pay($link)->assertStatus(429);
        $this->assertStringContainsString('Demasiados intentos', $r->json('message'));
        $this->assertCount($sent, Http::recorded(), 'El intento bloqueado no llega a Culqi.');
        $this->assertNotSame(429, $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.98'])->pay($other)->status(), 'Otro link no se ve afectado.');
    }

    public function test_the_limit_message_is_in_the_customers_language(): void
    {
        $url = fn (string $l) => route('checkout.culqi.charge', ['locale' => $l]);
        foreach (['es' => 'Demasiados intentos', 'en' => 'Too many payment attempts', 'pt' => 'Muitas tentativas'] as $l => $text) {
            $ip = ['REMOTE_ADDR' => '10.1.0.'.strlen($text)];
            foreach (range(1, 5) as $i) {
                $this->withServerVariables($ip)->postJson($url($l), []);
            }
            $this->assertStringContainsString($text, $this->withServerVariables($ip)->postJson($url($l), [])->assertStatus(429)->json('message'));
        }
    }

    /** T16 + Poc2: formulario abierto antes del pago. */
    public function test_a_stale_form_cannot_undo_a_payment(): void
    {
        $b = $this->booking(['travel_date' => now()->addDays(3)->toDateString(), 'created_at' => now()->subDay()]);
        $link = $this->balanceLink($b);
        $form = $this->editForm($b);

        $this->approve('chr_S');
        $this->pay($link)->assertOk();

        $form->set('data.notes', 'x')->call('save')->assertNotified('No se guardó: esta reserva cambió mientras la tenías abierta');
        $fresh = $b->fresh();
        $this->assertSame(['paid', 'confirmed', 'culqi', 'chr_S'], [$fresh->payment_status, $fresh->status, $fresh->payment_method, $fresh->payment_reference]);
        $this->assertNotSame('x', $fresh->notes);

        $this->artisan('bookings:send-payment-reminders');
        Mail::assertNotSent(BookingPaymentReminder::class);
    }

    public function test_legitimate_manual_changes_still_work_and_can_be_chained(): void
    {
        $b = $this->booking();
        $this->editForm($b)
            ->set('data.payment_status', 'paid')->set('data.status', 'confirmed')->call('save')->assertHasNoErrors()
            ->set('data.payment_status', 'refunded')->set('data.status', 'cancelled')->call('save')->assertHasNoErrors();

        $this->assertSame(['refunded', 'cancelled'], [$b->fresh()->payment_status, $b->fresh()->status]);
        $this->assertEquals(200.0, (float) $b->fresh()->amount_paid);
    }

    public function test_the_panel_shows_and_releases_a_link_being_verified(): void
    {
        $link = $this->standalone();
        $link->forceFill(['status' => PaymentLink::VERIFYING])->save();
        $this->actingAs(User::factory()->create());

        Livewire::test(ListPaymentLinks::class)->assertSee('Verificando cobro')
            ->assertTableActionVisible('check_culqi', $link)->assertTableActionHidden('release', $link);
        $this->travel(5)->minutes();

        // Última búsqueda antes de reactivar: si el cargo está, se registra y el link no se reactiva.
        $charge = $this->culqiCharge('chr_tarde', ['amount' => 15000, 'metadata' => ['payment_link_id' => (string) $link->id, 'payment_link' => $link->maskedCode()]]);
        $rows = [$charge];
        Http::fake(function ($r) use (&$rows) {
            return Http::response(str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/charges') ? ['data' => $rows] : $rows[0]);
        });
        $other = $this->standalone();
        $other->forceFill(['status' => PaymentLink::VERIFYING])->save();
        $this->travel(5)->minutes();
        Livewire::test(ListPaymentLinks::class)->callTableAction('release', $other);
        $this->assertSame('pending', $other->fresh()->status);

        Livewire::test(ListPaymentLinks::class)->callTableAction('release', $link)->assertNotified('El cliente SÍ pagó');
        $this->assertSame(['paid', 'chr_tarde'], [$link->fresh()->status, $link->fresh()->culqi_charge_id]);
    }

    // ── H5: privacidad ──────────────────────────────────────────

    /** T11 */
    public function test_the_payment_page_has_no_analytics_no_code_in_metadata_and_no_full_personal_data(): void
    {
        Setting::set('seo_gtm_id', 'GTM-X1');
        Setting::set('seo_google_analytics_id', 'G-X1');
        Setting::set('seo_facebook_pixel', '999');
        $link = $this->balanceLink($this->booking());

        $r = $this->get($link->url.'?lang=es')->assertOk();
        $html = $r->getContent();
        foreach (['gtm.js?id=', 'gtag/js?id=', "gtag('config'", "'PageView'", 'ana@example.com', '987654321', 'Ana Quispe', '<link rel="alternate" hreflang'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
        $this->assertStringContainsString('a***@e***.com', $html);
        $this->assertMatchesRegularExpression('#rel="canonical" href="[^"]*/pagar"#', $html);
        $this->assertMatchesRegularExpression('#og:url" content="[^"]*/pagar"#', $html);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $r->headers->get('Referrer-Policy'));

        // Y se paga sin mandar los datos: usa los de la reserva.
        $this->approve('chr_priv');
        $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), ['culqi_token' => 'tkn_x', 'shown_amount_cents' => 20000])
            ->assertOk()->assertJson(['success' => true]);
        Http::assertSent(fn ($q) => $q['email'] === 'ana@example.com');
        $this->assertSame('Ana Quispe', $link->fresh()->buyer_name);
    }

    public function test_the_thanks_page_keeps_gtm_but_never_shows_the_link_code(): void
    {
        Setting::set('seo_gtm_id', 'GTM-X1');
        $b = $this->booking();
        $link = $this->balanceLink($b);
        $session = ['last_bookings' => [$b->toArray()], 'conversion_pending' => true];

        $html = $this->withSession($session)->get('/es/checkout/gracias')->assertOk()->getContent();
        $this->assertStringContainsString('gtm.js?id=', $html);
        $this->assertStringContainsString('reserva_pagar_despues', $html);
        $this->assertStringContainsString('data-pay-now', $html);
        $this->assertStringNotContainsString($link->code, $html);

        $url = route('checkout.pay-booking', ['locale' => 'es', 'reference' => $b->reference]);
        $this->withSession($session)->get($url)->assertRedirect($link->url.'?lang=es');
        // Sin esa compra en la sesión, la referencia no sirve de nada.
        $this->flushSession();
        $this->get($url)->assertRedirect(route('checkout.thanks', ['locale' => 'es']));
    }

    public function test_a_refunded_link_no_longer_offers_payment(): void
    {
        $link = $this->standalone(['status' => 'refunded']);
        $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->assertDontSee('pl-culqi-btn', false);
    }
}
