<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Carrito abandonado -> reserva hecha por el equipo (17-dic-2026).
     *
     * SOLO aditiva y nullable: ninguna columna existente cambia.
     *   booking_id      reserva que cerró el carrito (la primera, si se convirtió por partes)
     *   converted_rows  { "<row_id del tour>": <id de la reserva> }: qué tours del carrito ya tienen reserva
     *   converted_via   panel (se convirtió desde el panel) | manual_sale (marcado como vendido a mano)
     */
    public function up(): void
    {
        if (! Schema::hasTable('abandoned_carts')) {
            return;
        }

        Schema::table('abandoned_carts', function (Blueprint $table) {
            if (! Schema::hasColumn('abandoned_carts', 'booking_id')) {
                $table->unsignedBigInteger('booking_id')->nullable()->index('abandoned_carts_booking_id_index');
            }
            if (! Schema::hasColumn('abandoned_carts', 'converted_rows')) {
                $table->json('converted_rows')->nullable();
            }
            if (! Schema::hasColumn('abandoned_carts', 'converted_via')) {
                $table->string('converted_via', 20)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('abandoned_carts')) {
            return;
        }

        if (Schema::hasColumn('abandoned_carts', 'booking_id')) {
            Schema::table('abandoned_carts', function (Blueprint $table) {
                $table->dropIndex('abandoned_carts_booking_id_index');
            });
        }

        $columns = array_values(array_filter(
            ['booking_id', 'converted_rows', 'converted_via'],
            fn (string $c): bool => Schema::hasColumn('abandoned_carts', $c)
        ));

        if ($columns !== []) {
            Schema::table('abandoned_carts', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
