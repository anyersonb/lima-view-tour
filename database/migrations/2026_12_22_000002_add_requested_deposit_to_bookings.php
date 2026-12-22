<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adelanto pedido por el operador a una reserva SIN pagar (22-dic, pedido de Leo): el link de pago
 * cobra solo ese importe (p. ej. el 50 %) y el resto queda como saldo. Null = se cobra el total.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bookings') && ! Schema::hasColumn('bookings', 'requested_deposit')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->decimal('requested_deposit', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'requested_deposit')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropColumn('requested_deposit');
            });
        }
    }
};
