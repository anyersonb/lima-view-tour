<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Columnas nuevas de la ficha final (28-nov-2026). Todas nullable y aditivas. */
    private function columns(): array
    {
        $cols = [
            'quick_access_es' => 'json', 'quick_access_en' => 'json', 'quick_access_pt' => 'json',
            'difficulty_level' => 'string',
            'difficulty_text_es' => 'text', 'difficulty_text_en' => 'text', 'difficulty_text_pt' => 'text',
            'pickup_maps_url' => 'string',
        ];
        foreach (['es', 'en', 'pt'] as $l) {
            $cols["pickup_zone_included_{$l}"] = 'text';
            $cols["pickup_zone_outside_{$l}"] = 'text';
            $cols["pickup_confirmation_{$l}"] = 'text';
            $cols["pickup_maps_label_{$l}"] = 'string';
        }

        return $cols;
    }

    public function up(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            foreach ($this->columns() as $name => $type) {
                if (Schema::hasColumn('tours', $name)) {
                    continue;
                }
                match ($type) {
                    'json' => $table->json($name)->nullable(),
                    'text' => $table->text($name)->nullable(),
                    default => $table->string($name, $name === 'difficulty_level' ? 20 : 500)->nullable(),
                };
            }
        });
    }

    public function down(): void
    {
        $present = array_values(array_filter(array_keys($this->columns()), fn ($c) => Schema::hasColumn('tours', $c)));
        if ($present !== []) {
            Schema::table('tours', function (Blueprint $table) use ($present) {
                $table->dropColumn($present);
            });
        }
    }
};
