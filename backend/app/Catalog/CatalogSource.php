<?php

namespace App\Catalog;

use App\Models\Store;

// Bir e-ticaret platformundan mağaza kataloğunu okuyan kaynak. Platforma özel kod (uçlar, sayfalama,
// alan adları, KDV) uygulamada kalır; DB'ye yazma platformdan bağımsız CatalogImporter'da.
interface CatalogSource
{
    // Kataloğun TAMAMINI okur. Tek bir sayfa bile okunamazsa CatalogFetchException fırlatır —
    // yarım katalogla pasifleştirme yapılmasın diye kısmi sonuç döndürülmez.
    // $baseUrl: mağazanın catalog_url'i (T-Soft: mağaza adresi; JSON: dosya yolu).
    public function fetch(Store $store, string $baseUrl): CatalogSnapshot;
}
