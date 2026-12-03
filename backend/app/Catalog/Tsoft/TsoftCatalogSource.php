<?php

namespace App\Catalog\Tsoft;

use App\Catalog\CatalogFetchException;
use App\Catalog\CatalogSnapshot;
use App\Catalog\CatalogSource;
use App\Catalog\CategoryData;
use App\Catalog\ProductData;
use App\Catalog\VariantColor;
use App\Catalog\VariantData;
use App\Models\Store;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// T-Soft vitrin API'si (/api/v3/storefront/{sürüm}/…): token gerektirmeyen, herkese açık, salt okunur.
// JSON:API; page[number] + page[size] (en fazla 100), meta.page.lastPage. Biçim 05 Tur 0'da (2026-10-06,
// 2026-10-12) demo mağazada gözlendi; ayrıntı STATE.md → Yol haritası → 05. Resmi belge:
// https://developer.tsoft.com.tr/storefront-api/genel-bakis. 06 Tur 5b: ayrıca her ürünün herkese açık sayfası
// okunur (kişiselleştirme işareti, KURALLAR).
class TsoftCatalogSource implements CatalogSource
{
    private const PAGE_SIZE = 100;

    // Bozuk bir "lastPage" sonsuz döngüye sokmasın.
    private const MAX_PAGES = 500;

    public function fetch(Store $store, string $baseUrl): CatalogSnapshot
    {
        $root = rtrim($baseUrl, '/').'/api/v3/storefront/'.config('services.tsoft.storefront_version');

        $categories = array_map(
            fn (array $item) => $this->category($item),
            $this->readAllPages("{$root}/categories", [])['data']
        );

        // Görseller ürün listesiyle aynı istekte (include=images, resmi belge); ayrı istek yok.
        $productPages = $this->readAllPages("{$root}/products", ['include' => 'variants,images', 'sort' => 'id']);
        $variantsByProduct = $this->variantsByProduct($productPages['included']);
        $imagesById = $this->imagesById($productPages['included']);

        $products = array_map(
            fn (array $item) => $this->product(
                $item,
                $variantsByProduct[(string) $item['id']] ?? [],
                $imagesById,
                rtrim($baseUrl, '/'),
            ),
            $productPages['data']
        );

        return new CatalogSnapshot($categories, $products);
    }

    /**
     * @return array{data: list<array>, included: list<array>}
     */
    private function readAllPages(string $url, array $query): array
    {
        $data = [];
        $included = [];
        $page = 1;

        do {
            try {
                // JSON:API türü: "application/json" isteği 406 alıyor (demo mağazada doğrulandı, 2026-10-12).
                $response = Http::accept('application/vnd.api+json')
                    ->timeout(30)
                    ->get($url, [...$query, 'page' => ['number' => $page, 'size' => self::PAGE_SIZE]]);
            } catch (ConnectionException $e) {
                throw new CatalogFetchException("{$url} sayfa {$page} okunamadı: {$e->getMessage()}", previous: $e);
            }

            if (! $response->successful() || ! is_array($response->json('data'))) {
                throw new CatalogFetchException("{$url} sayfa {$page} okunamadı (HTTP {$response->status()}).");
            }

            array_push($data, ...$response->json('data'));
            array_push($included, ...($response->json('included') ?? []));
            $lastPage = (int) ($response->json('meta.page.lastPage') ?? 1);
            $page++;
        } while ($page <= $lastPage && $page <= self::MAX_PAGES);

        return ['data' => $data, 'included' => $included];
    }

    private function category(array $item): CategoryData
    {
        $attributes = $item['attributes'] ?? [];
        $parentId = (string) ($attributes['parentId'] ?? '0');

        return new CategoryData(
            externalId: (string) $item['id'],
            name: (string) ($attributes['name'] ?? ''),
            slug: (string) ($attributes['slug'] ?? $item['id']),
            parentExternalId: $parentId === '0' || $parentId === '' ? null : $parentId,
            isActive: (bool) ($attributes['isActive'] ?? true),
        );
    }

