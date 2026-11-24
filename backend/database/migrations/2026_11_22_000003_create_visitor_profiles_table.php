<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sprint Bölüm 4: ziyaretçi/üye profili — widget_events'ten türetilen özet (App\Profile\ProfileBuilder). Anahtar:
// üye varsa "member:{id}", yoksa "visitor:{uuid}". Kişisel veri yok: kategori, marka, fiyat aralığı, ürün kimlikleri.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('profile_key', 100);
            $table->string('member_id', 64)->nullable();
            $table->uuid('visitor_id')->nullable();
            $table->jsonb('summary');
            // Son yenilemedeki kısa bağlam metni (inceleme için; modele giden metin okuma anında yeniden üretilir).
            $table->text('context_text')->nullable();
            $table->unsignedInteger('events_count')->default(0);
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'profile_key']);
            $table->index('last_event_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_profiles');
    }
};
