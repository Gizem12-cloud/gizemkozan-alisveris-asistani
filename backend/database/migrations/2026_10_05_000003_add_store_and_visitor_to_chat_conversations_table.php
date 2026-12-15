<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('visitor_id')->nullable();
            $table->index(['store_id', 'visitor_id']);
        });

        // Sohbet bir mağazanın ziyaretçisine aittir. Repo ayırma aşama 2 (2026-12-15): ilk hâlinde "ya sitenin
        // kullanıcısı (user_id) ya mağazanın ziyaretçisi" diyordu; site ayrılınca yalnız mağaza kolu kaldı.
        // Test ve geliştirme veritabanı Postgres (phpunit.xml sürücüyü değiştirmiyor).
        DB::statement('ALTER TABLE chat_conversations ADD CONSTRAINT chat_conversations_owner_check CHECK (store_id IS NOT NULL AND visitor_id IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chat_conversations DROP CONSTRAINT chat_conversations_owner_check');

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'visitor_id']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('visitor_id');
        });
    }
};
