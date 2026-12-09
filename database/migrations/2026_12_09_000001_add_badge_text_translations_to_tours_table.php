<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto del badge de la tarjeta por idioma. badge_text sigue siendo el de ES;
 * badge_text_en / badge_text_pt vacíos = se muestra el de ES (Tour::badgeText()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            if (! Schema::hasColumn('tours', 'badge_text_en')) {
                $table->string('badge_text_en')->nullable()->after('badge_text');
            }
            if (! Schema::hasColumn('tours', 'badge_text_pt')) {
                $table->string('badge_text_pt')->nullable()->after('badge_text_en');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            $table->dropColumn(['badge_text_en', 'badge_text_pt']);
        });
    }
};