    /**
     * @param  list<array>  $variants  bu ürünün included içindeki varyantları
     * @param  array<string, array>  $imagesById  included içindeki product-images, id => attributes
     */
    private function product(array $item, array $variants, array $imagesById, string $storeUrl): ProductData
    {
        $attributes = $item['attributes'] ?? [];
        $vatIncluded = (bool) ($attributes['vatIncluded'] ?? true);
        $vatRate = (float) ($attributes['vatRate'] ?? 0);

        $externalId = (string) $item['id'];
        $slug = (string) ($attributes['slug'] ?? $item['id']);
        // Ürün sayfası /{slug} (canonical adres, demo mağaza 2026-10-19). Göreli: müşteri www'lu ya da www'suz hangi
        // adresteyse orada kalır, mağaza oturumu kaybolmaz.
        $pageUrl = '/'.ltrim($slug, '/');
        $listPrice = $this->grossPrice($attributes['price']['amount'] ?? '0', $vatIncluded, $vatRate);
        $page = $this->readProductPage($storeUrl.$pageUrl, $externalId, $listPrice);

        $variantData = array_map(fn (array $variant) => new VariantData(
            externalId: (string) $variant['id'],
            options: array_values(array_map(
                fn (array $option) => ['name' => (string) $option['name'], 'value' => (string) $option['value']],
                $variant['attributes']['options'] ?? []
            )),
            inStock: (bool) ($variant['attributes']['inStock'] ?? false),
            price: isset($variant['attributes']['price']['amount'])
                ? $this->grossPrice($variant['attributes']['price']['amount'], $vatIncluded, $vatRate)
                : null,
            discountPrice: self::variantDiscount((string) $variant['id'], isset($variant['attributes']['price']['amount'])
                ? $this->grossPrice($variant['attributes']['price']['amount'], $vatIncluded, $vatRate) : null, $listPrice, $page),
        ), $variants);

        return new ProductData(
            externalId: $externalId,
            name: (string) ($attributes['name'] ?? ''),
            slug: $slug,
            categoryExternalId: (string) ($attributes['categoryId'] ?? ''),
            price: $listPrice,
            brand: ($attributes['brand'] ?? '') !== '' ? (string) $attributes['brand'] : null,
            color: VariantColor::single($variantData, config('services.tsoft.color_option_names', ['Renk'])),
            imageUrl: $this->cardImage($item, $imagesById)
                ?? (($attributes['image'] ?? '') !== '' ? (string) $attributes['image'] : null),
            inStock: (bool) ($attributes['availableForSale'] ?? false),
            variants: $variantData,
            pageUrl: $pageUrl,
            requiresProductPage: $page['requires_product_page'],
            priceRequiresLogin: $page['price_requires_login'],
            discountPrice: $page['product_discount'],
            discountKnown: $page['read'],
            notForSale: $page['not_for_sale'],
        );
    }

    /**
     * @return array<string, array> product-images id => attributes
     */
    private function imagesById(array $included): array
    {
        $images = [];

        foreach ($included as $resource) {
            if (($resource['type'] ?? null) === 'product-images' && isset($resource['id'])) {
                $images[(string) $resource['id']] = $resource['attributes'] ?? [];
            }
        }

        return $images;
    }

    // Kart fotoğrafı: galerinin ilk görselinin küçük boyu (smallUrl). Görsel kaydında ürün kimliği yok; ürüne bağlantı
    // ürünün images ilişkisinde. İlk görsel = en küçük sortOrder; sortOrder eşit olabiliyor (demo 781'de üç görsel 1),
    // o zaman en küçük id — demo mağazanın 15 ürününde ana görsele (image) denk geldi (2026-10-19). Galeri yoksa null.
    private function cardImage(array $item, array $imagesById): ?string
    {
        $candidates = [];

        foreach ($item['relationships']['images']['data'] ?? [] as $ref) {
            $id = (string) ($ref['id'] ?? '');
            $url = $imagesById[$id]['smallUrl'] ?? $imagesById[$id]['mediumUrl'] ?? $imagesById[$id]['url'] ?? '';

            if ($url !== '') {
                $candidates[] = ['order' => (int) ($imagesById[$id]['sortOrder'] ?? PHP_INT_MAX), 'id' => (int) $id, 'url' => (string) $url];
            }
        }

        usort($candidates, fn (array $a, array $b) => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);

        return $candidates[0]['url'] ?? null;
    }

