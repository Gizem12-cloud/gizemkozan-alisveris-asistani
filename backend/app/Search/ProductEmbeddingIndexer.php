<?php

namespace App\Search;

use App\AI\Embeddings\EmbeddingService;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Store;
use App\Tenancy\StoreContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 4: mağazanın ürün vektörlerini katalogla eşitler (catalog:embed, catalog:sync-all).
//   - sadece aktif ürünler; metin = ProductEmbeddingText; hash = sha256(model + metin)
//   - hash'i değişmeyen ürün gömülmez (Ollama'ya hiç gitmez)
//   - pasifleşen / silinen ürünün vektörü silinir (silinen zaten cascade)
// Mağaza bağlamında çalışır (StoreContext::run); yazım ham SQL (pgvector tipi) — store_id açıkça.
class ProductEmbeddingIndexer
{
    public function __construct(private readonly EmbeddingService $embeddings, private readonly StoreContext $context)
    {
    }

    /**
     * @param  (callable(int $done, int $total): void)|null  $progress
     * @return array{embedded: int, unchanged: int, removed: int, total: int}
     */
    public function sync(Store $store, bool $all = false, ?callable $progress = null): array
    {
        return $this->context->run($store, function () use ($store, $all, $progress) {
            $model = $this->embeddings->modelName();
            $text = new ProductEmbeddingText(Category::query()->get(['id', 'name', 'parent_id'])->keyBy('id'));

            $products = Product::query()->where('is_active', true)->orderBy('id')->get();

            $existing = ProductEmbedding::query()->where('model', $model)->pluck('hash', 'product_id');

            $pending = [];
            foreach ($products as $product) {
                $content = $text->for($product);
                $hash = hash('sha256', $model."\n".$content);

                if ($all || ($existing[$product->id] ?? null) !== $hash) {
                    $pending[] = ['product_id' => $product->id, 'text' => $content, 'hash' => $hash];
                }
            }

            $vectors = $this->embeddings->embedMany(array_column($pending, 'text'), $progress);
            $now = Carbon::now();

            foreach ($pending as $index => $row) {
                DB::statement(<<<'SQL'
                    INSERT INTO product_embeddings (store_id, product_id, text, hash, embedding, model, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?::vector, ?, ?, ?)
                    ON CONFLICT (product_id, model) DO UPDATE
                    SET text = EXCLUDED.text, hash = EXCLUDED.hash, embedding = EXCLUDED.embedding, store_id = EXCLUDED.store_id,
                        updated_at = EXCLUDED.updated_at
                SQL, [$store->id, $row['product_id'], $row['text'], $row['hash'], Vector::literal($vectors[$index]), $model, $now, $now]);
            }

            $removed = ProductEmbedding::query()
                ->where(fn ($query) => $query->where('model', '!=', $model)->orWhereNotIn('product_id', $products->pluck('id')))
                ->delete();

            return [
                'embedded' => count($pending),
                'unchanged' => $products->count() - count($pending),
                'removed' => $removed,
                'total' => $products->count(),
            ];
        });
    }
}
