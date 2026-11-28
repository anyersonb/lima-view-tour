<?php

namespace Tests\Feature;

use App\Filament\Resources\TourResource\Pages\EditTour;
use App\Models\Extra;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Migraciones de la ficha final (down() funcional y up() repetible) y pestaña "Ficha del tour" del admin.
 */
class ExtrasMigrationsAndTourFormTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    public function test_extras_tables_migration_is_reversible_and_repeatable(): void
    {
        $m = $this->migration('2026_11_28_200000_create_extras_tables.php');

        $m->down();
        $this->assertFalse(Schema::hasTable('extras'));
        $this->assertFalse(Schema::hasTable('extra_tour'));

        $m->up();
        $m->up(); // tolerante: no falla si ya existe
        $this->assertTrue(Schema::hasTable('extras'));
        $this->assertTrue(Schema::hasTable('extra_tour'));
    }

    public function test_tours_and_bookings_migrations_are_reversible_and_repeatable(): void
    {
        $tours = $this->migration('2026_11_28_200100_add_ficha_fields_to_tours_table.php');
        $bookings = $this->migration('2026_11_28_200200_add_extras_to_bookings_table.php');

        $tours->down();
        $bookings->down();
        $this->assertFalse(Schema::hasColumn('tours', 'difficulty_level'));
        $this->assertFalse(Schema::hasColumn('tours', 'pickup_zone_included_es'));
        $this->assertFalse(Schema::hasColumn('bookings', 'extras'));
        $this->assertFalse(Schema::hasColumn('bookings', 'extras_total'));
        // Sin las columnas nuevas la ficha y el carrito siguen funcionando (despliegue de código antes que la migración).
        $tour = Tour::factory()->create(['is_published' => true]);
        $this->assertNull(\App\Support\TourFichaData::build($tour, 'es')['difficulty']);
        app(\App\Services\CartService::class)->add($tour, 1, 0, now()->addDays(10)->format('Y-m-d'));
        $this->assertCount(1, app(\App\Services\CartService::class)->items());

        $tours->up();
        $tours->up();
        $bookings->up();
        $bookings->up();
        $this->assertTrue(Schema::hasColumn('tours', 'difficulty_level'));
        $this->assertTrue(Schema::hasColumn('tours', 'pickup_maps_url'));
        $this->assertTrue(Schema::hasColumn('tours', 'quick_access_pt'));
        $this->assertTrue(Schema::hasColumn('bookings', 'extras'));
    }

    public function test_admin_saves_the_ficha_fields_itinerary_types_and_extras_of_a_tour(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tour = Tour::factory()->create(['is_published' => true, 'slug_en' => null, 'slug_pt' => null]);
        $extra = Extra::create(['name_es' => 'Almuerzo', 'price' => 15, 'unit' => 'per_person', 'is_active' => true]);

        Livewire::test(EditTour::class, ['record' => $tour->getKey()])
            ->fillForm([
                'difficulty_level' => 'medium',
                'difficulty_text_es' => 'Caminata moderada.',
                'pickup_zone_included_es' => 'Miraflores y San Isidro.',
                'pickup_maps_url' => 'https://maps.google.com/?q=el+beso',
                'quick_access_es' => [['label' => 'Recojo en hotel', 'detail' => 'Ver cobertura', 'target' => 'recojo']],
                'itinerary_es' => [['title' => 'Parque del Amor', 'description' => 'Primera parada', 'type' => 'photo', 'detail' => 'Texto largo']],
                'extras' => [$extra->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $tour->refresh();
        $this->assertSame('medium', $tour->difficulty_level);
        $this->assertSame('Miraflores y San Isidro.', $tour->pickup_zone_included_es);
        $this->assertSame('recojo', $tour->quick_access_es[0]['target']);
        $this->assertSame('photo', $tour->itinerary_es[0]['type']);
        $this->assertSame('Texto largo', $tour->itinerary_es[0]['detail']);
        $this->assertSame([$extra->id], $tour->extras()->pluck('extras.id')->all());
    }

    public function test_admin_rejects_a_non_url_maps_link(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tour = Tour::factory()->create(['is_published' => true, 'slug_en' => null, 'slug_pt' => null]);

        Livewire::test(EditTour::class, ['record' => $tour->getKey()])
            ->fillForm(['pickup_maps_url' => 'no es una url'])
            ->call('save')
            ->assertHasFormErrors(['pickup_maps_url']);
    }
}
