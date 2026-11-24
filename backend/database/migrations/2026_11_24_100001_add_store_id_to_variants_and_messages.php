<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Mimari revizyon 1 (2026-11-24): mağazaya ait olup store_id'si olmayan iki tablo. Backfill üst kayıttan: varyant →
// ürünün mağazası, mesaj → sohbetin mağazası (bugün tek mağaza var; sitenin satırları NULL kalır — NULL = site).
// Silme: mağaza silinemez (ürünlerdeki restrict ile aynı çizgi); satır üst kaydıyla birlikte silinir.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->index(['store_id', 'product_id']);
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->index(['store_id', 'conversation_id']);
        });

        DB::statement('UPDATE product_variants v SET store_id = p.store_id FROM products p WHERE p.id = v.product_id AND v.store_id IS NULL');
        DB::statement('UPDATE chat_messages m SET store_id = c.store_id FROM chat_conversations c WHERE c.id = m.conversation_id AND m.store_id IS NULL');
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
        });
    }
};
