<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Repo ayırma aşama 2 (2026-12-15): ilk hâlinde user_id (sitenin kullanıcısı, users'a bağlı) vardı; site ayrılınca
// çıkarıldı. Var olan veritabanında sütunu 2026_12_15_000001_remove_site_tables_and_rows kaldırır.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_conversations');
    }
};