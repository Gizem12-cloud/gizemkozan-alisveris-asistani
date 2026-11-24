<?php

namespace App\Console\Commands;

use App\Knowledge\StoreDocumentIndexer;
use App\Knowledge\StorePageSource;
use App\Models\Store;
use Illuminate\Console\Command;
use Throwable;

// Mimari revizyon 5 (2026-11-24): mağazanın bilgi sayfalarını (teslimat, garanti / iade, gizlilik, SSS, iletişim) okuyup
// parçalara bölerek gömer (store_documents). T-Soft'ta sadece GET (herkese açık sayfalar). Ollama demo ile paylaşılıyor:
// gömme partiler hâlinde.
class SyncStoreDocuments extends Command
{
    protected $signature = 'store:docs-sync
        {store : Mağazanın ID\'si}
        {--url=* : Ayrıca okunacak sayfa (mağazanın kendi adresinde; ör. /hakkimizda)}';

    protected $description = 'Mağazanın bilgi sayfalarını okuyup anlamsal arama için parçalara böler ve gömer (RAG)';

    public function handle(StorePageSource $source, StoreDocumentIndexer $indexer): int
    {
        $store = Store::find($this->argument('store'));

        if (! $store) {
            $this->error("Mağaza bulunamadı: {$this->argument('store')}");

            return self::FAILURE;
        }

        try {
            $pages = $source->pages($store, (array) $this->option('url'));
        } catch (Throwable $e) {
            $this->error('Bilgi sayfaları okunamadı, hiçbir şey değişmedi: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($pages === []) {
            $this->warn('Okunabilen bilgi sayfası yok; mevcut kayıtlar korundu.');

            return self::SUCCESS;
        }

        foreach ($pages as $page) {
            $this->line("  {$page->title} — {$page->url} (".mb_strlen($page->text).' karakter)');
        }

        try {
            $result = $indexer->sync($store, $pages);
        } catch (Throwable $e) {
            $this->error('Sayfalar gömülemedi: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$store->name}: {$result['pages']} sayfa, {$result['chunks']} parça; {$result['embedded_pages']} sayfa gömüldü, "
            ."{$result['unchanged_pages']} değişmedi, {$result['removed_pages']} sayfa silindi.");

        return self::SUCCESS;
    }
}
