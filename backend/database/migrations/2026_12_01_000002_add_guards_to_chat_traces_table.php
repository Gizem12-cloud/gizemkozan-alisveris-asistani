<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gece işi 8c / 8a (2026-12-01): turun guard adları (ör. "tool_not_allowed:add_to_cart", "tool_args_coerced",
// "injection_suspect:user"). Yalnız adlar — kullanıcı metni yazılmaz. Ekleyici, boş olabilir.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('chat_traces', 'guards')) {
            Schema::table('chat_traces', function (Blueprint $table) {
                $table->jsonb('guards')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_traces', 'guards')) {
            Schema::table('chat_traces', function (Blueprint $table) {
                $table->dropColumn('guards');
            });
        }
    }
};
