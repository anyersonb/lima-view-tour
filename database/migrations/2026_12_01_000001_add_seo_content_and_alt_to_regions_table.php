<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint SEO (ESPASEO), flujo "Región". Aditiva y nullable:
 *  - seo_content_{es,en,pt}: texto editorial que se muestra bajo las tarjetas de la categoría.
 *  - image_alt_{es,en,pt}: texto alternativo de la imagen de la región.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'seo_content_es', 'seo_content_en', 'seo_content_pt',
        'image_alt_es', 'image_alt_en', 'image_alt_pt',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('regions') || Schema::hasColumn('regions', 'seo_content_es')) {
            return;
        }

        Schema::table('regions', function (Blueprint $table) {
            $table->longText('seo_content_es')->nullable();
            $table->longText('seo_content_en')->nullable();
            $table->longText('seo_content_pt')->nullable();
            $table->string('image_alt_es', 255)->nullable();
            $table->string('image_alt_en', 255)->nullable();
            $table->string('image_alt_pt', 255)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('regions', 'seo_content_es')) {
            return;
        }

        Schema::table('regions', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
