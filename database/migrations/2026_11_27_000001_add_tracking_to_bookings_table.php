<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimiento de la compra (27-nov-2026). Aditiva y nullable: no toca filas existentes.
 *
 *  - tracking_token: token de la COMPRA, compartido por todas las reservas del mismo pago
 *    (por eso el índice NO es unique). Rotable desde el admin.
 *  - operator_confirmed_at / logistics_confirmed_at: marcas que mueve el operador en el admin.
 *  - public_note: mensaje visible al turista (opcional).
 *  - pickup_customer_updated_at: el turista completó su recojo desde la página (aviso para operaciones).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('tracking_token', 64)->nullable()->after('reference')->index();
            $table->timestamp('operator_confirmed_at')->nullable();
            $table->timestamp('logistics_confirmed_at')->nullable();
            $table->text('public_note')->nullable();
            $table->timestamp('pickup_customer_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['tracking_token']);
            $table->dropColumn([
                'tracking_token',
                'operator_confirmed_at',
                'logistics_confirmed_at',
                'public_note',
                'pickup_customer_updated_at',
            ]);
        });
    }
};
