<?php

namespace App\Knowledge;

use App\AI\Embeddings\EmbeddingService;
use App\Models\Store;
use App\Models\StoreDocument;
use App\Search\Vector;
use App\Tenancy\StoreContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 5 (2026-11-24): bilgi sayfalarını parçalara bölüp gömer ve store_documents'a yazar (store:docs-sync).
// Sayfanın metni değişmediyse (page_hash) yeniden gömülmez; okunamayan / artık bulunmayan sayfanın parçaları silinir.
// Gömülen metin "Sayfa başlığı: parça" — parçanın hangi sayfadan olduğu vektöre de girsin; saklanan metin sadece parça.
class StoreDocumentIndexer
{
    public function __construct(private readonly EmbeddingService $embeddings, private readonly StoreContext $context)
    {
    }

    /**
     * @param  list<StorePage>  $pages
     * @return array{pages: int, chunks: int, embedded_pages: int, unchanged_pages: int, removed_pages: int}
     */
    public function sync(Store $store, array $pages): array
    {
        return $this->context->run($store, function () use ($store, $pages) {
            $model = $this->embeddings->modelName();
            $existing = StoreDocument::query()->where('model', $model)->get(['url', 'page_hash'])->pluck('page_hash', 'url');
            $now = Carbon::now();
            $embedded = 0;
            $chunks = 0;

            foreach ($pages as $page) {
                $hash = hash('sha256', $model."\n".$page->title."\n".$page->text);
                $parts = Chunker::split($page->text);
                $chunks += count($parts);

                if (($existing[$page->url] ?? null) === $hash) {
                    continue;
                }

                $vectors = $this->embeddings->embedMany(array_map(fn (string $part) => "{$page->title}: {$part}", $parts));

                DB::transaction(function () use ($store, $page, $parts, $vectors, $hash, $model, $now): void {
                    StoreDocument::query()->where('url', $page->url)->where('model', $model)->delete();
                    foreach ($parts as $index => $part) {
                        DB::insert(<<<'SQL'
                            INSERT INTO store_documents (store_id, url, title, chunk_index, text, page_hash, embedding, model, created_at, updated_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?::vector, ?, ?, ?)
                        SQL, [$store->id, $page->url, mb_substr($page->title, 0, 200), $index, $part, $hash, Vector::literal($vectors[$index]), $model, $now, $now]);
                    }
                });
                $embedded++;
            }

            $urls = array_map(fn (StorePage $page) => $page->url, $pages);
            $removed = StoreDocument::query()
                ->where(fn ($query) => $query->where('model', '!=', $model)->orWhereNotIn('url', $urls === [] ? [''] : $urls))
                ->distinct()->count('url');
            StoreDocument::query()->where(fn ($query) => $query->where('model', '!=', $model)->orWhereNotIn('url', $urls === [] ? [''] : $urls))->delete();

            return ['pages' => count($pages), 'chunks' => $chunks, 'embedded_pages' => $embedded,
                'unchanged_pages' => count($pages) - $embedded, 'removed_pages' => $removed];
        });
    }
}
