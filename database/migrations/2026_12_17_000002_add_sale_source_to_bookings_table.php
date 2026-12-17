<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Origen de la venta (17-dic-2026): de dónde llegó el cliente. Ver App\Support\SaleSource.
     *
     * SOLO aditiva y nullable. NO se rellena nada hacia atrás: las reservas antiguas quedan en NULL
     * ("Sin registrar"); no se inventa su origen.
     */
    public function up(): void
    {
        if (Schema::hasColumn('bookings', 'sale_source')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('sale_source', 20)->nullable()->index('bookings_sale_source_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('bookings', 'sale_source')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex('bookings_sale_source_index');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('sale_source');
        });
    }
};
