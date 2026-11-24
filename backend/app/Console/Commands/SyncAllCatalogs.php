<?php

namespace App\Console\Commands;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSourceResolver;
use App\Console\Commands\Concerns\SyncsCatalog;
use App\Models\Store;
use App\Search\ProductEmbeddingIndexer;
use App\Tenancy\StoreContext;
use Illuminate\Console\Command;

// Sprint Bölüm 5: bütün aktif mağazaların kataloğu (zamanlayıcı saatlik çalıştırır — routes/console.php). Her mağaza
// catalog:sync ile aynı akıştan geçer; biri başarısız olursa diğerleri yine senkronlanır, komut sonunda hata döner.
// Katalog konumu (catalog_url) olmayan ya da platformu desteklenmeyen mağaza atlanır. Mimari revizyon 4: başarılı senkrondan
// sonra mağazanın ürün vektörleri de güncellenir (catalog:embed ile aynı iş; sadece değişenler).
class SyncAllCatalogs extends Command
{
    use SyncsCatalog;

    protected $signature = 'catalog:sync-all';

    protected $description = 'Bütün aktif mağazaların kataloğunu senkronlar (zamanlayıcı: saatlik)';

    public function handle(CatalogSourceResolver $sources, CatalogImporter $importer, ProductEmbeddingIndexer $indexer): int
    {
        $failed = 0;
        $synced = 0;

        foreach (Store::where('is_active', true)->orderBy('id')->get() as $store) {
            $source = $sources->for($store);

            if ($source === null || blank($store->catalog_url)) {
                $this->line("Atlandı: {$store->name} (id {$store->id}) — katalog konumu ya da kaynağı yok.");

                continue;
            }

            $status = app(StoreContext::class)->run($store, fn () => $this->syncCatalog($store, $source, $store->catalog_url, $importer));

            if ($status === self::SUCCESS) {
                $synced++;
                $this->embed($store, $indexer);
            } else {
                $failed++;
            }
        }

        $this->info("Senkronlanan mağaza: {$synced}, başarısız: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    // Mimari revizyon 4: senkrondan sonra ürün vektörleri (sadece metni değişenler). Gömme başarısız olursa senkron yine
    // başarılı sayılır: arama eski vektörlerle (ya da kelimeyle) sürer; uyarı yazılır.
    private function embed(Store $store, ProductEmbeddingIndexer $indexer): void
    {
        if (! config('services.ai.embeddings.enabled', true)) {
            return;
        }

        try {
            $result = $indexer->sync($store);
            $this->line("  Vektörler: {$result['embedded']} gömüldü, {$result['unchanged']} değişmedi, {$result['removed']} silindi.");
        } catch (\Throwable $e) {
            $this->warn("  Vektörler güncellenemedi ({$store->name}): ".$e->getMessage());
        }
    }
}
