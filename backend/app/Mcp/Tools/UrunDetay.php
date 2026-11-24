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

#[Name('urun_detay')]
#[Description('Bir ürünün ayrıntısı: kategori yolu, marka, fiyat, stok durumu, varyantlar (renk / beden seçenekleri, stokta mı, varyant fiyatı).')]
#[IsReadOnly]
#[IsIdempotent]
class UrunDetay extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema) + ['urun_id' => $schema->integer()->min(1)->description('Ürün kimliği (urun_ara sonucundaki id)')->required()];
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        $product = Product::query()->with(['variants' => fn ($query) => $query->orderBy('id')])->find((int) $request->get('urun_id'));

        if ($product === null) {
            return Response::error('Bu mağazada böyle bir ürün yok: '.$request->get('urun_id'));
        }

        $path = [];
        for ($category = Category::query()->find($product->category_id), $guard = 0; $category !== null && $guard < 10; $guard++) {
            array_unshift($path, $category->name);
            $category = $category->parent_id !== null ? Category::query()->find($category->parent_id) : null;
        }
        $base = $store->platform === 'tsoft' ? rtrim((string) $store->catalog_url, '/') : null;

        return Response::structured([
            'id' => $product->id,
            'ad' => $product->name,
            'marka' => $product->brand,
            'kategori_yolu' => implode(' > ', $path),
            'fiyat' => (float) $product->price,
            'aktif' => (bool) $product->is_active,
            'stokta' => $product->stock > 0,
            'sayfa' => $base !== null && $product->page_url ? $base.$product->page_url : null,
            'varyantlar' => $product->variants->map(fn ($variant) => [
                'secenekler' => collect($variant->options)->mapWithKeys(fn ($option) => [$option['name'] => $option['value']])->all(),
                'stokta' => (bool) $variant->in_stock,
                'fiyat' => $variant->price !== null ? (float) $variant->price : (float) $product->price,
            ])->all(),
        ]);
    }
}
