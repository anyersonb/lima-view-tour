<?php

namespace Tests\Feature;

use App\Mail\AccountCredentials;
use App\Mail\BookingConfirmed;
use App\Mail\BookingLogisticsConfirmed;
use App\Mail\BookingTrackingLink;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Tour;
use App\Services\BookingCreationService;
use App\Support\BookingTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Seguimiento de la compra por enlace con token (/{locale}/mi-reserva/{token}).
 */
class BookingTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function paid(array $attrs = []): Booking
    {
        return Booking::factory()->paid()->create(array_merge([
            'tracking_token' => Str::random(48),
            'customer_name' => 'Maria Perez',
            'customer_email' => 'maria.perez@gmail.com',
            'customer_phone' => '987654321',
            'tour_title_snapshot' => 'City Tour Lima Test',
            'travel_date' => now()->addDays(10)->toDateString(),
            'amount_paid' => 100,
            'balance_due' => 0,
            'pickup_point' => 'Recojo pendiente de coordinar',
        ], $attrs));
    }

    /** Vacía la cola `tracking` (en prod lo hace schedule:run cada minuto). */
    private function runTrackingQueue(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'tracking', '--stop-when-empty' => true, '--memory' => 4096]); // --memory: en corridas largas PHPUnit pasa de 128 MB y el worker pararía tras 1 trabajo
    }

    private function url(Booking $b, string $locale = 'es', string $suffix = ''): string
    {
        return "/{$locale}/mi-reserva/{$b->tracking_token}{$suffix}";
    }

    // ── Acceso y token ──────────────────────────────────────────────────────

    public function test_valid_token_shows_the_purchase(): void
    {
        $b = $this->paid();

        $this->get($this->url($b))
            ->assertOk()
            ->assertSee('City Tour Lima Test')
            ->assertSee($b->reference)
            ->assertSee('Pago recibido');
    }

    public function test_invalid_or_malformed_token_gives_the_same_generic_404(): void
    {
        $this->paid();

        $unknown = $this->get('/es/mi-reserva/'.Str::random(48));
        $malformed = $this->get('/es/mi-reserva/corto');
        $sqli = $this->get("/es/mi-reserva/' OR 1=1 --");

        foreach ([$unknown, $malformed, $sqli] as $r) {
            $r->assertStatus(404)->assertSee('No encontramos esa reserva');
        }

        // Mismo cuerpo salvo el eco de la URL pedida y el CSRF.
        $normalize = fn (string $html): string => preg_replace(
            ['/csrf-token" content="[^"]+"/', '/mi-reserva(\/|%2F)[^"\'\s&<]*/', '/name="_token" value="[^"]+"/'],
            ['', 'mi-reserva/X', ''],
            $html
        );
        $this->assertSame($normalize($unknown->getContent()), $normalize($malformed->getContent()));
    }

    public function test_one_page_per_purchase_with_a_block_per_booking_and_no_leak_between_purchases(): void
    {
        $token = Str::random(48);
        $a = $this->paid(['tracking_token' => $token, 'tour_title_snapshot' => 'Tour Alfa']);
        $b = $this->paid(['tracking_token' => $token, 'tour_title_snapshot' => 'Tour Beta']);
        $other = $this->paid(['tour_title_snapshot' => 'Tour Ajeno', 'customer_email' => 'otro@example.com']);

        $this->get($this->url($a))
            ->assertOk()
            ->assertSee('Tour Alfa')->assertSee($a->reference)
            ->assertSee('Tour Beta')->assertSee($b->reference)
            ->assertDontSee('Tour Ajeno')->assertDontSee($other->reference);
    }

    public function test_security_headers_and_noindex(): void
    {
        $b = $this->paid();

        $r = $this->get($this->url($b))->assertOk();

        $this->assertStringContainsString('noindex', $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $r->headers->get('Referrer-Policy'));
        $r->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        // El botón flotante de WhatsApp precarga la URL actual: aquí no debe llevarse el token.
        $this->assertDoesNotMatchRegularExpression('#wa\.me/[^"]*'.preg_quote($b->tracking_token, '#').'#', $r->getContent());
        // Analítica: ni GTM ni Pixel en esta página; GA solo con ruta anonimizada.
        $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $r->getContent());
        $this->assertStringNotContainsString("fbq('init'", $r->getContent());

        $nf = $this->get('/es/mi-reserva/'.Str::random(48));
        $this->assertSame('no-referrer', $nf->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', $nf->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', $nf->headers->get('X-Robots-Tag'));
    }

    public function test_email_and_phone_are_masked_and_internal_ids_are_not_in_the_url(): void
    {
        $b = $this->paid(['notes' => 'NOTA INTERNA SECRETA']);

        $this->get($this->url($b))
            ->assertOk()
            ->assertDontSee('maria.perez@gmail.com')
            ->assertDontSee('987654321')
            ->assertDontSee('NOTA INTERNA SECRETA')
            ->assertSee('m***@g***.com');

        // La URL solo lleva el token aleatorio: ni id numérico ni referencia.
        $this->assertMatchesRegularExpression('#^/es/mi-reserva/[A-Za-z0-9]{40,64}$#', $this->url($b));
        $this->assertStringNotContainsString($b->reference, $this->url($b));
        $this->assertGreaterThanOrEqual(40, strlen($b->tracking_token));
    }

    public function test_robots_txt_disallows_the_tracking_pages_in_production(): void
    {
        config(['app.env' => 'production']);

        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('Disallow: /es/mi-reserva/', false)
            ->assertSee('Disallow: /en/mi-reserva/', false)
            ->assertSee('Disallow: /pt/mi-reserva/', false);
    }

    public function test_tracking_urls_are_not_in_the_sitemap(): void
    {
        $b = $this->paid();

        $this->get('/sitemap.xml')->assertOk()->assertDontSee('mi-reserva')->assertDontSee($b->tracking_token);
    }

    public function test_throttle_applies_to_the_tracking_route(): void
    {
        $b = $this->paid();

        for ($i = 0; $i < 30; $i++) {
            $this->get($this->url($b))->assertOk();
        }

        $this->get($this->url($b))->assertStatus(429);
    }

    public function test_page_renders_in_the_three_languages(): void
    {
        $b = $this->paid();

        $this->get($this->url($b, 'en'))->assertOk()->assertSee('Payment received');
        $this->get($this->url($b, 'pt'))->assertOk()->assertSee('Pagamento recebido');
    }

    // ── Línea de tiempo ─────────────────────────────────────────────────────

    public function test_timeline_states_follow_the_markers(): void
    {
        $b = $this->paid();
        $tl = BookingTracking::timeline($b->fresh());
        $this->assertSame(['done', 'current', 'waiting', 'waiting'], array_column($tl['steps'], 'state'));
        $this->assertSame('operator', $tl['now']);

        BookingTracking::confirmOperator($b);
        $tl = BookingTracking::timeline($b->fresh());
        $this->assertSame(['done', 'done', 'current', 'waiting'], array_column($tl['steps'], 'state'));

        BookingTracking::confirmLogistics($b->fresh(), null, false);
        $tl = BookingTracking::timeline($b->fresh());
        $this->assertSame(['done', 'done', 'done', 'current'], array_column($tl['steps'], 'state'));
        $this->assertSame('ready', $tl['now']);

        $b->update(['status' => 'completed']);
        $tl = BookingTracking::timeline($b->fresh());
        $this->assertSame(['done', 'done', 'done', 'done'], array_column($tl['steps'], 'state'));

        $b->update(['status' => 'cancelled']);
        $tl = BookingTracking::timeline($b->fresh());
        $this->assertTrue($tl['cancelled']);
        $this->assertSame('cancelled', $tl['now']);
    }

    public function test_unpaid_booking_shows_payment_pending(): void
    {
        $b = $this->paid(['status' => 'pending', 'payment_status' => 'pending']);

        $tl = BookingTracking::timeline($b->fresh());

        $this->assertSame('payment_pending', $tl['now']);
        $this->assertSame('paid_pending', $tl['steps'][0]['key']);
    }

    // ── Recuperación del enlace ─────────────────────────────────────────────

    public function test_recover_form_answers_the_same_whether_or_not_it_matches_and_only_emails_on_match(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'MARIA.PEREZ@gmail.com'])
            ->assertRedirect('/es/mi-reserva/recuperar')
            ->assertSessionHas('tracking_recover_done', true);
        $this->runTrackingQueue(); // el envío va por la cola `tracking` (pentest F4)

        Mail::assertSent(BookingTrackingLink::class, function (BookingTrackingLink $m) use ($b) {
            return $m->hasTo('maria.perez@gmail.com') && str_contains($m->trackingUrl, $b->tracking_token);
        });

        Mail::fake(); // reinicia

        $this->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'otro@example.com'])
            ->assertRedirect('/es/mi-reserva/recuperar')
            ->assertSessionHas('tracking_recover_done', true);
        $this->post('/es/mi-reserva/recuperar', ['reference' => 'LVT-NOEXISTE', 'email' => 'maria.perez@gmail.com'])
            ->assertRedirect('/es/mi-reserva/recuperar')
            ->assertSessionHas('tracking_recover_done', true);
        $this->runTrackingQueue();

        Mail::assertNothingSent();
    }

    public function test_recover_form_never_shows_the_booking_and_is_limited_per_email(): void
    {
        Mail::fake();
        $b = $this->paid();

        $resp = $this->followingRedirects()->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'maria.perez@gmail.com']);
        $resp->assertOk()->assertDontSee('City Tour Lima Test')->assertDontSee($b->tracking_token);

        for ($i = 0; $i < 3; $i++) {
            $this->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'maria.perez@gmail.com']);
        }
        $this->runTrackingQueue();

        // 1 (primera) + 2 más = 3 por pareja referencia+correo y hora; el resto responde igual pero no envía.
        Mail::assertSent(BookingTrackingLink::class, 3);
    }

    public function test_recover_form_is_throttled_by_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/es/mi-reserva/recuperar', ['reference' => 'LVT-AAAAAAAA', 'email' => "x{$i}@example.com"])->assertRedirect();
        }

        $this->post('/es/mi-reserva/recuperar', ['reference' => 'LVT-AAAAAAAA', 'email' => 'x9@example.com'])->assertStatus(429);
    }

    // ── Recojo editable por el turista ──────────────────────────────────────

    public function test_tourist_can_complete_pickup_and_only_those_fields_change(): void
    {
        Mail::fake();
        $b = $this->paid(['logistics_confirmed_at' => now()]);

        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), [
            'pickup_point' => '  Hotel <b>Miraflores</b> Park ',
            'pickup_detail' => 'Av. Larco 1232',
            // campos NO permitidos: deben ignorarse
            'status' => 'cancelled',
            'total_price' => 1,
            'amount_paid' => 999,
            'travel_date' => '2030-01-01',
            'tracking_token' => 'hackeado',
            'payment_status' => 'failed',
            'adults' => 99,
        ])
            ->assertRedirect($this->url($b))
            ->assertSessionHas('tracking_status');

        $fresh = $b->fresh();
        $this->assertSame('Hotel Miraflores Park', $fresh->pickup_point);
        $this->assertSame('Av. Larco 1232', $fresh->pickup_detail);
        $this->assertNull($fresh->logistics_confirmed_at, 'al cambiar el recojo vuelve a "coordinando"');
        $this->assertNotNull($fresh->pickup_customer_updated_at);

        // Nada más cambió.
        $this->assertSame($b->status, $fresh->status);
        $this->assertSame($b->payment_status, $fresh->payment_status);
        $this->assertEquals($b->total_price, $fresh->total_price);
        $this->assertEquals($b->amount_paid, $fresh->amount_paid);
        $this->assertSame($b->travel_date->toDateString(), $fresh->travel_date->toDateString());
        $this->assertSame($b->tracking_token, $fresh->tracking_token);
        $this->assertSame($b->adults, $fresh->adults);

        $this->get($this->url($b))->assertSee('Hotel Miraflores Park');
    }

    public function test_pickup_edit_is_blocked_within_the_deadline(): void
    {
        $b = $this->paid(['travel_date' => now(\App\Support\BookingCalendar::timezone())->addHours(5)->toDateString()]);
        // Salida dentro de < 12 h: el default 06:00 del día de hoy/mañana según hora; forzamos fecha de hoy.
        $b->update(['travel_date' => \App\Support\BookingCalendar::today()->toDateString()]);

        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), ['pickup_point' => 'Hotel Tarde'])
            ->assertRedirect($this->url($b))
            ->assertSessionHas('tracking_error');

        $this->assertSame('Recojo pendiente de coordinar', $b->fresh()->pickup_point);
        $this->assertFalse(BookingTracking::canEditPickup($b->fresh()));
    }

    public function test_pickup_edit_is_blocked_for_cancelled_bookings_and_validates_input(): void
    {
        $b = $this->paid();

        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), ['pickup_point' => ''])
            ->assertSessionHas('tracking_error');
        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), ['pickup_point' => str_repeat('a', 101)])
            ->assertSessionHas('tracking_error');
        $this->assertSame('Recojo pendiente de coordinar', $b->fresh()->pickup_point);

        $b->update(['status' => 'cancelled']);
        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), ['pickup_point' => 'Hotel X'])
            ->assertSessionHas('tracking_error');
        $this->assertSame('Recojo pendiente de coordinar', $b->fresh()->pickup_point);
    }

    public function test_pickup_edit_cannot_reach_a_booking_of_another_purchase(): void
    {
        $mine = $this->paid();
        $theirs = $this->paid(['customer_email' => 'otro@example.com']);

        $this->post($this->url($mine, 'es', "/recojo/{$theirs->reference}"), ['pickup_point' => 'Hotel Intruso'])
            ->assertStatus(404);

        $this->assertSame('Recojo pendiente de coordinar', $theirs->fresh()->pickup_point);
    }

    public function test_pickup_xss_is_stored_stripped_and_rendered_escaped(): void
    {
        $b = $this->paid();

        $this->post($this->url($b, 'es', "/recojo/{$b->reference}"), [
            'pickup_point' => '<script>alert(1)</script>Hotel',
            'pickup_detail' => '"><img src=x onerror=alert(1)>',
        ]);

        $html = $this->get($this->url($b))->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    // ── .ics ────────────────────────────────────────────────────────────────

    public function test_ics_download_and_all_day_event_when_time_unknown(): void
    {
        $b = $this->paid(['departure_slot' => null]);

        $r = $this->get($this->url($b, 'es', "/calendario/{$b->reference}"))->assertOk();

        $this->assertStringContainsString('text/calendar', $r->headers->get('Content-Type'));
        $body = $r->getContent();
        $this->assertStringContainsString('BEGIN:VEVENT', $body);
        $this->assertStringContainsString('SUMMARY:Lima View Tours: City Tour Lima Test', $body);
        $this->assertStringContainsString(Carbon::parse($b->travel_date)->format('Ymd'), $body);

        $this->get('/es/mi-reserva/'.Str::random(48).'/calendario/'.$b->reference)->assertStatus(404);
    }

    // ── Token por compra al crear reservas ──────────────────────────────────

    public function test_creation_service_gives_one_shared_token_per_purchase(): void
    {
        Mail::fake();
        $tour = Tour::factory()->create();
        $item = fn (string $title) => [
            'tour_id' => $tour->id, 'title_snapshot' => $title,
            'travel_date' => now()->addDays(8)->toDateString(),
            'adults' => 2, 'children' => 0, 'unit_price' => 50, 'subtotal' => 100,
        ];

        $svc = app(BookingCreationService::class);
        $first = $svc->createBookings(
            collect([$item('Uno'), $item('Dos')]),
            ['customer_name' => 'Ana', 'customer_email' => 'ana@example.com', 'customer_phone' => '999', 'travel_date' => now()->addDays(8)->toDateString()],
            'culqi', 'chr_1', true, 'es'
        );
        $second = $svc->createBookings(
            collect([$item('Tres')]),
            ['customer_name' => 'Ana', 'customer_email' => 'ana@example.com', 'customer_phone' => '999', 'travel_date' => now()->addDays(8)->toDateString()],
            'culqi', 'chr_2', true, 'es'
        );

        $this->assertCount(1, $first->pluck('tracking_token')->unique());
        $this->assertGreaterThanOrEqual(40, strlen($first->first()->tracking_token));
        $this->assertNotSame($first->first()->tracking_token, $second->first()->tracking_token);
    }

    public function test_old_bookings_get_a_token_lazily_grouped_by_payment_reference_and_email(): void
    {
        $a = Booking::factory()->paid()->create(['payment_reference' => 'chr_old', 'customer_email' => 'v@example.com']);
        $b = Booking::factory()->paid()->create(['payment_reference' => 'chr_old', 'customer_email' => 'V@example.com']);
        $c = Booking::factory()->paid()->create(['payment_reference' => 'chr_other', 'customer_email' => 'v@example.com']);
        $d = Booking::factory()->paid()->create(['payment_reference' => null, 'customer_email' => 'v@example.com']);
        Booking::query()->update(['tracking_token' => null]); // simula reservas anteriores a la función
        $this->assertNull($a->fresh()->tracking_token);

        $url = BookingTracking::url($a);

        $this->assertNotNull($url);
        $this->assertSame($a->fresh()->tracking_token, $b->fresh()->tracking_token);
        $this->assertNull($c->fresh()->tracking_token);
        $this->assertNull($d->fresh()->tracking_token);

        $this->artisan('lvt:backfill-tracking-tokens')->assertSuccessful();
        $this->assertNotNull($c->fresh()->tracking_token);
        $this->assertNotNull($d->fresh()->tracking_token);
        $this->assertNotSame($c->fresh()->tracking_token, $d->fresh()->tracking_token);
    }

    // ── Correos con el enlace ───────────────────────────────────────────────

    public function test_confirmation_email_links_to_the_tracking_page_once_per_purchase(): void
    {
        $token = Str::random(48);
        $a = $this->paid(['tracking_token' => $token]);
        $b = $this->paid(['tracking_token' => $token]);

        $html = (new BookingConfirmed(collect([$a, $b]), $a->customer_email))->render();

        $this->assertSame(1, substr_count($html, '/es/mi-reserva/'.$token));
        $this->assertStringContainsString('Ver mi reserva', $html);

        $en = $this->paid(['locale' => 'en']);
        $this->assertStringContainsString('/en/mi-reserva/'.$en->tracking_token, (new BookingConfirmed(collect([$en]), $en->customer_email))->render());
    }

    public function test_logistics_and_recover_emails_contain_the_link(): void
    {
        $b = $this->paid(['locale' => 'pt']);

        $html = (new BookingLogisticsConfirmed($b))->render();
        $this->assertStringContainsString('/pt/mi-reserva/'.$b->tracking_token, $html);
        $this->assertStringContainsString('Ver minha reserva', $html);

        $mail = new BookingTrackingLink($b, BookingTracking::url($b));
        $this->assertStringContainsString($b->tracking_token, $mail->render());
    }

    public function test_account_credentials_email_has_set_password_link_and_no_plain_password(): void
    {
        $customer = Customer::create(['name' => 'Ana Gómez', 'email' => 'ana@example.com', 'password' => 'secreto-azar-123']);

        $html = (new AccountCredentials($customer, 'es', 'https://example.test/es/mi-reserva/TOKEN'))->render();

        $this->assertStringNotContainsString('secreto-azar-123', $html);
        $this->assertStringNotContainsString('Contraseña temporal', $html);
        $this->assertStringContainsString('Crea tu contraseña', $html);
        $this->assertStringContainsString('/es/recuperar/', $html);
        $this->assertStringContainsString(rawurlencode('ana@example.com'), $html);
        $this->assertStringContainsString('https://example.test/es/mi-reserva/TOKEN', $html);
    }

    public function test_guest_account_email_sent_by_checkout_service_carries_both_links(): void
    {
        Mail::fake();
        $tour = Tour::factory()->create();

        $bookings = app(BookingCreationService::class)->createBookings(
            collect([[
                'tour_id' => $tour->id, 'title_snapshot' => 'X', 'travel_date' => now()->addDays(9)->toDateString(),
                'adults' => 1, 'children' => 0, 'unit_price' => 50, 'subtotal' => 50,
            ]]),
            ['customer_name' => 'Nuevo Invitado', 'customer_email' => 'nuevo@example.com', 'customer_phone' => '999', 'travel_date' => now()->addDays(9)->toDateString()],
            'culqi', 'chr_9', true, 'es'
        );

        Mail::assertSent(AccountCredentials::class, function (AccountCredentials $m) use ($bookings) {
            $html = $m->render();

            return str_contains($html, $bookings->first()->tracking_token) && str_contains($html, '/es/recuperar/');
        });
    }

    // ── /checkout/gracias ───────────────────────────────────────────────────

    public function test_thanks_page_links_to_the_tracking_page(): void
    {
        $b = $this->paid();

        $this->withSession([
            'last_bookings' => [[
                'id' => $b->id, 'reference' => $b->reference, 'tour_title_snapshot' => $b->tour_title_snapshot,
                'travel_date' => $b->travel_date->toDateString(), 'adults' => 1, 'children' => 0,
            ]],
        ])->get('/es/checkout/gracias')
            ->assertOk()
            ->assertSee('/es/mi-reserva/'.$b->tracking_token)
            ->assertSee('Guardar el seguimiento de mi reserva');
    }
}
