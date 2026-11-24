<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            // Boş = sitenin kataloğu. Mağaza silinmeden önce kataloğu ayrıca temizlenmeli
            // (products.category_id restrict olduğu için cascade sırası Postgres'te hata verebilir).
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            // Platformdaki kimlik (T-Soft kategori ID'si), metin olarak.
            $table->string('external_id')->nullable();

            // Slug tekilliği mağaza başına: T-Soft demo mağazalarının hepsi aynı örnek slug'ları taşıyor.
            $table->dropUnique(['slug']);
            $table->unique(['store_id', 'slug']);
            $table->unique(['store_id', 'external_id']);
        });

        // Postgres'te NULL'lar birbirinden farklı sayılır; sitenin slug tekilliğini ayrıca koru.
        DB::statement('CREATE UNIQUE INDEX categories_site_slug_unique ON categories (slug) WHERE store_id IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX categories_site_slug_unique');

        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['store_id', 'external_id']);
            $table->dropUnique(['store_id', 'slug']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('external_id');
            // İki mağazada aynı slug varken bu adım başarısız olur.
            $table->unique('slug');
        });
    }
};
