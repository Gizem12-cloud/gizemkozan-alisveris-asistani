<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Laravel'in oturum tablosu (SESSION_DRIVER=database; web grubundaki istekler kullanır). Repo ayırma aşama 2
// (2026-12-15): eskiden 0001_01_01_000000_create_users_table içindeydi; users ve password_reset_tokens sitenindi,
// siteyle gitti. Var olan veritabanında tablo zaten durduğu için bu migration orada boş geçer.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sessions')) {
            return;
        }

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};
