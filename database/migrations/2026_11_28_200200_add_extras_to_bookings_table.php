<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extras contratados en la reserva (snapshot de nombre y precio) y su subtotal.
     * `total_price` YA incluye los extras. Aditiva y nullable.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('bookings', 'extras')) {
                $table->json('extras')->nullable();
            }
            if (! Schema::hasColumn('bookings', 'extras_total')) {
                $table->decimal('extras_total', 10, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        $drop = array_values(array_filter(['extras', 'extras_total'], fn ($c) => Schema::hasColumn('bookings', $c)));
        if ($drop !== []) {
            Schema::table('bookings', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
