<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2026-11-23 gece (olay doğrulaması, widget:events-report): olay paketi gönderilirken tarayıcı "giriş yapmış üye"
// dedi mi (MEMBER_INFO.ID var mı). Sadece evet / hayır — üye kimliği değil, doğrulanmamış. Üye kimliği
// (trust_member_id kapalıyken) hâlâ yazılmaz; bu bayrak raporda üye / misafir ayrımını gösterir. Eski olaylarda boş.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('widget_events', function (Blueprint $table) {
            $table->boolean('member_claimed')->nullable()->after('member_id');
        });
    }

    public function down(): void
    {
        Schema::table('widget_events', function (Blueprint $table) {
            $table->dropColumn('member_claimed');
        });
    }
};
