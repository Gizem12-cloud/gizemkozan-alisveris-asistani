<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Search\ProductEmbeddingIndexer;
use Illuminate\Console\Command;
use Throwable;

// Mimari revizyon 4 (2026-11-24): mağazanın ürün vektörlerini günceller (sadece metni değişenler). catalog:sync-all her
// başarılı senkrondan sonra bunu da yapar. Ollama demo ile paylaşıldığı için istekler küçük partiler hâlinde.
class EmbedCatalog extends Command
{
    protected $signature = 'catalog:embed
        {store : Mağazanın ID\'si}
        {--hepsi : Değişmemiş ürünleri de yeniden göm (model ya da metin biçimi değişince)}';

    protected $description = 'Mağazanın ürünlerini anlamsal arama için vektöre çevirir (Ollama bge-m3; sadece değişenler)';

    public function handle(ProductEmbeddingIndexer $indexer): int
    {
        $store = Store::find($this->argument('store'));

        if (! $store) {
            $this->error("Mağaza bulunamadı: {$this->argument('store')}");

            return self::FAILURE;
        }

        if (! config('services.ai.embeddings.enabled', true)) {
            $this->warn('Anlamsal arama kapalı (AI_EMBEDDINGS=false); hiçbir şey yapılmadı.');

            return self::SUCCESS;
        }

        try {
            $result = $indexer->sync($store, (bool) $this->option('hepsi'), function (int $done, int $total): void {
                $this->output->write("\r  gömülen: {$done}/{$total}");
            });
        } catch (Throwable $e) {
            $this->newLine();
            $this->error('Vektörler güncellenemedi (anlamsal arama eski vektörlerle sürer): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("{$store->name}: {$result['total']} aktif ürün; {$result['embedded']} gömüldü, {$result['unchanged']} değişmedi, {$result['removed']} vektör silindi.");

        return self::SUCCESS;
    }
}
