<?php

namespace Database\Seeders;

use App\Models\Extra;
use App\Models\Tour;
use Illuminate\Database\Seeder;

/**
 * Extras de EJEMPLO para ver la ficha en LOCAL (precios de la maqueta, no reales).
 * Se niega a correr fuera de local/testing y NO está en DatabaseSeeder: en producción
 * los extras se crean a mano desde el panel (Catálogo → Extras).
 *
 *   php artisan db:seed --class=LocalExtrasSeeder
 */
class LocalExtrasSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            $this->command?->error('LocalExtrasSeeder solo corre en local/testing (los precios son de ejemplo).');

            return;
        }

        $defs = [
            [
                'name_es' => 'Traslado al aeropuerto', 'name_en' => 'Airport transfer', 'name_pt' => 'Traslado ao aeroporto',
                'description_es' => 'Traslado directo entre tu hotel y el aeropuerto, en cualquiera de los dos sentidos.',
                'description_en' => 'Direct transfer between your hotel and the airport, in either direction.',
                'description_pt' => 'Traslado direto entre seu hotel e o aeroporto, em qualquer sentido.',
                'tag_es' => 'Servicio privado', 'tag_en' => 'Private service', 'tag_pt' => 'Serviço privado',
                'price' => 40, 'unit' => Extra::UNIT_VEHICLE, 'requires_transfer_details' => true, 'order' => 1,
            ],
            [
                'name_es' => 'Almuerzo peruano', 'name_en' => 'Peruvian lunch', 'name_pt' => 'Almoço peruano',
                'description_es' => 'Completa tu día en Lima con un almuerzo de cocina peruana.',
                'tag_es' => 'Cocina local', 'tag_en' => 'Local cuisine', 'tag_pt' => 'Cozinha local',
                'price' => 15, 'unit' => Extra::UNIT_PERSON, 'requires_transfer_details' => false, 'order' => 2,
            ],
            [
                'name_es' => 'Taller de pisco sour', 'name_en' => 'Pisco sour workshop', 'name_pt' => 'Oficina de pisco sour',
                'description_es' => 'Mezcla, agita y prueba el pisco sour que tú mismo preparas.',
                'tag_es' => 'Prepara tu cóctel', 'tag_en' => 'Make your cocktail', 'tag_pt' => 'Prepare seu coquetel',
                'price' => 12, 'unit' => Extra::UNIT_ADULT, 'requires_transfer_details' => false, 'order' => 3,
            ],
        ];

        $tourIds = Tour::query()->where('is_published', true)->pluck('id')->all();

        foreach ($defs as $def) {
            $extra = Extra::updateOrCreate(['name_es' => $def['name_es']], $def + ['is_active' => true]);
            $extra->tours()->syncWithoutDetaching($tourIds);
        }
    }
}
