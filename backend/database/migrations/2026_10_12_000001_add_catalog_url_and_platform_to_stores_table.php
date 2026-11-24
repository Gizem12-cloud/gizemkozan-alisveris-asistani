<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            // Kataloğun okunduğu mağaza adresi (tsoft:sync-catalog); bizim backend'in adresi değil.
            $table->string('catalog_url')->nullable();
            // Ürün ileride başka e-ticaret platformlarına da satılabilir (2026-10-12).
            $table->string('platform', 32)->default('tsoft');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['catalog_url', 'platform']);
        });
    }
};
