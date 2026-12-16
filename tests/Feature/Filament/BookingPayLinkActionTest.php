<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\BookingBalanceLink;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Panel > Reservas: "Link de pago" (antes "Generar link de saldo") ahora también en reservas
 * pendientes de pago, y "Enviar link por WhatsApp".
 */
class BookingPayLinkActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
        ]);
    }

    private function list(): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs(User::firstOrCreate(['email' => 'qa@webtilia.com'], User::factory()->make()->getAttributes()));

        return Livewire::test(ListBookings::class)->set('activeTab', 'all');
    }

    private function pending(array $overrides = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'tour_id' => Tour::factory()->create(['departure_time' => '09:00'])->id,
            'travel_date' => now()->addDays(10)->toDateString(),
            'total_price' => 200, 'adults' => 2, 'children' => 0, 'unit_price' => 100,
            'payment_status' => 'pending', 'status' => 'pending',
            'customer_phone' => '987654321',
        ], $overrides));
    }

    public function test_link_action_is_available_for_pending_and_hidden_for_paid_cancelled_or_in_flight(): void
    {
        $pending = $this->pending();
        $paid = Booking::factory()->paid()->create();
        $cancelled = $this->pending(['status' => 'cancelled']);
        $inFlight = $this->pending(['payment_reference' => 'chr_x']);

        $this->list()
            ->assertTableActionVisible('balanceLink', $pending)
            ->assertTableActionHidden('balanceLink', $paid)
            ->assertTableActionHidden('balanceLink', $cancelled)
            ->assertTableActionHidden('balanceLink', $inFlight);
    }

    public function test_generating_the_link_for_a_pending_booking_creates_it_and_can_email_it(): void
    {
        Mail::fake();
        $b = $this->pending();

        $this->list()
            ->callTableAction('balanceLink', $b, data: ['send_email' => true])
            ->assertHasNoTableActionErrors();

        $link = PaymentLink::where('booking_id', $b->id)->firstOrFail();
        $this->assertEquals(200.00, (float) $link->amount);
        Mail::assertSent(BookingBalanceLink::class, fn ($m) => $m->hasTo($b->customer_email));
    }

    public function test_generating_without_email_sends_nothing(): void
    {
        Mail::fake();
        $b = $this->pending();

        $this->list()->callTableAction('balanceLink', $b, data: ['send_email' => false]);

        $this->assertSame(1, PaymentLink::where('booking_id', $b->id)->count());
        Mail::assertNothingSent();
    }

    public function test_whatsapp_action_needs_a_usable_phone(): void
    {
        $with = $this->pending();
        $without = $this->pending(['customer_phone' => null]);

        $this->list()
            ->assertTableActionVisible('payLinkWhatsapp', $with)
            ->assertTableActionHidden('payLinkWhatsapp', $without);
    }

    public function test_the_list_shows_what_an_unpaid_operator_booking_owes(): void
    {
        $manual = $this->pending(['balance_due' => 0, 'amount_paid' => 0]);
        $paid = Booking::factory()->paid()->create(['balance_due' => 0]);

        $this->list()
            ->assertTableColumnStateSet('balance_due', 200.0, $manual)
            ->assertTableColumnStateSet('balance_due', 0.0, $paid);
    }

    public function test_the_edit_form_shows_what_an_unpaid_operator_booking_owes(): void
    {
        $manual = $this->pending(['balance_due' => 0, 'amount_paid' => 0]);
        $this->list();

        Livewire::test(\App\Filament\Resources\BookingResource\Pages\EditBooking::class, ['record' => $manual->getRouteKey()])
            ->assertFormSet(['balance_due' => '200.00']);
    }
}
