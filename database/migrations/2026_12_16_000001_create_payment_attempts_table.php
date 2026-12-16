<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Intentos de cobro con tarjeta (16-dic-2026): constancia ANTES de llamar a Culqi, para poder
     * averiguar después si un cargo con respuesta perdida (timeout) existió o no.
     *
     * Solo aditiva: tabla nueva, sin llaves foráneas ni cambios en tablas existentes. El código
     * funciona también sin ella (PaymentAttempt::available()).
     */
    public function up(): void
    {
        if (Schema::hasTable('payment_attempts')) {
            return;
        }

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            // Identificador propio: viaja a Culqi en metadata.attempt_id.
            $table->string('attempt_id', 40)->unique();
            $table->string('kind', 12); // link | checkout
            $table->unsignedBigInteger('payment_link_id')->nullable()->index();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->unsignedInteger('amount_cents')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('buyer_name')->nullable();
            $table->string('buyer_email')->nullable();
            $table->string('buyer_phone')->nullable();
            // started | uncertain | charged | declined | no_charge
            $table->string('status', 12)->default('started')->index();
            $table->string('charge_id')->nullable()->index();
            $table->json('payload')->nullable(); // checkout: qué se estaba comprando
            $table->text('last_error')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
    }
};
