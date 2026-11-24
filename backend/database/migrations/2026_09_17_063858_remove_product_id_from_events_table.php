<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mevcut product_id verisini kaybetmemek için önce metadata içine taşıyoruz
        DB::table('events')->whereNotNull('product_id')->get()->each(function ($event) {
            $metadata = $event->metadata ? json_decode($event->metadata, true) : [];
            $metadata['product_id'] = $event->product_id;

            DB::table('events')->where('id', $event->id)->update([
                'metadata' => json_encode($metadata),
            ]);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
        });
        // Not: down() sadece kolonu geri ekler, metadata içindeki product_id'yi
        // otomatik geri taşımaz — geri dönersen manuel taşıman gerekir.
    }
};
