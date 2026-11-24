<?php

namespace App\Mcp\Tools;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('kategori_agaci')]
#[Description('Mağazanın aktif kategori ağacı; her düğümde altındakiler dahil aktif + stoktaki ürün sayısı.')]
#[IsReadOnly]
#[IsIdempotent]
class KategoriAgaci extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema);
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        $categories = Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'parent_id']);
        $direct = Product::query()->where('is_active', true)->where('stock', '>', 0)
            ->selectRaw('category_id, COUNT(*) AS n')->groupBy('category_id')->pluck('n', 'category_id');
        $children = $categories->groupBy(fn (Category $c) => $c->parent_id ?? 0);
        $ids = $categories->pluck('id')->flip();

        $node = function (Category $category, int $depth) use (&$node, $children, $direct): array {
            $sub = $depth < 10 ? ($children[$category->id] ?? collect())->map(fn (Category $child) => $node($child, $depth + 1))->values()->all() : [];

            return array_filter([
                'id' => $category->id,
                'ad' => $category->name,
                'urun_sayisi' => (int) ($direct[$category->id] ?? 0) + array_sum(array_column($sub, 'urun_sayisi')),
                'alt' => $sub ?: null,
            ], fn ($value) => $value !== null);
        };

        // Kökler: üst kategorisi olmayan ya da üstü pasif olanlar.
        $tree = $categories->filter(fn (Category $c) => $c->parent_id === null || ! $ids->has($c->parent_id))
            ->map(fn (Category $c) => $node($c, 0))->values()->all();

        return Response::structured(['magaza' => $store->name, 'kategoriler' => $tree]);
    }
}
