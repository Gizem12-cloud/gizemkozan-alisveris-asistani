<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Mimari revizyon 3: model çağrısı için seçilen skill'lerin adları (iz kaydı; hangi talimatla çağrıldığı görülsün).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_traces', function (Blueprint $table) {
            $table->jsonb('skills')->nullable()->after('purpose');
        });
    }

    public function down(): void
    {
        Schema::table('chat_traces', function (Blueprint $table) {
            $table->dropColumn('skills');
        });
    }
};
