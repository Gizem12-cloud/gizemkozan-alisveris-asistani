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
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('visitor_id')->nullable();
            $table->index(['store_id', 'visitor_id']);
        });

        // Sohbet ya sitenin kullanıcısına ya da bir mağazanın ziyaretçisine aittir, ikisine birden değil.
        // Test ve geliştirme veritabanı Postgres (phpunit.xml sürücüyü değiştirmiyor).
        DB::statement(<<<'SQL'
            ALTER TABLE chat_conversations ADD CONSTRAINT chat_conversations_owner_check CHECK (
                (user_id IS NOT NULL AND store_id IS NULL AND visitor_id IS NULL)
                OR (user_id IS NULL AND store_id IS NOT NULL AND visitor_id IS NOT NULL)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chat_conversations DROP CONSTRAINT chat_conversations_owner_check');

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'visitor_id']);
            $table->dropConstrainedForeignId('store_id');
            $table->dropColumn('visitor_id');
            // Widget sohbetleri varken (user_id boş) bu adım başarısız olur.
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
