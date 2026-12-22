<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Services\BalancePaymentService;
use App\Services\DuplicateBookingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 21-dic-2026: reserva manual sin pagar + el cliente vuelve a comprar en la web = dos reservas.
 * La pagada anula a la duplicada; y el pago se ve arriba (correo, seguimiento, panel).
 */
class DuplicateBookingAndPayBoxTest extends TestCase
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
        ]);
    }

    private function manual(Tour $tour, array $attrs = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'tour_id' => $tour->id,
            'customer_email' => 'Erika.Test@Example.com',
            'travel_date' => now()->addDays(50)->toDateString(),
            'adults' => 5,
            'children' => 0,
            'total_price' => 350,
            'amount_paid' => 0,
            'balance_due' => 0,
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'pay_later',
            'payment_reference' => null,
            'tracking_token' => Str::random(48),
        ], $attrs));
    }

    private function webPaid(Tour $tour, array $attrs = []): Booking
    {
        return Booking::factory()->paid()->create(array_merge([
            'tour_id' => $tour->id,
            'customer_email' => 'erika.test@example.com ',
            'travel_date' => now()->addDays(50)->toDateString(),
            'total_price' => 350,
            'amount_paid' => 350,
            'balance_due' => 0,
            'payment_reference' => 'chr_test_'.Str::random(8),
        ], $attrs));
    }

    public function test_paid_web_booking_cancels_the_unpaid_duplicate_and_its_link(): void
    {
        $tour = Tour::factory()->create();
        $old = $this->manual($tour);
        $link = app(BalancePaymentService::class)->ensureLink($old);
        $this->assertNotNull($link);

        $new = $this->webPaid($tour);
        $cancelled = app(DuplicateBookingResolver::class)->supersede(collect([$new]));

        $this->assertSame([$old->reference], $cancelled);
        $old->refresh();
        $this->assertSame('cancelled', $old->status);
        $this->assertStringContainsString($new->reference, (string) $old->notes);
        $this->assertSame('cancelled', $link->fresh()->status);
        $this->assertSame('paid', $new->fresh()->payment_status);
    }

    public function test_other_date_other_tour_or_money_taken_are_not_touched(): void
    {
        $tour = Tour::factory()->create();
        $other = Tour::factory()->create();
        $otherDate = $this->manual($tour, ['travel_date' => now()->addDays(51)->toDateString()]);
        $otherTour = $this->manual($other);
        $withMoney = $this->manual($tour, ['amount_paid' => 10]);
        $otherEmail = $this->manual($tour, ['customer_email' => 'otra@example.com']);

        $new = $this->webPaid($tour);
        $this->assertSame([], app(DuplicateBookingResolver::class)->supersede(collect([$new])));

        foreach ([$otherDate, $otherTour, $withMoney, $otherEmail] as $b) {
            $this->assertSame('pending', $b->fresh()->status, $b->reference);
        }
    }

    public function test_an_unpaid_new_booking_cancels_nothing(): void
    {
        $tour = Tour::factory()->create();
        $old = $this->manual($tour);
        $new = $this->manual($tour);

        $this->assertSame([], app(DuplicateBookingResolver::class)->supersede(collect([$new])));
        $this->assertSame('pending', $old->fresh()->status);
    }

    public function test_verifying_link_blocks_the_cancellation(): void
    {
        $tour = Tour::factory()->create();
        $old = $this->manual($tour);
        $link = app(BalancePaymentService::class)->ensureLink($old);
        $link->forceFill(['status' => PaymentLink::VERIFYING])->save();

        $this->assertSame([], app(DuplicateBookingResolver::class)->supersede(collect([$this->webPaid($tour)])));
        $this->assertSame('pending', $old->fresh()->status);
    }

    public function test_email_shows_the_pay_box_on_top_with_the_link(): void
    {
        $tour = Tour::factory()->create();
        $b = $this->manual($tour);
        $link = app(BalancePaymentService::class)->ensureLink($b);

        $html = (new BookingConfirmed(collect([$b]), $b->customer_email))->render();

        $this->assertStringContainsString('data-pay-box', $html);
        $this->assertStringContainsString($link->url, $html);
        $this->assertStringContainsString('solo ingresas los datos de tu tarjeta', $html);
        // El recuadro va antes del detalle de la reserva.
        $this->assertLessThan(strpos($html, 'Pasajeros'), strpos($html, 'data-pay-box'));
    }

    public function test_email_without_link_still_has_a_pay_button_to_the_tracking_page(): void
    {
        $tour = Tour::factory()->create();
        $b = $this->manual($tour);
        $this->assertSame(0, PaymentLink::where('booking_id', $b->id)->count());

        $html = (new BookingConfirmed(collect([$b]), $b->customer_email))->render();

        $this->assertStringContainsString('data-pay-box', $html);
        $this->assertMatchesRegularExpression('#href="[^"]*/mi-reserva/'.$b->tracking_token.'"[^>]*data-pay-now#', $html);
    }

    public function test_paid_email_has_no_pay_box(): void
    {
        $tour = Tour::factory()->create();
        $b = $this->webPaid($tour, ['tracking_token' => Str::random(48)]);

        $html = (new BookingConfirmed(collect([$b]), $b->customer_email))->render();
        $this->assertStringNotContainsString('data-pay-box', $html);
    }

    public function test_tracking_page_shows_the_pay_box_first(): void
    {
        $tour = Tour::factory()->create();
        $b = $this->manual($tour);

        $html = $this->get("/es/mi-reserva/{$b->tracking_token}")->assertOk()->getContent();

        $this->assertStringContainsString('Falta pagar tu reserva', $html);
        $link = PaymentLink::where('booking_id', $b->id)->where('status', 'pending')->first();
        $this->assertNotNull($link);
        $this->assertLessThan(strpos($html, 'tk-summary'), strpos($html, 'tk-paybox'));
        $this->assertStringContainsString($link->url, $html);
    }

    public function test_real_web_purchase_supersedes_the_manual_booking(): void
    {
        $tour = Tour::factory()->create();
        $date = now()->addDays(50)->toDateString();
        $old = $this->manual($tour, ['travel_date' => $date]);

        $new = app(\App\Services\BookingCreationService::class)->createBookings(
            collect([[
                'tour_id' => $tour->id, 'title_snapshot' => 'X', 'travel_date' => $date,
                'adults' => 5, 'children' => 0, 'unit_price' => 70, 'subtotal' => 350,
            ]]),
            ['customer_name' => 'Erika', 'customer_email' => 'erika.test@example.com', 'customer_phone' => '999', 'travel_date' => $date],
            'culqi', 'chr_dup_1', true, 'es'
        );

        $this->assertSame('paid', $new->first()->fresh()->payment_status);
        $this->assertSame('cancelled', $old->fresh()->status);
    }
}
