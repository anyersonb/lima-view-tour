<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Nombre de la zona de recojo (negrita que abre el primer párrafo de "Recojo y retorno"). Aditiva y nullable. */
    public function up(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            foreach (['es', 'en', 'pt'] as $l) {
                if (! Schema::hasColumn('tours', "pickup_zone_name_{$l}")) {
                    $table->string("pickup_zone_name_{$l}", 120)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        $present = array_values(array_filter(
            array_map(fn ($l) => "pickup_zone_name_{$l}", ['es', 'en', 'pt']),
            fn ($c) => Schema::hasColumn('tours', $c)
        ));
        if ($present !== []) {
            Schema::table('tours', fn (Blueprint $t) => $t->dropColumn($present));
        }
    }
};
