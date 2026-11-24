<?php

namespace App\Console\Commands;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSourceResolver;
use App\Console\Commands\Concerns\SyncsCatalog;
use App\Models\Store;
use Illuminate\Console\Command;

// Sprint Bölüm 5: bütün aktif mağazaların kataloğu (zamanlayıcı saatlik çalıştırır — routes/console.php). Her mağaza
// catalog:sync ile aynı akıştan geçer; biri başarısız olursa diğerleri yine senkronlanır, komut sonunda hata döner.
// Katalog konumu (catalog_url) olmayan ya da platformu desteklenmeyen mağaza atlanır.
class SyncAllCatalogs extends Command
{
    use SyncsCatalog;

    protected $signature = 'catalog:sync-all';

    protected $description = 'Bütün aktif mağazaların kataloğunu senkronlar (zamanlayıcı: saatlik)';

    public function handle(CatalogSourceResolver $sources, CatalogImporter $importer): int
    {
        $failed = 0;
        $synced = 0;

        foreach (Store::where('is_active', true)->orderBy('id')->get() as $store) {
            $source = $sources->for($store);

            if ($source === null || blank($store->catalog_url)) {
                $this->line("Atlandı: {$store->name} (id {$store->id}) — katalog konumu ya da kaynağı yok.");

                continue;
            }

            if ($this->syncCatalog($store, $source, $store->catalog_url, $importer) === self::SUCCESS) {
                $synced++;
            } else {
                $failed++;
            }
        }

        $this->info("Senkronlanan mağaza: {$synced}, başarısız: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
