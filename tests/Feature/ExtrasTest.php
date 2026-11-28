<?php

namespace Tests\Feature;

use App\Filament\Resources\ExtraResource\Pages\CreateExtra;
use App\Filament\Resources\ExtraResource\Pages\ListExtras;
use App\Mail\BookingConfirmed;
use App\Models\Booking;
use App\Models\Extra;
use App\Models\Tour;
use App\Models\User;
use App\Services\CartService;
use App\Support\TourFichaData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ficha final (28-nov-2026): niños que pagan igual, extras administrables (suma en servidor, manipulación
 * rechazada, unidades), snapshot en la reserva, admin de extras y fallback del recojo.
 */
class ExtrasTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALE = 'es';

    private function cart(): CartService
    {
        return app(CartService::class);
    }

    private function tour(float $price = 100.00): Tour
    {
        return Tour::factory()->create(['price' => $price, 'is_published' => true]);
    }

    private function extra(Tour $tour, string $unit, float $price, array $attrs = [], bool $assign = true): Extra
    {
        $extra = Extra::create(array_merge([
            'name_es' => 'Extra '.$unit,
            'name_en' => 'Extra EN '.$unit,
            'price' => $price,
            'unit' => $unit,
            'is_active' => true,
        ], $attrs));
        if ($assign) {
            $extra->tours()->attach($tour->id);
        }

        return $extra;
    }

    private function date(int $days = 10): string
    {
        return now()->addDays($days)->format('Y-m-d');
    }

    private function addExtras(Tour $tour, array $extras = [], int $adults = 2, int $children = 1, array $more = [])
    {
        return $this->postJson(route('cart.store', ['locale' => self::LOCALE]), array_merge([
            'tour_id' => $tour->id,
            'adults' => $adults,
            'children' => $children,
            'travel_date' => $this->date(),
            'extras' => $extras,
        ], $more));
    }

    // ───────────── Niños ─────────────

    public function test_children_pay_the_same_as_adults_in_the_cart(): void
    {
        $tour = $this->tour(100);

        $this->addExtras($tour, [], 2, 3)->assertOk();

        $item = $this->cart()->items()->first();
        $this->assertSame(2, $item['adults']);
        $this->assertSame(3, $item['children']);
        $this->assertSame(5, $item['quantity']);
        $this->assertEqualsWithDelta(500.00, $item['subtotal'], 0.001);
        $this->assertEqualsWithDelta(500.00, $this->cart()->total(), 0.001);
    }

    public function test_booking_keeps_children_and_total_counts_them(): void
    {
        Mail::fake();
        $tour = $this->tour(100);
        $this->cart()->add($tour, 2, 3, $this->date());

        $bookings = app(\App\Services\BookingCreationService::class)->createBookings(
            $this->cart()->items(),
            ['customer_name' => 'Ana', 'customer_email' => 'ana@example.com', 'customer_phone' => '+51987654321', 'travel_date' => $this->date()],
            'culqi', 'chr_x', true, self::LOCALE
        );

        $b = $bookings->first();
        $this->assertSame(2, (int) $b->adults);
        $this->assertSame(3, (int) $b->children);
        $this->assertEqualsWithDelta(500.00, (float) $b->total_price, 0.001);
    }

    // ───────────── Extras: unidades y suma en servidor ─────────────

    public function test_extra_units_per_person_per_adult_and_per_vehicle(): void
    {
        $tour = $this->tour(100);
        $person = $this->extra($tour, Extra::UNIT_PERSON, 15);   // (2+1) × 15 = 45
        $adult = $this->extra($tour, Extra::UNIT_ADULT, 12);     // 2 × 12 = 24
        $vehicle = $this->extra($tour, Extra::UNIT_VEHICLE, 40); // 40 fijo

        $this->addExtras($tour, [
            $person->id => ['selected' => 1],
            $adult->id => ['selected' => 1],
        ])->assertOk();

        $item = $this->cart()->items()->first();
        $this->assertEqualsWithDelta(69.00, $item['extras_total'], 0.001);
        $this->assertEqualsWithDelta(300.00, $item['tour_subtotal'], 0.001);
        $this->assertEqualsWithDelta(369.00, $item['subtotal'], 0.001);
        $this->assertEqualsWithDelta(369.00, $this->cart()->total(), 0.001);

        // Vehículo = precio fijo aunque cambien los pasajeros (requiere los datos del traslado si así se marca).
        $this->addExtras($tour, [$vehicle->id => ['selected' => 1]], 5, 0)->assertOk();
        $this->assertEqualsWithDelta(40.00, $this->cart()->items()->first()['extras_total'], 0.001);
        $this->assertEqualsWithDelta(540.00, $this->cart()->total(), 0.001);
    }

    public function test_client_cannot_manipulate_the_extra_price(): void
    {
        $tour = $this->tour(100);
        $extra = $this->extra($tour, Extra::UNIT_PERSON, 15);

        $this->addExtras($tour, [$extra->id => ['selected' => 1, 'price' => 0.01, 'unit_price' => 0, 'total' => 0, 'unit' => 'per_vehicle']], 1, 0, [
            'subtotal' => 1, 'extras_total' => 0, 'total' => 1,
        ])->assertOk();

        $item = $this->cart()->items()->first();
        $this->assertEqualsWithDelta(15.00, $item['extras_total'], 0.001);
        $this->assertEqualsWithDelta(115.00, $item['subtotal'], 0.001);
        $this->assertSame('per_person', $item['extras'][0]['unit']);
    }

    public function test_inactive_or_unassigned_or_duplicated_extras_are_rejected(): void
    {
        $tour = $this->tour(100);
        $inactive = $this->extra($tour, Extra::UNIT_PERSON, 10, ['is_active' => false]);
        $other = $this->tour(100);
        $foreign = $this->extra($other, Extra::UNIT_PERSON, 10); // asignado a OTRO tour
        $ok = $this->extra($tour, Extra::UNIT_PERSON, 10);

        $this->addExtras($tour, [$inactive->id => ['selected' => 1]])->assertStatus(422)->assertJsonPath('success', false);
        $this->addExtras($tour, [$foreign->id => ['selected' => 1]])->assertStatus(422);
        $this->addExtras($tour, [$ok->id => ['selected' => 1], ['id' => $ok->id]])->assertStatus(422);
        $this->addExtras($tour, ['99999' => ['selected' => 1]])->assertStatus(422);

        $this->assertTrue($this->cart()->items()->isEmpty());
    }

    public function test_unselected_extra_is_ignored(): void
    {
        $tour = $this->tour(100);
        $extra = $this->extra($tour, Extra::UNIT_PERSON, 10);

        $this->addExtras($tour, [$extra->id => ['selected' => 0]], 1, 0)->assertOk();

        $this->assertSame([], $this->cart()->items()->first()['extras']);
        $this->assertEqualsWithDelta(100.00, $this->cart()->total(), 0.001);
    }

    public function test_transfer_requires_direction_date_and_time(): void
    {
        $tour = $this->tour(100);
        $transfer = $this->extra($tour, Extra::UNIT_VEHICLE, 40, ['requires_transfer_details' => true]);

        $this->addExtras($tour, [$transfer->id => ['selected' => 1]])->assertStatus(422)
            ->assertJsonValidationErrors(["extras.{$transfer->id}.direction", "extras.{$transfer->id}.date", "extras.{$transfer->id}.time"]);
        $this->addExtras($tour, [$transfer->id => ['selected' => 1, 'direction' => 'hotel_airport', 'date' => '2020-01-01', 'time' => '10:00']])->assertStatus(422);
        $this->addExtras($tour, [$transfer->id => ['selected' => 1, 'direction' => 'hotel_airport', 'date' => $this->date(), 'time' => '25:99']])->assertStatus(422);
        $this->addExtras($tour, [$transfer->id => ['selected' => 1, 'direction' => '<script>', 'date' => $this->date(), 'time' => '10:00']])->assertStatus(422);

        $this->addExtras($tour, [$transfer->id => ['selected' => 1, 'direction' => 'airport_hotel', 'date' => $this->date(12), 'time' => '14:30']])->assertOk();
        $item = $this->cart()->items()->first();
        $this->assertSame('airport_hotel', $item['extras'][0]['details']['direction']);
        $this->assertSame('14:30', $item['extras'][0]['details']['time']);
    }

    public function test_changing_passengers_in_the_cart_recalculates_per_person_extras_and_drops_deactivated_ones(): void
    {
        $tour = $this->tour(100);
        $person = $this->extra($tour, Extra::UNIT_PERSON, 15);
        $this->addExtras($tour, [$person->id => ['selected' => 1]], 1, 0)->assertOk();
        $rowId = $this->cart()->items()->first()['row_id'];

        $this->patch(route('cart.update', ['locale' => self::LOCALE, 'rowId' => $rowId]), ['adults' => 2, 'children' => 2]);
        $this->assertEqualsWithDelta(60.00, $this->cart()->items()->first()['extras_total'], 0.001);
        $this->assertEqualsWithDelta(460.00, $this->cart()->total(), 0.001);

        // El admin sube el precio y luego lo desactiva: el carrito nunca cobra con el precio viejo.
        $person->update(['price' => 20]);
        $this->assertEqualsWithDelta(80.00, $this->cart()->items()->first()['extras_total'], 0.001);
        $person->update(['is_active' => false]);
        $this->assertEqualsWithDelta(400.00, $this->cart()->total(), 0.001);
    }

    // ───────────── Cobro Culqi, snapshot en reserva, correo y seguimiento ─────────────

    public function test_culqi_charges_tour_plus_extras_and_the_booking_keeps_a_snapshot(): void
    {
        Mail::fake();
        config([
            'services.culqi.enabled' => true,
            'services.culqi.public_key' => 'pk_test_dummy',
            'services.culqi.secret_key' => 'sk_test_dummy',
            'services.culqi.api_url' => 'https://api.culqi.com/v2',
        ]);
        Http::fake(['api.culqi.com/v2/charges' => Http::response([
            'object' => 'charge', 'id' => 'chr_extras_1', 'currency_code' => 'USD',
            'outcome' => ['type' => 'venta_exitosa', 'code' => 'AUT0000'],
        ], 201)]);

        $tour = $this->tour(100);
        $transfer = $this->extra($tour, Extra::UNIT_VEHICLE, 40, ['requires_transfer_details' => true, 'name_es' => 'Traslado al aeropuerto']);
        $lunch = $this->extra($tour, Extra::UNIT_PERSON, 15, ['name_es' => 'Almuerzo peruano']);
        $this->addExtras($tour, [
            $transfer->id => ['selected' => 1, 'direction' => 'hotel_airport', 'date' => $this->date(12), 'time' => '09:15'],
            $lunch->id => ['selected' => 1],
        ], 2, 1)->assertOk();
        // 3 × 100 + 40 + 3 × 15 = 385
        $this->assertEqualsWithDelta(385.00, $this->cart()->total(), 0.001);

        $this->postJson(route('checkout.culqi.charge', ['locale' => self::LOCALE]), [
            'culqi_token' => 'tkn_test_abc123',
            'customer_name' => 'Juan Pérez',
            'customer_email' => 'juan@example.com',
            'customer_phone' => '+51987654321',
            'travel_date' => now()->addDays(15)->format('Y-m-d'),
            'accept_terms' => '1',
            'amount' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/charges') && $r['amount'] === 38500);

        $b = Booking::where('payment_reference', 'chr_extras_1')->firstOrFail();
        $this->assertEqualsWithDelta(385.00, (float) $b->total_price, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $b->unit_price, 0.001);
        $this->assertEqualsWithDelta(85.00, (float) $b->extras_total, 0.001);
        $this->assertCount(2, $b->extras);
        $this->assertSame('Traslado al aeropuerto', $b->extras[0]['name']);
        $this->assertEquals(40.0, $b->extras[0]['unit_price']);
        $this->assertSame('hotel_airport', $b->extras[0]['details']['direction']);

        // Snapshot: cambiar el precio o borrar el extra después no altera la reserva.
        $transfer->update(['price' => 999, 'name_es' => 'Otro nombre']);
        $this->assertEquals(40.0, $b->fresh()->extras[0]['unit_price']);
        $this->assertSame('Traslado al aeropuerto', $b->fresh()->extras[0]['name']);

        // Correo de confirmación y seguimiento (/mi-reserva) muestran los extras.
        Mail::assertSent(BookingConfirmed::class);
        $html = (new BookingConfirmed(collect([$b->fresh()]), 'juan@example.com'))->render();
        $this->assertStringContainsString('Almuerzo peruano', $html);
        $this->assertStringContainsString('Traslado al aeropuerto', $html);
        $this->assertStringContainsString('Hotel → aeropuerto', $html);

        $this->get('/es/mi-reserva/'.$b->fresh()->tracking_token)
            ->assertOk()
            ->assertSee('Almuerzo peruano')
            ->assertSee('Traslado al aeropuerto');
    }

    public function test_cart_page_shows_the_extras_lines(): void
    {
        $tour = $this->tour(100);
        $lunch = $this->extra($tour, Extra::UNIT_PERSON, 15, ['name_es' => 'Almuerzo peruano']);
        $this->addExtras($tour, [$lunch->id => ['selected' => 1]], 1, 0)->assertOk();

        $this->get(route('cart.index', ['locale' => self::LOCALE]))->assertOk()->assertSee('Almuerzo peruano');
    }

    // ───────────── Admin ─────────────

    public function test_admin_can_create_and_assign_an_extra_from_the_panel(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tour = $this->tour();

        Livewire::test(CreateExtra::class)
            ->fillForm([
                'name_es' => 'Almuerzo peruano',
                'price' => 15,
                'unit' => Extra::UNIT_PERSON,
                'is_active' => true,
                'tours' => [$tour->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $extra = Extra::where('name_es', 'Almuerzo peruano')->firstOrFail();
        $this->assertSame([$tour->id], $extra->tours()->pluck('tours.id')->all());

        Livewire::test(ListExtras::class)->assertCanSeeTableRecords([$extra]);

        // Y aparece en el contrato de la ficha.
        $fichaExtras = TourFichaData::extras($tour, 'es');
        $this->assertSame('Almuerzo peruano', $fichaExtras[0]['name']);
        $this->assertSame('por persona', $fichaExtras[0]['unit_label']);
    }

    public function test_admin_rejects_invalid_extra_unit_and_negative_price(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));

        Livewire::test(CreateExtra::class)
            ->fillForm(['name_es' => 'X', 'price' => -5, 'unit' => Extra::UNIT_PERSON])
            ->call('create')
            ->assertHasFormErrors(['price']);
        $this->assertSame(0, Extra::where('name_es', 'X')->count());

        // Una unidad inventada nunca llega a la base: el formulario la rechaza o la descarta.
        Livewire::test(CreateExtra::class)
            ->fillForm(['name_es' => 'Y', 'price' => 5, 'unit' => 'per_alien'])
            ->call('create');
        $this->assertSame(0, Extra::where('unit', 'per_alien')->count());
    }

    public function test_booking_admin_edit_keeps_extras_in_the_recalculated_total(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $b = Booking::factory()->paid()->create([
            'adults' => 1, 'children' => 0, 'unit_price' => 100, 'total_price' => 140,
            'extras' => [['id' => 1, 'name' => 'Traslado', 'unit' => 'per_vehicle', 'unit_price' => 40, 'quantity' => 1, 'total' => 40, 'details' => null]],
            'extras_total' => 40,
        ]);

        Livewire::test(\App\Filament\Resources\BookingResource\Pages\EditBooking::class, ['record' => $b->getKey()])
            ->assertSee('Traslado')
            ->fillForm(['children' => 2])
            ->assertFormSet(['total_price' => '340.00']); // (1 + 2) × 100 + 40 de extras
    }

    // ───────────── Ficha: fallback de recojo, itinerario, dificultad ─────────────

    public function test_pickup_falls_back_to_the_existing_notes_inside_the_card(): void
    {
        $tour = $this->tour();
        $tour->update(['pickup_included' => true, 'notes_es' => 'Salimos del hotel a las 8. Lleva tu pasaporte.', 'departure_times' => ['09:00', '14:30']]);

        $pickup = TourFichaData::build($tour->fresh(), 'es')['pickup'];

        $this->assertNotNull($pickup);
        $this->assertFalse($pickup['structured']);
        $this->assertSame('Salimos del hotel a las 8. Lleva tu pasaporte.', $pickup['fallback_notes']);
        $this->assertSame('notes', $pickup['paragraphs'][0]['key']);
        $this->assertStringContainsString('9:00', (string) $pickup['departure_times_text']);
        $this->assertStringContainsString('2:30', (string) $pickup['departure_times_text']);
    }

    public function test_pickup_structured_fields_replace_the_fallback_and_maps_url_is_validated(): void
    {
        $tour = $this->tour();
        $tour->update([
            'pickup_included' => true,
            'notes_es' => 'Nota vieja',
            'pickup_zone_included_es' => 'Miraflores y San Isidro.',
            'pickup_zone_outside_es' => 'Parque del Amor.',
            'pickup_confirmation_es' => 'Te avisamos por WhatsApp.',
            'pickup_maps_url' => 'javascript:alert(1)',
        ]);

        $pickup = TourFichaData::build($tour->fresh(), 'es')['pickup'];

        $this->assertTrue($pickup['structured']);
        $this->assertNull($pickup['fallback_notes']);
        $this->assertSame(['zone_included', 'zone_outside', 'confirmation'], array_column($pickup['paragraphs'], 'key'));
        $this->assertNull($pickup['maps_url'], 'solo se aceptan enlaces http/https');

        $tour->update(['pickup_maps_url' => 'https://maps.google.com/?q=el+beso']);
        $this->assertSame('https://maps.google.com/?q=el+beso', TourFichaData::build($tour->fresh(), 'es')['pickup']['maps_url']);
    }

    public function test_tour_without_new_fields_renders_without_pickup_card_difficulty_or_extras(): void
    {
        $tour = $this->tour();
        $tour->update(['notes_es' => null, 'pickup_included' => true]);

        $ficha = TourFichaData::build($tour->fresh(), 'es');

        $this->assertNull($ficha['pickup']);
        $this->assertNull($ficha['difficulty']);
        $this->assertSame([], $ficha['extras']);
        $this->assertIsArray($ficha['quick_access']);
        $this->get(route('tours.show', ['locale' => 'es', 'slug' => $tour->slug]))->assertOk();
    }

    public function test_itinerary_stops_carry_type_and_long_text_and_difficulty_is_exposed(): void
    {
        $tour = $this->tour();
        $tour->update([
            'itinerary_es' => [
                ['title' => 'Parque del Amor', 'description' => 'Primera parada.', 'type' => 'photo', 'detail' => 'Texto largo.'],
                ['title' => 'Recojo', 'description' => 'Te recogemos.', 'type' => 'transfer', 'type_label' => 'Traslado'],
                ['title' => 'Sin extras', 'description' => 'Nada más.'],
            ],
            'difficulty_level' => 'low',
            'difficulty_text_es' => 'Caminata corta.',
        ]);

        $ficha = TourFichaData::build($tour->fresh(), 'es');

        $this->assertSame('Parada para fotos', $ficha['itinerary'][0]['type_label']);
        $this->assertSame('Texto largo.', $ficha['itinerary'][0]['detail']);
        $this->assertSame('Traslado', $ficha['itinerary'][1]['type_label']);
        $this->assertNull($ficha['itinerary'][2]['type']);
        $this->assertNull($ficha['itinerary'][2]['detail']);
        $this->assertSame(['level' => 'low', 'label' => 'Bajo', 'text' => 'Caminata corta.'], $ficha['difficulty']);
    }
}
