<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class JsonCatalogSourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // JSON kaynağı dosyadan okur; hiçbir istek beklenmiyor (sahte cevap yok, kaçak istek testi düşürür).
        Http::fake([]);
        Http::preventStrayRequests();
    }

    public function test_syncs_mixed_depth_tree_and_products_into_store(): void
    {
        $store = $this->jsonStore($this->catalogFile([
            'categories' => [
                ['id' => 'kadin-ust-tisort', 'name' => 'Tişört', 'parent' => 'kadin-ust'], // çocuk ebeveynden önce
                ['id' => 'kadin', 'name' => 'Kadın', 'parent' => null],
                ['id' => 'kadin-ust', 'name' => 'Üst Giyim', 'parent' => 'kadin'],
                ['id' => 'erkek', 'name' => 'Erkek', 'parent' => null],
                ['id' => 'erkek-ust', 'name' => 'Üst Giyim', 'parent' => 'erkek'], // aynı ad, başka dal
                ['id' => 'erkek-ust-tisort', 'name' => 'Tişört', 'parent' => 'erkek-ust'],
                ['id' => 'aksesuar', 'name' => 'Aksesuar', 'parent' => null],
                ['id' => 'aksesuar-canta', 'name' => 'Çanta', 'parent' => 'aksesuar'], // sığ dal
            ],
            'products' => [
                $this->productRow('LN-0001', 'Lina Kadın Basic Pamuklu Tişört', 'kadin-ust-tisort', ['brand' => 'Lina', 'price' => '349.90']),
                $this->productRow('NH-0001', 'Nehir Deri Omuz Çantası', 'aksesuar-canta', ['brand' => 'Nehir', 'price' => 1299]),
            ],
        ]));

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        // Aynı adlı kategoriler (iki "Tişört", iki "Üst Giyim") mağaza içinde çakışmadan yazılır.
        $this->assertSame(8, Category::where('store_id', $store->id)->count());
        $tisort = $this->category($store, 'kadin-ust-tisort');
        $this->assertSame('Tişört', $tisort->name);
        $this->assertSame('kadin-ust', $tisort->parent->external_id);
        $this->assertSame('kadin', $tisort->parent->parent->external_id);
        $this->assertNull($tisort->parent->parent->parent_id);
        $this->assertSame('aksesuar', $this->category($store, 'aksesuar-canta')->parent->external_id);

        $tshirt = $this->syncedProduct($store, 'LN-0001');
        $this->assertSame('Lina Kadın Basic Pamuklu Tişört', $tshirt->name);
        $this->assertNotSame('', $tshirt->slug);
        $this->assertSame('Lina', $tshirt->brand);
        $this->assertEquals(349.9, (float) $tshirt->price);
        $this->assertTrue($tshirt->category->is($tisort));
        $this->assertTrue((bool) $tshirt->is_active);
        $this->assertEquals(1299.0, (float) $this->syncedProduct($store, 'NH-0001')->price); // sayı olarak yazılmış fiyat
        Http::assertNothingSent();
    }

    public function test_syncs_variants_and_product_stock_follows_variants(): void
    {
        $store = $this->jsonStore($this->catalogFile([
            'categories' => $this->tinyTree(),
            'products' => [
                $this->productRow('KZ-0001', 'Kuzey Kadın Kapüşonlu Mont', 'mont', ['price' => '2499.00', 'variants' => [
                    ['id' => 'KZ-0001-SYH-M', 'options' => ['Renk' => 'Siyah', 'Beden' => 'M'], 'stock' => 3],
                    ['id' => 'KZ-0001-SYH-XL', 'options' => ['Renk' => 'Siyah', 'Beden' => 'XL'], 'stock' => 0, 'price' => '2699.00'],
                ]]),
                $this->productRow('KZ-0002', 'Kuzey Kadın Uzun Mont', 'mont', ['variants' => [
                    ['id' => 'KZ-0002-GRI-S', 'options' => ['Renk' => 'Gri', 'Beden' => 'S'], 'stock' => 0],
                ]]),
                $this->productRow('KZ-0003', 'Kuzey Kadın Kapitone Yelek', 'mont', ['stock' => 0]), // varyantsız
            ],
        ]));

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $mont = $this->syncedProduct($store, 'KZ-0001');
        $variants = $mont->variants->keyBy('external_id');
        $this->assertCount(2, $variants);
        $this->assertSame(
            [['name' => 'Renk', 'value' => 'Siyah'], ['name' => 'Beden', 'value' => 'M']],
            $variants['KZ-0001-SYH-M']->options
        );
        $this->assertTrue((bool) $variants['KZ-0001-SYH-M']->in_stock);
        $this->assertNull($variants['KZ-0001-SYH-M']->price); // fiyatı yoksa ürünün fiyatı geçerli
        $this->assertFalse((bool) $variants['KZ-0001-SYH-XL']->in_stock);
        $this->assertEquals(2699.0, (float) $variants['KZ-0001-SYH-XL']->price);

        // Ürün, en az bir varyantı stoktaysa stokta. Adet DB'ye taşınmaz (T-Soft mağazası gibi var/yok).
        $this->assertSame(1, $mont->stock);
        $this->assertSame(0, $this->syncedProduct($store, 'KZ-0002')->stock);
        $this->assertSame(0, $this->syncedProduct($store, 'KZ-0003')->stock);
        $this->assertFalse($mont->stockQuantityKnown());
    }

    public function test_single_color_fills_color_and_multi_color_leaves_it_empty(): void
    {
        $store = $this->jsonStore($this->catalogFile([
            'categories' => $this->tinyTree(),
            'products' => [
                $this->productRow('LN-0002', 'Lina Kadın Örgü Hırka', 'mont', ['variants' => [
                    ['id' => 'LN-0002-KRM-S', 'options' => ['Renk' => 'Krem', 'Beden' => 'S'], 'stock' => 2],
                    ['id' => 'LN-0002-KRM-M', 'options' => ['Renk' => 'Krem', 'Beden' => 'M'], 'stock' => 2],
                ]]),
                $this->productRow('LN-0003', 'Lina Kadın Kuşaklı Ceket', 'mont', ['variants' => [
                    ['id' => 'LN-0003-SYH-M', 'options' => ['Renk' => 'Siyah', 'Beden' => 'M'], 'stock' => 1],
                    ['id' => 'LN-0003-BYZ-M', 'options' => ['Renk' => 'Beyaz', 'Beden' => 'M'], 'stock' => 1],
                ]]),
                $this->productRow('LN-0004', 'Lina Kadın Yelek', 'mont'), // varyantsız: renk bilinmez
            ],
        ]));

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertSame('Krem', $this->syncedProduct($store, 'LN-0002')->color);
        $this->assertNull($this->syncedProduct($store, 'LN-0003')->color);
        $this->assertNull($this->syncedProduct($store, 'LN-0004')->color);

        // Renk seçeneğinin adı dosyada değiştirilebilir (varsayılan ["Renk"]).
        $other = $this->jsonStore($this->catalogFile([
            'color_options' => ['Color'],
            'categories' => $this->tinyTree(),
            'products' => [
                $this->productRow('X-0001', 'Basic Tee', 'mont', ['variants' => [
                    ['id' => 'X-0001-RED-M', 'options' => ['Color' => 'Red', 'Size' => 'M'], 'stock' => 1],
                ]]),
            ],
        ]));

        $this->artisan('catalog:sync', ['store' => $other->id])->assertSuccessful();

        $this->assertSame('Red', $this->syncedProduct($other, 'X-0001')->color);
    }

    public function test_relative_catalog_path_is_resolved_from_project_root(): void
    {
        $relative = 'storage/framework/testing/katalog-'.Str::lower(Str::random(8)).'.json';
        $this->writeCatalog(base_path($relative), [
            'categories' => $this->tinyTree(),
            'products' => [$this->productRow('MV-0001', 'Mavera Unisex Bere', 'mont')],
        ]);
        $store = $this->jsonStore($relative);

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertSame(1, Product::where('store_id', $store->id)->count());
        $this->assertSame($relative, $store->fresh()->catalog_url); // kayıtlı yol göreli kalır (makineden bağımsız)
    }

    public function test_missing_catalog_file_fails_and_writes_nothing(): void
    {
        $store = $this->jsonStore('/olmayan/klasor/katalog.json');

        $this->artisan('catalog:sync', ['store' => $store->id])->assertFailed();

        $this->assertSame(0, Category::count());
        $this->assertSame(0, Product::count());
    }

    public function test_invalid_catalog_content_fails_and_writes_nothing(): void
    {
        $tree = $this->tinyTree();
        $variant = ['id' => 'X-1-SYH', 'options' => ['Renk' => 'Siyah'], 'stock' => 1];
        $cases = [
            'bozuk JSON' => '{"categories": [',
            'products listesi yok' => ['categories' => $tree],
            'bilinmeyen kategori' => ['categories' => $tree, 'products' => [$this->productRow('X-1', 'Ürün', 'olmayan')]],
            'bilinmeyen ebeveyn' => [
                'categories' => [...$tree, ['id' => 'yetim', 'name' => 'Yetim', 'parent' => 'olmayan']],
                'products' => [$this->productRow('X-1', 'Ürün', 'mont')],
            ],
            'tekrarlanan ürün id' => ['categories' => $tree, 'products' => [
                $this->productRow('X-1', 'Ürün A', 'mont'),
                $this->productRow('X-1', 'Ürün B', 'mont'),
            ]],
            'fiyatsız ürün' => ['categories' => $tree, 'products' => [
                array_diff_key($this->productRow('X-1', 'Ürün', 'mont'), ['price' => true]),
            ]],
            'varyant varken ürün stoğu' => ['categories' => $tree, 'products' => [
                $this->productRow('X-1', 'Ürün', 'mont', ['stock' => 3, 'variants' => [$variant]]),
            ]],
            'stok alanı olmayan varyant' => ['categories' => $tree, 'products' => [
                $this->productRow('X-1', 'Ürün', 'mont', ['variants' => [array_diff_key($variant, ['stock' => true])]]),
            ]],
        ];

        foreach ($cases as $label => $content) {
            $store = $this->jsonStore($this->catalogFile($content));

            $this->artisan('catalog:sync', ['store' => $store->id])->assertFailed();

            $this->assertSame(0, Category::count(), $label);
            $this->assertSame(0, Product::count(), $label);
        }
    }

    public function test_category_missing_from_resynced_file_is_deactivated(): void
    {
        $tree = $this->tinyTree();
        $path = $this->catalogFile([
            'categories' => [...$tree, ['id' => 'ceket', 'name' => 'Ceket', 'parent' => 'dis-giyim']],
            'products' => [
                $this->productRow('KZ-0001', 'Kuzey Kadın Mont', 'mont'),
                $this->productRow('KZ-0002', 'Kuzey Kadın Ceket', 'ceket'),
            ],
        ]);
        $store = $this->jsonStore($path);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        // Ceket dosyadan kalktı (ürünüyle birlikte).
        $this->writeCatalog($path, ['categories' => $tree, 'products' => [$this->productRow('KZ-0001', 'Kuzey Kadın Mont', 'mont')]]);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertFalse((bool) $this->category($store, 'ceket')->is_active);
        $this->assertTrue((bool) $this->category($store, 'mont')->is_active);
        $this->assertFalse((bool) $this->syncedProduct($store, 'KZ-0002')->is_active);
        // Modele giden kategori listesinde de yok.
        $definitions = json_encode(app(ChatTools::class)->forStore($store)->definitions(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Ceket', $definitions);

        // Kategorisiz bir dosya bir okuma sorunu olabilir: hiçbir kategori pasifleşmez.
        $this->writeCatalog($path, ['categories' => [], 'products' => []]);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertTrue((bool) $this->category($store, 'mont')->is_active);
    }

    // --- Yardımcılar ---

    private function jsonStore(string $path): Store
    {
        return Store::create([
            'name' => 'Yerel test mağazası',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'json',
            'catalog_url' => $path,
        ]);
    }

    // Kadın > Dış Giyim > Mont: varyant/renk/stok testleri için en küçük ağaç.
    private function tinyTree(): array
    {
        return [
            ['id' => 'kadin', 'name' => 'Kadın', 'parent' => null],
            ['id' => 'dis-giyim', 'name' => 'Dış Giyim', 'parent' => 'kadin'],
            ['id' => 'mont', 'name' => 'Mont', 'parent' => 'dis-giyim'],
        ];
    }

    // Varyant verilmezse ürünün kendi stoğu (5) eklenir.
    private function productRow(string $id, string $name, string $category, array $overrides = []): array
    {
        $row = ['id' => $id, 'name' => $name, 'category' => $category, 'brand' => 'Mavera', 'price' => '499.00'];

        if (! array_key_exists('variants', $overrides)) {
            $row['stock'] = 5;
        }

        return array_merge($row, $overrides);
    }

    // Dizi JSON olarak, metin olduğu gibi (bozuk JSON denemesi) geçici dosyaya yazılır.
    private function catalogFile(array|string $content): string
    {
        $path = sys_get_temp_dir().'/katalog-'.Str::lower(Str::random(12)).'.json';
        $this->writeCatalog($path, $content);

        return $path;
    }

    private function writeCatalog(string $path, array|string $content): void
    {
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
    }

    private function category(Store $store, string $externalId): Category
    {
        return Category::where('store_id', $store->id)->where('external_id', $externalId)->sole();
    }

    private function syncedProduct(Store $store, string $externalId): Product
    {
        return Product::where('store_id', $store->id)->where('external_id', $externalId)->sole();
    }
}