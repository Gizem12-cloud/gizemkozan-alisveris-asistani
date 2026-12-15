<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;
use App\Catalog\CatalogFetchException;
use App\Catalog\CatalogSnapshot;
use App\Catalog\CatalogSource;
use App\Catalog\Tsoft\TsoftCatalogSource;

class SyncTsoftCatalogCommandTest extends TestCase
{
    use RefreshDatabase;

    // host => ['categories' => [...], 'products' => [sayfa, ...]];
    // sayfa = apiProduct() listesi ya da HTTP durum kodu (int).
    private array $catalogs = [];
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->catalogResponse($request));
    }

    public function test_syncs_category_tree_even_when_child_comes_before_parent(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);

        $this->sync($store)->assertSuccessful();

        $pantolon = $this->category($store, '348');
        $this->assertSame('Pantolon', $pantolon->name);
        $this->assertSame('341', $pantolon->parent->external_id);
        $this->assertSame('335', $pantolon->parent->parent->external_id);
        $this->assertNull($pantolon->parent->parent->parent_id); // parentId 0 = kök
        $this->assertSame(5, Category::where('store_id', $store->id)->count());
    }

    public function test_syncs_products_bound_to_store_with_price_brand_category_and_image(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(771, 'Örnek Ürün 1', ['price' => $this->money('699.00')]),
        ]]);

        $this->sync($store)->assertSuccessful();

        $product = $this->product($store, '771');
        $this->assertSame('Örnek Ürün 1', $product->name);
        $this->assertSame('ornek-urun-1', $product->slug);
        $this->assertEquals(699.0, (float) $product->price);
        $this->assertSame('T-Soft', $product->brand);
        $this->assertTrue($product->category->is($this->category($store, '346')));
        $this->assertSame('https://cdn.magaza.test/771.jpg', $product->image_url);
        $this->assertTrue((bool) $product->is_active);
        $this->assertGreaterThan(0, $product->stock);
    }

    public function test_unavailable_product_is_synced_as_out_of_stock(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(772, 'Örnek Ürün 12 - Stoksuz', ['availableForSale' => false]),
        ]]);

        $this->sync($store)->assertSuccessful();

        $product = $this->product($store, '772');
        $this->assertSame(0, $product->stock);
        $this->assertTrue((bool) $product->is_active); // mağazada duruyor, sadece stokta yok
    }

    public function test_reads_all_pages(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [
            [$this->apiProduct(771, 'Örnek Ürün 1')],
            [$this->apiProduct(773, 'Örnek Ürün 3')],
        ]);

        $this->sync($store)->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['771', '773'],
            Product::where('store_id', $store->id)->pluck('external_id')->all()
        );
    }

    public function test_storefront_requests_send_json_api_accept_header(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);

        $this->sync($store)->assertSuccessful();

        // Gerçek vitrin API'si "Accept: application/json"ı 406 ile reddediyor (2026-10-12, demo mağaza).
        $recorded = Http::recorded(fn (Request $request) => str_contains($request->url(), '/api/v3/storefront/'));
        $this->assertNotEmpty($recorded);

        foreach ($recorded as [$request]) {
            $this->assertTrue(
                $request->hasHeader('Accept', 'application/vnd.api+json'),
                $request->url().' isteğinde Accept: '.implode(', ', $request->header('Accept'))
            );
        }
    }

    public function test_syncs_variants_with_options_stock_and_optional_price(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(779, 'Örnek Ürün 2 - Alt Ürün', ['price' => $this->money('9999.00')], [
                $this->apiVariant(760, 779, ['Renk' => 'Siyah', 'Hafıza' => '512 GB'], true, '24000.00'),
                $this->apiVariant(761, 779, ['Renk' => 'Beyaz', 'Hafıza' => '64 GB'], false),
            ]),
        ]]);

        $this->sync($store)->assertSuccessful();

        $variants = $this->product($store, '779')->variants->keyBy('external_id');
        $this->assertCount(2, $variants);
        $this->assertSame(
            [['name' => 'Renk', 'value' => 'Siyah'], ['name' => 'Hafıza', 'value' => '512 GB']],
            $variants['760']->options
        );
        $this->assertTrue((bool) $variants['760']->in_stock);
        $this->assertEquals(24000.0, (float) $variants['760']->price);
        $this->assertFalse((bool) $variants['761']->in_stock);
        $this->assertNull($variants['761']->price); // fiyatı yoksa ürünün fiyatı geçerli
    }

    public function test_single_color_option_fills_color_and_multi_color_leaves_it_empty(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(773, 'Örnek Ürün 3 (Mavi)', [], [
                $this->apiVariant(803, 773, ['Renk' => 'Mavi', 'Beden' => 'M']),
                $this->apiVariant(804, 773, ['Renk' => 'Mavi', 'Beden' => 'L']),
            ]),
            $this->apiProduct(783, 'Örnek Ürün 11 - Karışık', [], [
                $this->apiVariant(900, 783, ['Renk' => 'Beyaz', 'Beden' => 'S']),
                $this->apiVariant(901, 783, ['Renk' => 'Siyah', 'Beden' => 'S']),
            ]),
            $this->apiProduct(771, 'Örnek Ürün 1'),
        ]]);

        $this->sync($store)->assertSuccessful();

        $this->assertSame('Mavi', $this->product($store, '773')->color);
        $this->assertNull($this->product($store, '783')->color);
        $this->assertNull($this->product($store, '771')->color);
    }

    public function test_rerun_updates_existing_rows_without_duplicates(): void
    {
        $store = $this->createStore('magaza-a.test');
        $variant = $this->apiVariant(803, 773, ['Renk' => 'Mavi', 'Beden' => 'M']);
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(773, 'Örnek Ürün 3', [], [$variant])]]);
        $this->sync($store)->assertSuccessful();

        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(773, 'Örnek Ürün 3', ['price' => $this->money('899.00')], [$variant]),
        ]]);
        $this->sync($store)->assertSuccessful();

        $this->assertSame(1, Product::where('store_id', $store->id)->count());
        $this->assertSame(5, Category::where('store_id', $store->id)->count());
        $product = $this->product($store, '773');
        $this->assertEquals(899.0, (float) $product->price);
        $this->assertCount(1, $product->variants);
    }

    public function test_product_missing_from_complete_sync_is_deactivated(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(771, 'Örnek Ürün 1'),
            $this->apiProduct(773, 'Örnek Ürün 3'),
        ]]);
        $this->sync($store)->assertSuccessful();

        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);
        $this->sync($store)->assertSuccessful();

        $this->assertTrue((bool) $this->product($store, '771')->is_active);
        $this->assertFalse((bool) $this->product($store, '773')->is_active);
    }

    public function test_failed_page_deactivates_nothing_and_command_fails(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(771, 'Örnek Ürün 1'),
            $this->apiProduct(773, 'Örnek Ürün 3'),
        ]]);
        $this->sync($store)->assertSuccessful();

        // 2. sayfa okunamadı: 773 belki o sayfadaydı.
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')], 500]);
        $this->sync($store)->assertFailed();

        $this->assertTrue((bool) $this->product($store, '773')->is_active);
    }

    public function test_empty_catalog_deactivates_nothing(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);
        $this->sync($store)->assertSuccessful();

        $this->fakeCatalog('magaza-a.test', [[]]);
        $this->sync($store);

        $this->assertTrue((bool) $this->product($store, '771')->is_active);
    }

    public function test_sync_never_touches_other_stores_even_with_same_slug(): void
    {
        // Repo ayırma aşama 2: eskiden sitenin (store_id NULL) ürünüydü; site kataloğu kalktı, artık üçüncü bir mağazanın.
        $c = $this->createStore('magaza-c.test');
        $siteCategory = Category::create(['store_id' => $c->id, 'name' => 'Kulaklık', 'slug' => 'kulaklik', 'is_active' => true]);
        $siteProduct = Product::create([
            'store_id' => $c->id,
            'category_id' => $siteCategory->id,
            'name' => 'Site Ürünü',
            'slug' => 'ornek-urun-1', // senkronlanacak ürünle aynı slug
            'description' => 'Site Ürünü',
            'price' => 100,
            'stock' => 5,
            'is_active' => true,
        ]);
        $b = $this->createStore('magaza-b.test');
        $this->fakeCatalog('magaza-b.test', [[$this->apiProduct(773, 'Örnek Ürün 3')]]);
        $this->sync($b)->assertSuccessful();

        $a = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);
        $this->sync($a)->assertSuccessful();

        $siteProduct->refresh();
        $this->assertTrue((bool) $siteProduct->is_active);
        $this->assertSame('Site Ürünü', $siteProduct->name);
        $this->assertTrue((bool) $this->product($b, '773')->is_active);
    }

    public function test_two_stores_with_identical_catalogs_do_not_collide(): void
    {
        $a = $this->createStore('magaza-a.test');
        $b = $this->createStore('magaza-b.test');
        $page = [[$this->apiProduct(771, 'Örnek Ürün 1')]];
        $this->fakeCatalog('magaza-a.test', $page);
        $this->fakeCatalog('magaza-b.test', $page);

        $this->sync($a)->assertSuccessful();
        $this->sync($b)->assertSuccessful();

        $this->assertSame(2, Product::where('external_id', '771')->count());
        $this->assertSame(5, Category::where('store_id', $a->id)->count());
        $this->assertSame(5, Category::where('store_id', $b->id)->count());
        $this->assertSame($b->id, $this->product($b, '771')->category->store_id);
    }

    public function test_url_argument_is_saved_as_catalog_url_and_reused(): void
    {
        $store = $this->createStore('magaza-a.test', withCatalogUrl: false);
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);

        $this->artisan('tsoft:sync-catalog', ['store' => $store->id, 'url' => 'https://magaza-a.test'])
            ->assertSuccessful();
        $this->assertSame('https://magaza-a.test', $store->fresh()->catalog_url);

        $this->sync($store)->assertSuccessful(); // adres verilmeden, kayıtlı adresle
        $this->assertSame(1, Product::where('store_id', $store->id)->count());
    }

    public function test_command_without_any_catalog_url_fails(): void
    {
        $store = $this->createStore('magaza-a.test', withCatalogUrl: false);

        $this->sync($store)->assertFailed();

        $this->assertSame(0, Product::count());
    }

    public function test_price_without_vat_gets_vat_added(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(771, 'Örnek Ürün 1', [
                'price' => $this->money('1000.00'),
                'vatIncluded' => false,
                'vatRate' => 20,
            ]),
        ]]);

        $this->sync($store)->assertSuccessful();

        $this->assertEquals(1200.0, (float) $this->product($store, '771')->price);
    }

    public function test_stock_reply_for_synced_product_does_not_state_a_quantity(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);
        $this->sync($store)->assertSuccessful();
        $product = $this->product($store, '771');

        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($product): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [['function' => ['name' => 'check_stock', 'arguments' => ['product_id' => $product->id]]]],
                ],
            ]);
        });

        $reply = $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90',
            'message' => 'bu stokta var mı',
        ], ['Origin' => 'https://magaza-a.test'])->assertOk()->json('reply');

        // Vitrin API'si sadece var/yok veriyor; "1 adet" demek yanlış olur.
        $this->assertStringContainsString('stokta', $reply);
        $this->assertStringNotContainsString('adet', $reply);
    }


    // --- Ürün fotoğrafı ve ürün sayfası (06 Tur 5b, kararlar M ve K) ---  (Yardımcılar bölümünden önce)

    public function test_image_is_small_size_of_first_gallery_image(): void
    {
        $store = $this->createStore('magaza-a.test');
        // 781 demo mağazadaki gibi: üç görselin sırası 1, ilişki sırası sortOrder'la aynı değil; ana görsel 820.
        $this->fakeCatalog('magaza-a.test', [[
            $this->withImages($this->apiProduct(781, 'Örnek Ürün 10 - Ürün Paketi'), [
                $this->apiImage(822, 1),
                $this->apiImage(821, 1),
                $this->apiImage(820, 1),
                $this->apiImage(823, 2),
            ]),
            $this->apiProduct(771, 'Örnek Ürün 1'), // galerisi yok: ürünün kendi image alanı
        ]]);

        $this->sync($store)->assertSuccessful();

        $this->assertSame('https://cdn.magaza.test/Data/K/820.jpg', $this->product($store, '781')->image_url);
        $this->assertSame('https://cdn.magaza.test/771.jpg', $this->product($store, '771')->image_url);
        // Görseller ayrı istekle değil, ürün listesiyle birlikte istenir (include=variants,images).
        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/products')
                && in_array('images', explode(',', (string) ($query['include'] ?? '')), true);
        });
    }

    public function test_personalization_marker_on_product_page_marks_product(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[
            $this->apiProduct(780, 'Örnek Ürün 9', ['slug' => 'ornek-urun-9']),
            $this->apiProduct(771, 'Örnek Ürün 1', ['slug' => 'ornek-urun-1']),
        ]]);
        $this->fakePage('magaza-a.test', '/ornek-urun-9', $this->personalizationPage(780));

        $this->sync($store)->assertSuccessful();

        $marked = $this->product($store, '780');
        $this->assertTrue((bool) $marked->requires_product_page);
        $this->assertSame('/ornek-urun-9', $marked->page_url); // göreli: müşteri hangi adresteyse orada kalır
        $this->assertFalse((bool) $this->product($store, '771')->requires_product_page);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://magaza-a.test/ornek-urun-9');
    }

    public function test_marker_of_another_product_does_not_mark_product(): void
    {
        $store = $this->createStore('magaza-a.test');
        $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1', ['slug' => 'ornek-urun-1'])]]);
        // Sayfada başka bir ürünün formu (ör. benzer ürünler alanı); 771'in kendisi kişiselleştirmeli değil.
        $this->fakePage('magaza-a.test', '/ornek-urun-1', $this->personalizationPage(999));

        $this->sync($store)->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://magaza-a.test/ornek-urun-1');
        $this->assertFalse((bool) $this->product($store, '771')->requires_product_page);
    }

    public function test_unreadable_product_page_keeps_previous_flag_and_new_product_goes_to_product_page(): void
    {
        $store = $this->createStore('magaza-a.test');
        $first = [
            $this->apiProduct(780, 'Örnek Ürün 9', ['slug' => 'ornek-urun-9']),
            $this->apiProduct(771, 'Örnek Ürün 1', ['slug' => 'ornek-urun-1']),
        ];
        $this->fakeCatalog('magaza-a.test', [$first]);
        $this->fakePage('magaza-a.test', '/ornek-urun-9', $this->personalizationPage(780));
        $this->sync($store)->assertSuccessful();

        // İkinci senkron: ürün sayfaları okunamıyor; 773 yeni.
        $this->fakeCatalog('magaza-a.test', [[...$first, $this->apiProduct(773, 'Örnek Ürün 3', ['slug' => 'ornek-urun-3'])]]);
        foreach (['/ornek-urun-9', '/ornek-urun-1', '/ornek-urun-3'] as $path) {
            $this->fakePage('magaza-a.test', $path, 500);
        }

        $this->sync($store)
            ->expectsOutputToContain('3 ürünün sayfası okunamadı')
            ->assertSuccessful();

        $this->assertTrue((bool) $this->product($store, '780')->requires_product_page);  // önceki değer
        $this->assertFalse((bool) $this->product($store, '771')->requires_product_page); // önceki değer
        $this->assertTrue((bool) $this->product($store, '773')->requires_product_page);  // yeni ürün: güvenli taraf
    }


    // --- Yardımcılar ---

    private function sync(Store $store)
    {
        return $this->artisan('tsoft:sync-catalog', ['store' => $store->id]);
    }

    private function createStore(string $host, bool $withCatalogUrl = true): Store
    {
        $store = Store::create([
            'name' => $host,
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'catalog_url' => $withCatalogUrl ? "https://{$host}" : null,
        ]);
        $store->origins()->create(['origin' => "https://{$host}"]);

        return $store;
    }

    private function category(Store $store, string $externalId): Category
    {
        return Category::where('store_id', $store->id)->where('external_id', $externalId)->sole();
    }

    private function product(Store $store, string $externalId): Product
    {
        return Product::where('store_id', $store->id)->where('external_id', $externalId)->sole();
    }

    private function fakeCatalog(string $host, array $productPages, ?array $categories = null): void
    {
        $this->catalogs[$host] = [
            'categories' => $categories ?? $this->demoCategories(),
            'products' => $productPages,
        ];
    }

        // (Yardımcılar: fakeCatalog'dan sonra)
    // Ürün sayfası: HTML ya da HTTP durum kodu (int).
    private function fakePage(string $host, string $path, string|int $page): void
    {
        $this->pages[$host][$path] = $page;
    }

    // Demo mağazanın v4 temasındaki işaret (Claude, curl, 2026-10-19; KARARLAR.md → Adım 7 → 06).
    private function personalizationPage(int $productId): string
    {
        return '<html><body><div class="col-span-12 w-full [&[v-cloak]]:hidden" data-product="'.$productId
            .'" data-form="16" data-cart="" data-toggle="personalization" v-cloak></div></body></html>';
    }

    // (apiVariant'tan sonra)
    // Demo mağazadaki gibi (2026-10-19): url büyük (B), mediumUrl orta (O), smallUrl küçük (K) boy.
    // product-images kaydında ürün kimliği yok; ürüne bağlantı sadece ürünün images ilişkisinde.
    private function apiImage(int $id, int $sortOrder): array
    {
        return [
            'type' => 'product-images',
            'id' => (string) $id,
            'attributes' => [
                'url' => "https://cdn.magaza.test/Data/B/{$id}.jpg",
                'mediumUrl' => "https://cdn.magaza.test/Data/O/{$id}.jpg",
                'smallUrl' => "https://cdn.magaza.test/Data/K/{$id}.jpg",
                'sortOrder' => $sortOrder,
            ],
        ];
    }

    // Ürüne galeri ekler: images ilişkisi (verilen sırayla) + included kayıtları.
    private function withImages(array $product, array $images): array
    {
        $product['data']['relationships']['images'] = ['data' => array_map(
            fn (array $image) => ['type' => 'product-images', 'id' => $image['id']],
            $images
        )];
        $product['included'] = [...$product['included'], ...$images];

        return $product;
    }
    // Demo mağazadaki gibi: çocuk ebeveynden önce gelebiliyor (348 → 341), slug'lar anlamsız.
    private function demoCategories(): array
    {
        return [
            $this->apiCategory(335, 'Kadın', 0),
            $this->apiCategory(340, 'Üst Giyim', 335),
            $this->apiCategory(348, 'Pantolon', 341),
            $this->apiCategory(341, 'Alt Giyim', 335),
            $this->apiCategory(346, 'Gömlek', 340),
        ];
    }

    private function apiCategory(int $id, string $name, int $parentId): array
    {
        return [
            'type' => 'categories',
            'id' => (string) $id,
            'attributes' => [
                'name' => $name,
                'slug' => "ornek-kategori-{$id}",
                'parentId' => $parentId,
                'isActive' => true,
                'productCount' => 0,
            ],
        ];
    }

    private function apiProduct(int $id, string $name, array $attributes = [], array $variants = []): array
    {
        return [
            'data' => [
                'type' => 'products',
                'id' => (string) $id,
                'attributes' => array_merge([
                    'name' => $name,
                    'slug' => Str::slug($name),
                    'brand' => 'T-Soft',
                    'brandId' => 80,
                    'categoryId' => 346,
                    'categoryPath' => 'Kadın > Üst Giyim >',
                    'price' => $this->money('799.00'),
                    'vatIncluded' => true,
                    'vatRate' => 20,
                    'availableForSale' => true,
                    'hasVariants' => $variants !== [],
                    'image' => "https://cdn.magaza.test/{$id}.jpg",
                ], $attributes),
                'relationships' => [
                    'variants' => ['data' => array_map(
                        fn (array $variant) => ['type' => 'variants', 'id' => $variant['id']],
                        $variants
                    )],
                ],
            ],
            'included' => $variants,
        ];
    }

    // $options: ['Renk' => 'Mavi', 'Beden' => 'M']
    private function apiVariant(int $id, int $productId, array $options, bool $inStock = true, ?string $price = null): array
    {
        $attributes = [
            'productId' => $productId,
            'sku' => '',
            'barcode' => '',
            'options' => array_map(
                fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                array_keys($options),
                $options
            ),
            'inStock' => $inStock,
        ];

        if ($price !== null) {
            $attributes['price'] = $this->money($price);
        }

        return ['type' => 'variants', 'id' => (string) $id, 'attributes' => $attributes];
    }

    private function money(string $amount): array
    {
        return ['amount' => $amount, 'currencyCode' => 'TRY', 'decimalPlaces' => 2];
    }

    // Bilinmeyen adres ya da uç için null → preventStrayRequests testi düşürür.
    private function catalogResponse(Request $request)
    {
        $parts = parse_url($request->url());
        $catalog = $this->catalogs[$parts['host'] ?? ''] ?? null;

        if ($catalog === null) {
            
            return null;
                   
     
        }

        parse_str($parts['query'] ?? '', $query);
        $number = (int) ($query['page']['number'] ?? 1);
        $path = $parts['path'] ?? '';

        if (str_ends_with($path, '/categories')) {
            return Http::response($this->apiPage($request, $catalog['categories'], [], 1, 1, count($catalog['categories'])));
        }

        if (str_ends_with($path, '/products')) {
            $pages = $catalog['products'];
            $page = $pages[$number - 1] ?? [];

            if (is_int($page)) {
                return Http::response(['errors' => [['status' => (string) $page]]], $page);
            }

            $total = array_sum(array_map(fn ($p) => is_array($p) ? count($p) : 0, $pages));

            return Http::response($this->apiPage(
                $request,
                array_column($page, 'data'),
                array_merge([], ...array_column($page, 'included')),
                $number,
                max(1, count($pages)),
                $total
            ));
        }

        if (! str_starts_with($path, '/api/')) {
            $html = $this->pages[$parts['host']][$path] ?? '<html><body></body></html>';

            return is_int($html)
                ? Http::response('Sunucu hatası', $html)
                : Http::response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }


        return null;
    }

    private function apiPage(Request $request, array $data, array $included, int $number, int $lastPage, int $total): array
    {
        $base = strtok($request->url(), '?');
  
        return [
            'meta' => ['page' => ['currentPage' => $number, 'lastPage' => $lastPage, 'perPage' => 100, 'total' => $total]],
            'links' => [
                'next' => $number < $lastPage
                    ? $base.'?'.http_build_query(['page' => ['number' => $number + 1, 'size' => 100]])
                    : null,
            ],
            'data' => $data,
            'included' => $included,
        ];
    }

        // --- Platform (2026-10-12) ---

        public function test_store_platform_defaults_to_tsoft(): void
        {
            $store = $this->createStore('magaza-a.test');
    
            $this->assertSame('tsoft', $store->fresh()->platform);
        }
    
        public function test_sync_refuses_store_of_another_platform_and_writes_nothing(): void
        {
            $store = Store::create([
                'name' => 'Başka platform',
                'public_key' => 'st_'.Str::lower(Str::random(24)),
                'is_active' => true,
                'platform' => 'baska-platform',
            ]);
            $this->fakeCatalog('magaza-a.test', [[$this->apiProduct(771, 'Örnek Ürün 1')]]);
    
            $this->artisan('tsoft:sync-catalog', ['store' => $store->id, 'url' => 'https://magaza-a.test'])
                ->assertFailed();
    
            $this->assertNull($store->fresh()->catalog_url); // adres de kaydedilmedi
            $this->assertSame(0, Category::count());
            $this->assertSame(0, Product::count());
            Http::assertNothingSent();
        }
    
        public function test_tsoft_catalog_source_is_the_default_catalog_source(): void
        {
            $source = app(CatalogSource::class);
    
            $this->assertInstanceOf(TsoftCatalogSource::class, $source);
        }
    
        public function test_command_reads_catalog_through_catalog_source(): void
        {
            $store = $this->createStore('magaza-a.test');
            $fake = new class implements CatalogSource {
                public array $calls = [];
    
                public function fetch(Store $store, string $baseUrl): CatalogSnapshot
                {
                    $this->calls[] = [$store->id, $baseUrl];
    
                    throw new CatalogFetchException('sahte kaynak okunamadı');
                }
            };
            $this->app->instance(CatalogSource::class, $fake);
    
            $this->sync($store)->assertFailed();
    
            $this->assertSame([[$store->id, 'https://magaza-a.test']], $fake->calls);
            $this->assertSame(0, Product::count());
            Http::assertNothingSent(); // komut T-Soft'a kendisi bağlanmıyor
        }
}