    // Kişiselleştirme formu (06 karar K): vitrin API'si bu ürünleri ayırt etmiyor; ürün sayfasında kendi kimliğini
    // taşıyan `data-toggle="personalization"` öğesi var (v4 teması: data-product="780" data-form="16"; ürün paketi
    // 781 de aynı işaretle). Başka bir ürünün formu (data-product farklı) sayılmaz. Herkese açık sayfa, oturumsuz ve
    // çerezsiz okunur. Okunamazsa null (bilinmiyor): senkron düşmez, importer karar verir.
    // Ürün sayfası bir kez okunur (GET, oturumsuz): kişiselleştirme işareti (Tur 5b), bayi girişi uyarısı (gece işi 7c-2),
    // indirimli fiyat ve satışa kapalı ürün (gün işi G3). Okunamazsa hepsi bilinmiyor (null / read false).
    /** @return array{read: bool, requires_product_page: ?bool, price_requires_login: ?bool, not_for_sale: ?bool, product_discount: ?string, variant_discounts: array<string, string>, page_variants: list<string>} */
    private function readProductPage(string $url, string $externalId, string $listPrice): array
    {
        $unknown = ['read' => false, 'requires_product_page' => null, 'price_requires_login' => null, 'not_for_sale' => null,
            'product_discount' => null, 'variant_discounts' => [], 'page_variants' => []];
        try {
            $response = Http::accept('text/html')
                ->withOptions(['decode_content' => 'gzip']) // sayfa ~240 kB, gzip ile ~42 kB
                ->timeout(15)
                ->get($url);
        } catch (ConnectionException) {
            return $unknown;
        }

        if (! $response->successful()) {
            return $unknown;
        }

        $html = $response->body();

        return [
            'read' => true,
            'requires_product_page' => $this->requiresProductPage($html, $externalId),
            'price_requires_login' => self::priceRequiresLogin($html),
            'not_for_sale' => self::notForSale($html),
            'product_discount' => self::productDiscount($html, $externalId, $listPrice),
            'variant_discounts' => self::variantDiscounts($html, $externalId),
            'page_variants' => array_map('strval', array_keys(self::variantTags($html, $externalId))),
        ];
    }

    // Varyantın indirimi: sayfada görünen varyant sayfadaki değeri alır (indirimli ya da indirimsiz — 779'da 763 indirimsiz);
    // sayfada görünmeyen varyant ürünün indirimini, yalnız kendi fiyatı yoksa ya da liste fiyatı ürünün liste fiyatına
    // eşitse alır (788: ürün 999,90 → 799,90, görünmeyen bedenler de 999,90); farklı fiyatlı görünmeyen varyant indirimsiz
    // sayılır (779'un 128 / 256 / 512 GB'ları — bilinmiyor).
    /** @param array{read: bool, product_discount: ?string, variant_discounts: array<string, string>, page_variants: list<string>} $page */
    public static function variantDiscount(string $variantId, ?string $variantPrice, string $listPrice, array $page): ?string
    {
        if (in_array($variantId, $page['page_variants'] ?? [], true)) {
            return $page['variant_discounts'][$variantId] ?? null;
        }
        if (($page['product_discount'] ?? null) !== null && ($variantPrice === null || abs((float) $variantPrice - (float) $listPrice) < 0.01)) {
            return $page['product_discount'];
        }

        return null;
    }

