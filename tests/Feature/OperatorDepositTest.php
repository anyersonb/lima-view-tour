<?php

namespace Tests\Feature;

use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\BookingBalanceLink;
use App\Mail\BookingBalancePaid;
use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Models\User;
use App\Services\BalancePaymentService;
use App\Support\BookingCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * 22-dic (pedidos de Leo):
 *  - una reserva sin pagar puede cobrar con su link solo un adelanto del 50 % (el resto queda como saldo);
 *  - marcar "Adelanto pagado" a mano deja el saldo registrado y puede enviar el link del saldo;
 *  - el correo de confirmación explica que el horario de recojo llega por WhatsApp la víspera a las 7:30 p. m.
 */
class OperatorDepositTest extends TestCase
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
            'services.paypal.mode' => 'sandbox',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Reserva creada a mano en el panel: sin plan, total 200, nada pagado. */
    private function operatorBooking(array $overrides = [], int $days = 10): Booking
    {
        $tour = Tour::factory()->create(['price' => 100.00, 'is_published' => true, 'departure_time' => '09:00']);

        return Booking::factory()->create(array_merge([
            'tour_id' => $tour->id,
            'tour_title_snapshot' => 'City Tour',
            'travel_date' => now(BookingCalendar::timezone())->addDays($days)->toDateString(),
            'adults' => 2, 'children' => 0, 'unit_price' => 100, 'total_price' => 200,
            'status' => 'pending', 'payment_status' => 'pending', 'payment_plan' => null,
            'payment_method' => 'pay_later', 'payment_reference' => null,
            'amount_paid' => 0, 'balance_due' => 0,
            'customer_name' => 'Ana Torres', 'customer_email' => 'ana@example.com', 'customer_phone' => '987654321',
            'locale' => 'es',
        ], $overrides));
    }

    private function service(): BalancePaymentService
    {
        return app(BalancePaymentService::class);
    }

    private function payWithCulqi(PaymentLink $link, string $chargeId): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory); // cada cobro con su propio id (los fakes se acumulan)
        Http::fake(['api.culqi.com/v2/charges' => Http::response([
            'object' => 'charge', 'id' => $chargeId, 'outcome' => ['type' => 'venta_exitosa'],
        ], 201)]);

        $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), ['culqi_token' => 'tkn_test'])
            ->assertOk()->assertJson(['success' => true]);
    }

    private function admin(): void
    {
        $this->actingAs(User::firstOrCreate(['email' => 'qa@webtilia.com'], User::factory()->make()->getAttributes()));
    }

    public function test_requested_deposit_link_charges_half_and_leaves_the_rest_as_balance(): void
    {
        Mail::fake();
        $b = $this->operatorBooking(['requested_deposit' => 100]);

        $this->assertTrue($b->isDepositRequested());
        $link = $this->service()->createLink($b, null, false);
        $this->assertEquals(100.00, (float) $link->amount);

        $this->payWithCulqi($link, 'chr_dep_1');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/charges') && $r['amount'] === 10000);

        $b->refresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertSame('confirmed', $b->status);
        $this->assertEquals(100.00, (float) $b->amount_paid);
        $this->assertEquals(100.00, (float) $b->balance_due);
        $this->assertNull($b->getAttributes()['requested_deposit']);
        $this->assertTrue($b->hasPendingBalance());
        // Al cliente le llega la confirmación (que explica adelanto + saldo), no el recibo de "pagada al 100 %".
        Mail::assertSent(BookingConfirmed::class);
        Mail::assertNotSent(BookingBalancePaid::class);

        // El saldo se cobra después con otro link, y entonces queda pagada.
        $balance = $this->service()->createLink($b->fresh(), null, false);
        $this->assertEquals(100.00, (float) $balance->amount);
        $this->payWithCulqi($balance, 'chr_bal_1');
        $this->assertSame('paid', $b->fresh()->payment_status);
        $this->assertEquals(200.00, (float) $b->fresh()->amount_paid);
        $this->assertSame(1, Booking::count());
    }

    public function test_operator_deposit_balance_link_works_until_departure_even_within_48_hours(): void
    {
        Mail::fake();
        $b = $this->operatorBooking(['requested_deposit' => 100], 1);

        $this->payWithCulqi($this->service()->createLink($b, null, false), 'chr_dep_2');
        $b->refresh();
        $this->assertSame('partial', $b->payment_status);

        $link = $this->service()->createLink($b, null, false);
        $this->assertSame($b->departureAt()->getTimestamp(), $link->expires_at->getTimestamp());
    }

    public function test_web_deposit_bookings_keep_the_48_hour_deadline(): void
    {
        $b = $this->operatorBooking(['payment_status' => 'partial', 'payment_plan' => 'deposit', 'status' => 'confirmed', 'amount_paid' => 100, 'balance_due' => 100]);

        $this->assertSame($b->departureAt()->subHours(48)->getTimestamp(), $b->paymentLinkDeadline()->getTimestamp());
    }

    public function test_deposit_link_page_and_email_say_it_is_a_deposit(): void
    {
        Mail::fake();
        $b = $this->operatorBooking(['requested_deposit' => 100]);
        $link = $this->service()->createLink($b, null, true);

        Mail::assertSent(BookingBalanceLink::class, function (BookingBalanceLink $m) {
            $html = $m->render();

            return str_contains($m->envelope()->subject, 'adelanto')
                && str_contains($html, 'Adelanto a pagar ahora')
                && str_contains($html, 'Pagar adelanto');
        });

        $this->get(route('payment-links.show', ['code' => $link->code]))
            ->assertOk()
            ->assertSee('data-deposit-ask', false)
            ->assertSee('Adelanto a pagar ahora')
            ->assertSee('US$200.00');
    }

    /** Leo: la ventana de Culqi no debe volver a pedir el correo que la reserva ya tiene. */
    public function test_payment_link_page_hands_the_booking_email_to_the_culqi_window(): void
    {
        Mail::fake();
        $b = $this->operatorBooking();
        $link = $this->service()->createLink($b, null, false);

        $this->get(route('payment-links.show', ['code' => $link->code]))
            ->assertOk()
            ->assertSee('https://js.culqi.com/checkout-js', false)
            ->assertSee('LVTCulqiCheckout.open', false)
            ->assertSee('"ana@example.com"', false)
            ->assertSee('"Ana Torres"', false)
            ->assertDontSee('Culqi.settings(', false);
    }

    public function test_pay_link_action_lets_the_operator_choose_a_50_percent_deposit(): void
    {
        Mail::fake();
        $this->admin();
        $b = $this->operatorBooking();

        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->callTableAction('balanceLink', $b, data: ['charge' => 'deposit', 'send_email' => false])
            ->assertHasNoTableActionErrors();

        $this->assertEquals(100.00, (float) $b->fresh()->getAttributes()['requested_deposit']);
        $this->assertEquals(100.00, (float) PaymentLink::where('booking_id', $b->id)->where('status', 'pending')->value('amount'));

        // Y volver al total anula el link del adelanto.
        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->callTableAction('balanceLink', $b, data: ['charge' => 'full', 'send_email' => false]);
        $this->assertNull($b->fresh()->getAttributes()['requested_deposit']);
        $this->assertEquals(200.00, (float) PaymentLink::where('booking_id', $b->id)->where('status', 'pending')->value('amount'));
    }

    public function test_edit_form_can_ask_for_a_deposit_on_a_pending_booking(): void
    {
        $this->admin();
        $b = $this->operatorBooking();

        Livewire::test(EditBooking::class, ['record' => $b->getKey()])
            ->set('data.link_charge', 'deposit')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(100.00, (float) $b->fresh()->getAttributes()['requested_deposit']);
        $this->assertSame(10000, $b->fresh()->payableCents());
    }

    public function test_marking_a_deposit_by_hand_records_the_balance_and_emails_its_link(): void
    {
        Mail::fake();
        $this->admin();
        $b = $this->operatorBooking();

        Livewire::test(EditBooking::class, ['record' => $b->getKey()])
            ->set('data.payment_status', 'partial')
            ->assertSet('data.manual_deposit', '100.00')
            ->set('data.manual_deposit', '80')
            ->set('data.send_balance_link', true)
            ->call('save')
            ->assertHasNoFormErrors();

        $b->refresh();
        $this->assertSame('partial', $b->payment_status);
        $this->assertSame('confirmed', $b->status);
        $this->assertEquals(80.00, (float) $b->amount_paid);
        $this->assertEquals(120.00, (float) $b->balance_due);
        $this->assertNotNull($b->paid_at);
        Mail::assertSent(BookingBalanceLink::class, fn (BookingBalanceLink $m) => (float) $m->link->amount === 120.0);
    }

    public function test_manual_deposit_must_be_less_than_the_total(): void
    {
        $this->admin();
        $b = $this->operatorBooking();

        Livewire::test(EditBooking::class, ['record' => $b->getKey()])
            ->set('data.payment_status', 'partial')
            ->set('data.manual_deposit', '200')
            ->call('save')
            ->assertHasFormErrors(['manual_deposit']);

        $this->assertSame('pending', $b->fresh()->payment_status);
    }

    public function test_marking_a_deposit_by_hand_without_sending_sends_nothing(): void
    {
        Mail::fake();
        $this->admin();
        $b = $this->operatorBooking();

        Livewire::test(EditBooking::class, ['record' => $b->getKey()])
            ->set('data.payment_status', 'partial')
            ->set('data.send_balance_link', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(100.00, (float) $b->fresh()->balance_due);
        Mail::assertNothingSent();
    }

    public function test_confirmation_email_announces_the_pickup_time_on_whatsapp_the_day_before_at_7_30_pm(): void
    {
        // Reserva hecha el 22 a las 13:50 para el 23: todavía hay víspera a las 7:30 p. m.
        Carbon::setTestNow(Carbon::parse('2026-12-22 13:50', BookingCalendar::timezone()));
        $b = $this->operatorBooking(['travel_date' => '2026-12-23']);
        $html = (new BookingConfirmed(collect([$b]), 'ana@example.com'))->render();
        $this->assertStringContainsString('El día anterior a tu tour, a las 7:30 p. m. (hora de Perú), te enviaremos por WhatsApp la hora exacta', $html);
        $this->assertStringNotContainsString('en breve', $html);

        // Reservada a las 20:00 para el día siguiente: ya pasó la víspera, se coordina en breve.
        Carbon::setTestNow(Carbon::parse('2026-12-22 20:00', BookingCalendar::timezone()));
        $html = (new BookingConfirmed(collect([$b->fresh()]), 'ana@example.com'))->render();
        $this->assertStringContainsString('Te contactaremos por WhatsApp en breve para coordinar tu recojo.', $html);

        $en = $this->operatorBooking(['travel_date' => '2026-12-30', 'locale' => 'en']);
        $this->assertStringContainsString('at 7:30 p.m. (Peru time), we will send you on WhatsApp the exact time', (new BookingConfirmed(collect([$en]), 'ana@example.com'))->render());
    }
}
