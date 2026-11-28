<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Extras opcionales de la ficha (traslado, almuerzo, taller...). Aditiva y tolerante:
     * si la tabla ya existe (prod con migración manual) no la vuelve a crear.
     */
    public function up(): void
    {
        if (! Schema::hasTable('extras')) {
            Schema::create('extras', function (Blueprint $table) {
                $table->id();
                foreach (['es', 'en', 'pt'] as $l) {
                    $table->string("name_{$l}")->nullable();
                    $table->text("description_{$l}")->nullable();
                    $table->string("tag_{$l}", 80)->nullable();
                }
                $table->decimal('price', 10, 2)->default(0);
                // per_person | per_adult | per_vehicle
                $table->string('unit', 20)->default('per_person');
                $table->boolean('requires_transfer_details')->default(false);
                $table->boolean('is_active')->default(false)->index();
                $table->unsignedInteger('order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('extra_tour')) {
            Schema::create('extra_tour', function (Blueprint $table) {
                $table->id();
                $table->foreignId('extra_id')->constrained('extras')->cascadeOnDelete();
                $table->foreignId('tour_id')->constrained('tours')->cascadeOnDelete();
                $table->unique(['extra_id', 'tour_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('extra_tour');
        Schema::dropIfExists('extras');
    }
};
