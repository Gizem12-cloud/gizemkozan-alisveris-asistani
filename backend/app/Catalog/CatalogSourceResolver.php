<?php

namespace App\Catalog;

use App\Catalog\Json\JsonCatalogSource;
use App\Catalog\Tsoft\TsoftCatalogSource;
use App\Models\Store;

// Mağazanın platformuna göre katalog kaynağı (catalog:sync). Kaynak container'dan alınır; testte sahtesi bağlanabilir.
class CatalogSourceResolver
{
    private const SOURCES = [
        'tsoft' => TsoftCatalogSource::class,
        'json' => JsonCatalogSource::class,
    ];

    // Desteklenmeyen platform için null.
    public function for(Store $store): ?CatalogSource
    {
        $class = self::SOURCES[$store->platform] ?? null;

        return $class !== null ? app($class) : null;
    }
}