    // Gün işi G3 — TEMAYA ÖZGÜ (v4 "Tailwind Theme", demo mağaza 2026-12-01; KARARLAR → Gün işi → G3): ana ürün bloğu
    // (h1#product-title ile gizli #product-id arası; priceRequiresLogin ile aynı blok).
    private static function mainBlock(string $html): ?string
    {
        $start = strpos($html, 'id="product-title"');
        $end = $start === false ? false : strpos($html, 'id="product-id"', $start);

        return $start === false || $end === false ? null : substr($html, $start, $end - $start);
    }

    // Satışa kapalı: ana blokta fiyat (data-toggle="price-sell-vat") da "Sepete Ekle" (data-toggle="add-to-cart") da yok ve
    // bayi uyarısı yok (778 "Tanıtım Ürünü"). Stoksuz ürünün fiyatı görünür → satışa kapalı sayılmaz. Blok yoksa false.
    public static function notForSale(string $html): bool
    {
        $block = self::mainBlock($html);
        if ($block === null) {
            return false;
        }

        return ! str_contains($block, 'data-toggle="price-sell-vat"') && ! str_contains($block, 'data-toggle="add-to-cart"')
            && ! self::priceRequiresLogin($html);
    }

    // Varyant indirimi: ana bloktaki seçenek öğeleri (data-subproduct-id = varyant kimliği, data-pid = ürün kimliği) KDV
    // hariç indirimli (data-price) ve indirimsiz (data-not-discounted) fiyatı ayrı taşır; data-price daha düşükse KDV'li
    // (data-vat) indirimli fiyat. Sayfa yalnız seçicilerde görünen varyantları taşır (779'da 16 varyantın 8'i): görünmeyen
    // varyant için variantDiscount. Ürün sayfasındaki "Sepette X TL" / "Havale fiyatı" (data-mop, ödeme yöntemine bağlı) indirim
    // sayılmaz — ana fiyat ve varyant fiyatı aynı kalır (783).
    /** @return array<string, string> varyant kimliği => "499.00" */
    public static function variantDiscounts(string $html, string $externalId): array
    {
        $discounts = [];
        foreach (self::variantTags($html, $externalId) as $variantId => $tag) {
            if ($tag['discounted'] !== null) {
                $discounts[$variantId] = $tag['discounted'];
            }
        }

        return $discounts;
    }

