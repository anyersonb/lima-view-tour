<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AbandonedCartResource;
use App\Filament\Resources\AbandonedCartResource\Pages\EditAbandonedCart;
use App\Filament\Resources\AbandonedCartResource\Pages\ListAbandonedCarts;
use App\Filament\Resources\BookingResource\Pages\CreateBooking;
use App\Models\AbandonedCart;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Editar un carrito abandonado desde el panel. Ver App\Services\AbandonedCartEditor. */
class AbandonedCartEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        Mail::fake();
    }

    private function tour(array $o = []): Tour
    {
        return Tour::factory()->create(array_merge(['price' => 100, 'departure_time' => '09:00', 'departure_times' => null], $o));
    }

    private function item(Tour $t, string $row = 'r1', array $o = []): array
    {
        return array_merge([
            'row_id' => $row, 'tour_id' => $t->id, 'title_snapshot' => 'Snapshot '.$row, 'unit_price' => 90.0,
            'adults' => 2, 'children' => 1, 'quantity' => 3, 'extras' => [], 'extras_total' => 0, 'subtotal' => 270.0,
            'travel_date' => now()->addDays(20)->toDateString(), 'departure_slot' => null,
        ], $o);
    }

    private function cart(array $items, array $o = []): AbandonedCart
    {
        $sum = array_sum(array_column($items, 'subtotal'));

        return AbandonedCart::create(array_merge([
            'session_id' => 'sess-'.uniqid(), 'email' => 'rosa@example.com', 'name' => 'Rosa', 'phone' => '987654321',
            'locale' => 'es', 'items' => $items, 'subtotal' => $sum, 'total' => $sum, 'status' => 'active',
            'last_activity_at' => now()->subHours(3),
        ], $o));
    }

    private function edit(AbandonedCart $cart): Testable
    {
        return Livewire::test(EditAbandonedCart::class, ['record' => $cart->getRouteKey()]);
    }

    private function row(Testable $page, int $n = 0): string
    {
        return 'data.rows.'.array_keys($page->get('data.rows'))[$n];
    }

    public function test_editing_only_the_contact_keeps_the_tours_exactly_as_they_were(): void
    {
        $extra = [['extra_id' => 1, 'name' => 'Caballo', 'total' => 15.0]];
        $cart = $this->cart([$this->item($this->tour(), 'r1', ['extras' => $extra, 'extras_total' => 15, 'subtotal' => 285.0, 'travel_date' => now()->subDays(3)->toDateString()])]);
        $before = $cart->fresh();

        $this->edit($cart)->fillForm(['name' => 'Rosa María', 'phone' => '999888777'])->call('save')->assertHasNoFormErrors();

        $after = $cart->fresh();
        $this->assertSame('Rosa María', $after->name);
        $this->assertSame('999888777', $after->phone);
        $this->assertSame($before->items, $after->items);
        $this->assertEquals($before->total, $after->total);
        $this->assertEquals($before->last_activity_at, $after->last_activity_at);
        $this->assertSame('active', $after->status);
        $this->assertSame(0, Booking::count());
        Mail::assertNothingSent();
    }

    public function test_changing_people_and_date_recalculates_the_total_and_reaches_the_booking(): void
    {
        $cart = $this->cart([$this->item($this->tour())]);
        $date = now()->addDays(30)->toDateString();

        $page = $this->edit($cart);
        $r = $this->row($page);
        $page->set("$r.adults", 4)->set("$r.children", 0)->set("$r.travel_date", $date)->call('save')->assertHasNoFormErrors();

        $cart = $cart->fresh();
        $this->assertEquals(360, $cart->total, 'Mantiene el precio que vio el cliente (90 x 4).');
        $this->assertSame($date, $cart->items[0]['travel_date']);

        Livewire::withQueryParams(['cart' => $cart->id])->test(CreateBooking::class)
            ->assertFormSet(['adults' => 4, 'children' => 0, 'total_price' => '360.00'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame($date, Booking::first()->travel_date->toDateString());
        $this->assertSame('converted', $cart->fresh()->status);
    }

    public function test_changing_the_tour_uses_the_catalog_price_and_the_customer_link_gets_it(): void
    {
        $cart = $this->cart([$this->item($this->tour())]);
        $other = $this->tour(['price' => 50, 'title_es' => 'Otro tour']);

        $page = $this->edit($cart);
        $r = $this->row($page);
        $page->set("$r.tour_id", $other->id)->call('save')->assertHasNoFormErrors();

        $cart = $cart->fresh();
        $this->assertEquals(150, $cart->total);
        $this->assertSame('Otro tour', $cart->items[0]['title_snapshot']);
        $this->get($cart->recovery_url)->assertRedirect();
        $this->assertEquals(150, app(\App\Services\CartService::class)->total());
    }

    public function test_tours_can_be_added_and_removed_but_not_all_of_them(): void
    {
        $t = $this->tour();
        $cart = $this->cart([$this->item($t)]);
        $new = ['tour_id' => $this->tour(['price' => 40])->id, 'travel_date' => now()->addDays(9)->toDateString(), 'adults' => 1, 'children' => 0];

        $page = $this->edit($cart);
        $page->set('data.rows.nuevo', $new + ['key' => null, 'missing_tour' => null, 'departure_slot' => null])->call('save')->assertHasNoFormErrors();
        $this->assertCount(2, $cart->fresh()->items);
        $this->assertEquals(310, $cart->fresh()->total);

        $page = $this->edit($cart);
        $rows = $page->get('data.rows');
        array_shift($rows);
        $page->set('data.rows', $rows)->call('save')->assertHasNoFormErrors();
        $this->assertEquals(40, $cart->fresh()->total);

        $this->edit($cart)->set('data.rows', [])->call('save');
        $this->assertCount(1, $cart->fresh()->items);
    }

    public function test_a_tour_with_several_departures_requires_one_and_saves_it(): void
    {
        $t = $this->tour(['departure_times' => ['09:00', '14:30']]);
        $cart = $this->cart([$this->item($t)]);

        $page = $this->edit($cart);
        $r = $this->row($page);
        $page->set("$r.adults", 3)->call('save')->assertHasErrors();
        $page->set("$r.departure_slot", '14:30')->call('save')->assertHasNoErrors();

        $this->assertSame('14:30', $cart->fresh()->items[0]['departure_slot']);
    }

    public function test_invalid_changes_are_rejected_and_nothing_is_saved(): void
    {
        $t = $this->tour();
        $cart = $this->cart([$this->item($t), $this->item($t, 'r2', ['travel_date' => now()->addDays(5)->toDateString()])]);
        $before = $cart->fresh()->items;

        $page = $this->edit($cart);
        $page->set($this->row($page).'.travel_date', now()->subDays(5)->toDateString())->call('save')->assertNotified('No se guardó el carrito');

        $page = $this->edit($cart);
        $page->set($this->row($page).'.adults', 15)->set($this->row($page).'.children', 15)->call('save')->assertNotified('No se guardó el carrito');

        // Dos filas del mismo tour en la misma fecha y horario.
        $page = $this->edit($cart);
        $d = now()->addDays(40)->toDateString();
        $page->set($this->row($page, 0).'.travel_date', $d)->set($this->row($page, 1).'.travel_date', $d)->call('save')->assertNotified('No se guardó el carrito');

        $this->assertSame($before, $cart->fresh()->items);
    }

    public function test_a_cart_changed_meanwhile_is_not_overwritten(): void
    {
        $cart = $this->cart([$this->item($this->tour())]);
        $page = $this->edit($cart);
        $cart->fresh()->update(['phone' => '911111111']);

        $page->fillForm(['phone' => '922222222'])->call('save')->assertNotified('No se guardó el carrito');

        $this->assertSame('911111111', $cart->fresh()->phone);
    }

    public function test_tours_with_a_booking_are_kept_and_closed_carts_are_not_editable(): void
    {
        $t = $this->tour();
        $b = Booking::factory()->create(['tour_id' => $t->id]);
        $cart = $this->cart([$this->item($t), $this->item($t, 'r2', ['travel_date' => now()->addDays(5)->toDateString()])],
            ['booking_id' => $b->id, 'converted_rows' => ['r1' => $b->id]]);

        $page = $this->edit($cart);
        $this->assertCount(1, $page->get('data.rows'));
        $page->set($this->row($page).'.adults', 5)->call('save')->assertHasNoFormErrors();
        $cart = $cart->fresh();
        $this->assertSame('r1', $cart->items[0]['row_id']);
        $this->assertSame(2, $cart->items[0]['adults']);
        $this->assertSame(5, $cart->items[1]['adults']);
        $this->assertCount(1, $cart->pendingRows());

        $closed = $this->cart([$this->item($t)], ['status' => 'converted', 'converted_at' => now(), 'converted_via' => 'panel', 'booking_id' => $b->id, 'converted_rows' => ['r1' => $b->id]]);
        Livewire::test(ListAbandonedCarts::class)->assertTableActionHidden('edit', $closed)->assertTableActionVisible('edit', $cart);
        $this->get(AbandonedCartResource::getUrl('edit', ['record' => $closed]))->assertForbidden();
    }

    public function test_a_tour_that_left_the_catalog_can_stay(): void
    {
        $cart = $this->cart([$this->item($this->tour(), 'r1', ['tour_id' => 99999, 'title_snapshot' => 'Tour viejo'])]);

        $page = $this->edit($cart)->assertSee('Tour viejo');
        $page->set($this->row($page).'.adults', 1)->call('save')->assertHasNoFormErrors();

        $this->assertSame('Tour viejo', $cart->fresh()->items[0]['title_snapshot']);
        $this->assertEquals(180, $cart->fresh()->total);
    }

    public function test_a_new_email_relinks_the_customer_profile(): void
    {
        $old = Customer::create(['name' => 'Rosa', 'email' => 'rosa@example.com', 'password' => 'secret-123']);
        $cart = $this->cart([$this->item($this->tour())], ['customer_id' => $old->id]);

        $this->edit($cart)->fillForm(['email' => 'otra@example.com'])->call('save')->assertHasNoFormErrors();

        $this->assertNull($cart->fresh()->customer_id);
        $this->assertSame('otra@example.com', $cart->fresh()->email);
    }
}
