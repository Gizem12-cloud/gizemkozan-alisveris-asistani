<?php

namespace App\Catalog;

// Bir kaynaktan eksiksiz okunmuş katalog (platformdan bağımsız biçim).
final class CatalogSnapshot
{
    /**
     * @param  list<CategoryData>  $categories
     * @param  list<ProductData>  $products
     */
    public function __construct(
        public readonly array $categories,
        public readonly array $products,
    ) {
    }
}
