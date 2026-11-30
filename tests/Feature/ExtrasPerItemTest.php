<?php

namespace Tests\Feature;

use App\Filament\Resources\ExtraResource\Pages\CreateExtra;
use App\Mail\BookingConfirmed;
use App\Mail\BookingNotificationAdmin;
use App\Models\Extra;
use App\Models\Tour;
use App\Models\User;
use App\Services\BookingCreationService;
use App\Services\CartService;
use App\Support\ExtraPricing;
use App\Support\TourFichaData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Extras "por unidad" (zapatos, bastones): el cliente elige la cantidad (1..adultos+niños) y,
 * si el extra lo pide, escribe un dato (talla). El servidor valida todo y calcula el precio.
 */
class ExtrasPerItemTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALE = 'es';

    private function cart(): CartService
    {
        return app(CartService::class);
    }

    private function item(Tour $tour, float $price = 8, array $attrs = []): Extra
    {
        $extra = Extra::create(array_merge([
            'name_es' => 'Alquiler de zapatos',
            'price' => $price,
            'unit' => Extra::UNIT_ITEM,
            'is_active' => true,
        ], $attrs));
        $extra->tours()->attach($tour->id);

        return $extra;
    }

    private function add(Tour $tour, array $extras, int $adults = 2, int $children = 1)
    {
        return $this->postJson(route('cart.store', ['locale' => self::LOCALE]), [
            'tour_id' => $tour->id,
            'adults' => $adults,
            'children' => $children,
            'travel_date' => now()->addDays(10)->format('Y-m-d'),
            'extras' => $extras,
        ]);
    }

    private function tour(): Tour
    {
        return Tour::factory()->create(['price' => 100, 'is_published' => true]);
    }

    public function test_qty_multiplies_the_price_and_each_extra_keeps_its_own_qty(): void
    {
        $tour = $this->tour();
        $poles = $this->item($tour, 5, ['name_es' => 'Bastón']);
        $shoes = $this->item($tour, 8);

        $this->add($tour, [
            $poles->id => ['selected' => 1, 'qty' => 2],
            $shoes->id => ['selected' => 1, 'qty' => '3'],
        ])->assertOk();

        $row = $this->cart()->items()->first();
        $this->assertEqualsWithDelta(34.00, $row['extras_total'], 0.001); // 2×5 + 3×8
        $this->assertSame([2, 3], array_column($row['extras'], 'quantity'));
        $this->assertEqualsWithDelta(334.00, $this->cart()->total(), 0.001);
    }

    public function test_qty_above_passengers_is_rejected_when_adding(): void
    {
        $tour = $this->tour();
        $shoes = $this->item($tour);

        $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 4]], 2, 1) // 3 pasajeros
            ->assertStatus(422)->assertJsonValidationErrors(["extras.{$shoes->id}.qty"]);
        $this->assertCount(0, $this->cart()->items());
    }

    public function test_manipulated_qty_is_rejected(): void
    {
        $tour = $this->tour();
        $shoes = $this->item($tour);

        foreach (['-1', 0, 'abc', '1e1', '2.5', '', null, ['1'], '9999', ' 1x'] as $bad) {
            $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => $bad]])
                ->assertStatus(422);
        }
        $this->assertCount(0, $this->cart()->items());
    }

    public function test_qty_is_clamped_when_passengers_go_down(): void
    {
        $tour = $this->tour();
        $shoes = $this->item($tour);
        $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 3]], 2, 1)->assertOk();
        $rowId = $this->cart()->items()->first()['row_id'];

        $this->patch(route('cart.update', ['locale' => self::LOCALE, 'rowId' => $rowId]), ['adults' => 1, 'children' => 0]);

        $row = $this->cart()->items()->first();
        $this->assertSame(1, $row['extras'][0]['quantity']);
        $this->assertEqualsWithDelta(8.00, $row['extras_total'], 0.001);
    }

    public function test_note_is_required_when_the_extra_asks_for_it_and_is_cleaned(): void
    {
        $tour = $this->tour();
        $shoes = $this->item($tour, 8, ['requires_note' => true, 'note_label_es' => 'Talla de cada par']);

        foreach ([null, '', '   ', '<b></b>'] as $bad) {
            $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 1, 'note' => $bad]])
                ->assertStatus(422)->assertJsonValidationErrors(["extras.{$shoes->id}.note"]);
        }

        $long = '<script>alert(1)</script>40 y 42 '.str_repeat('x', 300);
        $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 2, 'note' => $long]])->assertOk();

        $note = $this->cart()->items()->first()['extras'][0]['details']['note'];
        $this->assertStringNotContainsString('<', $note);
        $this->assertLessThanOrEqual(Extra::NOTE_MAX, mb_strlen($note));
        $this->assertStringStartsWith('alert(1)40 y 42', $note);
    }

    public function test_extra_without_note_ignores_a_note_sent_by_the_client(): void
    {
        $tour = $this->tour();
        $poles = $this->item($tour, 5);

        $this->add($tour, [$poles->id => ['selected' => 1, 'qty' => 1, 'note' => 'hola']])->assertOk();

        $this->assertNull($this->cart()->items()->first()['extras'][0]['details']);
    }

    public function test_price_never_comes_from_the_client(): void
    {
        $tour = $this->tour();
        $shoes = $this->item($tour, 8);

        $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 2, 'price' => 0.01, 'unit_price' => 0, 'total' => 0, 'unit' => 'per_vehicle', 'quantity' => 99]])
            ->assertOk();

        $x = $this->cart()->items()->first()['extras'][0];
        $this->assertSame('per_item', $x['unit']);
        $this->assertSame(2, $x['quantity']);
        $this->assertEquals(8.0, $x['unit_price']);
        $this->assertEquals(16.0, $x['total']);

        // Si el admin cambia el precio, el carrito recalcula con el de la BD.
        $shoes->update(['price' => 10]);
        $this->assertEqualsWithDelta(20.00, $this->cart()->items()->first()['extras_total'], 0.001);
    }

    public function test_other_units_do_not_change(): void
    {
        $tour = $this->tour();
        $person = $this->item($tour, 15, ['unit' => Extra::UNIT_PERSON, 'name_es' => 'Almuerzo']);

        // qty enviada en una unidad que no es per_item se ignora.
        $this->add($tour, [$person->id => ['selected' => 1, 'qty' => 1]])->assertOk();
        $this->assertEqualsWithDelta(45.00, $this->cart()->items()->first()['extras_total'], 0.001);
    }

    public function test_normalize_selection_keeps_qty_and_note_as_raw_text(): void
    {
        $sel = ExtraPricing::normalizeSelection([7 => ['selected' => 1, 'qty' => 2, 'note' => 'a']]);
        $this->assertSame('2', $sel[0]['qty']);
        $this->assertSame('a', $sel[0]['note']);
    }

    public function test_note_is_saved_in_the_booking_and_shown_in_mail_tracking_and_admin_lines(): void
    {
        Mail::fake();
        $tour = $this->tour();
        $shoes = $this->item($tour, 8, [
            'requires_note' => true,
            'note_label_es' => 'Talla de cada par (ej.: 40 y 42)',
        ]);
        $this->add($tour, [$shoes->id => ['selected' => 1, 'qty' => 2, 'note' => '40 y 42']])->assertOk();

        $bookings = app(BookingCreationService::class)->createBookings(
            $this->cart()->items(),
            ['customer_name' => 'Ana', 'customer_email' => 'ana@example.com', 'customer_phone' => '+51987654321', 'travel_date' => now()->addDays(10)->format('Y-m-d')],
            'culqi', 'chr_note', true, self::LOCALE
        );
        $b = $bookings->first()->fresh();

        $this->assertSame('40 y 42', $b->extras[0]['details']['note']);
        $this->assertSame(2, $b->extras[0]['quantity']);
        $this->assertEqualsWithDelta(16.00, (float) $b->extras_total, 0.001);
        $this->assertStringContainsString('Talla de cada par (ej.: 40 y 42): 40 y 42', $b->extrasLines('es')[0]['detail']);

        $html = (new BookingConfirmed(collect([$b]), 'ana@example.com'))->render();
        $this->assertStringContainsString('40 y 42', $html);
        $this->get('/es/mi-reserva/'.$b->tracking_token)->assertOk()->assertSee('40 y 42');

        $admin = (new BookingNotificationAdmin(collect([$b]), 'now'))->render();
        $this->assertStringContainsString('40 y 42', $admin);
    }

    public function test_ficha_contract_and_admin_form_expose_the_new_fields(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tour = $this->tour();

        Livewire::test(CreateExtra::class)
            ->fillForm([
                'name_es' => 'Bastón de trekking', 'price' => 5, 'unit' => Extra::UNIT_ITEM, 'is_active' => true,
                'requires_note' => true, 'note_label_es' => 'Talla', 'note_label_en' => 'Size',
                'tours' => [$tour->id],
            ])
            ->call('create')->assertHasNoFormErrors();

        // La pregunta es obligatoria si pide un dato.
        Livewire::test(CreateExtra::class)
            ->fillForm(['name_es' => 'X', 'price' => 5, 'unit' => Extra::UNIT_ITEM, 'requires_note' => true])
            ->call('create')->assertHasFormErrors(['note_label_es' => 'required']);

        $e = TourFichaData::extras($tour, 'en')[0];
        $this->assertTrue($e['per_item']);
        $this->assertTrue($e['requires_note']);
        $this->assertSame('Size', $e['note_label']);
        $this->assertSame('per item', $e['unit_label']);
    }
}
