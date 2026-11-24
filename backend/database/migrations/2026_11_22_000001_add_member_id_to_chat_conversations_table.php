<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sprint Bölüm 2: widget sohbeti giriş yapmış üyeye bağlanır (mağazanın üye kimliği, MEMBER_INFO.ID — tarayıcıdan
// gelir, doğrulanmamış; KARARLAR.md → açık soru). Boş: ziyaretçi sohbeti (visitor_id).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->string('member_id', 64)->nullable()->after('visitor_id');
            $table->index(['store_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'member_id']);
            $table->dropColumn('member_id');
        });
    }
};
