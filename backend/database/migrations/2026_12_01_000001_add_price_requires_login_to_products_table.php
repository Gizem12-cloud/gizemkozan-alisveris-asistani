<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gece işi 7c-2 (2026-12-01): fiyatı bayi girişiyle görünen ürün (T-Soft ürün sayfasındaki bayi girişi uyarısı). Ekleyici;
// varsayılan false (json mağaza ve site ürünleri hep false).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'price_requires_login')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('price_requires_login')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'price_requires_login')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('price_requires_login');
            });
        }
    }
};
