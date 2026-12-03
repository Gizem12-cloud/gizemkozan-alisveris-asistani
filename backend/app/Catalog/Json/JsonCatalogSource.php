<?php

namespace App\Catalog\Json;

use App\Catalog\CatalogFetchException;
use App\Catalog\CatalogSnapshot;
use App\Catalog\CatalogSource;
use App\Catalog\CategoryData;
use App\Catalog\ProductData;
use App\Catalog\VariantColor;
use App\Catalog\VariantData;
use App\Models\Store;
use Illuminate\Support\Str;
use JsonException;

// Kataloğu bir JSON dosyasından okur (yerel test mağazası; ileride aynı dosyadan T-Soft CSV'leri üretilecek).
// Biçim: {"color_options"?: [ad, …], "categories": [{id, name, parent}], "products": [{id, name, category, brand?,
// price, stock | variants: [{id, options: {ad: değer}, stock, price?}]}]}. Fiyatlar KDV dahil. Dosyada stok ADEDİ
// tutulur, senkron var/yok'a indirger (vitrin API'si gibi). Sadece yapı denetlenir (kaynak her katalog için genel
// kalır); bir kayıt bile bozuksa CatalogFetchException — hiçbir şey yazılmaz, pasifleştirilmez.
class JsonCatalogSource implements CatalogSource
{
    // $location: dosya yolu; göreli ise proje köküne (base_path) göre — kayıtlı yol makineden bağımsız kalır.
    public function fetch(Store $store, string $location): CatalogSnapshot
    {
        $data = $this->read($location);
        $colorOptions = $this->colorOptions($data);

        $categories = $this->categories($data['categories']);
        $categoryIds = array_flip(array_map(fn (CategoryData $category) => $category->externalId, $categories));

        $products = [];
        $productIds = [];
        $slugs = [];

        foreach ($data['products'] as $index => $item) {
            $product = $this->product($item, 'ürün #'.($index + 1), $categoryIds, $colorOptions);

            if (isset($productIds[$product->externalId])) {
                throw new CatalogFetchException("ürün {$product->externalId}: id iki kez geçiyor");
            }

            // products.slug mağaza içinde tekil; DB hatası yerine okunur bir hata.
            if (isset($slugs[$product->slug])) {
                throw new CatalogFetchException("ürün {$product->externalId}: adı ürün {$slugs[$product->slug]} ile aynı ({$product->slug})");
            }

            $productIds[$product->externalId] = true;
            $slugs[$product->slug] = $product->externalId;
            $products[] = $product;
        }

        return new CatalogSnapshot($categories, $products);
    }

