<?php

namespace App\Search;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Collection;

// Mimari revizyon 4: ürünün gömülecek metni — ad, kategori yolu, özellikler, açıklama. Fiyat, stok, renk ve beden
// listesi YOK: fiyat / stok sık değişir (her değişimde yeniden gömmek gerekirdi); renk ve beden yapılandırılmış süzgeçle
// aranır, beden listesi ("XS, S, M, L, XL") ölçümde benzerliği bulandırdı (KARARLAR → 4). Kategori yolu ağaçtan.
final class ProductEmbeddingText
{
    /** @param Collection<int, Category> $categories mağazanın bütün kategorileri, id'ye göre */
    public function __construct(private readonly Collection $categories)
    {
    }

    public function for(Product $product): string
    {
        $parts = [trim($product->name).'.'];

        $path = $this->path($product->category_id);
        if ($path !== '') {
            $parts[] = "{$path}.";
        }
        if (filled($product->brand) && ! str_contains(mb_strtolower($product->name), mb_strtolower((string) $product->brand))) {
            $parts[] = "Marka: {$product->brand}.";
        }

        foreach ((array) ($product->features ?? []) as $key => $value) {
            if (is_scalar($value) && filled($value)) {
                $parts[] = (is_string($key) ? "{$key}: " : '').$value.'.';
            }
        }

        if (filled($product->description)) {
            $parts[] = mb_substr(trim(strip_tags((string) $product->description)), 0, 1500);
        }

        return implode(' ', $parts);
    }

    private function path(?int $categoryId): string
    {
        $names = [];
        $seen = [];

        while ($categoryId !== null && ($category = $this->categories->get($categoryId)) !== null && ! isset($seen[$categoryId])) {
            $seen[$categoryId] = true;
            array_unshift($names, $category->name);
            $categoryId = $category->parent_id;
        }

        return implode(' > ', $names);
    }
}
