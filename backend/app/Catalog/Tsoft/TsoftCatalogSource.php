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
        ), $variants);

        $externalId = (string) $item['id'];
        $slug = (string) ($attributes['slug'] ?? $item['id']);
        // Ürün sayfası /{slug} (canonical adres, demo mağaza 2026-10-19). Göreli: müşteri www'lu ya da www'suz hangi
        // adresteyse orada kalır, mağaza oturumu kaybolmaz.
        $pageUrl = '/'.ltrim($slug, '/');

        return new ProductData(
            externalId: $externalId,
            name: (string) ($attributes['name'] ?? ''),
            slug: $slug,
            categoryExternalId: (string) ($attributes['categoryId'] ?? ''),
            price: $this->grossPrice($attributes['price']['amount'] ?? '0', $vatIncluded, $vatRate),
            brand: ($attributes['brand'] ?? '') !== '' ? (string) $attributes['brand'] : null,
            color: VariantColor::single($variantData, config('services.tsoft.color_option_names', ['Renk'])),
            imageUrl: $this->cardImage($item, $imagesById)
                ?? (($attributes['image'] ?? '') !== '' ? (string) $attributes['image'] : null),
            inStock: (bool) ($attributes['availableForSale'] ?? false),
            variants: $variantData,
            pageUrl: $pageUrl,
            requiresProductPage: ($page = $this->readProductPage($storeUrl.$pageUrl, $externalId))['requires_product_page'],
            priceRequiresLogin: $page['price_requires_login'],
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
    // Ürün sayfası bir kez okunur (GET, oturumsuz): kişiselleştirme işareti (Tur 5b) ve bayi girişi uyarısı (gece işi 7c-2).
    // Okunamazsa ikisi de null (bilinmiyor).
    /** @return array{requires_product_page: ?bool, price_requires_login: ?bool} */
    private function readProductPage(string $url, string $externalId): array
    {
        try {
            $response = Http::accept('text/html')
                ->withOptions(['decode_content' => 'gzip']) // sayfa ~240 kB, gzip ile ~42 kB
                ->timeout(15)
                ->get($url);
        } catch (ConnectionException) {
            return ['requires_product_page' => null, 'price_requires_login' => null];
        }

        if (! $response->successful()) {
            return ['requires_product_page' => null, 'price_requires_login' => null];
        }

        $html = $response->body();

        return ['requires_product_page' => $this->requiresProductPage($html, $externalId), 'price_requires_login' => self::priceRequiresLogin($html)];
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