    private function read(string $location): array
    {
        $path = str_starts_with($location, '/') ? $location : base_path($location);

        if (! is_file($path) || ! is_readable($path)) {
            throw new CatalogFetchException("katalog dosyası bulunamadı: {$location}");
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new CatalogFetchException("katalog dosyası geçerli JSON değil ({$location}): {$e->getMessage()}", previous: $e);
        }

        foreach (['categories', 'products'] as $key) {
            if (! is_array($data) || ! is_array($data[$key] ?? null) || ! array_is_list($data[$key])) {
                throw new CatalogFetchException("katalog dosyasında \"{$key}\" listesi yok ({$location})");
            }
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private function colorOptions(array $data): array
    {
        $names = $data['color_options'] ?? ['Renk'];

        if (! is_array($names) || ! array_is_list($names) || $names === []
            || array_filter($names, fn ($name) => ! is_string($name) || trim($name) === '') !== []) {
            throw new CatalogFetchException('color_options boş olmayan metinlerden oluşan bir liste olmalı');
        }

        return $names;
    }

    /**
     * @return list<CategoryData>
     */
    private function categories(array $items): array
    {
        $categories = [];

        foreach ($items as $index => $item) {
            $id = $this->requiredId($item, 'id', 'kategori #'.($index + 1));
            $label = "kategori {$id}";

            if (isset($categories[$id])) {
                throw new CatalogFetchException("{$label}: id iki kez geçiyor");
            }

            $parent = $item['parent'] ?? null;

            $categories[$id] = new CategoryData(
                externalId: $id,
                name: $this->requiredString($item, 'name', $label),
                // Addan değil id'den: aynı adlı kategoriler (iki "Tişört") mağaza içinde çakışmasın.
                slug: Str::slug($id) ?: $id,
                parentExternalId: $parent === null ? null : $this->requiredId($item, 'parent', $label),
                isActive: true,
            );
        }

        foreach ($categories as $id => $category) {
            if ($category->parentExternalId !== null && ! isset($categories[$category->parentExternalId])) {
                throw new CatalogFetchException("kategori {$id}: ebeveyn {$category->parentExternalId} yok");
            }
        }

        return array_values($categories);
    }

    /**
     * @param  array<string, int>  $categoryIds
     * @param  list<string>  $colorOptions
     */
    private function product(mixed $item, string $label, array $categoryIds, array $colorOptions): ProductData
    {
        $id = $this->requiredId($item, 'id', $label);
        $label = "ürün {$id}";
        $name = $this->requiredString($item, 'name', $label);
        $category = $this->requiredId($item, 'category', $label);

        if (! isset($categoryIds[$category])) {
            throw new CatalogFetchException("{$label}: kategori {$category} yok");
        }

        $brand = $item['brand'] ?? null;

        if ($brand !== null && (! is_string($brand) || trim($brand) === '')) {
            throw new CatalogFetchException("{$label}: brand boş olmayan bir metin ya da null olmalı");
        }

        $rawVariants = $item['variants'] ?? [];

        if (! is_array($rawVariants) || ! array_is_list($rawVariants)) {
            throw new CatalogFetchException("{$label}: variants bir liste olmalı");
        }

        if ($rawVariants !== [] && array_key_exists('stock', $item)) {
            throw new CatalogFetchException("{$label}: varyantı olan üründe stok varyantlarda tutulur");
        }

        $variants = $this->variants($rawVariants, $label);
        $inStock = $variants === []
            ? $this->stock($item['stock'] ?? null, $label) > 0
            : array_filter($variants, fn (VariantData $variant) => $variant->inStock) !== [];

        return new ProductData(
            externalId: $id,
            name: $name,
            slug: Str::slug($name) ?: Str::slug($id),
            categoryExternalId: $category,
            price: $this->price($item['price'] ?? null, $label),
            brand: $brand,
            color: VariantColor::single($variants, $colorOptions),
            imageUrl: null,
            inStock: $inStock,
            variants: $variants,
            // G3: katalog dosyasında indirim alanı varsa (discount_price), yoksa indirimsiz.
            discountPrice: array_key_exists('discount_price', $item) && $item['discount_price'] !== null ? $this->price($item['discount_price'], $label) : null,
        );
    }

    /**
     * @return list<VariantData>
     */
    private function variants(array $items, string $productLabel): array
    {
        $variants = [];

        foreach ($items as $index => $item) {
            $id = $this->requiredId($item, 'id', "{$productLabel} varyant #".($index + 1));
            $label = "{$productLabel} varyant {$id}";

            if (isset($variants[$id])) {
                throw new CatalogFetchException("{$label}: id iki kez geçiyor");
            }

            $options = $item['options'] ?? null;

            if (! is_array($options) || $options === [] || array_is_list($options)) {
                throw new CatalogFetchException("{$label}: options {\"ad\": \"değer\"} biçiminde, boş olmayan bir nesne olmalı");
            }

            $optionList = [];
            foreach ($options as $name => $value) {
                if ((! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
                    throw new CatalogFetchException("{$label}: {$name} seçeneğinin değeri boş olmayan bir metin olmalı");
                }

                $optionList[] = ['name' => (string) $name, 'value' => (string) $value];
            }

            $variants[$id] = new VariantData(
                externalId: $id,
                options: $optionList,
                inStock: $this->stock($item['stock'] ?? null, $label) > 0,
                price: array_key_exists('price', $item) ? $this->price($item['price'], $label) : null,
                discountPrice: array_key_exists('discount_price', $item) && $item['discount_price'] !== null ? $this->price($item['discount_price'], $label) : null,
            );
        }

        return array_values($variants);
    }

    // Metin ya da tam sayı kimlik (JSON'da 12 de "12" de yazılabilir); metne çevrilir.
    private function requiredId(mixed $item, string $key, string $label): string
    {
        $value = is_array($item) ? ($item[$key] ?? null) : null;

        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            throw new CatalogFetchException("{$label}: {$key} boş olmayan bir metin olmalı");
        }

        return $value;
    }

    private function requiredString(mixed $item, string $key, string $label): string
    {
        $value = is_array($item) ? ($item[$key] ?? null) : null;

        if (! is_string($value) || trim($value) === '') {
            throw new CatalogFetchException("{$label}: {$key} boş olmayan bir metin olmalı");
        }

        return $value;
    }

    private function stock(mixed $value, string $label): int
    {
        if (! is_int($value) || $value < 0) {
            throw new CatalogFetchException("{$label}: stock 0 ya da daha büyük bir tam sayı olmalı");
        }

        return $value;
    }

    // KDV dahil, "799.00" biçimine çevrilir (ProductData sözleşmesi).
    private function price(mixed $value, string $label): string
    {
        if (! is_numeric($value) || (float) $value < 0) {
            throw new CatalogFetchException("{$label}: price 0 ya da daha büyük bir sayı olmalı");
        }

        return number_format((float) $value, 2, '.', '');
    }
}
