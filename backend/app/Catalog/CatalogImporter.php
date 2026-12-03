<?php

namespace App\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

// Eksiksiz okunmuş bir kataloğu mağazanın kayıtlarına yazar. Platformdan bağımsız; sadece o mağazanın
// satırlarına dokunur (site kataloğu ve başka mağazalar etkilenmez).
class CatalogImporter
{
    /**
     * @return array{categories: int, products: int, variants: int, skipped: list<string>, deactivated: int, deactivated_categories: int, requires_product_page: int, price_requires_login: int, not_for_sale: int, discounted: int}
     */
    public function import(Store $store, CatalogSnapshot $snapshot): array
    {
        return DB::transaction(function () use ($store, $snapshot) {
            $categoryIds = $this->importCategories($store, $snapshot->categories);

            $variantCount = 0;
            $skipped = [];

            foreach ($snapshot->products as $data) {
                $categoryId = $categoryIds[$data->categoryExternalId] ?? null;

                // Kategorisi gelmeyen ürün (ör. pasif/gizli kategori) yazılamaz: category_id zorunlu.
                if ($categoryId === null) {
                    $skipped[] = $data->externalId;

                    continue;
                }

                $product = Product::firstOrNew(['store_id' => $store->id, 'external_id' => $data->externalId]);
                $product->fill([
                    'category_id' => $categoryId,
                    'name' => $data->name,
                    'slug' => $data->slug,
                    'price' => $data->price,
                    // Adet bilinmiyor: stok 1/0 sadece var/yok demek (check_stock adet söylemez).
                    'stock' => $data->inStock ? 1 : 0,
                    'brand' => $data->brand,
                    'color' => $data->color,
                    'image_url' => $data->imageUrl,
                    'page_url' => $data->pageUrl,
                    'is_active' => true,
                ]);

                // Ürün sayfası okunamadıysa (null) mevcut ürün önceki değerini korur; yeni ürün güvenli tarafta kalır:
                // müşteri ürün sayfasına gider, kişiselleştirme formu atlanmaz (06 Tur 5b, karar 2).
                if ($data->requiresProductPage !== null) {
                    $product->requires_product_page = $data->requiresProductPage;
                } elseif (! $product->exists) {
                    $product->requires_product_page = true;
                }

                // 7c-2: bayi girişine bağlı fiyat — sayfa okunamadıysa (null) mevcut ürün önceki değerini korur, yeni ürün false.
                if ($data->priceRequiresLogin !== null) {
                    $product->price_requires_login = $data->priceRequiresLogin;
                } elseif (! $product->exists) {
                    $product->price_requires_login = false;
                }

                // G3: satışa kapalı — sayfa okunamadıysa (null) mevcut ürün önceki değeri korur, yeni ürün false.
                if ($data->notForSale !== null) {
                    $product->not_for_sale = $data->notForSale;
                } elseif (! $product->exists) {
                    $product->not_for_sale = false;
                }

                // G3: indirimli fiyat — sayfa okunamadıysa mevcut ürün önceki değeri korur, yeni ürün indirimsiz.
                if ($data->discountKnown) {
                    $product->discount_price = $data->discountPrice;
                } elseif (! $product->exists) {
                    $product->discount_price = null;
                }

                $product->save();

                $variantCount += $this->importVariants($product, $data->variants, $data->discountKnown);
            }

            $deactivated = $this->deactivateMissingProducts($store, $snapshot);

            return [
                'categories' => count($categoryIds),
                'products' => count($snapshot->products) - count($skipped),
                'variants' => $variantCount,
                'skipped' => $skipped,
                'deactivated' => $deactivated,
                'deactivated_categories' => $this->deactivateMissingCategories($store, $snapshot),
                // Özet satırı için: sayı beklenmedik şekilde 0'a düşerse platformun işareti değişmiş olabilir.
                'requires_product_page' => Product::where('store_id', $store->id)
                    ->where('is_active', true)
                    ->where('requires_product_page', true)
                    ->count(),
                'price_requires_login' => Product::where('store_id', $store->id)
                    ->where('is_active', true)
                    ->where('price_requires_login', true)
                    ->count(),
                'not_for_sale' => Product::where('store_id', $store->id)
                    ->where('is_active', true)
                    ->where('not_for_sale', true)
                    ->count(),
                'discounted' => Product::where('store_id', $store->id)
                    ->where('is_active', true)
                    ->where(fn ($query) => $query->whereNotNull('discount_price')
                        ->orWhereHas('variants', fn ($variants) => $variants->whereNotNull('discount_price')))
                    ->count(),
            ];
        });
    }

    /**
     * @param  list<CategoryData>  $categories
     * @return array<string, int> external_id => bizim id
     */
    private function importCategories(Store $store, array $categories): array
    {
        $ids = [];

        // İki geçiş: kaynakta çocuk ebeveynden önce gelebiliyor.
        foreach ($categories as $data) {
            $ids[$data->externalId] = Category::updateOrCreate(
                ['store_id' => $store->id, 'external_id' => $data->externalId],
                ['name' => $data->name, 'slug' => $data->slug, 'is_active' => $data->isActive]
            )->id;
        }

        foreach ($categories as $data) {
            Category::whereKey($ids[$data->externalId])->update([
                'parent_id' => $data->parentExternalId !== null ? ($ids[$data->parentExternalId] ?? null) : null,
            ]);
        }

        return $ids;
    }

    /**
     * @param  list<VariantData>  $variants
     */
    private function importVariants(Product $product, array $variants, bool $discountKnown = true): int
    {
        $seen = [];

        foreach ($variants as $data) {
            // G3: indirim bilinmiyorsa (sayfa okunamadı) mevcut varyantın indirimi korunur, yeni varyant indirimsiz.
            $product->variants()->updateOrCreate(
                ['external_id' => $data->externalId],
                ['options' => $data->options, 'in_stock' => $data->inStock, 'price' => $data->price]
                    + ($discountKnown ? ['discount_price' => $data->discountPrice] : [])
            );
            $seen[] = $data->externalId;
        }

        $product->variants()->whereNotIn('external_id', $seen)->delete();

        return count($seen);
    }

    // Kaynakta artık görünmeyen ürünler pasifleşir. Snapshot zaten eksiksiz (CatalogSource sözleşmesi);
    // 0 ürün gelirse bu bir okuma sorunu olabilir, hiçbir şey pasifleşmez.
    private function deactivateMissingProducts(Store $store, CatalogSnapshot $snapshot): int
    {
        if ($snapshot->products === []) {
            return 0;
        }

        $seen = array_map(fn (ProductData $data) => $data->externalId, $snapshot->products);

        return Product::where('store_id', $store->id)
            ->where('is_active', true)
            ->whereNotIn('external_id', $seen)
            ->update(['is_active' => false]);
    }

    // Kaynakta artık görünmeyen kategoriler de pasifleşir: eşleştirmeden ve modele giden listeden düşer (silinen ya
    // da id'si değişen kategori aktif kalmasın). Ürünlerle aynı kural: 0 kategori gelirse hiçbir şey pasifleşmez.
    private function deactivateMissingCategories(Store $store, CatalogSnapshot $snapshot): int
    {
        if ($snapshot->categories === []) {
            return 0;
        }

        $seen = array_map(fn (CategoryData $data) => $data->externalId, $snapshot->categories);

        return Category::where('store_id', $store->id)
            ->where('is_active', true)
            ->whereNotIn('external_id', $seen)
            ->update(['is_active' => false]);
    }
}
