<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blog: caja "Tour relacionado (CTA)" al final del artículo. Aditiva y nullable:
 * un artículo sin estos campos se ve exactamente igual que antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('blog_posts') || Schema::hasColumn('blog_posts', 'related_tour_id')) {
            return;
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->foreignId('related_tour_id')->nullable()->constrained('tours')->nullOnDelete();
            $table->foreignId('related_region_id')->nullable()->constrained('regions')->nullOnDelete();
            $table->string('cta_label_es', 80)->nullable();
            $table->string('cta_label_en', 80)->nullable();
            $table->string('cta_label_pt', 80)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('blog_posts', 'related_tour_id')) {
            return;
        }

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->dropForeign(['related_tour_id']);
            $table->dropForeign(['related_region_id']);
            $table->dropColumn(['related_tour_id', 'related_region_id', 'cta_label_es', 'cta_label_en', 'cta_label_pt']);
        });
    }
};
