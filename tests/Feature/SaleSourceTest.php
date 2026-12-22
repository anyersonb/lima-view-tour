<?php

namespace Tests\Feature;

use App\Filament\Pages\SalesBySource;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Models\User;
use App\Services\CartService;
use App\Support\SaleSource;
use App\Support\SalesBySourceReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Origen de la venta (bookings.sale_source): opciones en una clase, valor automático en la web,
 * formulario/tabla/filtro del panel y resumen mensual.
 */
class SaleSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow();
        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        $u = User::factory()->create(['email' => 'qa@webtilia.com']);
        $this->actingAs($u);

        return $u;
    }

    // ── Una sola clase de opciones ─────────────────────────────────────────

    public function test_the_eight_options_live_in_one_class_and_unregistered_is_not_an_option(): void
    {
        $this->assertSame([
            'meta' => 'Meta (Facebook / Instagram)',
            'google' => 'Google (búsqueda / anuncios)',
            'google_maps' => 'Google Maps',
            'whatsapp' => 'WhatsApp directo',
            'web_direct' => 'Web directa',
            'office' => 'Oficina',
            'referral' => 'Recomendación',
            'other' => 'Otro',
        ], SaleSource::options());

        $this->assertSame('Sin registrar', SaleSource::label(null));
        $this->assertSame('Sin registrar', SaleSource::label(''));
        $this->assertSame('Web directa', SaleSource::label('web_direct'));
    }

    // ── Automático según de dónde viene la compra ──────────────────────────

    private function webPurchase(string $mode = 'later'): void
    {
        Mail::fake();
        $tour = Tour::factory()->create(['price' => 150, 'is_published' => true]);
        app(CartService::class)->add($tour, 2, 0, now()->addDays(10)->format('Y-m-d'));
        Http::fake();

        $this->post(route('checkout.process', ['locale' => 'es']), [
            'payment_mode' => $mode,
            'customer_name' => 'Juan Pérez García',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
            'accept_terms' => '1',
        ])->assertRedirectToRoute('checkout.thanks', ['locale' => 'es']);
    }

    public function test_a_purchase_made_by_the_customer_on_the_web_is_saved_as_web_direct(): void
    {
        $this->webPurchase('later');

        $this->assertSame('web_direct', Booking::firstOrFail()->sale_source);
    }

    public function test_a_card_purchase_on_the_web_is_also_web_direct(): void
    {
        Mail::fake();
        $tour = Tour::factory()->create(['price' => 150, 'is_published' => true]);
        app(CartService::class)->add($tour, 2, 0, now()->addDays(10)->format('Y-m-d'));
        Http::fake(['api.culqi.com/v2/charges' => Http::response(['object' => 'charge', 'id' => 'chr_src_1', 'outcome' => ['type' => 'venta_exitosa']], 201)]);

        $this->postJson(route('checkout.culqi.charge', ['locale' => 'es']), [
            'culqi_token' => 'tkn_test_abc123', 'payment_mode' => 'full',
            'customer_name' => 'Juan Pérez García', 'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321', 'accept_terms' => '1',
        ])->assertOk();

        $this->assertSame('web_direct', Booking::where('payment_reference', 'chr_src_1')->firstOrFail()->sale_source);
    }

    public function test_a_booking_created_by_paying_a_standalone_link_stays_unregistered(): void
    {
        Mail::fake();
        $link = PaymentLink::factory()->create([
            'tour_id' => Tour::factory()->create(['price' => 150, 'is_published' => true, 'departure_time' => '09:00'])->id,
            'amount' => 150.00, 'adults' => 2, 'children' => 0, 'locale' => 'es',
        ]);
        Http::fake(['api.culqi.com/v2/charges' => Http::response(['object' => 'charge', 'id' => 'chr_src_link', 'outcome' => ['type' => 'venta_exitosa']], 201)]);

        $this->postJson(route('payment-links.culqi.charge', ['code' => $link->code]), [
            'culqi_token' => 'tkn_test_link', 'customer_name' => 'Juan Pérez',
            'customer_email' => 'juan@example.com', 'customer_phone' => '+51987654321',
        ])->assertOk();

        $this->assertNull(Booking::firstOrFail()->sale_source, 'Un link suelto NO pasa por "Web directa" sin saberlo.');
    }

    public function test_the_creation_service_only_accepts_known_sources(): void
    {
        $tour = Tour::factory()->create();
        $items = collect([[
            'tour_id' => $tour->id, 'title_snapshot' => 'X', 'travel_date' => now()->addDays(5)->toDateString(),
            'adults' => 1, 'children' => 0, 'unit_price' => 10, 'subtotal' => 10,
        ]]);
        $customer = ['customer_name' => 'A', 'customer_email' => 'a@example.com', 'customer_phone' => null, 'travel_date' => now()->addDays(5)->toDateString()];

        Mail::fake();
        $b = app(\App\Services\BookingCreationService::class)->createBookings($items, $customer, 'pay_later', null, false, 'es', null, 'inventado');

        $this->assertNull($b->first()->sale_source);
    }

    // ── Reservas antiguas ──────────────────────────────────────────────────

    public function test_old_bookings_stay_unregistered_and_the_migration_does_not_backfill(): void
    {
        $old = Booking::factory()->paid()->create();
        $this->assertNull($old->fresh()->sale_source);

        $migration = require collect(glob(database_path('migrations/*add_sale_source_to_bookings_table.php')))->first();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('bookings', 'sale_source'), 'down() quita la columna');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('bookings', 'sale_source'));
        $this->assertNull($old->fresh()->sale_source, 'Subir la migración no inventa el origen de las antiguas.');
    }

    // ── Formulario crear / editar ──────────────────────────────────────────

    public function test_the_operator_can_set_and_change_the_source_when_editing(): void
    {
        $this->admin();
        $b = Booking::factory()->create(['sale_source' => 'web_direct']);

        Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->assertFormSet(['sale_source' => 'web_direct'])
            ->fillForm(['sale_source' => 'google_maps'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('google_maps', $b->fresh()->sale_source);
    }

    public function test_an_unknown_source_is_rejected(): void
    {
        $this->admin();
        $b = Booking::factory()->create();

        Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->fillForm(['sale_source' => 'hackeado'])
            ->call('save')
            ->assertHasFormErrors(['sale_source']);

        $this->assertNull($b->fresh()->sale_source);
    }

    public function test_the_source_can_be_cleared_back_to_unregistered(): void
    {
        $this->admin();
        $b = Booking::factory()->create(['sale_source' => 'office']);

        Livewire::test(EditBooking::class, ['record' => $b->getRouteKey()])
            ->fillForm(['sale_source' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($b->fresh()->sale_source);
    }

    public function test_the_create_form_saves_the_chosen_source(): void
    {
        $this->admin();
        Mail::fake();
        $t = Tour::factory()->create(['price' => 100, 'departure_time' => '09:00']);

        Livewire::test(CreateBooking::class)
            ->fillForm([
                'tour_id' => $t->id, 'tour_title_snapshot' => 'X', 'customer_name' => 'Rosa', 'customer_email' => 'rosa@example.com',
                'travel_date' => now()->addDays(5)->toDateString(), 'adults' => 1, 'children' => 0, 'unit_price' => 100,
                'total_price' => 100, 'currency' => 'USD', 'status' => 'pending', 'payment_status' => 'pending', 'locale' => 'es',
                'sale_source' => 'whatsapp', 'send_emails' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('whatsapp', Booking::firstOrFail()->sale_source);
    }

    // ── Tabla y filtro ─────────────────────────────────────────────────────

    public function test_the_table_shows_the_source_column_and_filters_by_it(): void
    {
        $this->admin();
        $meta = Booking::factory()->create(['sale_source' => 'meta']);
        $web = Booking::factory()->create(['sale_source' => 'web_direct']);
        $none = Booking::factory()->create(['sale_source' => null]);

        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->assertTableColumnExists('sale_source')
            ->assertTableColumnFormattedStateSet('sale_source', 'Meta (Facebook / Instagram)', $meta)
            ->assertTableColumnFormattedStateSet('sale_source', 'Sin registrar', $none)
            ->filterTable('sale_source', ['meta'])
            ->assertCanSeeTableRecords([$meta])
            ->assertCanNotSeeTableRecords([$web, $none]);

        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->filterTable('sale_source', [SaleSource::UNREGISTERED_FILTER])
            ->assertCanSeeTableRecords([$none])
            ->assertCanNotSeeTableRecords([$meta, $web]);

        Livewire::test(ListBookings::class)->set('activeTab', 'all')
            ->filterTable('sale_source', ['web_direct', SaleSource::UNREGISTERED_FILTER])
            ->assertCanSeeTableRecords([$web, $none])
            ->assertCanNotSeeTableRecords([$meta]);
    }

    // ── Resumen mensual ────────────────────────────────────────────────────

    private function sale(array $o): Booking
    {
        return Booking::factory()->create(array_merge([
            'payment_status' => 'paid', 'status' => 'confirmed', 'total_price' => 100, 'amount_paid' => 100,
            'payment_method' => 'culqi', 'payment_reference' => 'chr_live_'.\Illuminate\Support\Str::random(10),
            'paid_at' => Carbon::parse('2026-12-10 15:00:00', 'UTC'),
        ], $o));
    }

    private function row(array $report, ?string $source): array
    {
        return collect($report['rows'])->firstWhere('source', $source);
    }

    public function test_monthly_summary_counts_paid_and_partial_sold_and_collected_per_source(): void
    {
        $this->sale(['sale_source' => 'meta', 'total_price' => 200, 'amount_paid' => 200]);
        $this->sale(['sale_source' => 'meta', 'payment_status' => 'partial', 'total_price' => 300, 'amount_paid' => 150]); // adelanto
        $this->sale(['sale_source' => 'google', 'total_price' => 80, 'amount_paid' => 80]);
        $this->sale(['sale_source' => null, 'total_price' => 50, 'amount_paid' => 50]);

        $r = SalesBySourceReport::forMonth('2026-12');

        $meta = $this->row($r, 'meta');
        $this->assertSame(2, $meta['sales']);
        $this->assertEquals(500.0, $meta['sold']);
        $this->assertEquals(350.0, $meta['collected']);
        $this->assertSame(1, $this->row($r, 'google')['sales']);
        $this->assertSame(1, $this->row($r, null)['sales']);
        $this->assertSame('Sin registrar', $this->row($r, null)['label']);
        $this->assertSame(4, $r['totals']['sales']);
        $this->assertEquals(630.0, $r['totals']['sold']);
        $this->assertEquals(480.0, $r['totals']['collected']);
        $this->assertSame(0, $this->row($r, 'office')['sales'], 'Los orígenes sin ventas salen en cero.');
    }

    public function test_monthly_summary_excludes_cancelled_refunded_pending_and_failed(): void
    {
        $this->sale(['sale_source' => 'meta']); // cuenta
        $this->sale(['sale_source' => 'meta', 'status' => 'cancelled']);
        $this->sale(['sale_source' => 'meta', 'payment_status' => 'refunded']);
        $this->sale(['sale_source' => 'meta', 'payment_status' => 'pending', 'amount_paid' => 0, 'paid_at' => null, 'created_at' => '2026-12-10 15:00:00']);
        $this->sale(['sale_source' => 'meta', 'payment_status' => 'failed']);

        $this->assertSame(1, $this->row(SalesBySourceReport::forMonth('2026-12'), 'meta')['sales']);
    }

    public function test_the_month_comes_from_paid_at_and_falls_back_to_created_at_in_lima_time(): void
    {
        // paid_at 2026-12-01 03:00 UTC = 30-nov 22:00 en Lima -> noviembre, no diciembre.
        $this->sale(['sale_source' => 'meta', 'paid_at' => Carbon::parse('2026-12-01 03:00:00', 'UTC')]);
        // 2026-12-01 05:00 UTC = 1-dic 00:00 Lima -> diciembre (límite exacto).
        $this->sale(['sale_source' => 'google', 'paid_at' => Carbon::parse('2026-12-01 05:00:00', 'UTC')]);
        // Sin paid_at: usa created_at (10-dic).
        $b = $this->sale(['sale_source' => 'office', 'paid_at' => null]);
        Booking::whereKey($b->id)->update(['paid_at' => null, 'created_at' => '2026-12-10 12:00:00']);
        // Fin de mes: 1-ene 04:59 UTC = 31-dic 23:59 Lima -> diciembre.
        $this->sale(['sale_source' => 'whatsapp', 'paid_at' => Carbon::parse('2027-01-01 04:59:00', 'UTC')]);

        $dec = SalesBySourceReport::forMonth('2026-12');
        $nov = SalesBySourceReport::forMonth('2026-11');

        $this->assertSame(0, $this->row($dec, 'meta')['sales']);
        $this->assertSame(1, $this->row($nov, 'meta')['sales']);
        $this->assertSame(1, $this->row($dec, 'google')['sales']);
        $this->assertSame(1, $this->row($dec, 'office')['sales']);
        $this->assertSame(1, $this->row($dec, 'whatsapp')['sales']);
        $this->assertSame(3, $dec['totals']['sales']);
    }

    public function test_a_top_up_after_payment_does_not_move_the_sale_to_another_month(): void
    {
        $b = $this->sale(['sale_source' => 'meta', 'paid_at' => Carbon::parse('2026-11-20 15:00:00', 'UTC')]);
        Booking::whereKey($b->id)->update(['updated_at' => '2026-12-15 10:00:00']);

        $this->assertSame(1, $this->row(SalesBySourceReport::forMonth('2026-11'), 'meta')['sales']);
        $this->assertSame(0, $this->row(SalesBySourceReport::forMonth('2026-12'), 'meta')['sales']);
    }

    public function test_only_sales_with_a_live_culqi_charge_count(): void
    {
        $this->sale(['sale_source' => 'meta', 'total_price' => 100]); // cargo real
        $this->sale(['sale_source' => 'meta', 'payment_method' => 'payment_link', 'payment_reference' => null, 'total_price' => 70]); // marcada a mano
        $this->sale(['sale_source' => 'meta', 'payment_reference' => 'chr_test_abc', 'total_price' => 50]); // prueba
        $this->sale(['sale_source' => 'web_direct', 'payment_method' => 'cash', 'payment_reference' => null, 'total_price' => 40]); // efectivo
        // Pagada con su link: el cargo real está en el link, no en la reserva.
        $viaLink = $this->sale(['sale_source' => 'whatsapp', 'payment_method' => 'payment_link', 'payment_reference' => null, 'total_price' => 140]);
        \App\Models\PaymentLink::factory()->create(['booking_id' => $viaLink->id, 'status' => 'paid', 'culqi_charge_id' => 'chr_live_link1']);

        $r = SalesBySourceReport::forMonth('2026-12');

        $this->assertSame(1, $this->row($r, 'meta')['sales']);
        $this->assertSame(1, $this->row($r, 'whatsapp')['sales']);
        $this->assertSame(0, $this->row($r, 'web_direct')['sales']);
        $this->assertSame(2, $r['totals']['sales']);
        $this->assertEquals(240.0, $r['totals']['sold']);
        $this->assertSame(3, $r['unverified']['sales']);
        $this->assertEquals(160.0, $r['unverified']['sold']);
    }

    public function test_an_invalid_month_falls_back_to_the_current_one(): void
    {
        $this->assertSame(SalesBySourceReport::currentMonth(), SalesBySourceReport::normalizeMonth("2026-13'; DROP TABLE bookings;--"));
        $this->assertSame('2026-02', SalesBySourceReport::normalizeMonth('2026-02'));
    }

    public function test_the_summary_page_shows_the_rule_the_selector_and_the_numbers(): void
    {
        $this->admin();
        $this->sale(['sale_source' => 'meta', 'total_price' => 200, 'amount_paid' => 200]);

        Livewire::withQueryParams(['mes' => '2026-12'])->test(SalesBySource::class)
            ->assertSee('Ventas por origen')
            ->assertSee('Solo cuentan las ventas con un cobro confirmado por Culqi')
            ->assertSee('hora de Lima')
            ->assertSee('Meta (Facebook / Instagram)')
            ->assertSee('US$ 200.00')
            ->set('month', '2026-11')
            ->assertSet('month', '2026-11')
            ->assertDontSee('US$ 200.00')
            ->set('month', 'basura')
            ->assertSet('month', SalesBySourceReport::currentMonth());
    }

    public function test_the_summary_page_requires_a_logged_in_user(): void
    {
        $this->get('/admin/ventas-por-origen')->assertRedirect();
    }
}
