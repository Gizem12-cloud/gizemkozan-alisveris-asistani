<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gün işi G8 (2026-12-01): widget turunda cevabı veren IntentRouter dalının sabit, kısa adı (asistan mesajında; kişisel
// veri yok). Ekleyici; eski satırlar ve site / legacy yolunun mesajları boş.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chat_messages', 'route')) {
            Schema::table('chat_messages', function (Blueprint $table) {
                $table->string('route', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_messages', 'route')) {
            Schema::table('chat_messages', function (Blueprint $table) {
                $table->dropColumn('route');
            });
        }
    }
};
