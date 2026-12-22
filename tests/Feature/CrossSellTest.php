<?php

namespace Tests\Feature;

use App\Mail\CrossSellRecommendations;
use App\Models\Booking;
use App\Models\MarketingOptout;
use App\Models\Tour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Venta cruzada: correo de tours recomendados al día siguiente de reservar (13:00 Lima). */
class CrossSellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Hoy 13:00 Lima = 18:00 UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-22 13:00', 'America/Lima'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tourWith(iterable $recommended): Tour
    {
        $tour = Tour::factory()->create(['is_published' => true]);
        $tour->recommendedTours()->sync(collect($recommended)->pluck('id'));

        return $tour;
    }

    private function booking(Tour $tour, array $attrs = [], string $createdLima = '2026-12-21 10:00'): Booking
    {
        $b = Booking::factory()->create(array_merge([
            'tour_id' => $tour->id,
            'payment_status' => 'paid',
            'status' => 'confirmed',
            'customer_email' => 'ana@example.com',
            'locale' => 'es',
        ], $attrs));
        $b->forceFill(['created_at' => Carbon::parse($createdLima, 'America/Lima')->utc()])->saveQuietly();

        return $b;
    }

    public function test_paid_booking_from_yesterday_gets_recommendations_once(): void
    {
        Mail::fake();
        [$r1, $r2] = Tour::factory()->count(2)->create(['is_published' => true]);
        $b = $this->booking($this->tourWith([$r1, $r2]));

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();
        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertSent(CrossSellRecommendations::class, 1);
        Mail::assertSent(CrossSellRecommendations::class, fn ($m) => $m->hasTo('ana@example.com')
            && $m->tours->pluck('id')->sort()->values()->all() === collect([$r1->id, $r2->id])->sort()->values()->all());
        $this->assertNotNull($b->fresh()->cross_sell_sent_at);
    }

    public function test_partial_payment_also_qualifies(): void
    {
        Mail::fake();
        $this->booking($this->tourWith([Tour::factory()->create(['is_published' => true])]), ['payment_status' => 'partial']);

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertSent(CrossSellRecommendations::class, 1);
    }

    public function test_unpaid_cancelled_or_today_bookings_are_skipped(): void
    {
        Mail::fake();
        $tour = $this->tourWith([Tour::factory()->create(['is_published' => true])]);
        $this->booking($tour, ['payment_status' => 'pending', 'status' => 'pending', 'customer_email' => 'a@example.com']);
        $this->booking($tour, ['status' => 'cancelled', 'customer_email' => 'b@example.com']);
        $this->booking($tour, ['customer_email' => 'c@example.com'], '2026-12-22 08:00');

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_booking_late_last_night_lima_counts_as_yesterday(): void
    {
        Mail::fake();
        // 23:30 Lima del 21 = 04:30 UTC del 22: sigue siendo "ayer" en Lima.
        $this->booking($this->tourWith([Tour::factory()->create(['is_published' => true])]), [], '2026-12-21 23:30');

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertSent(CrossSellRecommendations::class, 1);
    }

    public function test_already_booked_and_unpublished_tours_are_not_offered(): void
    {
        Mail::fake();
        $booked = Tour::factory()->create(['is_published' => true]);
        $hidden = Tour::factory()->create(['is_published' => false]);
        $ok = Tour::factory()->create(['is_published' => true]);
        $this->booking($this->tourWith([$booked, $hidden, $ok]));
        // El cliente ya reservó "$booked" antes (otra reserva, misma persona con mayúsculas).
        $old = $this->booking($booked, ['customer_email' => 'ANA@example.com'], '2026-11-01 10:00');
        $old->forceFill(['cross_sell_sent_at' => now()])->saveQuietly();

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertSent(CrossSellRecommendations::class, fn ($m) => $m->tours->pluck('id')->all() === [$ok->id]);
    }

    public function test_nothing_to_offer_sends_nothing_and_keeps_booking_pending(): void
    {
        Mail::fake();
        $b = $this->booking(Tour::factory()->create(['is_published' => true]));

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNull($b->fresh()->cross_sell_sent_at);
    }

    public function test_one_email_per_customer_with_at_most_three_tours(): void
    {
        Mail::fake();
        $recs = Tour::factory()->count(5)->create(['is_published' => true]);
        $this->booking($this->tourWith($recs->take(3)));
        $this->booking($this->tourWith($recs->slice(2)));

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertSent(CrossSellRecommendations::class, 1);
        Mail::assertSent(CrossSellRecommendations::class, fn ($m) => $m->tours->count() === 3 && $m->bookings->count() === 2);
    }

    public function test_opted_out_customer_gets_nothing(): void
    {
        Mail::fake();
        MarketingOptout::add('Ana@Example.com');
        $b = $this->booking($this->tourWith([Tour::factory()->create(['is_published' => true])]));

        $this->artisan('bookings:send-cross-sell')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNotNull($b->fresh()->cross_sell_sent_at);
    }

    public function test_email_renders_in_customer_language_with_tour_links_and_unsubscribe(): void
    {
        $rec = Tour::factory()->create(['is_published' => true, 'title_en' => 'Paracas Islands EN', 'price' => 89]);
        $b = $this->booking($this->tourWith([$rec]), ['locale' => 'en']);

        $mail = new CrossSellRecommendations(collect([$b]), collect([$rec]));
        $html = $mail->render();

        $this->assertStringContainsString('Paracas Islands EN', $html);
        $this->assertStringContainsString('US$89.00', $html);
        $this->assertStringContainsString('/en/tours/', $html);
        $this->assertStringContainsString('utm_campaign=venta-cruzada', $html);
        $this->assertStringContainsString('Stop receiving recommendations', $html);
        $this->assertSame('More experiences for your trip to Peru (Lima View Tours)', $mail->envelope()->subject);
    }

    public function test_unsubscribe_needs_signature_and_confirmation(): void
    {
        $b = $this->booking(Tour::factory()->create(['is_published' => true]));
        $url = URL::signedRoute('cross-sell.unsubscribe', ['locale' => 'es', 'booking' => $b->id]);

        $this->get(route('cross-sell.unsubscribe', ['locale' => 'es', 'booking' => $b->id]))->assertForbidden();

        // Abrir el enlace (o que lo abra un antivirus) no da de baja.
        $this->get($url)->assertOk()->assertSee('data-unsubscribe-confirm', false);
        $this->assertFalse(MarketingOptout::has('ana@example.com'));

        $this->post($url)->assertOk()->assertSee('no te enviaremos más recomendaciones');
        $this->assertTrue(MarketingOptout::has('ana@example.com'));
    }
}
