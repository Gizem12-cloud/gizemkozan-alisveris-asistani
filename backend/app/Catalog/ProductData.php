<?php

namespace App\Catalog;

final class ProductData
{
    /**
     * @param  list<VariantData>  $variants
     */
    public function __construct(
        public readonly string $externalId,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $categoryExternalId,
        public readonly string $price, // KDV dahil, "799.00" biçiminde
        public readonly ?string $brand,
        public readonly ?string $color, // tek renkliyse; çok renkli ya da bilinmiyorsa null
        public readonly ?string $imageUrl, // platformun mutlak adresi (bizim adresimizden üretilmez)
        public readonly bool $inStock, // vitrin API'leri adet vermiyor, sadece var/yok
        public readonly array $variants = [],
        public readonly ?string $pageUrl = null, // mağaza içindeki göreli yol ("/ornek-urun-9"); sayfası yoksa null
        // Sepete ekleme ürün sayfasında mı yapılmalı (ör. kişiselleştirme formu). null: sayfa okunamadı, bilinmiyor —
        // importer mevcut üründe önceki değeri korur, yeni üründe güvenli tarafı (true) seçer (06 Tur 5b, karar 2).
        public readonly ?bool $requiresProductPage = false,
        // Gece işi 7c-2: fiyat bayi girişiyle görünüyor (sitede misafire fiyat ve "Sepete Ekle" yok). null: sayfa okunamadı —
        // importer mevcut üründe önceki değeri korur, yeni üründe false.
        public readonly ?bool $priceRequiresLogin = false,
        // Gün işi G3: indirimli fiyat (KDV dahil; null = indirim yok). $discountKnown false: sayfa okunamadı — importer
        // mevcut üründe (ve varyantlarında) önceki değeri korur, yeni ürün indirimsiz.
        public readonly ?string $discountPrice = null,
        public readonly bool $discountKnown = true,
        // Gün işi G3: satışa kapalı (sitede fiyat ve "Sepete Ekle" yok, bayi uyarısı yok). null: sayfa okunamadı.
        public readonly ?bool $notForSale = false,
    ) {
    }
}
