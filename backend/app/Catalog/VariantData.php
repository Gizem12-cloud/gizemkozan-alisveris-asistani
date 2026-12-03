<?php

namespace App\Catalog;

final class VariantData
{
    /**
     * @param  list<array{name: string, value: string}>  $options  sıralı
     */
    public function __construct(
        public readonly string $externalId,
        public readonly array $options,
        public readonly bool $inStock,
        public readonly ?string $price = null, // KDV dahil; null = ürünün fiyatı geçerli
        public readonly ?string $discountPrice = null, // Gün işi G3: indirimli fiyat (KDV dahil); null = indirim yok
    ) {
    }
}
