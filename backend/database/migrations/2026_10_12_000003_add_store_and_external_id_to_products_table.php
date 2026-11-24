<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Boş = sitenin kataloğu (bkz. categories migration'ı, aynı gerekçe).
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            // Platformdaki kimlik (T-Soft ürün ID'si), metin olarak.
            $table->string('external_id')->nullable();

            $table->dropUnique(['slug']);
            $table->unique(['store_id', 'slug']);
            $table->unique(['store_id', 'external_id']);
        });

        DB::statement('CREATE UNIQUE INDEX products_site_slug_unique ON products (slug) WHERE store_id IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX products_site_slug_unique');

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['store_id', 'external_id']);
            $table->dropUnique(['store_id', 'slug']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('external_id');
            // İki mağazada aynı slug varken bu adım başarısız olur.
            $table->unique('slug');
        });
    }
};
