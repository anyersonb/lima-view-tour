<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AbandonedCartResource\Pages\ListAbandonedCarts;
use App\Filament\Resources\AbandonedCartResource\Pages\ViewAbandonedCart;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\PaymentLink;
use App\Models\Tour;
use App\Models\User;
use App\Services\AbandonedCartConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Carrito abandonado -> reserva (panel). Ver App\Services\AbandonedCartConversionService.
 */
class AbandonedCartConversionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['email' => 'qa@webtilia.com']);
        $this->actingAs($u);

        return $u;
    }

    private function tour(array $o = []): Tour
    {
        return Tour::factory()->create(array_merge(['price' => 100, 'departure_time' => '09:00'], $o));
    }

    /** @param  list<array<string,mixed>>  $items */
    private function cart(array $items, array $o = []): AbandonedCart
    {
        return AbandonedCart::create(array_merge([
            'session_id' => 'sess-'.uniqid(),
            'email' => 'rosa@example.com',
            'name' => 'Rosa Martínez',
            'phone' => '987654321',
            'locale' => 'en',
            'items' => $items,
            'subtotal' => array_sum(array_column($items, 'subtotal')),
            'total' => array_sum(array_column($items, 'subtotal')),
            'status' => 'active',
            'last_activity_at' => now()->subHours(3),
        ], $o));
    }

    private function item(Tour $t, string $row = 'r1', array $o = []): array
    {
        return array_merge([
            'row_id' => $row, 'tour_id' => $t->id, 'title_snapshot' => 'Snapshot '.$row,
            'unit_price' => 100.0, 'adults' => 2, 'children' => 1, 'quantity' => 3,
            'extras' => [], 'extras_total' => 0, 'subtotal' => 300.0,
            'travel_date' => now()->addDays(20)->toDateString(), 'departure_slot' => null,
        ], $o);
    }

    private function create(AbandonedCart $cart, ?string $row = null): \Livewire\Features\SupportTesting\Testable
    {
        $q = ['cart' => $cart->id] + ($row !== null ? ['row' => $row] : []);

        return Livewire::withQueryParams($q)->test(CreateBooking::class);
    }

    public function test_opening_the_form_prefills_the_data_and_changes_nothing(): void
    {
        $this->admin();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);
        $before = $cart->fresh()->getAttributes();

        $this->create($cart)
            ->assertFormSet([
                'customer_name' => 'Rosa Martínez',
                'customer_email' => 'rosa@example.com',
                'customer_phone' => '987654321',
                'locale' => 'en',
                'tour_id' => $t->id,
                'adults' => 2,
                'children' => 1,
                'unit_price' => '100.00',
                'total_price' => '300.00',
            ]);

        $this->assertSame(0, Booking::count(), 'Abrir el formulario no debe crear reservas.');
        $this->assertEquals($before, $cart->fresh()->getAttributes(), 'Abrir el formulario no debe tocar el carrito.');
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_saving_creates_the_booking_closes_the_cart_and_links_both(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);

        $this->create($cart)
            ->set('data.customer_email', 'rosa.corregido@example.com') // el operador corrige antes de guardar
            ->call('create')
            ->assertHasNoFormErrors();

        $b = Booking::firstOrFail();
        $this->assertSame('rosa.corregido@example.com', $b->customer_email);
        $this->assertSame($t->id, $b->tour_id);
        $this->assertSame('pending', $b->payment_status);
        $this->assertEquals(300.00, (float) $b->total_price);

        $cart = $cart->fresh();
        $this->assertSame('converted', $cart->status);
        $this->assertNotNull($cart->converted_at);
        $this->assertSame($b->id, $cart->booking_id);
        $this->assertSame('panel', $cart->converted_via);
        $this->assertSame(['r1' => $b->id], $cart->converted_rows);
        $this->assertSame(0, PaymentLink::where('purpose', '!=', 'balance')->count(), 'No se crean cobros sueltos.');
    }

    public function test_tampering_with_the_total_does_not_change_what_is_saved(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);

        $this->create($cart)
            ->set('data.total_price', '1.00')
            ->set('data.extras_total', '0.00')
            ->call('create');

        $this->assertEquals(300.00, (float) Booking::firstOrFail()->total_price, 'El total lo calcula el servidor.');
    }

    public function test_extras_are_kept_from_the_cart_and_added_to_the_total_server_side(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $extras = [['name' => 'Almuerzo', 'unit' => 'per_person', 'quantity' => 3, 'unit_price' => 10.0, 'total' => 30.0]];
        $cart = $this->cart([$this->item($t, 'r1', ['extras' => $extras, 'extras_total' => 30.0, 'subtotal' => 330.0])]);

        $component = $this->create($cart);
        $component->assertFormSet(['extras_total' => '30.00', 'total_price' => '330.00']);
        $component->set('data.extras_total', '0.00')->set('data.total_price', '5')->call('create');

        $b = Booking::firstOrFail();
        $this->assertSame('Almuerzo', $b->extras[0]['name']);
        $this->assertEquals(30.0, (float) $b->extras_total);
        $this->assertEquals(330.0, (float) $b->total_price);
    }

    public function test_the_cart_page_opens_and_lists_the_extras_of_each_tour(): void
    {
        $this->admin();
        $t = $this->tour();
        // Forma real del checkout: cada extra lleva datos anidados (details).
        $extras = [
            ['name' => 'Almuerzo', 'unit' => 'per_person', 'quantity' => 3, 'unit_price' => 10.0, 'total' => 30.0, 'details' => []],
            ['name' => 'Traslado al aeropuerto', 'unit' => 'per_booking', 'quantity' => 1, 'unit_price' => 25.0, 'total' => 25.0, 'details' => ['date' => '2027-01-10', 'time' => '08:00']],
        ];
        $cart = $this->cart([
            $this->item($t, 'r1', ['extras' => $extras, 'extras_total' => 55.0, 'subtotal' => 355.0]),
            $this->item($t, 'r2'),
        ]);

        Livewire::test(ViewAbandonedCart::class, ['record' => $cart->getRouteKey()])
            ->assertOk()
            ->assertSee('Almuerzo · US$30.00')
            ->assertSee('Traslado al aeropuerto · US$25.00');

        $plain = $this->cart([$this->item($t)], ['email' => 'otro@example.com']);
        Livewire::test(ViewAbandonedCart::class, ['record' => $plain->getRouteKey()])->assertOk()->assertDontSee('Extras (incluidos');
    }

    public function test_extras_prompt_an_on_screen_notice(): void
    {
        $this->admin();
        $t = $this->tour();
        $extras = [['name' => 'Almuerzo', 'unit' => 'per_person', 'quantity' => 3, 'unit_price' => 10.0, 'total' => 30.0]];
        $cart = $this->cart([$this->item($t, 'r1', ['extras' => $extras, 'extras_total' => 30.0, 'subtotal' => 330.0])]);

        $this->create($cart)->assertNotified('El carrito traía extras');
    }

    public function test_a_cart_discount_is_announced_not_applied_silently(): void
    {
        $this->admin();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)], ['subtotal' => 300, 'total' => 270, 'coupon_code' => 'VERANO']);

        $this->create($cart)
            ->assertNotified('El carrito tenía un descuento')
            ->assertFormSet(['total_price' => '300.00']);
    }

    public function test_a_second_operator_cannot_create_a_second_booking_for_the_same_cart_row(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);

        $a = $this->create($cart);
        $b = $this->create($cart); // segundo operador con el formulario ya abierto

        $a->call('create');
        $this->assertSame(1, Booking::count());

        $b->call('create');
        $this->assertSame(1, Booking::count(), 'No se duplica la reserva.');
        $b->assertNotified('No se creó la reserva: el carrito ya fue convertido');
    }

    public function test_double_click_on_save_creates_only_one_booking(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);

        $c = $this->create($cart);
        $c->call('create');
        $c->call('create');

        $this->assertSame(1, Booking::count());
    }

    public function test_create_another_is_not_offered_when_converting_a_cart(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour())]);
        $visible = fn (\Livewire\Features\SupportTesting\Testable $c): bool => collect($c->instance()->getCachedFormActions())
            ->first(fn ($a) => $a->getName() === 'createAnother')
            ?->isVisible() ?? false;

        $this->assertTrue($visible(Livewire::test(CreateBooking::class)));
        $this->assertFalse($visible($this->create($cart)));
    }

    public function test_opening_an_already_converted_cart_warns_and_offers_its_booking(): void
    {
        $this->admin();
        $t = $this->tour();
        $booking = Booking::factory()->create(['tour_id' => $t->id]);
        $cart = $this->cart([$this->item($t)], [
            'status' => 'converted', 'converted_at' => now(), 'booking_id' => $booking->id, 'converted_rows' => ['r1' => $booking->id],
        ]);

        $this->create($cart, 'r1')
            ->assertNotified('No se puede convertir este carrito')
            ->assertRedirect();
        $this->assertSame(1, Booking::count());
    }

    public function test_the_detail_view_only_explains_how_it_was_closed_when_it_is_closed(): void
    {
        $this->admin();
        $t = $this->tour();
        $active = $this->cart([$this->item($t)]);
        $sold = $this->cart([$this->item($t)], ['status' => 'converted', 'converted_at' => now(), 'converted_via' => 'manual_sale']);

        Livewire::test(ViewAbandonedCart::class, ['record' => $active->getRouteKey()])->assertDontSee('Cómo se cerró');
        Livewire::test(ViewAbandonedCart::class, ['record' => $sold->getRouteKey()])->assertSee('Marcado como vendido a mano');
    }

    public function test_the_convert_action_is_hidden_when_converted_and_view_booking_is_offered(): void
    {
        $this->admin();
        $t = $this->tour();
        $booking = Booking::factory()->create(['tour_id' => $t->id]);
        $cart = $this->cart([$this->item($t)], [
            'status' => 'converted', 'converted_at' => now(), 'booking_id' => $booking->id, 'converted_rows' => ['r1' => $booking->id],
        ]);

        Livewire::test(ListAbandonedCarts::class)
            ->assertTableActionHidden('convert', $cart)
            ->assertTableActionHidden('convertPick', $cart)
            ->assertTableActionHidden('markSold', $cart)
            ->assertTableActionVisible('viewBooking', $cart);
    }

    public function test_convert_action_is_available_in_table_and_in_the_detail_view(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour())]);

        Livewire::test(ListAbandonedCarts::class)->assertTableActionVisible('convert', $cart);
        Livewire::test(ViewAbandonedCart::class, ['record' => $cart->getRouteKey()])->assertActionVisible('convert');
    }

    public function test_multi_tour_cart_converts_one_by_one_and_stays_active_until_the_last(): void
    {
        $this->admin();
        Mail::fake();
        $t1 = $this->tour();
        $t2 = $this->tour(['price' => 50]);
        $cart = $this->cart([
            $this->item($t1, 'r1'),
            $this->item($t2, 'r2', ['unit_price' => 50.0, 'adults' => 1, 'children' => 0, 'quantity' => 1, 'subtotal' => 50.0]),
        ]);

        Livewire::test(ListAbandonedCarts::class)
            ->assertTableActionVisible('convertPick', $cart)
            ->assertTableActionHidden('convert', $cart)
            ->callTableAction('convertPick', $cart, ['row' => 'r2'])
            ->assertRedirect();

        // Primer tour: r2
        $this->create($cart, 'r2')->assertFormSet(['tour_id' => $t2->id, 'total_price' => '50.00'])->call('create');
        $cart = $cart->fresh();
        $this->assertSame('active', $cart->status, 'Sigue activo: falta un tour.');
        $this->assertNull($cart->converted_at);
        $this->assertSame(['r2'], array_keys($cart->converted_rows));
        $this->assertSame(1, Booking::count());

        // El tour ya convertido ya no se puede convertir otra vez
        $this->create($cart, 'r2')->assertNotified('No se puede convertir este carrito');
        $this->assertSame(1, Booking::count());

        // Segundo tour: r1 cierra el carrito
        $this->create($cart, 'r1')->call('create');
        $cart = $cart->fresh();
        $this->assertSame('converted', $cart->status);
        $this->assertSame(['r2', 'r1'], array_keys($cart->converted_rows));
        $this->assertSame(2, Booking::count());
        $this->assertSame($cart->booking_id, Booking::where('tour_id', $t2->id)->value('id'), 'booking_id = la primera reserva.');
    }

    public function test_creating_a_booking_for_a_cart_does_not_close_other_carts_of_the_same_email(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t, 'r1'), $this->item($t, 'r2', ['travel_date' => now()->addDays(30)->toDateString()])]);
        $other = $this->cart([$this->item($t, 'x1')]);

        $this->create($cart, 'r1')->call('create');

        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame('active', $other->fresh()->status, 'Solo se toca el carrito que se convirtió.');
    }

    public function test_a_normal_admin_booking_still_closes_active_carts_of_that_email(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);

        Livewire::test(CreateBooking::class)
            ->fillForm([
                'tour_id' => $t->id, 'tour_title_snapshot' => 'X', 'customer_name' => 'Rosa', 'customer_email' => 'rosa@example.com',
                'travel_date' => now()->addDays(5)->toDateString(), 'adults' => 1, 'children' => 0, 'unit_price' => 100,
                'total_price' => 100, 'currency' => 'USD', 'status' => 'pending', 'payment_status' => 'pending', 'locale' => 'es',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('converted', $cart->fresh()->status);
    }

    public function test_no_reminders_for_converted_or_partially_converted_carts(): void
    {
        Mail::fake();
        $t = $this->tour();
        $item = $this->item($t);
        $sold = $this->cart([$item], ['status' => 'converted', 'converted_at' => now()]);
        $partial = $this->cart([$item, $this->item($t, 'r2')], ['converted_rows' => ['r1' => 1]]);
        $normal = $this->cart([$item], ['email' => 'otro@example.com']);

        Artisan::call('carts:send-recovery');

        $this->assertSame(0, $sold->fresh()->reminders_sent);
        $this->assertSame(0, $partial->fresh()->reminders_sent);
        $this->assertSame(1, $normal->fresh()->reminders_sent, 'Control: un carrito normal sí recibe recordatorio.');
    }

    public function test_the_manual_resend_action_is_hidden_for_converted_carts(): void
    {
        $this->admin();
        $t = $this->tour();
        $sold = $this->cart([$this->item($t)], ['status' => 'converted', 'converted_at' => now()]);
        $active = $this->cart([$this->item($t)]);

        Livewire::test(ListAbandonedCarts::class)
            ->assertTableActionHidden('resend', $sold)
            ->assertTableActionVisible('resend', $active);
    }

    public function test_mark_as_sold_closes_the_cart_without_creating_booking_or_charge(): void
    {
        $this->admin();
        Mail::fake();
        $cart = $this->cart([$this->item($this->tour())]);

        Livewire::test(ListAbandonedCarts::class)
            ->callTableAction('markSold', $cart, [])
            ->assertHasNoTableActionErrors();

        $cart = $cart->fresh();
        $this->assertSame('converted', $cart->status);
        $this->assertNotNull($cart->converted_at);
        $this->assertSame('manual_sale', $cart->converted_via);
        $this->assertNull($cart->booking_id);
        $this->assertSame(0, Booking::count());
        $this->assertSame(0, PaymentLink::count());
        Mail::assertNothingSent();
    }

    /** 17-dic: un carrito marcado como vendido quedaba cerrado y su venta nunca podía pasar a Reservas. */
    public function test_a_cart_closed_by_hand_without_booking_can_still_be_converted(): void
    {
        $this->admin();
        Mail::fake();
        $t = $this->tour();
        $cart = $this->cart([$this->item($t), $this->item($t, 'r2')]);
        app(AbandonedCartConversionService::class)->markSold($cart->id);
        $closedAt = $cart->fresh()->converted_at;

        Livewire::test(ListAbandonedCarts::class)
            ->assertTableActionVisible('convertPick', $cart->fresh())
            ->assertTableActionHidden('resend', $cart->fresh());
        Livewire::test(ViewAbandonedCart::class, ['record' => $cart->getRouteKey()])->assertSee('Falta crear la reserva');

        $this->create($cart, 'r1')->assertFormSet(['customer_name' => 'Rosa Martínez', 'total_price' => '300.00'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('converted', $cart->fresh()->status, 'Sigue cerrado: no vuelve a recibir recordatorios.');
        $this->assertSame(['r2'], array_keys($cart->fresh()->pendingRows()));

        $this->create($cart, 'r2')->call('create')->assertHasNoFormErrors();
        $cart = $cart->fresh();
        $this->assertSame(2, Booking::count());
        $this->assertSame('panel', $cart->converted_via);
        $this->assertEquals($closedAt, $cart->converted_at);
        $this->assertFalse($cart->canConvert());

        $this->create($cart, 'r1')->assertNotified('No se puede convertir este carrito');
        $this->assertSame(2, Booking::count());
    }

    public function test_a_cart_closed_by_hand_with_a_linked_booking_cannot_be_converted_again(): void
    {
        $this->admin();
        $t = $this->tour();
        $booking = Booking::factory()->create(['tour_id' => $t->id]);
        $cart = $this->cart([$this->item($t)]);
        app(AbandonedCartConversionService::class)->markSold($cart->id, $booking->id);

        Livewire::test(ListAbandonedCarts::class)->assertTableActionHidden('convert', $cart->fresh());
        $this->create($cart, 'r1')->assertNotified('No se puede convertir este carrito');
        $this->assertSame(1, Booking::count());
    }

    public function test_mark_as_sold_can_link_an_existing_booking_and_changes_nothing_else(): void
    {
        $this->admin();
        $t = $this->tour();
        $booking = Booking::factory()->create(['tour_id' => $t->id, 'payment_status' => 'paid', 'total_price' => 200]);
        $snapshot = $booking->fresh()->getAttributes();
        $cart = $this->cart([$this->item($t)]);

        Livewire::test(ListAbandonedCarts::class)
            ->callTableAction('markSold', $cart, ['booking_id' => $booking->id]);

        $this->assertSame($booking->id, $cart->fresh()->booking_id);
        $this->assertSame('converted', $cart->fresh()->status);
        $this->assertEquals($snapshot, $booking->fresh()->getAttributes(), 'La reserva enlazada no se modifica.');
        $this->assertSame(1, Booking::count());
    }

    public function test_mark_as_sold_on_an_already_converted_cart_does_not_change_it(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour())], ['status' => 'converted', 'converted_at' => now()->subDay(), 'converted_via' => 'panel']);
        $at = $cart->fresh()->converted_at;

        $this->assertFalse(app(AbandonedCartConversionService::class)->markSold($cart->id, null));

        $this->assertSame('panel', $cart->fresh()->converted_via);
        $this->assertEquals($at, $cart->fresh()->converted_at);
    }

    public function test_mark_as_sold_rejects_a_booking_that_does_not_exist(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour())]);

        $this->expectException(\App\Exceptions\CartConversionException::class);
        app(AbandonedCartConversionService::class)->markSold($cart->id, 99999);
    }

    public function test_mark_as_sold_asks_for_confirmation(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour())]);

        Livewire::test(ListAbandonedCarts::class)
            ->mountTableAction('markSold', $cart)
            ->assertSee('Esta venta NO va a aparecer en Reservas');

        $this->assertSame('active', $cart->fresh()->status, 'Abrir la confirmación no cierra el carrito.');
    }

    public function test_a_tour_that_left_the_catalog_becomes_a_custom_tour_with_a_notice(): void
    {
        $this->admin();
        $cart = $this->cart([$this->item($this->tour(), 'r1', ['tour_id' => 987654, 'title_snapshot' => 'Tour viejo'])]);

        $this->create($cart)
            ->assertNotified('Ese tour ya no está en el catálogo')
            ->assertFormSet(['tour_title_snapshot' => 'Tour viejo', 'use_custom_tour' => true]);
    }

    public function test_the_convert_url_ignores_forged_data_and_unknown_carts(): void
    {
        $this->admin();
        Livewire::withQueryParams(['cart' => 424242, 'row' => 'r1'])->test(CreateBooking::class)
            ->assertNotified('No se puede convertir este carrito')
            ->assertRedirect();
        $this->assertSame(0, Booking::count());
    }

    public function test_migration_down_removes_the_columns_and_up_restores_them(): void
    {
        $file = collect(glob(database_path('migrations/*add_conversion_fields_to_abandoned_carts_table.php')))->first();
        $migration = require $file;

        $this->assertTrue(Schema::hasColumn('abandoned_carts', 'converted_rows'));
        $migration->down();
        foreach (['booking_id', 'converted_rows', 'converted_via'] as $c) {
            $this->assertFalse(Schema::hasColumn('abandoned_carts', $c), "down() debe quitar {$c}");
        }
        $migration->up();
        foreach (['booking_id', 'converted_rows', 'converted_via'] as $c) {
            $this->assertTrue(Schema::hasColumn('abandoned_carts', $c));
        }
    }
}
