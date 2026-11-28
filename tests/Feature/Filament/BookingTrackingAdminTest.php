<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Mail\BookingConfirmed;
use App\Mail\BookingLogisticsConfirmed;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Acciones del admin que mueven la línea de tiempo del seguimiento de la compra.
 */
class BookingTrackingAdminTest extends TestCase
{
    use RefreshDatabase;

    private function list(): \Livewire\Features\SupportTesting\Testable
    {
        $this->actingAs(User::firstOrCreate(['email' => 'qa@webtilia.com'], User::factory()->make()->getAttributes()));

        return Livewire::test(ListBookings::class)->set('activeTab', 'all');
    }

    private function paid(array $attrs = []): Booking
    {
        return Booking::factory()->paid()->create(array_merge([
            'travel_date' => now()->addDays(10)->toDateString(),
            'amount_paid' => 100,
            'locale' => 'en',
            'pickup_point' => 'Hotel Test',
        ], $attrs));
    }

    private function nowKey(Booking $b): string
    {
        return $this->get("/es/mi-reserva/{$b->fresh()->tracking_token}")->assertOk()->viewData('items')->first()['timeline']['now'];
    }

    public function test_confirm_and_logistics_actions_move_the_timeline_seen_by_the_tourist(): void
    {
        Mail::fake();
        $b = $this->paid();
        $this->assertSame('operator', $this->nowKey($b));

        $this->list()->callTableAction('confirmBooking', $b)->assertHasNoTableActionErrors();
        $this->assertNotNull($b->fresh()->operator_confirmed_at);
        $this->assertNull($b->fresh()->logistics_confirmed_at);
        $this->assertSame('logistics', $this->nowKey($b));
        $this->get("/es/mi-reserva/{$b->fresh()->tracking_token}")->assertSee('Reserva confirmada por el operador');

        $this->list()->callTableAction('confirmLogistics', $b, data: ['notify' => true, 'public_note' => 'Te recogemos a las 7:10 en el lobby'])
            ->assertHasNoTableActionErrors();

        $fresh = $b->fresh();
        $this->assertNotNull($fresh->logistics_confirmed_at);
        $this->assertSame('Te recogemos a las 7:10 en el lobby', $fresh->public_note);
        $this->assertSame('ready', $this->nowKey($b));
        $this->get("/es/mi-reserva/{$fresh->tracking_token}")->assertSee('Te recogemos a las 7:10 en el lobby');

        Mail::assertSent(BookingLogisticsConfirmed::class, function (BookingLogisticsConfirmed $m) use ($fresh) {
            return $m->hasTo($fresh->customer_email)
                && $m->locale === 'en'
                && str_contains($m->render(), $fresh->tracking_token);
        });
    }

    public function test_logistics_without_notify_sends_no_email_and_also_confirms_the_booking(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->list()->callTableAction('confirmLogistics', $b, data: ['notify' => false, 'public_note' => ''])
            ->assertHasNoTableActionErrors();

        $fresh = $b->fresh();
        $this->assertNotNull($fresh->logistics_confirmed_at);
        $this->assertNotNull($fresh->operator_confirmed_at);
        Mail::assertNothingSent();
    }

    public function test_actions_are_hidden_for_unpaid_or_cancelled_bookings(): void
    {
        $unpaid = Booking::factory()->pendingPayment()->create();
        $cancelled = $this->paid(['status' => 'cancelled']);

        $this->list()
            ->assertTableActionHidden('confirmBooking', $unpaid)
            ->assertTableActionHidden('confirmLogistics', $unpaid)
            ->assertTableActionHidden('confirmBooking', $cancelled)
            ->assertTableActionHidden('confirmLogistics', $cancelled);
    }

    public function test_regenerate_link_rotates_the_token_for_the_whole_purchase(): void
    {
        $token = str_repeat('a', 48);
        $a = $this->paid(['tracking_token' => $token]);
        $b = $this->paid(['tracking_token' => $token]);
        $other = $this->paid();
        $otherToken = $other->tracking_token;

        $this->get("/es/mi-reserva/{$token}")->assertOk();

        $this->list()->callTableAction('regenerateTrackingLink', $a)->assertHasNoTableActionErrors();

        $this->get("/es/mi-reserva/{$token}")->assertStatus(404);
        $new = $a->fresh()->tracking_token;
        $this->assertNotSame($token, $new);
        $this->assertSame($new, $b->fresh()->tracking_token);
        $this->assertSame($otherToken, $other->fresh()->tracking_token, 'otras compras no se tocan');
        $this->get("/es/mi-reserva/{$new}")->assertOk();
    }

    public function test_resend_confirmation_email_carries_the_tracking_link(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->list()->callTableAction('resendConfirmation', $b, data: ['email' => 'x@example.com']);

        Mail::assertSent(BookingConfirmed::class, fn (BookingConfirmed $m) => str_contains($m->render(), $b->fresh()->tracking_token));
    }

    public function test_tracking_link_action_shows_the_url(): void
    {
        $b = $this->paid();

        $this->list()
            ->mountTableAction('trackingLink', $b)
            ->assertTableActionDataSet(['url' => route('tracking.show', ['locale' => 'en', 'token' => $b->tracking_token])]);
    }
}
