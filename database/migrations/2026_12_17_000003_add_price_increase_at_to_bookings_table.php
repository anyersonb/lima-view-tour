<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reserva ya pagada cuyo total subió (17-dic-2026).
     *
     * `price_increase_at` marca que el saldo (balance_due) de una reserva 'partial' NO es el resto de un
     * adelanto del 50 %, sino la DIFERENCIA que apareció al subir el total de una reserva ya pagada.
     * Con esa marca los correos no dicen "adelanto 50 %", el recordatorio automático de saldo no se
     * dispara solo y el panel lo explica. Se borra cuando la diferencia se cobra.
     *
     * SOLO aditiva y nullable: ninguna reserva existente cambia.
     */
    public function up(): void
    {
        if (Schema::hasColumn('bookings', 'price_increase_at')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('price_increase_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('bookings', 'price_increase_at')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('price_increase_at');
        });
    }
};
