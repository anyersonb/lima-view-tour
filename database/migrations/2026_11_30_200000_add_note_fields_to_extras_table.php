<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extras "por unidad" con dato libre del cliente (p. ej. talla del calzado).
 * Aditiva: la columna `unit` ya es string(20), el valor nuevo 'per_item' cabe sin cambios.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('extras') || Schema::hasColumn('extras', 'requires_note')) {
            return;
        }

        Schema::table('extras', function (Blueprint $table) {
            $table->boolean('requires_note')->default(false)->after('requires_transfer_details');
            $table->string('note_label_es', 160)->nullable()->after('requires_note');
            $table->string('note_label_en', 160)->nullable()->after('note_label_es');
            $table->string('note_label_pt', 160)->nullable()->after('note_label_en');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('extras', 'requires_note')) {
            return;
        }

        Schema::table('extras', function (Blueprint $table) {
            $table->dropColumn(['requires_note', 'note_label_es', 'note_label_en', 'note_label_pt']);
        });
    }
};
