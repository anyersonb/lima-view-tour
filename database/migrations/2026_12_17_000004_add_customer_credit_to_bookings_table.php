<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Saldo a favor del cliente (17-dic-2026): lo que ya pagó por encima del total cuando el total bajó.
     *
     * Se guarda porque no siempre se puede deducir: con cupón el total es bruto y lo pagado es neto. Si el
     * total vuelve a subir, primero se usa este importe. NULL = nunca se calculó.
     *
     * SOLO aditiva y nullable: ninguna reserva existente cambia.
     */
    public function up(): void
    {
        if (Schema::hasColumn('bookings', 'customer_credit')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('customer_credit', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('bookings', 'customer_credit')) {
            return;
        }

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('customer_credit');
        });
    }
};
