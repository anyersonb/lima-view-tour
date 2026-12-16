<?php

namespace Tests\Feature;

use App\Mail\BookingBalanceLink;
use App\Mail\BookingBalancePaid;
use App\Mail\BookingConfirmed;
use App\Mail\BookingNotificationAdmin;
use App\Mail\BookingPaymentReminder;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Setting;
use App\Models\Tour;
use App\Services\BalancePaymentService;
use App\Support\BookingCalendar;
use App\Support\BookingTracking;
use App\Support\PayLinkMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FakesCulqiCharges;
use Tests\TestCase;

/**
 * Reservas SIN pagar ("pagar después" y las creadas a mano en el panel): cada una tiene su link
 * de pago automático (purpose=balance ligado a la reserva; nunca crea una reserva nueva), con
 * tarjeta. Las reservas con adelanto (partial) deben comportarse exactamente igual que antes.
 */
class PendingBookingPayLinkTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): BalancePaymentService
    {
        return app(BalancePaymentService::class);
    }

    /** "Pagar después" del checkout: plan later, total 200, nada pagado, saldo = 200. */
    private function laterBooking(array $overrides = [], int $days = 10): Booking
    {
        $tour = Tour::factory()->create(['price' => 100.00, 'is_published' => true, 'departure_time' => '09:00']);

        return Booking::factory()->create(array_merge([
            'tour_id' => $tour->id,
            'tour_title_snapshot' => 'City Tour',
            'travel_date' => now()->addDays($days)->toDateString(),
            'adults' => 2,
            'children' => 0,
            'unit_price' => 100,
            'total_price' => 200,
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_plan' => 'later',
            'payment_method' => 'pay_later',
            'payment_reference' => null,
            'amount_paid' => 0,
            'balance_due' => 200,
            'customer_name' => 'Ana Torres',
            'customer_email' => 'ana@example.com',
            'customer_phone' => '987654321',
            'locale' => 'es',
        ], $overrides));
    }

    /** Reserva creada a mano en el panel: sin payment_plan, balance_due 0. */
    private function operatorBooking(array $overrides = [], int $days = 10): Booking
    {
        return $this->laterBooking(array_merge([
            'payment_plan' => null,
            'balance_due' => 0,
            'payment_method' => 'cash',
        ], $overrides), $days);
    }

    private function depositBooking(): Booking
    {
        return $this->laterBooking([
            'status' => 'confirmed',
            'payment_status' => 'partial',
            'payment_plan' => 'deposit',
            'payment_method' => 'culqi',
            'payment_reference' => 'chr_deposit_1',
            'amount_paid' => 100,
            'balance_due' => 100,
        ]);
    }

    private function fakeCulqiApproved(string $id = 'chr_pend_ok'): void
    {
        Http::fake([
            'api.culqi.com/v2/charges' => Http::response([
                'object' => 'charge', 'id' => $id, 'outcome' => ['type' => 'venta_exitosa'],
            ], 201),
        ]);
    }

    private function culqiPay(PaymentLink $link, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), array_merge([
            'culqi_token' => 'tkn_test_pending',
        ], $body));
    }

    // ── Creación del link ───────────────────────────────────────

    public function test_a_later_booking_gets_a_link_for_the_net_amount_that_expires_48h_before_departure(): void
    {
        Mail::fake();
        $booking = $this->laterBooking();

        $link = $this->service()->ensureLink($booking);

        $this->assertNotNull($link);
        $this->assertSame('balance', $link->purpose);
        $this->assertSame($booking->id, $link->booking_id);
        $this->assertSame('pending', $link->status);
        $this->assertEquals(200.00, (float) $link->amount);
        $this->assertSame('es', $link->locale);
        $expected = BookingCalendar::departureAt($booking->travel_date->toDateString(), $booking->tour)->subHours(48);
        $this->assertSame($expected->getTimestamp(), $link->expires_at->getTimestamp());

        // No manda ningún correo.
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_ensure_link_reuses_the_open_link_instead_of_creating_more(): void
    {
        $booking = $this->laterBooking();

        $a = $this->service()->ensureLink($booking);
        $b = $this->service()->ensureLink($booking->fresh());

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, PaymentLink::where('booking_id', $booking->id)->count());
    }

    public function test_operator_created_booking_is_charged_the_total_and_the_link_lasts_until_departure(): void
    {
        $booking = $this->operatorBooking();

        $link = $this->service()->ensureLink($booking);

        $this->assertEquals(200.00, (float) $link->amount);
        $departure = BookingCalendar::departureAt($booking->travel_date->toDateString(), $booking->tour);
        $this->assertSame($departure->getTimestamp(), $link->expires_at->getTimestamp());
    }

    public function test_a_booking_without_travel_date_gets_a_link_that_never_expires(): void
    {
        $booking = $this->operatorBooking(['travel_date' => null]);

        $link = $this->service()->ensureLink($booking);

        $this->assertNotNull($link);
        $this->assertNull($link->expires_at);
    }

    public function test_discount_is_not_charged_twice_nor_missed(): void
    {
        // Reserva del panel: total 200 bruto - 40 de descuento => total_price 160 (ya NETO). Se cobra 160.
        $manual = $this->operatorBooking(['total_price' => 160, 'discount_type' => 'fixed', 'discount_value' => 40, 'discount_amount' => 40]);
        $this->assertEquals(160.00, (float) $this->service()->ensureLink($manual)->amount);

        // Checkout con cupón: total_price BRUTO 200, pero el saldo (neto del cupón) es 180. Se cobra 180.
        $coupon = $this->laterBooking(['total_price' => 200, 'balance_due' => 180, 'customer_email' => 'c@example.com']);
        $this->assertEquals(180.00, (float) $this->service()->ensureLink($coupon)->amount);

        // El operador bajó el precio después de la compra: nunca se cobra más que el total vigente.
        $lowered = $this->laterBooking(['total_price' => 150, 'balance_due' => 200, 'customer_email' => 'd@example.com']);
        $this->assertEquals(150.00, (float) $this->service()->ensureLink($lowered)->amount);
    }

    public function test_a_changed_amount_cancels_the_old_link_and_the_old_link_stops_charging(): void
    {
        $booking = $this->operatorBooking();
        $old = $this->service()->ensureLink($booking);

        $booking->update(['total_price' => 120]);

        // El link viejo ya no cobra (monto distinto al de hoy).
        $this->assertFalse($old->fresh()->load('booking')->balanceIsPayable());
        Http::fake();
        $this->culqiPay($old)->assertStatus(422);
        Http::assertNothingSent();

        $new = $this->service()->ensureLink($booking->fresh());
        $this->assertNotSame($old->id, $new->id);
        $this->assertEquals(120.00, (float) $new->amount);
        $this->assertSame('cancelled', $old->fresh()->status);
    }

    public function test_a_changed_travel_date_does_not_reuse_a_link_with_the_old_expiry(): void
    {
        $booking = $this->laterBooking();
        $old = $this->service()->ensureLink($booking);

        $booking->update(['travel_date' => now()->addDays(20)->toDateString()]);
        $new = $this->service()->ensureLink($booking->fresh());

        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('cancelled', $old->fresh()->status);
    }

    public function test_no_link_when_the_booking_already_has_a_payment_reference(): void
    {
        $booking = $this->laterBooking(['payment_reference' => 'chr_in_flight']);

        $this->assertNull($this->service()->ensureLink($booking));
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_no_link_for_cancelled_completed_paid_or_zero_amount_bookings(): void
    {
        $this->assertNull($this->service()->ensureLink($this->laterBooking(['status' => 'cancelled'])));
        $this->assertNull($this->service()->ensureLink($this->laterBooking(['status' => 'completed'])));
        $this->assertNull($this->service()->ensureLink($this->laterBooking(['status' => 'confirmed', 'payment_status' => 'paid', 'balance_due' => 0])));
        $this->assertNull($this->service()->ensureLink($this->operatorBooking(['total_price' => 0])));
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_no_link_when_the_deadline_already_passed_and_ensure_link_never_throws(): void
    {
        // later: sale en 1 día => el link habría vencido hace 24 h (48 h antes).
        $this->assertNull($this->service()->ensureLink($this->laterBooking([], 1)));
        // Operador: la salida ya ocurrió.
        $this->assertNull($this->service()->ensureLink($this->operatorBooking([], -2)));
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_operator_booking_can_still_get_a_link_inside_the_48h_window(): void
    {
        // Operador: vence a la hora de salida, no 48 h antes.
        $booking = $this->operatorBooking([], 1);

        $this->assertNotNull($this->service()->ensureLink($booking));
    }

    public function test_nothing_changes_when_no_payment_method_is_available(): void
    {
        config(['services.culqi.enabled' => false, 'services.paypal.client_id' => '']);
        $booking = $this->laterBooking();

        $this->assertNull($this->service()->ensureLink($booking));
        $this->assertSame(0, PaymentLink::count());
    }

    // ── Pago ────────────────────────────────────────────────────

    public function test_paying_the_link_with_card_confirms_and_pays_the_booking_once(): void
    {
        Mail::fake();
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $this->fakeCulqiApproved('chr_pend_1');

        $this->culqiPay($link, ['amount' => 1])->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/charges')
            && $r['amount'] === 20000
            && $r['email'] === 'ana@example.com'
            && $r['metadata']['kind'] === 'booking_payment');

        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('confirmed', $booking->status);
        $this->assertEquals(200.00, (float) $booking->amount_paid);
        $this->assertEquals(0.00, (float) $booking->balance_due);
        $this->assertNotNull($booking->paid_at);
        $this->assertSame('culqi', $booking->payment_method);
        $this->assertSame('chr_pend_1', $booking->payment_reference);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame(1, Booking::count(), 'Pagar el link nunca crea una reserva nueva');

        // Recibo con texto de "pago" (no de saldo) y conversión como compra pagada al 100%.
        Mail::assertSent(BookingBalancePaid::class, fn (BookingBalancePaid $m) => $m->fullPayment && $m->hasTo('ana@example.com'));
        $this->assertSame('booking', session('last_payment.kind'));
        $this->assertSame('full', session('last_payment.mode'));
    }

    public function test_double_submit_and_replayed_webhook_are_idempotent(): void
    {
        Mail::fake();
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $this->fakeCulqiApproved('chr_pend_2');

        $this->culqiPay($link)->assertOk();
        $this->culqiPay($link, ['culqi_token' => 'tkn_again'])->assertStatus(422);
        Http::assertSentCount(1);

        // El webhook de Culqi llega después: no toca nada.
        $this->fakeCulqiLookup();
        $payload = json_encode(['type' => 'charge.creation.succeeded', 'data' => ['id' => 'chr_pend_2']]);
        $this->call('POST', route('webhooks.culqi'), [], [], [], [
            'HTTP_X-Culqi-Signature' => hash_hmac('sha256', $payload, $this->webhookSecret),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertEquals(200.00, (float) $booking->amount_paid);
        $this->assertFalse($this->service()->settle($booking, 'culqi', 'chr_pend_2', 200.00, $link->fresh()));
        Mail::assertSent(BookingBalancePaid::class, 1);
    }

    public function test_webhook_completes_a_charge_whose_sync_flow_never_marked_the_booking(): void
    {
        Mail::fake();
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        // Cobrado, link con constancia, pero la reserva quedó sin marcar (falló a medias).
        $link->forceFill(['culqi_charge_id' => 'chr_half', 'status' => 'paid', 'paid_at' => now()])->save();

        $this->fakeCulqiLookup();
        $payload = json_encode(['type' => 'charge.succeeded', 'data' => ['id' => 'chr_half']]);
        $this->call('POST', route('webhooks.culqi'), [], [], [], [
            'HTTP_X-Culqi-Signature' => hash_hmac('sha256', $payload, $this->webhookSecret),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('confirmed', $booking->status);
        $this->assertEquals(200.00, (float) $booking->amount_paid);
    }

    public function test_declined_card_leaves_the_booking_pending(): void
    {
        Mail::fake();
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        Http::fake(['api.culqi.com/v2/charges' => Http::response(['object' => 'error', 'type' => 'card_error', 'code' => 'card_declined', 'user_message' => 'x'], 400)]);

        $this->culqiPay($link)->assertStatus(402);

        $this->assertSame('pending', $booking->fresh()->payment_status);
        $this->assertSame('pending', $link->fresh()->status);
    }

    public function test_a_cancelled_booking_cannot_be_paid_with_its_old_link(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $booking->update(['status' => 'cancelled']);
        Http::fake();

        $this->culqiPay($link)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_an_expired_link_cannot_be_paid(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $link->forceFill(['expires_at' => now()->subMinute()])->save();
        Http::fake();

        $this->culqiPay($link)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame('pending', $booking->fresh()->payment_status);
    }

    public function test_a_booking_that_got_a_payment_reference_meanwhile_cannot_be_paid_by_link(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $booking->update(['payment_reference' => 'chr_other']);
        Http::fake();

        $this->culqiPay($link)->assertStatus(422);

        Http::assertNothingSent();
    }

    // ── partial no cambia ───────────────────────────────────────

    public function test_partial_bookings_behave_exactly_as_before(): void
    {
        Mail::fake();
        $booking = $this->depositBooking();

        // hasPendingBalance / scope siguen hablando SOLO de adelanto + saldo.
        $this->assertTrue($booking->hasPendingBalance());
        $pending = $this->laterBooking(['customer_email' => 'p@example.com']);
        $this->assertFalse($pending->hasPendingBalance());
        $this->assertSame([$booking->id], Booking::withPendingBalance()->pluck('id')->all());

        // ensureLink en partial NO crea links (solo reutiliza el existente).
        $this->assertNull($this->service()->ensureLink($booking));
        $this->assertSame(0, PaymentLink::where('booking_id', $booking->id)->count());

        $link = $this->service()->createLink($booking, null, false);
        $this->assertEquals(100.00, (float) $link->amount);
        $this->assertSame($link->id, $this->service()->ensureLink($booking)->id);
        $this->assertSame($link->id, BookingTracking::payLink($booking)->id);

        $this->fakeCulqiApproved('chr_bal_x');
        $this->culqiPay($link)->assertOk();

        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertEquals(200.00, (float) $booking->amount_paid);
        $this->assertSame('culqi', $booking->balance_payment_method);
        $this->assertNotNull($booking->balance_paid_at);
        // El adelanto conserva su método y referencia originales.
        $this->assertSame('chr_deposit_1', $booking->payment_reference);
        Mail::assertSent(BookingBalancePaid::class, fn ($m) => ! $m->fullPayment);
    }

    public function test_marking_a_pending_booking_does_not_open_the_balance_actions(): void
    {
        $this->assertFalse($this->laterBooking()->hasPendingBalance());
        $this->assertTrue($this->laterBooking(['customer_email' => 'q@example.com'])->hasPayableAmount());
    }

    // ── Dónde se ve el botón ────────────────────────────────────

    public function test_thanks_page_offers_pay_now_per_pending_booking_above_the_other_actions(): void
    {
        $a = $this->laterBooking();
        $b = $this->laterBooking(['customer_email' => 'ana@example.com', 'tour_title_snapshot' => 'Paracas']);

        $html = $this->withSession(['last_bookings' => collect([$a, $b])->toArray()])
            ->get(route('checkout.thanks', ['locale' => 'es']))
            ->assertOk()
            ->getContent();

        $this->assertSame(2, substr_count($html, 'data-pay-now'));
        $this->assertStringContainsString('Pagar ahora', $html);
        $this->assertStringContainsString('US$200.00', $html);
        $this->assertStringContainsString($a->reference, $html);
        // Por encima de "Ver más tours" y sin tocar el resto de la página.
        $this->assertLessThan(strpos($html, __('checkout_ui.thanks_back_tours')), strpos($html, 'data-pay-now'));
        $this->assertStringContainsString(route('home', ['locale' => 'es']), $html);
        $this->assertSame(2, PaymentLink::count());
    }

    public function test_thanks_page_has_no_pay_button_for_paid_bookings(): void
    {
        $paid = $this->laterBooking(['status' => 'confirmed', 'payment_status' => 'paid', 'amount_paid' => 200, 'balance_due' => 0, 'payment_reference' => 'chr_x']);

        $html = $this->withSession(['last_bookings' => collect([$paid])->toArray()])
            ->get(route('checkout.thanks', ['locale' => 'es']))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('data-pay-now', $html);
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_thanks_page_in_english_and_portuguese(): void
    {
        $en = $this->laterBooking(['locale' => 'en']);
        $this->withSession(['last_bookings' => collect([$en])->toArray()])
            ->get(route('checkout.thanks', ['locale' => 'en']))->assertSee('Pay now', false);

        $pt = $this->laterBooking(['locale' => 'pt', 'customer_email' => 'pt@example.com']);
        $this->withSession(['last_bookings' => collect([$pt])->toArray()])
            ->get(route('checkout.thanks', ['locale' => 'pt']))->assertSee('Pagar agora', false);
    }

    public function test_tracking_page_says_pay_now_for_pending_and_pay_balance_for_partial(): void
    {
        $pending = $this->laterBooking();
        $url = BookingTracking::url($pending, 'es');
        $this->get($url)->assertOk()->assertSee('Pagar ahora', false)->assertSee('data-pay-now', false)->assertDontSee('Pagar saldo');

        $deposit = $this->depositBooking();
        $this->service()->createLink($deposit, null, false);
        $this->get(BookingTracking::url($deposit, 'es'))->assertOk()->assertSee('Pagar saldo', false)->assertDontSee('Pagar ahora');
    }

    public function test_confirmed_email_for_a_pending_booking_has_the_button_and_no_longer_promises_a_link(): void
    {
        $booking = $this->laterBooking();

        // El correo SOLO lee: sin link previo no crea ninguno (los correos no cuestan una consulta por reserva).
        (new BookingConfirmed(collect([$booking]), 'ana@example.com'))->render();
        $this->assertSame(0, PaymentLink::count());

        $link = $this->service()->ensureLink($booking);
        $html = (new BookingConfirmed(collect([$booking->fresh()]), 'ana@example.com'))->render();

        $this->assertStringContainsString($link->url, $html);
        $this->assertStringContainsString('Pagar ahora', $html);
        $this->assertStringContainsString('#153f32', $html);
        $this->assertStringNotContainsString('te enviaremos el link de pago', $html);
    }

    public function test_confirmed_email_keeps_the_old_promise_when_no_link_can_exist(): void
    {
        config(['services.culqi.enabled' => false, 'services.paypal.client_id' => '']);
        $booking = $this->laterBooking();

        $html = (new BookingConfirmed(collect([$booking]), 'ana@example.com'))->render();

        $this->assertStringContainsString('te enviaremos el link de pago', $html);
        $this->assertStringNotContainsString('data-pay-now', $html);
    }

    public function test_confirmed_email_for_a_deposit_booking_shows_the_balance_button_only_if_a_link_exists(): void
    {
        $booking = $this->depositBooking();

        $without = (new BookingConfirmed(collect([$booking]), 'ana@example.com'))->render();
        $this->assertStringNotContainsString('data-pay-now', $without);
        $this->assertStringContainsString('Te enviaremos por correo un enlace de pago seguro para el saldo', $without);

        $link = $this->service()->createLink($booking, null, false);
        $with = (new BookingConfirmed(collect([$booking->fresh()]), 'ana@example.com'))->render();
        $this->assertStringContainsString($link->url, $with);
        $this->assertStringContainsString('Pagar saldo', $with);
    }

    public function test_payment_reminder_prefers_the_manual_link_and_otherwise_uses_the_automatic_one(): void
    {
        $manual = $this->laterBooking(['payment_link_url' => 'https://pago.example.com/manual-123']);
        $html = (new BookingPaymentReminder(collect([$manual]), 'ana@example.com'))->render();
        $this->assertStringContainsString('https://pago.example.com/manual-123', $html);
        $this->assertSame(0, PaymentLink::where('booking_id', $manual->id)->count(), 'Con link manual no se crea uno automático');
        $this->assertStringNotContainsString('data-pay-now', $html);

        $auto = $this->laterBooking(['customer_email' => 'b@example.com']);
        $link = $this->service()->ensureLink($auto);
        $html = (new BookingPaymentReminder(collect([$auto]), 'b@example.com'))->render();
        $this->assertStringContainsString($link->url, $html);
        $this->assertStringContainsString('Pagar ahora y confirmar mi reserva', $html);
    }

    public function test_admin_notification_carries_the_link_to_forward_it_by_whatsapp(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);

        $html = (new BookingNotificationAdmin(collect([$booking]), 'later'))->render();

        $this->assertStringContainsString($link->url, $html);
        $this->assertStringContainsString('Link de pago para el cliente', $html);
    }

    public function test_balance_link_email_never_says_balance_or_deposit_to_someone_who_paid_nothing(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);

        foreach (['es' => 'Pagar ahora', 'en' => 'Pay now', 'pt' => 'Pagar agora'] as $locale => $cta) {
            $booking->update(['locale' => $locale]);
            $html = (new BookingBalanceLink($booking->fresh(), $link))->render();
            $this->assertStringContainsString($cta, $html, $locale);
            $this->assertDoesNotMatchRegularExpression('/\b(saldo|adelanto|balance|deposit|sinal)\b/iu', strip_tags($html), $locale);
        }

        $envelope = (new BookingBalanceLink($booking->fresh(), $link))->envelope();
        $this->assertStringNotContainsString('saldo', mb_strtolower($envelope->subject));
    }

    public function test_pay_page_for_a_booking_link_does_not_talk_about_balance_or_paid_deposit(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);

        $html = $this->get(route('payment-links.show', ['code' => $link->code]))->assertOk()->getContent();

        $this->assertStringContainsString('pl-culqi-btn', $html);
        $this->assertDoesNotMatchRegularExpression('/\b(saldo|adelanto)\b/iu', strip_tags($html));

        $booking->update(['total_price' => 120, 'balance_due' => 120]);
        $this->assertDoesNotMatchRegularExpression('/\b(saldo|adelanto)\b/iu', $this->get(route('payment-links.show', ['code' => $link->code]))->getContent());
    }

    // ── Quién crea el link antes del correo ─────────────────────

    public function test_checkout_pay_later_creates_the_link_before_the_emails_and_thanks_shows_the_button(): void
    {
        Mail::fake();
        $tour = Tour::factory()->create(['price' => 150.00, 'is_published' => true]);
        app(\App\Services\CartService::class)->add($tour, 2, 1, now()->addDays(10)->format('Y-m-d'));
        Http::fake();

        $this->post(route('checkout.process', ['locale' => 'es']), [
            'payment_mode' => 'later',
            'customer_name' => 'Juan Pérez García',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
            'accept_terms' => '1',
        ])->assertRedirectToRoute('checkout.thanks', ['locale' => 'es']);

        $booking = Booking::firstOrFail();
        $link = PaymentLink::where('booking_id', $booking->id)->firstOrFail();
        $this->assertEquals(450.00, (float) $link->amount);
        $this->assertSame(1, PaymentLink::count());

        Mail::assertSent(BookingConfirmed::class, fn (BookingConfirmed $m) => str_contains($m->render(), $link->url));
        Mail::assertSent(BookingNotificationAdmin::class, fn (BookingNotificationAdmin $m) => str_contains($m->render(), $link->url));

        $this->get(route('checkout.thanks', ['locale' => 'es']))
            ->assertOk()->assertSee('data-pay-now', false)->assertSee('Pagar ahora', false)->assertSee('US$450.00', false);
        $this->assertSame(1, PaymentLink::count(), 'La página de gracias reutiliza el link, no crea otro');
    }

    public function test_the_reminder_command_gives_old_pending_bookings_their_link_and_puts_it_in_the_email(): void
    {
        Mail::fake();
        $booking = $this->laterBooking([], 3);
        $booking->forceFill(['created_at' => now()->subDay()])->saveQuietly();
        $this->assertSame(0, PaymentLink::count());

        $this->artisan('bookings:send-payment-reminders')->assertSuccessful();

        // Sale en 3 días: el link (vence 48 h antes) todavía es válido y viaja en el recordatorio.
        $link = PaymentLink::where('booking_id', $booking->id)->first();
        $this->assertNotNull($link);
        Mail::assertSent(BookingPaymentReminder::class, fn ($m) => str_contains($m->render(), $link->url));
    }

    // ── Panel / WhatsApp / recordatorio ─────────────────────────

    public function test_whatsapp_message_is_in_the_booking_language_and_carries_the_link(): void
    {
        $booking = $this->laterBooking(['locale' => 'en', 'customer_phone' => '987654321']);
        $link = $this->service()->ensureLink($booking);

        $url = PayLinkMessage::whatsappUrl($booking, $link);

        $this->assertStringStartsWith('https://wa.me/51987654321?text=', $url);
        $text = urldecode(substr($url, strlen('https://wa.me/51987654321?text=')));
        $this->assertStringContainsString('Hi Ana', $text);
        $this->assertStringContainsString($link->url.'?lang=en', $text);
        $this->assertStringContainsString('US$200.00', $text);

        $this->assertNull(PayLinkMessage::whatsappUrl($this->laterBooking(['customer_phone' => null, 'customer_email' => 'z@example.com']), $link));
        $this->assertSame('51987654321', PayLinkMessage::phoneDigits('+51 987-654-321'));
    }

    public function test_payment_reminder_goes_out_three_days_before(): void
    {
        $this->assertSame(3, config('cart.payment_reminder.days_before'));
    }

    public function test_an_unusable_link_tells_the_customer_how_to_get_a_new_one(): void
    {
        $booking = $this->laterBooking();
        $link = $this->service()->ensureLink($booking);
        $booking->update(['status' => 'cancelled']);

        foreach (['es', 'en', 'pt'] as $lang) {
            $this->get('/pagar/'.$link->code.'?lang='.$lang)
                ->assertOk()
                ->assertSee(__('payment_links.not_available', [], $lang))
                ->assertSee('data-wa-location="link-pago"', false);
        }
    }
}
