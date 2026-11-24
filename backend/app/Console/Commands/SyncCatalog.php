<?php

namespace App\Console\Commands;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSourceResolver;
use App\Console\Commands\Concerns\SyncsCatalog;
use App\Models\Store;
use App\Tenancy\StoreContext;
use Illuminate\Console\Command;

class SyncCatalog extends Command
{
    use SyncsCatalog;

    protected $signature = 'catalog:sync
        {store : Mağazanın ID\'si}';

    protected $description = 'Mağazanın kataloğunu platformuna uygun kaynaktan (T-Soft vitrin API\'si, JSON dosyası) okuyup mağazanın kayıtlarına yazar';

    public function handle(CatalogSourceResolver $sources, CatalogImporter $importer): int
    {
        $store = Store::find($this->argument('store'));

        if (! $store) {
            $this->error("Mağaza bulunamadı: {$this->argument('store')}");

            return self::FAILURE;
        }

        $source = $sources->for($store);

        if ($source === null) {
            $this->error("Mağaza {$store->id} için katalog kaynağı yok (platform: {$store->platform}). Hiçbir şey yazılmadı.");

            return self::FAILURE;
        }

        if (blank($store->catalog_url)) {
            $this->error("Mağaza {$store->id} için katalog konumu yok (catalog_url: T-Soft'ta mağaza adresi, json'da dosya yolu). Hiçbir şey yazılmadı.");

            return self::FAILURE;
        }

        // Mimari revizyon 1: mağaza açık parametreden; yazım ve okumalar bu mağazanın bağlamında.
        return app(StoreContext::class)->run($store, fn () => $this->syncCatalog($store, $source, $store->catalog_url, $importer));
    }
}
