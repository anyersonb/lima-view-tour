<?php

namespace Tests\Feature;

use App\Mail\BookingTrackingLink;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regresiones del pentest del seguimiento (28-nov-2026, .claude/proyecto/pentest-seguimiento-20261128.md).
 * Cada test falla sin su fix.
 */
class TrackingSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const EVIL = 'http://attacker-qa.invalid';

    protected function tearDown(): void
    {
        // setTrustedHosts es estático (Symfony): que no se arrastre a otros tests.
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    private function paid(array $attrs = []): Booking
    {
        return Booking::factory()->paid()->create(array_merge([
            'tracking_token' => Str::random(48),
            'customer_name' => 'Maria Perez',
            'customer_email' => 'maria.perez@gmail.com',
            'tour_title_snapshot' => 'City Tour Lima Test',
            'travel_date' => now()->addDays(10)->toDateString(),
            'amount_paid' => 100,
            'balance_due' => 0,
            'pickup_point' => 'Recojo pendiente de coordinar',
        ], $attrs));
    }

    private function runTrackingQueue(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'tracking', '--stop-when-empty' => true, '--memory' => 4096]); // --memory: en corridas largas PHPUnit pasa de 128 MB y el worker pararía tras 1 trabajo
    }

    private function appRoot(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    // ── F1: "Perdí mi enlace" con Host falseado ─────────────────────────────

    public function test_f1_recover_mail_link_ignores_a_spoofed_host_header(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->post(self::EVIL.'/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'maria.perez@gmail.com'])
            ->assertRedirect();
        $this->runTrackingQueue();

        Mail::assertSent(BookingTrackingLink::class, function (BookingTrackingLink $m) use ($b) {
            return (bool) preg_match('#^'.preg_quote($this->appRoot(), '#').'/(es|en|pt)/mi-reserva/'.$b->tracking_token.'$#', $m->trackingUrl)
                && ! str_contains($m->render(), 'attacker-qa.invalid');
        });
    }

    // ── F2: "Olvidé mi contraseña" con Host falseado ────────────────────────

    public function test_f2_password_reset_mail_link_ignores_a_spoofed_host_header(): void
    {
        $customer = Customer::create(['name' => 'Ana Gómez', 'email' => 'ana.reset@example.com', 'password' => 'secreto-azar-123']);

        $this->post(self::EVIL.'/es/recuperar', ['email' => $customer->email])->assertRedirect();

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages, 'debe salir un correo de restablecimiento');
        $body = $messages[0]->getOriginalMessage()->toString();

        $this->assertStringNotContainsString('attacker-qa.invalid', $body);
        $this->assertStringContainsString($this->appRoot().'/es/recuperar/', quoted_printable_decode($body));
    }

    // ── F1/F2: TrustHosts activo rechaza hosts ajenos y acepta apex + www ───

    public function test_f1_trusted_hosts_reject_foreign_hosts_and_accept_apex_and_www(): void
    {
        config(['app.enforce_trusted_hosts' => true]);

        $this->get(self::EVIL.'/es/mi-reserva/recuperar')->assertNotFound();
        $this->get('https://www.limaviewtours.com/es/mi-reserva/recuperar')->assertOk();
        $this->get('https://limaviewtours.com/es/mi-reserva/recuperar')->assertOk();
        $this->get('/es/mi-reserva/recuperar')->assertOk(); // host de APP_URL
    }

    // ── F3: página de "Crea tu contraseña" / restablecimiento ──────────────

    public function test_f3_reset_page_is_private_and_sends_no_token_to_analytics(): void
    {
        Setting::set('seo_gtm_id', 'GTM-TEST123');
        Setting::set('seo_google_analytics_id', 'G-TEST123456');
        Setting::set('seo_facebook_pixel', '123456789012345');

        $customer = Customer::create(['name' => 'Ana Gómez', 'email' => 'ana.f3@example.com', 'password' => 'secreto-azar-123']);
        $token = Password::broker('customers')->createToken($customer);

        $r = $this->get("/es/recuperar/{$token}?email=".urlencode($customer->email))->assertOk();
        $html = $r->getContent();

        $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $r->headers->get('Referrer-Policy'));
        $r->assertSee('<meta name="robots" content="noindex,nofollow">', false);

        $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $html);
        $this->assertStringNotContainsString("fbq('init'", $html);
        $this->assertStringContainsString("page_location: location.origin + '/recuperar/*'", $html);

        // El token y el correo solo pueden estar en el formulario, nunca en <head> (canonical, hreflang, og:url).
        $head = Str::before($html, '</head>');
        $this->assertStringNotContainsString($token, $head);
        $this->assertStringNotContainsString(urlencode($customer->email), $head);
        // El formulario sigue funcionando (CustomerResetPasswordFormTest).
        $this->assertStringContainsString('name="token" value="'.$token.'"', $html);
    }

    // ── F5: el tope por correo no lo agota un tercero; GET con limitador propio ──

    public function test_f5_invented_references_do_not_burn_the_victims_recover_quota(): void
    {
        Mail::fake();
        $b = $this->paid();

        foreach (['LVT-FAKE0001', 'LVT-FAKE0002', 'LVT-FAKE0003'] as $ref) {
            $this->post('/es/mi-reserva/recuperar', ['reference' => $ref, 'email' => 'maria.perez@gmail.com'])->assertRedirect();
        }

        $this->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'maria.perez@gmail.com'])->assertRedirect();
        $this->runTrackingQueue();

        Mail::assertSent(BookingTrackingLink::class, 1);
    }

    public function test_f5_viewing_tracking_pages_does_not_block_the_recover_form(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->get('/es/mi-reserva/'.Str::random(48))->assertNotFound();
        }

        $this->get('/es/mi-reserva/recuperar')->assertOk();
    }

    // ── F4: el envío no ocurre dentro de la petición ────────────────────────

    public function test_f4_recover_request_does_not_send_mail_inline_and_always_enqueues(): void
    {
        Mail::fake();
        $b = $this->paid();

        $this->post('/es/mi-reserva/recuperar', ['reference' => $b->reference, 'email' => 'maria.perez@gmail.com'])->assertRedirect();
        $this->post('/es/mi-reserva/recuperar', ['reference' => 'LVT-NOEXISTE', 'email' => 'maria.perez@gmail.com'])->assertRedirect();

        // Nada se envía durante la petición (ni en terminate): ambos casos dejan un trabajo idéntico en la cola.
        Mail::assertNothingSent();
        $this->assertSame(2, DB::table('jobs')->where('queue', 'tracking')->count());

        $this->runTrackingQueue();
        Mail::assertSent(BookingTrackingLink::class, 1);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    // ── F7: carrera entre el guardado del recojo y la confirmación del admin ──

    public function test_f7_pickup_save_rechecks_the_lock_inside_a_row_lock(): void
    {
        Mail::fake();
        $b = $this->paid(['pickup_point' => 'Hotel Inicial', 'logistics_confirmed_at' => null]);

        // Simula al admin confirmando justo después de que el controlador leyó la compra.
        $done = false;
        Event::listen('eloquent.retrieved: '.Booking::class, function () use ($b, &$done) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('bookings')->where('id', $b->id)->update(['logistics_confirmed_at' => now()]);
        });

        $this->post("/es/mi-reserva/{$b->tracking_token}/recojo/{$b->reference}", ['pickup_point' => 'Hotel Atacante'])
            ->assertRedirect("/es/mi-reserva/{$b->tracking_token}")
            ->assertSessionHas('tracking_error');

        $fresh = $b->fresh();
        $this->assertSame('Hotel Inicial', $fresh->pickup_point);
        $this->assertNotNull($fresh->logistics_confirmed_at, 'la confirmación del operador no se pisa');
    }

    // ── F6: avisos al operador limitados por reserva ────────────────────────

    public function test_f6_operator_is_notified_only_on_real_changes_and_with_a_cap_per_booking(): void
    {
        // Sin Mail::fake: el aviso es Mail::raw y el fake lo descarta. Se cuentan los mensajes del transporte array.
        Setting::set('booking_notification_email', 'ops@limaviewtours.test');
        $b = $this->paid(['pickup_point' => 'Hotel Inicial']);
        $url = "/es/mi-reserva/{$b->tracking_token}/recojo/{$b->reference}";
        $notices = fn (): int => collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
            ->filter(fn ($m) => str_contains((string) $m->getOriginalMessage()->getSubject(), '[Recojo actualizado]'))
            ->count();

        $this->post($url, ['pickup_point' => 'Hotel Uno'])->assertSessionHas('tracking_status');
        $this->post($url, ['pickup_point' => 'Hotel Uno'])->assertSessionHas('tracking_status'); // mismo valor: no avisa
        $this->assertSame(1, $notices());
        $this->assertSame('Hotel Uno', $b->fresh()->pickup_point);

        // Tope por reserva (aunque cambie de IP): a partir del límite diario se guarda pero no se avisa.
        $cap = \App\Http\Controllers\BookingTrackingController::OPERATOR_NOTICES_PER_DAY;
        for ($i = 2; $i <= $cap + 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])
                ->post($url, ['pickup_point' => "Hotel {$i}"])->assertSessionHas('tracking_status');
        }

        $this->assertSame($cap, $notices());
        $this->assertSame('Hotel '.($cap + 3), $b->fresh()->pickup_point);
    }

    // ── F9: public_note sin HTML también desde el formulario de edición del panel ──

    public function test_f9_public_note_is_stored_without_html_from_the_admin_edit_form(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $b = $this->paid(['pickup_point' => 'Hotel Test']);

        \Livewire\Livewire::test(\App\Filament\Resources\BookingResource\Pages\EditBooking::class, ['record' => $b->getKey()])
            ->fillForm(['public_note' => '<b>Te recogemos</b> a las 7:10<script>alert(1)</script>'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Te recogemos a las 7:10alert(1)', $b->fresh()->public_note);

        $b->public_note = '   <i></i>  ';
        $b->save();
        $this->assertNull($b->fresh()->public_note);
    }

    // ── F8: el token no va en canonical / hreflang / og:url ────────────────

    public function test_f8_tracking_page_head_has_no_token(): void
    {
        $b = $this->paid();

        $html = $this->get("/es/mi-reserva/{$b->tracking_token}")->assertOk()->getContent();
        $head = Str::before($html, '</head>');

        $this->assertStringNotContainsString($b->tracking_token, $head);
        $this->assertStringContainsString('<link rel="canonical" href="'.$this->appRoot().'/es/mi-reserva">', $head);
        $this->assertStringNotContainsString('hreflang', $head);
    }
}
