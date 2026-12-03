<?php

namespace App\Console\Commands\Concerns;

use App\Catalog\CatalogFetchException;
use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSource;
use App\Models\Store;

// catalog:sync ve tsoft:sync-catalog'un ortak akışı: oku, mağazanın kayıtlarına yaz, konumu kaydet, özeti yaz.
trait SyncsCatalog
{
    protected function syncCatalog(Store $store, CatalogSource $source, string $location, CatalogImporter $importer): int
    {
        try {
            $snapshot = $source->fetch($store, $location);
        } catch (CatalogFetchException $e) {
            $this->error('Katalog okunamadı, hiçbir şey yazılmadı ve pasifleştirilmedi: '.$e->getMessage());

            return self::FAILURE;
        }

        $result = $importer->import($store, $snapshot);

        // Konum sadece başarılı okumadan sonra kaydedilir (yanlış adres/yol mağazaya yazılmasın).
        if ($store->catalog_url !== $location) {
            $store->update(['catalog_url' => $location]);
        }

        $this->info("{$store->name}: {$result['categories']} kategori, {$result['products']} ürün, {$result['variants']} varyant; "
            ."{$result['deactivated']} ürün, {$result['deactivated_categories']} kategori pasifleştirildi.");

        if ($result['requires_product_page'] > 0) {
            $this->info("{$result['requires_product_page']} ürün ürün sayfasında seçim istiyor (kartta \"Ürün sayfasında seç\").");
        }

        if (($result['price_requires_login'] ?? 0) > 0) {
            $this->info("{$result['price_requires_login']} ürünün fiyatı bayi girişiyle görünüyor (kartta fiyat ve \"Sepete ekle\" yok).");
        }

        // G3: satışa kapalı ve indirimli ürün sayısı (sayı beklenmedik şekilde 0'a düşerse platformun işareti değişmiş olabilir).
        if (($result['not_for_sale'] ?? 0) > 0) {
            $this->info("{$result['not_for_sale']} ürün satışa kapalı (kartta fiyat ve \"Sepete ekle\" yok).");
        }
        if (($result['discounted'] ?? 0) > 0) {
            $this->info("{$result['discounted']} üründe indirimli fiyat var.");
        }

        $unreadPages = count(array_filter($snapshot->products, fn ($product) => $product->requiresProductPage === null));
        if ($unreadPages > 0) {
            $this->warn("{$unreadPages} ürünün sayfası okunamadı; mevcut ürünler önceki değerini korudu, yeni ürünler \"Ürün sayfasında seç\" aldı.");
        }

        if ($result['skipped'] !== []) {
            $this->warn('Kategorisi gelmediği için atlanan ürünler: '.implode(', ', $result['skipped']));
        }

        if ($snapshot->products === []) {
            $this->warn('Kaynak 0 ürün döndü; hiçbir ürün pasifleştirilmedi.');
        }

        return self::SUCCESS;
    }
}
