<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\BookingBalanceLink;
use App\Mail\BookingBalancePaid;
use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\PaymentAttempt;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Models\User;
use App\Services\BalancePaymentService;
use App\Support\BookingCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Reserva YA PAGADA cuyo total cambia al editarla: la diferencia queda registrada ('partial' + price_increase_at),
 * no se envía nada solo, los correos no hablan de adelanto del 50 %, ningún cron la toca y se cobra con un link
 * solo por la diferencia. Si el total baja no se devuelve nada ni se falsea amount_paid.
 */
class PaidBookingPriceIncreaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
            'services.paypal.client_id' => 'paypal-client-id',
            'services.paypal.secret' => 'paypal-secret',
            'services.paypal.mode' => 'sandbox',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        $u = User::firstWhere('email', 'qa@webtilia.com') ?? User::factory()->create(['email' => 'qa@webtilia.com']);
        $this->actingAs($u);

        return $u;
    }

    /** Pagada al 100 % con Culqi: 2 personas a US$100 = US$200. */
    private function paid(array $o = []): Booking
    {
        $tour = Tour::factory()->create(['price' => 100, 'is_published' => true, 'departure_time' => '09:00']);

        return Booking::factory()->create(array_merge([
            'tour_id' => $tour->id, 'tour_title_snapshot' => 'City Tour',
            'travel_date' => now()->addDays(10)->toDateString(),
            'adults' => 2, 'children' => 0, 'unit_price' => 100, 'total_price' => 200,
            'status' => 'confirmed', 'payment_status' => 'paid', 'payment_plan' => 'full',
            'payment_method' => 'culqi', 'payment_reference' => 'chr_first',
            'amount_paid' => 200, 'balance_due' => 0,
            'customer_name' => 'Ana Torres', 'customer_email' => 'ana@example.com', 'customer_phone' => '987654321', 'locale' => 'es',
        ], $o));
    }

    private function deposit(array $o = []): Booking
    {
        return $this->paid(array_merge([
            'payment_status' => 'partial', 'payment_plan' => 'deposit', 'amount_paid' => 100, 'balance_due' => 100,
            'payment_reference' => 'chr_deposit_1',
        ], $o));
    }

    private function edit(Booking $b, array $form): \Livewire\Features\SupportTesting\Testable
    {
        $this->admin();

        return Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->fillForm($form)
            ->call('save');
    }

    private function service(): BalancePaymentService
    {
        return app(BalancePaymentService::class);
    }

    // ── El total SUBE en una reserva pagada ────────────────────────────────

    public function test_raising_the_total_of_a_paid_booking_registers_the_difference_and_sends_nothing(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->edit($b, ['adults' => 3, 'total_price' => '300.00'])
            ->assertHasNoFormErrors()
            ->assertNotified('Falta cobrar US$100.00 de esta reserva');

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertEquals(200.00, (float) $b->amount_paid, 'amount_paid no se falsea');
        $this->assertEquals(300.00, (float) $b->total_price);
        $this->assertNotNull($b->price_increase_at);
        $this->assertSame('chr_first', $b->payment_reference);
        $this->assertTrue($b->isPriceIncreaseDue());
        $this->assertTrue($b->hasPendingBalance());
        $this->assertSame(10000, $b->payableCents());

        Mail::assertNothingSent();
        $this->assertSame(0, PaymentLink::count(), 'No se crea ni se envía ningún link solo.');
    }

    public function test_changing_passengers_in_the_form_recalculates_and_registers_the_difference(): void
    {
        $this->admin();
        Mail::fake();
        $b = $this->paid();

        Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->set('data.adults', 3)
            ->call('save')
            ->assertHasNoFormErrors();

        $b = $b->fresh();
        $this->assertEquals(300.00, (float) $b->total_price);
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(100.00, (float) $b->balance_due);
    }

    public function test_a_paid_booking_with_a_coupon_keeps_its_discount_and_only_the_increase_is_owed(): void
    {
        Mail::fake();
        // Como el checkout: el total queda bruto (200) y lo cobrado es neto del cupón (180).
        $b = $this->paid(['amount_paid' => 180]);

        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(100.00, (float) $b->balance_due, 'Solo los US$100 que subió; el cupón no se vuelve a cobrar.');
        $this->assertEquals(180.00, (float) $b->amount_paid);

        $this->assertTrue($this->service()->settle($b, 'culqi', 'chr_second', 100.00));
        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(280.00, (float) $b->amount_paid);
        $this->assertEquals(0.00, (float) $b->balance_due);
    }

    public function test_the_difference_is_registered_even_if_the_booking_never_stored_amount_paid(): void
    {
        Mail::fake();
        $b = $this->paid(['amount_paid' => 0, 'payment_plan' => null]); // importe antiguo

        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);

        $this->assertEquals(100.00, (float) $b->fresh()->balance_due, 'No se cobra el total entero por un dato antiguo.');
    }

    public function test_going_down_and_back_up_never_charges_money_the_customer_already_paid(): void
    {
        Mail::fake();
        $b = $this->paid(); // pagó 200

        $this->edit($b, ['adults' => 1, 'total_price' => '100.00']);
        $this->edit($b->fresh(), ['adults' => 2, 'total_price' => '200.00'])
            ->assertNotified('El cliente ya tenía pagado este total');

        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertNull($b->price_increase_at);

        // Baja a 100 (100 a favor) y sube a 300: solo debe 100, no 200.
        $this->edit($b, ['adults' => 1, 'total_price' => '100.00']);
        $this->edit($b->fresh(), ['adults' => 3, 'total_price' => '300.00'])
            ->assertNotified('Falta cobrar US$100.00 de esta reserva');

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertEquals(200.00, (float) $b->amount_paid);
    }

    public function test_saving_twice_without_reloading_keeps_the_difference_owed(): void
    {
        Mail::fake();
        $this->admin();
        $b = $this->paid();

        $page = Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->set('data.adults', 3)
            ->call('save')
            ->assertSet('data.payment_status', 'partial')
            ->call('save')
            ->assertHasNoFormErrors();

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status, 'El segundo guardado no puede borrar la deuda.');
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertEquals(200.00, (float) $b->amount_paid, 'No se registra dinero que no entró.');
        $this->assertNotNull($b->price_increase_at);

        // Y al revés: si vuelve al total que ya pagó, el formulario también queda en Pagada.
        $page->set('data.adults', 2)->call('save')->assertSet('data.payment_status', 'paid')->call('save');
        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(200.00, (float) $b->amount_paid);
    }

    public function test_the_public_link_says_it_is_only_the_difference(): void
    {
        Mail::fake();
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $link = $this->service()->createLink($b->fresh(), null, false);

        foreach (['es' => 'Diferencia por pagar', 'en' => 'Difference to pay', 'pt' => 'Diferença a pagar'] as $locale => $label) {
            $this->assertSame($label, __('payment_links.difference_due_label', [], $locale));
        }
        $this->get('/pagar/'.$link->code)->assertOk()->assertSee('Diferencia por pagar')->assertSee('US$200.00')->assertSee('US$100.00');
    }

    // ── Cron, correos y seguimiento ────────────────────────────────────────

    public function test_no_cron_cancels_reminds_or_flags_a_paid_booking_that_went_up(): void
    {
        Mail::fake();
        // Sale en 3 días: dentro de todas las ventanas de recordatorio y de "pago en riesgo".
        $b = $this->paid(['travel_date' => BookingCalendar::today()->addDays(3)->toDateString()]);
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        Mail::fake(); // lo que importa es lo que mandan los comandos

        foreach (['bookings:send-balance-reminders', 'bookings:send-payment-reminders', 'carts:send-recovery'] as $cmd) {
            Artisan::call($cmd);
        }
        Artisan::call('bookings:send-payment-reminders', ['--urgent' => true]);

        $b = $b->fresh();
        Mail::assertNothingSent();
        $this->assertSame('confirmed', $b->status, 'Ningún proceso la cancela.');
        $this->assertSame('partial', $b->payment_status);
        $this->assertNull($b->balance_reminder_sent_at);
        $this->assertNull($b->payment_reminder_sent_at);
        $this->assertSame(0, PaymentLink::count());
        $this->assertFalse(Booking::query()->paymentAtRisk()->whereKey($b->id)->exists(), '"Pago en riesgo" es solo de reservas sin pagar.');
        $this->assertFalse(Booking::query()->withoutPaymentReminder()->whereKey($b->id)->exists());
    }

    public function test_the_automatic_balance_reminder_still_works_for_a_real_deposit(): void
    {
        Mail::fake();
        $b = $this->deposit(['travel_date' => BookingCalendar::today()->addDays(3)->toDateString()]);

        Artisan::call('bookings:send-balance-reminders');

        Mail::assertSent(BookingBalanceLink::class, fn ($m) => $m->hasTo('ana@example.com'));
        $this->assertNotNull($b->fresh()->balance_reminder_sent_at);
    }

    public function test_emails_for_a_price_increase_do_not_talk_about_a_50_percent_deposit(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $b = $b->fresh();
        $link = $this->service()->createLink($b, null, false);

        $mail = new BookingBalanceLink($b, $link);
        $html = $mail->render();
        $this->assertStringContainsString('Diferencia a pagar', $html);
        $this->assertStringContainsString('Pagar diferencia', $html);
        $this->assertStringNotContainsString('adelanto', mb_strtolower($html));
        $this->assertStringNotContainsString('50%', $html);
        $this->assertStringNotContainsString('reembolsable', $html, 'La regla del adelanto no aplica a una diferencia.');
        $this->assertStringContainsString('diferencia', mb_strtolower($mail->envelope()->subject));

        $confirmed = (new BookingConfirmed(collect([$b]), 'ana@example.com'))->render();
        $this->assertStringNotContainsString('Adelanto 50%', $confirmed);
        $this->assertStringContainsString('Diferencia por pagar', $confirmed);
        $this->assertStringContainsString('US$100.00', $confirmed);
    }

    public function test_emails_for_a_real_deposit_still_say_deposit(): void
    {
        $b = $this->deposit();
        $link = $this->service()->createLink($b, null, false);

        $this->assertStringContainsString('adelanto', mb_strtolower((new BookingBalanceLink($b, $link))->render()));
        $this->assertStringContainsString('Adelanto 50%', (new BookingConfirmed(collect([$b]), 'ana@example.com'))->render());
    }

    public function test_the_public_tracking_page_explains_the_difference(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);

        $html = $this->get($b->fresh()->trackingUrl('es'))->assertOk()->getContent();

        $this->assertStringContainsString('falta una diferencia', $html);
        $this->assertStringContainsString('Diferencia por pagar', $html);
        $this->assertStringNotContainsString('Adelanto pagado', $html);
    }

    // ── Enviar el link solo por la diferencia ──────────────────────────────

    public function test_the_operator_sends_a_link_only_for_the_difference_when_pressing_the_button(): void
    {
        Mail::fake();
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $b = $b->fresh();

        $this->actingAs(User::firstWhere('email', 'qa@webtilia.com'));
        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->assertTableActionVisible('balanceLink', $b)
            ->assertSee('Pagada · falta una diferencia')
            ->callTableAction('balanceLink', $b, ['send_email' => true]);

        $link = PaymentLink::firstOrFail();
        $this->assertSame('balance', $link->purpose);
        $this->assertEquals(100.00, (float) $link->amount, 'El link cobra solo la diferencia.');
        $this->assertSame($b->id, $link->booking_id);
        Mail::assertSent(BookingBalanceLink::class, fn ($m) => $m->hasTo('ana@example.com'));
        // El link vence a la hora de salida (no 48 h antes): el operador decide cuándo cobrar.
        $this->assertTrue($link->expires_at->equalTo($b->departureAt()->copy()->utc()));
    }

    public function test_paying_the_difference_link_leaves_the_booking_paid_and_keeps_the_first_reference(): void
    {
        Mail::fake();
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $b = $b->fresh();
        $link = $this->service()->createLink($b, null, false);

        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'fake-token'], 200),
            '*/v2/checkout/orders' => Http::response(['id' => 'ORDER-INC'], 201),
        ]);
        $this->postJson(route('payment-links.paypal.create', ['code' => $link->code]))->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v2/checkout/orders') && $r['purchase_units'][0]['amount']['value'] === '100.00');

        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'fake-token'], 200),
            '*/v2/checkout/orders/ORDER-INC/capture' => Http::response([
                'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['id' => 'CAP-INC-1']]]]],
            ], 200),
            '*/v2/checkout/orders/ORDER-INC' => Http::response([
                'id' => 'ORDER-INC', 'purchase_units' => [['amount' => ['currency_code' => 'USD', 'value' => '100.00']]],
            ], 200),
        ]);
        $this->postJson(route('payment-links.paypal.capture', ['code' => $link->code]), ['orderID' => 'ORDER-INC'])
            ->assertOk()->assertJson(['success' => true]);

        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertSame('confirmed', $b->status);
        $this->assertEquals(300.00, (float) $b->amount_paid, 'Suma lo cobrado: 200 + 100.');
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertNull($b->price_increase_at);
        $this->assertFalse($b->isPriceIncreaseDue());
        $this->assertSame('chr_first', $b->payment_reference, 'Conserva la referencia del primer pago.');
        $this->assertSame('CAP-INC-1', $b->balance_payment_reference);
        $this->assertSame('paypal', $b->balance_payment_method);
        $this->assertNotNull($b->balance_paid_at);
        $this->assertSame(1, Booking::count());
        $this->assertSame('paid', $link->fresh()->status);
        Mail::assertSent(BookingBalancePaid::class, 1);
    }

    public function test_the_difference_can_also_be_marked_as_paid_by_hand(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);

        $this->assertTrue($this->service()->markPaidManually($b->fresh(), 'cash', 'recibo-77'));

        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(300.00, (float) $b->amount_paid);
        $this->assertNull($b->price_increase_at);
        $this->assertSame('chr_first', $b->payment_reference);
    }

    public function test_the_same_payment_repeated_is_not_applied_twice_even_after_a_second_increase(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $this->assertTrue($this->service()->settle($b->fresh(), 'culqi', 'chr_diff_1', 100.00));

        // Otro aumento después de haber pagado el primero (la reserva ya tiene balance_paid_at).
        $this->edit($b->fresh(), ['adults' => 4, 'total_price' => '400.00']);
        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertNotNull($b->balance_paid_at);

        // El aviso repetido del primer cobro NO paga la segunda diferencia...
        $this->assertFalse($this->service()->settle($b, 'culqi', 'chr_diff_1', 100.00));
        $this->assertSame('partial', $b->fresh()->payment_status);
        $this->assertEquals(300.00, (float) $b->fresh()->amount_paid);

        // ...pero un cobro nuevo sí.
        $this->assertTrue($this->service()->settle($b->fresh(), 'culqi', 'chr_diff_2', 100.00));
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertEquals(400.00, (float) $b->fresh()->amount_paid);
    }

    // ── Con un adelanto del 50 % o un link de saldo ya abierto ─────────────

    public function test_the_balance_of_a_deposit_follows_the_total_and_the_old_link_stops_working(): void
    {
        Mail::fake();
        $b = $this->deposit();
        $link = $this->service()->createLink($b, null, false);

        $this->edit($b, ['adults' => 3, 'total_price' => '300.00'])->assertNotified('Ahora falta cobrar US$200.00');

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertEquals(200.00, (float) $b->balance_due);
        $this->assertEquals(100.00, (float) $b->amount_paid, 'Lo cobrado no cambia.');
        $this->assertNull($b->price_increase_at, 'Sigue siendo un adelanto: conserva su recordatorio automático.');
        $this->assertFalse($link->fresh()->balanceIsPayable(), 'El link con el saldo anterior ya no cobra.');
        Mail::assertNothingSent();

        $new = $this->service()->createLink($b, null, false);
        $this->assertEquals(200.00, (float) $new->amount);
        $this->assertTrue($this->service()->settle($b, 'culqi', 'chr_bal', 200.00, $new));
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertEquals(300.00, (float) $b->fresh()->amount_paid);
    }

    public function test_saving_a_deposit_twice_moves_the_balance_only_once_and_back_down_restores_it(): void
    {
        $b = $this->deposit();
        $this->admin();
        $form = Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->fillForm(['total_price' => '300.00'])->call('save')->call('save');
        $this->assertEquals(200.00, (float) $b->fresh()->balance_due);

        $form->fillForm(['total_price' => '200.00'])->call('save');
        $this->assertSame('partial', $b->fresh()->payment_status);
        $this->assertEquals(100.00, (float) $b->fresh()->balance_due);
        $this->assertEquals(100.00, (float) $b->fresh()->amount_paid);
    }

    public function test_a_deposit_with_a_coupon_keeps_its_discount_when_the_total_changes(): void
    {
        // Total bruto 200, cupón 20: pagó 90 y debe 90.
        $b = $this->deposit(['amount_paid' => 90, 'balance_due' => 90]);
        $this->edit($b, ['total_price' => '300.00']);
        $this->assertEquals(190.00, (float) $b->fresh()->balance_due);
    }

    public function test_lowering_a_deposit_to_or_below_what_was_paid_closes_it_without_inventing_money(): void
    {
        $exact = $this->deposit();
        $this->edit($exact, ['total_price' => '100.00'])->assertNotified('La reserva quedó pagada');
        $this->assertSame('paid', $exact->fresh()->payment_status);
        $this->assertEquals(0.00, (float) $exact->fresh()->balance_due);

        $below = $this->deposit(['payment_reference' => 'chr_deposit_2']);
        $this->edit($below, ['total_price' => '80.00'])->assertNotified('Al cliente le corresponden US$20.00 a favor');
        $this->assertSame('paid', $below->fresh()->payment_status);
        $this->assertEquals(100.00, (float) $below->fresh()->amount_paid);

        // Si vuelve a subir, primero se usa lo que tenía a favor.
        $this->edit($below->fresh(), ['total_price' => '200.00']);
        $this->assertEquals(100.00, (float) $below->fresh()->balance_due);
    }

    /** Con cupón el total es bruto: el saldo a favor no se puede deducir de los importes, se guarda. */
    public function test_going_down_and_back_up_with_a_coupon_never_charges_more_than_agreed(): void
    {
        // Pagada: bruto 200, cupón 20, pagó 180. Baja a 100 (a favor 100) y vuelve a 200: no debe nada.
        $paid = $this->paid(['amount_paid' => 180]);
        $this->edit($paid, ['total_price' => '100.00']);
        $this->assertEquals(100.00, (float) $paid->fresh()->customer_credit);
        $this->edit($paid->fresh(), ['total_price' => '200.00'])->assertNotified('El cliente ya tenía pagado este total');
        $this->assertSame('paid', $paid->fresh()->payment_status);
        $this->assertEquals(0.00, (float) $paid->fresh()->customer_credit);

        // Adelanto: bruto 200, cupón 20, pagó 90 y debe 90. Baja a 80 (a favor 30) y vuelve a 200: debe 90 otra vez.
        $deposit = $this->deposit(['payment_reference' => 'chr_dc', 'amount_paid' => 90, 'balance_due' => 90]);
        $this->edit($deposit, ['total_price' => '80.00'])->assertNotified('Al cliente le corresponden US$30.00 a favor');
        $this->assertEquals(30.00, (float) $deposit->fresh()->customer_credit);
        $this->edit($deposit->fresh(), ['total_price' => '200.00']);
        $this->assertEquals(90.00, (float) $deposit->fresh()->balance_due);
        $this->assertEquals(90.00, (float) $deposit->fresh()->amount_paid);
    }

    public function test_a_credit_is_used_little_by_little_and_old_bookings_without_amount_paid_are_protected(): void
    {
        $b = $this->paid(['amount_paid' => 0]); // importe antiguo sin registrar
        $this->edit($b, ['total_price' => '100.00']);
        $this->edit($b->fresh(), ['total_price' => '150.00']);
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertEquals(50.00, (float) $b->fresh()->customer_credit);
        $this->edit($b->fresh(), ['total_price' => '230.00']);
        $this->assertEquals(30.00, (float) $b->fresh()->balance_due);
        $this->assertEquals(0.00, (float) $b->fresh()->customer_credit);
    }

    public function test_the_public_link_of_a_deposit_says_balance_and_not_total(): void
    {
        foreach (['es' => ['Ya pagado', 'Saldo a pagar'], 'en' => ['Already paid', 'Balance to pay'], 'pt' => ['Já pago', 'Saldo a pagar']] as $lang => $texts) {
            $b = $this->deposit(['payment_reference' => 'chr_l_'.$lang]);
            $link = $this->service()->createLink($b, null, false);
            $r = $this->get(route('payment-links.show', ['code' => $link->code, 'lang' => $lang]))->assertOk();
            $r->assertSee($texts[0])->assertSee($texts[1]);
        }
    }

    public function test_the_total_of_a_deposit_is_not_changed_while_its_balance_is_being_charged(): void
    {
        $b = $this->deposit();
        $this->service()->createLink($b, null, false)->forceFill(['status' => PaymentLink::VERIFYING])->save();

        $this->edit($b, ['total_price' => '300.00'])->assertNotified('No se guardó: hay un cobro en curso de esta reserva');
        $this->assertEquals(200.00, (float) $b->fresh()->total_price);
        $this->assertEquals(100.00, (float) $b->fresh()->balance_due);
    }

    public function test_the_confirmation_only_says_50_percent_while_the_deposit_is_really_half(): void
    {
        $this->assertStringContainsString('Adelanto 50%', (new BookingConfirmed(collect([$this->deposit()]), 'ana@example.com'))->render());

        $raised = $this->deposit(['total_price' => 300, 'balance_due' => 200]);
        $html = (new BookingConfirmed(collect([$raised]), 'ana@example.com'))->render();
        $this->assertStringContainsString('Adelanto', $html);
        $this->assertStringNotContainsString('Adelanto 50%', $html);
    }

    public function test_a_deposit_that_finished_paying_and_then_goes_up_is_a_difference_not_a_deposit(): void
    {
        Mail::fake();
        $b = $this->deposit();
        $this->assertTrue($this->service()->settle($b, 'culqi', 'chr_bal', 100.00)); // pagó el saldo del 50 %
        $this->assertNotNull($b->fresh()->balance_paid_at);

        $this->edit($b->fresh(), ['adults' => 3, 'total_price' => '300.00']);

        $b = $b->fresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertSame('deposit', $b->payment_plan);
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertEquals(200.00, (float) $b->amount_paid);
        $this->assertTrue($b->isPriceIncreaseDue());
        $this->assertSame('chr_deposit_1', $b->payment_reference, 'Conserva la referencia del primer pago.');

        $link = $this->service()->createLink($b, null, false);
        $html = (new BookingBalanceLink($b, $link))->render();
        $this->assertStringContainsString('Diferencia a pagar', $html);
        $this->assertStringNotContainsString('adelanto', mb_strtolower($html));
        $this->assertTrue($this->service()->settle($b->fresh(), 'culqi', 'chr_diff', 100.00, $link));
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertEquals(300.00, (float) $b->fresh()->amount_paid);
        $this->assertSame('chr_deposit_1', $b->fresh()->payment_reference);
    }

    public function test_a_paid_booking_with_an_open_difference_link_follows_the_same_rule(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $link = $this->service()->createLink($b->fresh(), null, false);
        $this->assertTrue($link->balanceIsPayable());

        $this->edit($b->fresh(), ['adults' => 4, 'total_price' => '400.00']);

        $b = $b->fresh();
        $this->assertEquals(200.00, (float) $b->balance_due, '100 + 100 más: la diferencia total.');
        $this->assertTrue($b->isPriceIncreaseDue());
        $this->assertFalse($link->fresh()->balanceIsPayable(), 'El link con el importe viejo ya no cobra.');
        $this->postJson(route('payment-links.paypal.create', ['code' => $link->code]))->assertStatus(422);

        $new = $this->service()->createLink($b, null, false);
        $this->assertNotSame($link->id, $new->id);
        $this->assertEquals(200.00, (float) $new->amount);
        $this->assertSame('cancelled', $link->fresh()->status);
        $this->assertTrue($new->balanceIsPayable());
    }

    public function test_lowering_an_unpaid_difference_lowers_it_and_never_touches_amount_paid(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']); // debe 100

        $this->edit($b->fresh(), ['adults' => 3, 'total_price' => '260.00']);
        $this->assertEquals(60.00, (float) $b->fresh()->balance_due);
        $this->assertTrue($b->fresh()->isPriceIncreaseDue());

        // Vuelve por debajo de lo ya pagado (200): queda pagada y se avisa lo que le corresponde al cliente.
        $this->edit($b->fresh(), ['adults' => 1, 'total_price' => '180.00'])->assertNotified('Al cliente le corresponden US$20.00 a favor');
        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertEquals(200.00, (float) $b->amount_paid, 'amount_paid no se falsea.');
        $this->assertNull($b->price_increase_at);
    }

    // ── El total BAJA en una reserva pagada ────────────────────────────────

    public function test_lowering_the_total_of_a_paid_booking_changes_nothing_but_warns(): void
    {
        Mail::fake();
        $b = $this->paid(['total_price' => 300, 'amount_paid' => 300, 'adults' => 3]);

        $this->edit($b, ['adults' => 2, 'total_price' => '200.00'])
            ->assertNotified('El total bajó US$100.00: ese dinero le corresponde al cliente');

        $b = $b->fresh();
        $this->assertEquals(200.00, (float) $b->total_price);
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(300.00, (float) $b->amount_paid, 'amount_paid no se falsea.');
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertNull($b->price_increase_at);
        Mail::assertNothingSent();
        $this->assertSame(0, PaymentLink::count());
    }

    public function test_saving_a_paid_booking_without_changing_the_total_changes_nothing(): void
    {
        $b = $this->paid();

        $this->edit($b, ['notes' => 'nota']);

        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertNull($b->price_increase_at);
    }

    // ── Casos que no deben activarse ───────────────────────────────────────

    public function test_a_cancelled_or_refunded_booking_is_not_turned_into_a_debt(): void
    {
        $cancelled = $this->paid(['status' => 'cancelled']);
        $this->edit($cancelled, ['adults' => 3, 'total_price' => '300.00']);
        $this->assertSame('paid', $cancelled->fresh()->payment_status);
        $this->assertNull($cancelled->fresh()->price_increase_at);

        $refunded = $this->paid(['payment_status' => 'refunded']);
        $this->edit($refunded, ['adults' => 3, 'total_price' => '300.00']);
        $this->assertSame('refunded', $refunded->fresh()->payment_status);
        $this->assertEquals(0.00, (float) $refunded->fresh()->balance_due);
    }

    public function test_changing_the_payment_status_by_hand_wins_over_the_automatic_difference(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']);
        $this->assertTrue($b->fresh()->isPriceIncreaseDue());

        // El operador cobró en efectivo y marca "Pagado" en el formulario.
        $this->edit($b->fresh(), ['payment_status' => 'paid']);

        $b = $b->fresh();
        $this->assertSame('paid', $b->payment_status);
        $this->assertEquals(300.00, (float) $b->amount_paid);
        $this->assertEquals(0.00, (float) $b->balance_due);
        $this->assertNull($b->price_increase_at, 'La marca no sobrevive.');
    }

    // ── Garantías contra doble cobro ───────────────────────────────────────

    public function test_the_total_is_not_changed_while_a_charge_is_being_verified(): void
    {
        $b = $this->paid();
        $this->edit($b, ['adults' => 3, 'total_price' => '300.00']); // debe 100
        $link = $this->service()->createLink($b->fresh(), null, false);
        $link->forceFill(['status' => PaymentLink::VERIFYING])->save();

        $this->edit($b->fresh(), ['adults' => 4, 'total_price' => '400.00'])->assertNotified('No se guardó: hay un cobro en curso de esta reserva');

        $b = $b->fresh();
        $this->assertEquals(300.00, (float) $b->total_price);
        $this->assertEquals(100.00, (float) $b->balance_due);
    }

    public function test_the_total_is_not_changed_while_the_customer_is_paying(): void
    {
        $b = $this->paid();
        PaymentAttempt::create([
            'attempt_id' => PaymentAttempt::newId(), 'kind' => 'link', 'status' => PaymentAttempt::STARTED, 'booking_id' => $b->id, 'amount_cents' => 10000,
        ]);

        $this->edit($b, ['adults' => 3, 'total_price' => '300.00'])->assertNotified('No se guardó: hay un cobro en curso de esta reserva');

        $this->assertEquals(200.00, (float) $b->fresh()->total_price);
        $this->assertSame('paid', $b->fresh()->payment_status);
    }

    public function test_a_payment_that_lands_while_the_form_is_open_still_blocks_the_save(): void
    {
        $this->admin();
        $b = $this->deposit();
        $component = Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])->fillForm(['adults' => 3, 'total_price' => '300.00']);

        // Mientras tanto el cliente paga el saldo.
        $this->service()->settle($b->fresh(), 'culqi', 'chr_bal', 100.00);

        $component->call('save')->assertNotified('No se guardó: esta reserva cambió mientras la tenías abierta');
        $this->assertEquals(200.00, (float) $b->fresh()->total_price);
        $this->assertSame('paid', $b->fresh()->payment_status);
    }

    // ── Migración ──────────────────────────────────────────────────────────

    public function test_migration_down_removes_the_column_and_up_restores_it_without_touching_data(): void
    {
        $b = $this->paid();
        $migration = require collect(glob(database_path('migrations/*add_price_increase_at_to_bookings_table.php')))->first();

        $this->assertTrue(Schema::hasColumn('bookings', 'price_increase_at'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('bookings', 'price_increase_at'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('bookings', 'price_increase_at'));
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertNull($b->fresh()->price_increase_at);
    }
}
