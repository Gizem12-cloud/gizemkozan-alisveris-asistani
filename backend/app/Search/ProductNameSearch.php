<?php

namespace App\Search;

use App\Models\Store;

// Mağaza kataloğunda ürünü adına göre bulma (06 Tur 7). Bugün PostgresProductNameSearch; Typesense geçişinde
// (SONRA.md) bu arayüzün Typesense uygulaması yazılır, çağıran kod değişmez.
interface ProductNameSearch
{
    // Adı sorguya uyan aktif ürünlerin kimlikleri (bizim DB kimliği), en fazla $limit tane.
    /**
     * @return list<int>
     */
    public function find(Store $store, ProductNameQuery $query, int $limit = 5): array;

    // Sadece mağazanın en az bir aktif ürün adında geçen parçalar ("ürün 1 i almak isityorum" → "urun", "1"):
    // hiçbir adda geçmeyen kelime (yazım hatası, dolgu) ürün adı sayılmaz, eşleşmeyi bozmaz.
    public function knownTokens(Store $store, ProductNameQuery $query): ProductNameQuery;
}
