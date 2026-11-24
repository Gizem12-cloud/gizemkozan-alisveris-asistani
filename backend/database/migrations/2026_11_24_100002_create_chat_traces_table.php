<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Mimari revizyon 2: model çağrılarının izi. Sohbet silinince izi de gider (cascade); sohbetsiz izler widget:prune'da
// sohbetlerle aynı süreyle temizlenir.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_traces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('chat_conversations')->cascadeOnDelete();
            $table->string('model', 100);
            $table->string('purpose', 32)->default('chat');
            $table->string('input_summary', 300)->nullable();
            $table->unsignedInteger('prompt_chars')->default(0);
            $table->unsignedInteger('estimated_prompt_tokens')->default(0);
            $table->unsignedInteger('prompt_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            // ok | tool_calls | error | timeout | budget_exceeded
            $table->string('outcome', 32);
            $table->string('error', 300)->nullable();
            $table->jsonb('tool_calls')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['store_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_traces');
    }
};
