<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Venta cruzada (22-dic-2026): tours recomendados por tour, bajas del correo
     * de recomendaciones y la marca de envío por reserva. Aditiva y tolerante.
     */
    public function up(): void
    {
        if (! Schema::hasTable('tour_recommendations')) {
            Schema::create('tour_recommendations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tour_id')->constrained('tours')->cascadeOnDelete();
                $table->foreignId('recommended_tour_id')->constrained('tours')->cascadeOnDelete();
                $table->unique(['tour_id', 'recommended_tour_id']);
            });
        }

        if (! Schema::hasTable('marketing_optouts')) {
            Schema::create('marketing_optouts', function (Blueprint $table) {
                $table->id();
                $table->string('email', 190)->unique();
                $table->string('source', 40)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('bookings', 'cross_sell_sent_at')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->timestamp('cross_sell_sent_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'cross_sell_sent_at')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropColumn('cross_sell_sent_at');
            });
        }
        Schema::dropIfExists('marketing_optouts');
        Schema::dropIfExists('tour_recommendations');
    }
};