    // Ürün indirimi: (a) sayfanın schema.org verisi (ld+json Offer) üstü çizili fiyat (StrikethroughPrice) taşıyor ve Offer
    // fiyatı ondan düşükse Offer fiyatı (771: 499 / 699); (b) yoksa ana bloğun seçili (varsayılan) varyantı indirimliyse ve
    // indirimsiz fiyatı ürünün liste fiyatına eşitse onun indirimli fiyatı (779: 8.999 / 9.999). Değilse null.
    public static function productDiscount(string $html, string $externalId, string $listPrice): ?string
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $scripts);
        foreach ($scripts[1] as $json) {
            $data = json_decode($json, true);
            foreach (is_array($data) ? ($data['@graph'] ?? [$data]) : [] as $node) {
                if (! is_array($node) || ($node['@type'] ?? null) !== 'Product') {
                    continue;
                }
                $offer = $node['offers'] ?? null;
                $offer = is_array($offer) && array_is_list($offer) ? ($offer[0] ?? null) : $offer;
                $strike = is_array($offer) ? ($offer['priceSpecification'] ?? null) : null;
                if (is_array($strike) && str_contains((string) ($strike['priceType'] ?? ''), 'StrikethroughPrice')
                    && is_numeric($offer['price'] ?? null) && is_numeric($strike['price'] ?? null)
                    && (float) $offer['price'] < (float) $strike['price'] - 0.005) {
                    return number_format((float) $offer['price'], 2, '.', '');
                }
            }
        }

        foreach (self::variantTags($html, $externalId) as $tag) {
            if ($tag['selected'] && $tag['discounted'] !== null && abs((float) $tag['list'] - (float) $listPrice) < 0.01) {
                return $tag['discounted'];
            }
        }

        return null;
    }

    /** @return array<string, array{list: string, discounted: ?string, selected: bool}> */
    private static function variantTags(string $html, string $externalId): array
    {
        $block = self::mainBlock($html);
        if ($block === null) {
            return [];
        }
        preg_match_all('/<[^>]*\bdata-subproduct-id="([^"]*)"[^>]*>/s', $block, $tags, PREG_SET_ORDER);
        $variants = [];
        foreach ($tags as [$tag, $variantId]) {
            $attribute = fn (string $name) => preg_match('/\b'.$name.'="([^"]*)"/', $tag, $m) === 1 ? $m[1] : null;
            $price = $attribute('data-price');
            $notDiscounted = $attribute('data-not-discounted');
            if ($attribute('data-pid') !== $externalId || ! is_numeric($price) || ! is_numeric($notDiscounted)) {
                continue;
            }
            $vat = is_numeric($attribute('data-vat')) ? (float) $attribute('data-vat') : 0.0;
            $gross = fn (string $net) => number_format(round((float) $net * (1 + $vat / 100), 2), 2, '.', '');
            $variants[$variantId] = [
                'list' => $gross($notDiscounted),
                'discounted' => (float) $price < (float) $notDiscounted - 0.000001 ? $gross($price) : null,
                'selected' => ($variants[$variantId]['selected'] ?? false) || preg_match('/\sselected[\s>]/', $tag) === 1,
            ];
        }

        return $variants;
    }

    private function requiresProductPage(string $html, string $externalId): bool
    {
        preg_match_all('/<[^>]*\bdata-toggle=["\']personalization["\'][^>]*>/i', $html, $tags);

        foreach ($tags[0] as $tag) {
            if (preg_match('/\bdata-product=["\']([^"\']*)["\']/i', $tag, $match) && $match[1] === $externalId) {
                return true;
            }
        }

        return false;
    }

    // Gece işi 7c-2 — TEMAYA ÖZGÜ işaret (v4 "Tailwind Theme", demo mağaza 2026-12-01; KARARLAR): sitede misafire fiyatı
    // gizlenen üründe sayfanın ana ürün bloğunda (h1#product-title ile gizli #product-id alanı arası) "Ürün fiyatını görmek
    // için Bayi Girişi yapınız" uyarısı ve bayi girişi sayfası bağlantısı var; normal ve tanıtım (satışa kapalı) ürünlerde
    // yok. Yapısal bir öznitelik bulunamadı (uyarı div'inin data-qa'sı yok). Aynı uyarı "ilgili ürünler" kaydırıcısındaki
    // başka bir ürünün kartında da çıkabildiği için yalnız ana blok taranır. Ana blok bulunamazsa false.
    public static function priceRequiresLogin(string $html): bool
    {
        $start = strpos($html, 'id="product-title"');
        $end = $start === false ? false : strpos($html, 'id="product-id"', $start);
        if ($start === false || $end === false) {
            return false;
        }
        $block = substr($html, $start, $end - $start);

        return preg_match('/href=["\'][^"\']*bayi-giris/i', $block) === 1 || str_contains($block, 'fiyatını görmek için');
    }

    /**
     * @return array<string, list<array>> ürün ID'si => varyantlar
     */
    private function variantsByProduct(array $included): array
    {
        $byProduct = [];

        foreach ($included as $resource) {
            if (($resource['type'] ?? null) === 'variants' && isset($resource['attributes']['productId'])) {
                $byProduct[(string) $resource['attributes']['productId']][] = $resource;
            }
        }

        return $byProduct;
    }

    // vatIncluded false ise KDV eklenir (demo mağazada görülmedi, 05 kararı).
    private function grossPrice(string|int|float $amount, bool $vatIncluded, float $vatRate): string
    {
        $price = (float) $amount;

        if (! $vatIncluded && $vatRate > 0) {
            $price *= 1 + $vatRate / 100;
        }

        return number_format($price, 2, '.', '');
    }
}
