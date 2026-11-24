<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

// Yerel test mağazasının kataloğu (database/catalogs/demo-giyim.json) plana uyuyor mu?
// Plan: STATE.md → 05 → "05 DEVAMI". Eval cümleleri bu kurallara güvenilerek yazılıyor; dosya elle
// düzenlenip bir kural bozulursa burada görünür. Kataloğa özgü olması bilinçli: üretim kodu genel kalır.
class DemoCatalogFileTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'database/catalogs/demo-giyim.json';

    private const LEAF_PATHS = [
        'Kadın > Üst Giyim > Tişört',
        'Kadın > Üst Giyim > Gömlek',
        'Kadın > Üst Giyim > Kazak',
        'Kadın > Üst Giyim > Bluz',
        'Kadın > Alt Giyim > Pantolon',
        'Kadın > Alt Giyim > Etek',
        'Kadın > Dış Giyim > Mont',
        'Kadın > Dış Giyim > Ceket',
        'Kadın > Ayakkabı > Spor Ayakkabı',
        'Kadın > Ayakkabı > Bot',
        'Erkek > Üst Giyim > Tişört',
        'Erkek > Üst Giyim > Gömlek',
        'Erkek > Üst Giyim > Kazak',
        'Erkek > Alt Giyim > Pantolon',
        'Erkek > Alt Giyim > Şort',
        'Erkek > Dış Giyim > Mont',
        'Erkek > Ayakkabı > Spor Ayakkabı',
        'Aksesuar > Çanta',
        'Aksesuar > Şapka',
    ];

    private const BRANDS = ['Kuzey', 'Atlas', 'Lina', 'Rota', 'Mavera', 'Nehir'];

    private const COLORS = ['Siyah', 'Beyaz', 'Lacivert', 'Gri', 'Kırmızı', 'Mavi', 'Yeşil', 'Bej', 'Krem', 'Kahverengi', 'Sarı', 'Mor'];

    private const CLOTHING_SIZES = ['XS', 'S', 'M', 'L', 'XL'];

    private const SHOE_SIZES = ['36', '37', '38', '39', '40', '41', '42', '43', '44', '45'];

    // Hiçbir metinde (ad, kategori, marka, seçenek) geçmemeli. Alt dize olarak aranır, çünkü eşleştirme de
    // alt dizeyle çalışıyor ("Trençkot" → "kot"). Eş anlamlılar: kaban, parka, sneaker, jean, kot (katalogda
    // başka adla var). Bilerek olmayanlar: cocuk, kravat, kolye ("katalogda yok" davranışı ölçülsün).
    private const FORBIDDEN_WORDS = ['kaban', 'parka', 'sneaker', 'jean', 'kot', 'cocuk', 'kravat', 'kolye'];

    private ?array $decoded = null;

    public function test_category_tree_is_exactly_the_planned_tree(): void
    {
        $categories = $this->catalog()['categories'];
        $ids = array_column($categories, 'id');
        $this->assertSame(count($ids), count(array_unique($ids)), 'kategori id\'leri tekil olmalı');

        foreach ($categories as $category) {
            $parent = $category['parent'] ?? null;
            $this->assertTrue($parent === null || in_array($parent, $ids, true), "{$category['id']}: ebeveyni yok");
        }

        $leafPaths = array_values(array_intersect_key($this->paths(), array_flip($this->leafIds())));
        $this->assertEqualsCanonicalizing(self::LEAF_PATHS, $leafPaths);

        // Planda olmayan ara dal da yok: her kategori bir yaprak yolunun ön eki (toplam 30).
        $planned = [];
        foreach (self::LEAF_PATHS as $leafPath) {
            $parts = explode(' > ', $leafPath);
            for ($i = 1; $i <= count($parts); $i++) {
                $planned[implode(' > ', array_slice($parts, 0, $i))] = true;
            }
        }
        $this->assertEqualsCanonicalizing(array_keys($planned), array_values($this->paths()));
    }

    public function test_every_product_has_unique_id_and_name_leaf_category_brand_and_price(): void
    {
        $products = $this->catalog()['products'];
        $ids = array_column($products, 'id');
        $this->assertSame(count($ids), count(array_unique($ids)), 'ürün id\'leri tekil olmalı');
        $slugs = array_map(fn (array $product) => Str::slug($product['name'] ?? ''), $products);
        $this->assertSame(count($slugs), count(array_unique($slugs)), 'ürün adları tekil olmalı');

        foreach ($products as $product) {
            $id = $product['id'] ?? '?';
            $this->assertNotSame('', trim($product['name'] ?? ''), "{$id}: ad boş");
            $this->assertContains($product['category'] ?? null, $this->leafIds(), "{$id}: kategori yok ya da yaprak değil");
            $this->assertContains($product['brand'] ?? null, self::BRANDS, "{$id}: plandaki markalardan değil");
            $this->assertTrue(is_numeric($product['price'] ?? null) && $product['price'] > 0, "{$id}: fiyat geçersiz");
        }
    }

    public function test_each_leaf_has_three_to_five_products_and_total_is_in_range(): void
    {
        $products = $this->catalog()['products'];
        $perLeaf = array_count_values(array_column($products, 'category'));

        foreach ($this->leafIds() as $leafId) {
            $count = $perLeaf[$leafId] ?? 0;
            $this->assertTrue($count >= 3 && $count <= 5, "{$this->paths()[$leafId]}: {$count} ürün");
        }

        $this->assertTrue(count($products) >= 65 && count($products) <= 85, count($products).' ürün (hedef ~75)');
    }

    public function test_brands_stay_in_their_planned_categories(): void
    {
        $rules = [
            'Kuzey' => fn (string $path) => str_contains($path, ' > Dış Giyim > ') || str_ends_with($path, ' > Ayakkabı > Bot'),
            'Atlas' => fn (string $path) => str_ends_with($path, ' > Ayakkabı > Spor Ayakkabı'),
            'Lina' => fn (string $path) => preg_match('/^Kadın > (Üst|Alt|Dış) Giyim > /u', $path) === 1,
            'Rota' => fn (string $path) => preg_match('/^Erkek > (Üst|Alt|Dış) Giyim > /u', $path) === 1,
            'Nehir' => fn (string $path) => str_starts_with($path, 'Aksesuar > '),
            'Mavera' => fn (string $path) => true, // karışık
        ];
        $used = [];

        foreach ($this->catalog()['products'] as $product) {
            $path = $this->productPath($product);
            $used[$product['brand']] = true;
            $rule = $rules[$product['brand']] ?? fn () => false;
            $this->assertTrue($rule($path), "{$product['id']}: {$product['brand']} → {$path}");
        }

        $this->assertEqualsCanonicalizing(self::BRANDS, array_keys($used), 'her marka en az bir üründe');
    }

    public function test_variant_options_follow_category_rules(): void
    {
        $variantIds = [];

        foreach ($this->catalog()['products'] as $product) {
            $id = $product['id'];
            $path = $this->productPath($product);
            $variants = $product['variants'] ?? [];
            $this->assertNotEmpty($variants, "{$id}: varyant yok");
            $this->assertArrayNotHasKey('stock', $product, "{$id}: stok varyantlarda tutulur");

            [$optionNames, $sizes] = match (true) {
                str_contains($path, ' > Ayakkabı > ') => [['Renk', 'Beden'], self::SHOE_SIZES],
                str_starts_with($path, 'Aksesuar > ') => [['Renk'], []], // bedensiz
                default => [['Renk', 'Beden'], self::CLOTHING_SIZES], // Üst / Alt / Dış Giyim
            };
            $combinations = [];

            foreach ($variants as $variant) {
                $variantIds[] = $variant['id'] ?? null;
                $options = $variant['options'] ?? [];
                $this->assertSame($optionNames, array_keys($options), "{$id}: seçenek adları/sırası");
                $this->assertContains($options['Renk'], self::COLORS, "{$id}: renk");
                if ($sizes !== []) {
                    $this->assertContains($options['Beden'], $sizes, "{$id}: beden");
                }
                $this->assertIsInt($variant['stock'] ?? null, "{$id}: varyant stoğu tam sayı olmalı");
                $this->assertGreaterThanOrEqual(0, $variant['stock'], "{$id}: stok");
                if (array_key_exists('price', $variant)) {
                    $this->assertTrue(is_numeric($variant['price']) && $variant['price'] > 0, "{$id}: varyant fiyatı");
                }
                $combinations[] = implode('/', $options);
            }

            $this->assertSame(count($combinations), count(array_unique($combinations)), "{$id}: aynı seçenek iki kez");
        }

        $this->assertSame(count($variantIds), count(array_unique($variantIds)), 'varyant id\'leri tekil olmalı (ileride CSV stok kodu)');
    }

    public function test_every_color_has_single_color_products_in_at_least_two_leaves(): void
    {
        // Bot renk sözlüğünü tek renkli ürünlerin color alanından öğreniyor (matchColor). İki ayrı yaprak:
        // "sadece renk" mesajında (madde 6) adaylar stoklu ürünlerden türetiliyor, tek kategoriye bağlanmasın.
        $leavesByColor = [];

        foreach ($this->catalog()['products'] as $product) {
            $variants = $product['variants'] ?? [];
            $colors = array_unique(array_map(fn (array $variant) => $variant['options']['Renk'] ?? null, $variants));
            $inStock = array_filter($variants, fn (array $variant) => ($variant['stock'] ?? 0) > 0) !== [];

            if (count($colors) === 1 && $inStock) {
                $leavesByColor[reset($colors)][$product['category']] = true;
            }
        }

        foreach (self::COLORS as $color) {
            $leaves = count($leavesByColor[$color] ?? []);
            $this->assertGreaterThanOrEqual(2, $leaves, "{$color}: {$leaves} yaprakta stoklu tek renkli ürün");
        }
    }

    public function test_two_or_three_products_have_a_variant_specific_price(): void
    {
        $count = 0;

        foreach ($this->catalog()['products'] as $product) {
            foreach ($product['variants'] ?? [] as $variant) {
                if (isset($variant['price']) && (float) $variant['price'] !== (float) $product['price']) {
                    $count++;

                    continue 2;
                }
            }
        }

        $this->assertTrue($count >= 2 && $count <= 3, "{$count} üründe farklı varyant fiyatı");
    }

    public function test_about_ten_percent_out_of_stock_and_some_only_partially(): void
    {
        $products = $this->catalog()['products'];
        $outOfStock = 0;
        $partial = 0;

        foreach ($products as $product) {
            $stocks = array_map(fn (array $variant) => $variant['stock'] ?? 0, $product['variants'] ?? []);
            $inStock = count(array_filter($stocks, fn ($stock) => $stock > 0));

            if ($inStock === 0) {
                $outOfStock++;
            } elseif ($inStock < count($stocks)) {
                $partial++;
            }
        }

        $ratio = $outOfStock / count($products);
        $this->assertTrue($ratio >= 0.05 && $ratio <= 0.15, "{$outOfStock} stoksuz ürün (%".round($ratio * 100).')');
        $this->assertGreaterThanOrEqual(2, $partial, 'bazı ürünlerde sadece bazı varyantlar stoksuz olmalı');
    }

    public function test_prices_are_in_realistic_ranges(): void
    {
        foreach ($this->catalog()['products'] as $product) {
            $path = $this->productPath($product);
            $price = (float) $product['price'];

            [$min, $max] = match (true) {
                str_ends_with($path, ' > Tişört') => [200, 600],
                str_ends_with($path, ' > Mont') => [1500, 5000],
                default => [100, 10000], // genel akıl sağlığı sınırı
            };

            $this->assertTrue($price >= $min && $price <= $max, "{$product['id']} ({$path}): {$price} TL, beklenen {$min}-{$max}");
        }
    }

    public function test_forbidden_words_never_appear_and_krem_is_only_a_color(): void
    {
        $catalog = $this->catalog();
        $texts = array_column($catalog['categories'], 'name');
        $colorValues = [];

        foreach ($catalog['products'] as $product) {
            $texts[] = $product['name'];
            $texts[] = $product['brand'];

            foreach ($product['variants'] ?? [] as $variant) {
                foreach ($variant['options'] ?? [] as $name => $value) {
                    $texts[] = $name;

                    if ($name === 'Renk') {
                        $colorValues[] = $value;
                    } else {
                        $texts[] = $value;
                    }
                }
            }
        }

        foreach (array_unique($texts) as $text) {
            $normalized = $this->normalize((string) $text);

            foreach (self::FORBIDDEN_WORDS as $word) {
                $this->assertStringNotContainsString($word, $normalized, "\"{$text}\" içinde \"{$word}\" geçiyor");
            }

            $this->assertStringNotContainsString('krem', $normalized, "\"{$text}\": krem sadece renk olabilir");
        }

        $this->assertContains('Krem', $colorValues, 'Krem rengi en az bir varyantta olmalı');
    }

    public function test_demo_catalog_syncs_into_json_store_without_skips(): void
    {
        Http::fake([]);
        Http::preventStrayRequests();
        $store = Store::create([
            'name' => 'Yerel test mağazası',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'json',
            'catalog_url' => self::FILE,
        ]);

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $catalog = $this->catalog();
        $variantCount = array_sum(array_map(fn (array $product) => count($product['variants'] ?? []), $catalog['products']));
        $productIds = Product::where('store_id', $store->id)->pluck('id');

        $this->assertSame(count($catalog['categories']), Category::where('store_id', $store->id)->count());
        $this->assertSame(count($catalog['products']), Product::where('store_id', $store->id)->where('is_active', true)->count());
        $this->assertSame($variantCount, ProductVariant::whereIn('product_id', $productIds)->count());
        Http::assertNothingSent();
    }

    // --- Yardımcılar ---

    private function catalog(): array
    {
        if ($this->decoded === null) {
            $path = base_path(self::FILE);
            $this->assertFileExists($path, 'demo katalog dosyası yok');
            $decoded = json_decode((string) file_get_contents($path), true);
            $this->assertIsArray($decoded, 'demo katalog geçerli JSON değil');
            $this->assertIsArray($decoded['categories'] ?? null, 'categories listesi yok');
            $this->assertIsArray($decoded['products'] ?? null, 'products listesi yok');
            $this->decoded = $decoded;
        }

        return $this->decoded;
    }

    // [kategori id => "Kadın > Üst Giyim > Tişört"]
    private function paths(): array
    {
        $byId = array_column($this->catalog()['categories'], null, 'id');
        $paths = [];

        foreach ($byId as $id => $category) {
            $names = [];
            $current = $category;

            for ($depth = 0; $current !== null && $depth < 10; $depth++) { // bozuk veride döngüye karşı
                array_unshift($names, $current['name']);
                $current = $byId[$current['parent'] ?? ''] ?? null;
            }

            $paths[$id] = implode(' > ', $names);
        }

        return $paths;
    }

    private function leafIds(): array
    {
        $categories = $this->catalog()['categories'];
        $parents = array_filter(array_column($categories, 'parent'));

        return array_values(array_diff(array_column($categories, 'id'), $parents));
    }

    private function productPath(array $product): string
    {
        return $this->paths()[$product['category'] ?? ''] ?? '?';
    }

    private function normalize(string $text): string
    {
        return strtr(mb_strtolower($text, 'UTF-8'), ['ı' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c']);
    }
}