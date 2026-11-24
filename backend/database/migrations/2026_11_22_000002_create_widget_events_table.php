<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Sprint Bölüm 3: mağaza sayfasındaki alışveriş olayları (widget'ın toplayıcısı, POST /api/widget/events). Kişisel veri
// yok: ad, e-posta, telefon, adres, sipariş numarası, sayfa adresi tutulmaz; sadece ürün/kategori kimliği, arama
// metni (süzülmüş), zaman, ziyaretçi ve (doğrulanmamış) üye kimliği. Eski "events" tablosu (React sitesi, user_id)
// ayrı kalır.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widget_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->uuid('visitor_id');
            $table->string('member_id', 64)->nullable();
            // Ziyaret (oturum): aynı ziyaretçinin 30 dk'dan kısa aralıklı olayları aynı anahtarı alır.
            $table->uuid('session_key');
            $table->string('type', 32);
            $table->string('page_type', 50)->nullable();
            // Platformdaki kimlikler (T-Soft ürün/kategori id'si, ürün kodu) + çözülebildiyse bizim kayıtlarımız.
            $table->string('product_external_id', 64)->nullable();
            $table->string('product_code', 64)->nullable();
            $table->string('variant_external_id', 64)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category_external_id', 64)->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('search_query', 100)->nullable();
            $table->unsignedSmallInteger('quantity')->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['store_id', 'visitor_id', 'occurred_at']);
            $table->index(['store_id', 'member_id', 'occurred_at']);
            $table->index(['store_id', 'type', 'occurred_at']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('widget_events');
    }
};
