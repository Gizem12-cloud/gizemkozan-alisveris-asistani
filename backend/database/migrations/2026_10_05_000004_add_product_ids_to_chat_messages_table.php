<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            // Asistan mesajının gösterdiği ürünler; widget'ta sepet aksiyonlarının ID doğrulaması buna dayanır.
            $table->jsonb('product_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('product_ids');
        });
    }
};
