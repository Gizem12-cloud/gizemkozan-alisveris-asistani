<?php

namespace Tests\Feature;

use App\Catalog\CatalogSnapshot;
use App\Catalog\CatalogSource;
use App\Catalog\CatalogSourceResolver;
use App\Catalog\CategoryData;
use App\Catalog\Json\JsonCatalogSource;
use App\Catalog\ProductData;
use App\Catalog\Tsoft\TsoftCatalogSource;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogSyncCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([]);
        Http::preventStrayRequests();
    }

    public function test_resolver_picks_catalog_source_by_store_platform(): void
    {
        $resolver = app(CatalogSourceResolver::class);

        $this->assertInstanceOf(TsoftCatalogSource::class, $resolver->for($this->store('tsoft')));
        $this->assertInstanceOf(JsonCatalogSource::class, $resolver->for($this->store('json')));
        $this->assertNull($resolver->for($this->store('baska-platform')));
    }

    public function test_catalog_sync_reads_tsoft_store_through_tsoft_source(): void
    {
        $store = $this->store('tsoft', 'https://magaza-a.test');
        $fake = new class implements CatalogSource
        {
            public array $calls = [];

            public function fetch(Store $store, string $baseUrl): CatalogSnapshot
            {
                $this->calls[] = [$store->id, $baseUrl];

                return new CatalogSnapshot(
                    [new CategoryData(externalId: '346', name: 'Gömlek', slug: 'ornek-kategori-346', parentExternalId: null, isActive: true)],
                    [new ProductData(
                        externalId: '771',
                        name: 'Örnek Ürün 1',
                        slug: 'ornek-urun-1',
                        categoryExternalId: '346',
                        price: '799.00',
                        brand: 'T-Soft',
                        color: null,
                        imageUrl: null,
                        inStock: true,
                    )],
                );
            }
        };
        // Çözümleyici kaynağı container'dan alır; T-Soft'a gerçek istek atılmaz.
        $this->app->instance(TsoftCatalogSource::class, $fake);

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertSame([[$store->id, 'https://magaza-a.test']], $fake->calls);
        $this->assertSame(1, Product::where('store_id', $store->id)->where('external_id', '771')->count());
    }

    public function test_catalog_sync_refuses_unsupported_platform_and_writes_nothing(): void
    {
        $store = $this->store('baska-platform', 'https://magaza-a.test');

        $this->artisan('catalog:sync', ['store' => $store->id])->assertFailed();

        $this->assertSame(0, Category::count());
        $this->assertSame(0, Product::count());
        Http::assertNothingSent();
    }

    public function test_catalog_sync_fails_for_unknown_store_or_missing_catalog_location(): void
    {
        $this->artisan('catalog:sync', ['store' => 999999])->assertFailed();

        $store = $this->store('json');
        $this->artisan('catalog:sync', ['store' => $store->id])->assertFailed();

        $this->assertSame(0, Product::count());
    }

    public function test_tsoft_sync_command_still_refuses_json_store(): void
    {
        $store = $this->store('json', 'database/catalogs/demo-giyim.json');

        $this->artisan('tsoft:sync-catalog', ['store' => $store->id])->assertFailed();

        $this->assertSame('database/catalogs/demo-giyim.json', $store->fresh()->catalog_url);
        $this->assertSame(0, Product::count());
        Http::assertNothingSent();
    }

    private function store(string $platform, ?string $catalogUrl = null): Store
    {
        return Store::create([
            'name' => "Mağaza ({$platform})",
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => $platform,
            'catalog_url' => $catalogUrl,
        ]);
    }
}