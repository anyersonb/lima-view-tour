<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\TourResource\Pages\EditTour;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Venta cruzada" en la edición del tour: el selector guarda los tours elegidos (ids reales) y
 * sus opciones van con el id del tour. Regresión 22-dic-2026: ordenar la relación por la
 * tabla intermedia hacía que Filament usara el id de esa tabla como valor de cada opción.
 */
class TourCrossSellFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_options_are_keyed_by_tour_id_and_selection_is_saved(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tours = Tour::factory()->count(4)->create(['is_published' => true, 'slug_en' => null, 'slug_pt' => null]);
        $other = Tour::factory()->create(['is_published' => true, 'slug_en' => null, 'slug_pt' => null]);
        // Ya existen recomendaciones de otro tour: sus filas intermedias tienen ids propios.
        $other->recommendedTours()->sync([$tours[0]->id, $tours[1]->id]);
        $tour = $tours[3];

        $component = Livewire::test(EditTour::class, ['record' => $tour->getKey()])
            ->fillForm(['recommendedTours' => [$tours[2]->id, $other->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing([$tours[2]->id, $other->id], $tour->fresh()->recommendedTours->pluck('id')->all());

        $select = $component->instance()->form->getComponent('data.recommendedTours', withHidden: true);
        $options = $select->getOptions();
        $this->assertSame($tours[2]->title_es, $options[$tours[2]->id] ?? null);
        $this->assertArrayNotHasKey($tour->id, $options, 'El tour no se recomienda a sí mismo.');
    }

    public function test_more_than_three_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'qa@webtilia.com']));
        $tours = Tour::factory()->count(5)->create(['is_published' => true, 'slug_en' => null, 'slug_pt' => null]);

        Livewire::test(EditTour::class, ['record' => $tours[0]->getKey()])
            ->fillForm(['recommendedTours' => $tours->slice(1)->pluck('id')->all()])
            ->call('save')
            ->assertHasFormErrors(['recommendedTours']);
    }
}
