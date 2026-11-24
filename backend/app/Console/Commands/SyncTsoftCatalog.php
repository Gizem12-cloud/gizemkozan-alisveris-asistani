<?php

namespace App\Console\Commands;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSource;
use App\Console\Commands\Concerns\SyncsCatalog;
use App\Models\Store;
use App\Tenancy\StoreContext;
use Illuminate\Console\Command;

// Platforma göre genel komut catalog:sync; bu komut T-Soft'a özel kalır (adres argümanı, CatalogSource bağlaması).
class SyncTsoftCatalog extends Command
{
    use SyncsCatalog;

    protected $signature = 'tsoft:sync-catalog
        {store : Mağazanın ID\'si}
        {url? : Mağazanın adresi (ör. https://magaza.tsoft.biz); verilirse mağazaya kaydedilir}';

    protected $description = 'Bir T-Soft mağazasının kataloğunu vitrin API\'sinden okuyup mağazanın kayıtlarına yazar';

    public function handle(CatalogSource $source, CatalogImporter $importer): int
    {
        $store = Store::find($this->argument('store'));

        if (! $store) {
            $this->error("Mağaza bulunamadı: {$this->argument('store')}");

            return self::FAILURE;
        }

        // Platform kontrolü her şeyden önce: başka platformun mağazasına istek de kayıt da yok.
        if ($store->platform !== 'tsoft') {
            $this->error("Mağaza {$store->id} T-Soft mağazası değil (platform: {$store->platform}). Hiçbir şey yazılmadı.");

            return self::FAILURE;
        }

        $url = $this->argument('url') !== null
            ? $this->normalizeUrl($this->argument('url'))
            : $store->catalog_url;

        if ($url === null) {
            $this->error('Katalog adresi yok: adres verin (tsoft:sync-catalog {store} https://magaza.tsoft.biz). Hiçbir şey yazılmadı.');

            return self::FAILURE;
        }

        return app(StoreContext::class)->run($store, fn () => $this->syncCatalog($store, $source, $url, $importer));
    }

    // Kayıtlı biçim: şema + host (+ varsa yol), sonda "/" yok. http/https dışı → null.
    private function normalizeUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && parse_url($url, PHP_URL_HOST) ? $url : null;
    }
}
