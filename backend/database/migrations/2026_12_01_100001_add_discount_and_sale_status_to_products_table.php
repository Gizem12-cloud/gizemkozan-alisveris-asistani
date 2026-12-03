<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gün işi G3 (2026-12-01): ürün sayfasından okunan indirimli fiyat (ürün ve varyant; boş = indirim yok / bilinmiyor) ve
// satışa kapalı ürün (sayfada fiyat ve "Sepete ekle" yok, bayi uyarısı da yok). Ekleyici; mevcut satırlar boş / false.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'discount_price')) {
            Schema::table('products', function (Blueprint $table) {
                $table->decimal('discount_price', 10, 2)->nullable();
            });
        }
        if (! Schema::hasColumn('products', 'not_for_sale')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('not_for_sale')->default(false);
            });
        }
        if (! Schema::hasColumn('product_variants', 'discount_price')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->decimal('discount_price', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ([['products', 'discount_price'], ['products', 'not_for_sale'], ['product_variants', 'discount_price']] as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $blueprint) use ($column) {
                    $blueprint->dropColumn($column);
                });
            }
        }
    }
};
