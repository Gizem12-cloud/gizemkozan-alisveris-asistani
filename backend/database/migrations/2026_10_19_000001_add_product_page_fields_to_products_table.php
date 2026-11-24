<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 06 Tur 5b (kararlar M, K): mağaza ürününün sayfası ve sepete eklemenin ürün sayfasında yapılması gerekip gerekmediği.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Mağaza içindeki göreli yol ("/ornek-urun-9"); platformdan gelir. Sayfası olmayan (json, site) ürünlerde boş.
            $table->string('page_url')->nullable();
            // true: seçim (ör. kişiselleştirme formu) ürün sayfasında yapılmalı; kart "Sepete ekle" yerine bağlantı gösterir.
            $table->boolean('requires_product_page')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['page_url', 'requires_product_page']);
        });
    }
};
