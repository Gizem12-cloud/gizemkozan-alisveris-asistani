<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // Platformdaki varyant kimliği (T-Soft'ta sayfadaki subproduct_id).
            $table->string('external_id');
            // Sıralı liste: [{"name": "Renk", "value": "Mavi"}, {"name": "Beden", "value": "M"}]
            $table->jsonb('options');
            // Vitrin API'si adet vermiyor, sadece var/yok.
            $table->boolean('in_stock')->default(true);
            // Boş = ürünün fiyatı geçerli.
            $table->decimal('price', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
    }
};
