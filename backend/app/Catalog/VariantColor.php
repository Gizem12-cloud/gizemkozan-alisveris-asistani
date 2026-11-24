<?php

namespace App\Catalog;

// Ürünün tek rengi, platformdan bağımsız (05 karar 6): renk seçeneği (adları büyük/küçük harf duyarsız) bütün
// varyantlarda tek bir değerse o renk; çok renkli ya da renk seçeneği yoksa null. T-Soft ve JSON kaynağı aynı kuralı
// kullanır — bot renk sözlüğünü bu alandan öğreniyor (ChatTools::matchColor).
final class VariantColor
{
    /**
     * @param  list<VariantData>  $variants
     * @param  list<string>  $colorOptionNames
     */
    public static function single(array $variants, array $colorOptionNames): ?string
    {
        $names = array_map(fn (string $name) => mb_strtolower($name), $colorOptionNames);
        $colors = [];

        foreach ($variants as $variant) {
            foreach ($variant->options as $option) {
                if (in_array(mb_strtolower($option['name']), $names, true)) {
                    $colors[$option['value']] = true;
                }
            }
        }

        return count($colors) === 1 ? (string) array_key_first($colors) : null;
    }
}
