<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Repo ayırma aşama 2 (2026-12-15): e-ticaret sitesi kendi klasörüne, Docker projesine (eticaret) ve veritabanına
// taşındı. Asistanın veritabanından sitenin tabloları ve site satırları (store_id NULL: site kataloğu ve sitenin
// /api/chat sohbetleri) kalkar; bu dört tabloda store_id zorunlu olur.
//
// Sıfırdan kurulumda sitenin tabloları zaten hiç oluşmaz (migration dosyaları silindi); bu migration orada yalnız
// yapıyı aynı hâle getirir (dropIfExists / IF EXISTS adımları boş geçer).
//
// GERİ DÖNÜŞ: down() silinen veriyi ve tabloları geri getiremez, yalnız NOT NULL'ları gevşetir. Veriye dönüş yolu
// ayırma öncesi tam yedek: ~/desktop/projeler/yedek/ayirma-oncesi-20261215-1033.dump (pg_restore). Sitenin verisinin
// kopyası ayrıca sitenin kendi veritabanında (eticaret).
return new class extends Migration
{
    // Silinen (ya da aşama 1'de siteyle giden) migration dosyalarının kayıtları: dosyası olmayan kayıt kalmasın.
    private const REMOVED_MIGRATIONS = [
        '0001_01_01_000000_create_users_table',
        '2026_09_08_084157_create_carts_table',
        '2026_09_08_085016_create_cart_items_table',
        '2026_09_08_105316_create_orders_table',
        '2026_09_08_105609_create_order_items_table',
        '2026_09_08_121257_create_personal_access_tokens_table',
        '2026_09_11_080913_add_unique_user_id_to_carts_table',
        '2026_09_14_103605_add_phone_and_address_to_users_table',
        '2026_09_15_110547_create_addresses_table',
        '2026_09_15_111244_add_delivery_address_to_orders_table',
        '2026_09_15_130436_create_favorites_table',
        '2026_09_16_072411_create_events_table',
        '2026_09_17_063858_remove_product_id_from_events_table',
        '2026_09_21_141350_add_role_to_users_table',
    ];

    private const STORE_TABLES = ['categories', 'products', 'chat_conversations', 'chat_messages'];

    public function up(): void
    {
        // 1. Sitenin tabloları (yabancı anahtar sırasıyla: önce users'a / products'a bağlı olanlar).
        foreach (['order_items', 'orders', 'cart_items', 'carts', 'favorites', 'addresses', 'events',
            'personal_access_tokens', 'password_reset_tokens'] as $table) {
            Schema::dropIfExists($table);
        }

        // 2. Sohbetin sahibi artık hep bir mağazanın ziyaretçisi: user_id (sitenin girişli kullanıcısı) kalkar.
        DB::statement('ALTER TABLE chat_conversations DROP CONSTRAINT IF EXISTS chat_conversations_owner_check');

        if (Schema::hasColumn('chat_conversations', 'user_id')) {
            Schema::table('chat_conversations', function (Blueprint $table) {
                $table->dropConstrainedForeignId('user_id');
            });
        }

        Schema::dropIfExists('users');

        // 3. Site satırları: önce mesajlar ve sohbetler (izleri cascade ile gider), sonra ürünler (varyantları cascade),
        // en son kategoriler. Site satırına bağlı mağaza satırı yok (ayırma öncesi kontrol: 0).
        foreach (['chat_messages', 'chat_conversations', 'products', 'categories'] as $table) {
            DB::table($table)->whereNull('store_id')->delete();
        }

        // 4. Site kataloğunun slug tekilliği (store_id NULL satırlar için kısmi indeks) artık boş; mağaza tekilliği
        // (store_id, slug) duruyor.
        DB::statement('DROP INDEX IF EXISTS categories_site_slug_unique');
        DB::statement('DROP INDEX IF EXISTS products_site_slug_unique');

        // 5. store_id zorunlu; sohbet ziyaretçisiz olamaz (eski owner_check'in mağaza kolu).
        foreach (self::STORE_TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN store_id SET NOT NULL");
        }

        DB::statement('ALTER TABLE chat_conversations ADD CONSTRAINT chat_conversations_owner_check CHECK (visitor_id IS NOT NULL)');

        DB::table('migrations')->whereIn('migration', self::REMOVED_MIGRATIONS)->delete();
    }

    // Yalnız yapı: veri ve sitenin tabloları geri gelmez (bkz. dosya başı — dönüş yolu A0 yedeği).
    public function down(): void
    {
        DB::statement('ALTER TABLE chat_conversations DROP CONSTRAINT IF EXISTS chat_conversations_owner_check');

        foreach (self::STORE_TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN store_id DROP NOT NULL");
        }
    }
};
