<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class StoreCatalogIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN_A = 'https://magaza-a.test';
    private const ORIGIN_B = 'https://magaza-b.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    // --- Deterministik eşleştirme ---

    public function test_widget_search_returns_only_products_of_requesting_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        // Aynı ad ve slug iki mağazada: T-Soft demo mağazalarının hepsi aynı örnek kataloğu taşıyor.
        $productA = $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'kulaklik-1');
        $this->createProduct($this->createCategory($b, 'Kulaklık', 'kulaklik'), 'JBL Kulaklık', 'kulaklik-1');
        $this->mockHarmlessOllama();

        $response = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']));

        $response->assertOk()->assertJsonMissingPath('question');
        $this->assertSame([$productA->id], array_column($response->json('products'), 'id'));
    }

    public function test_widget_does_not_match_category_that_exists_only_in_another_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik');
        $this->createProduct($this->createCategory($b, 'Gömlek', 'gomlek'), 'Beyaz Gömlek', 'beyaz-gomlek');
        $this->mockHarmlessOllama();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'gömlek arıyorum']))
            ->assertOk()
            ->assertJsonPath('products', [])
            ->assertJsonMissingPath('question');
    }

    public function test_widget_does_not_match_brand_that_exists_only_in_another_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik', brand: 'Sony');
        $this->createProduct($this->createCategory($b, 'Spor Ayakkabı', 'spor-ayakkabi'), 'Nike Air', 'nike-air', brand: 'Nike');
        $this->mockHarmlessOllama();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'nike var mı']))
            ->assertOk()
            ->assertJsonPath('products', []);
    }

    public function test_widget_color_only_message_derives_categories_only_from_own_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $productA = $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik', color: 'Siyah');
        $this->createProduct($this->createCategory($b, 'Gömlek', 'gomlek'), 'Siyah Gömlek', 'siyah-gomlek', color: 'Siyah');
        $this->mockHarmlessOllama();

        // A'da siyah ürün tek kategoride → soru yok, ürünler doğrudan (madde 6).
        $response = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'siyah ürün var mı']));

        $response->assertOk()->assertJsonMissingPath('question');
        $this->assertSame([$productA->id], array_column($response->json('products'), 'id'));
    }

    public function test_widget_typo_correction_uses_only_own_store_categories(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->createProduct($this->createCategory($a, 'Gömlek', 'gomlek'), 'Beyaz Gömlek', 'beyaz-gomlek');
        $this->createProduct($this->createCategory($b, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik');
        $this->mockHarmlessOllama();

        $response = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklk arıyorum']));

        $response->assertOk()->assertJsonPath('products', []);
        $this->assertStringNotContainsString('Kulaklık', $response->json('reply'));
    }

    // --- Model araçları ---

    public function test_widget_tool_definitions_list_only_own_store_categories(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $leafA = $this->createCategory($a, 'Gömlek', 'ornek-kategori-1-1-2');
        $leafB = $this->createCategory($b, 'Bluz', 'ornek-kategori-1-1-1');

        $tools = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$tools): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages, array $definitions) use (&$tools) {
                $tools = $definitions;

                return ['message' => ['role' => 'assistant', 'content' => 'Merhaba']];
            });
        });

        $this->widgetPost(self::ORIGIN_A, $this->payload($a))->assertOk();

        $description = collect($tools)->firstWhere('function.name', 'search_products')
            ['function']['parameters']['properties']['category_id']['description'];
        // Biçimden bağımsız: "{id}: " kalıbıyla, başka bir ID'nin parçası olmadan.
        $this->assertMatchesRegularExpression("/(?<!\\d){$leafA->id}: /", $description);
        $this->assertDoesNotMatchRegularExpression("/(?<!\\d){$leafB->id}: /", $description);
    }

    public function test_widget_search_products_tool_ignores_category_id_of_another_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik');
        $categoryB = $this->createCategory($b, 'Gömlek', 'gomlek');
        $this->createProduct($categoryB, 'Beyaz Gömlek', 'beyaz-gomlek');
        $this->mockToolCall('search_products', ['category_id' => $categoryB->id]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a))
            ->assertOk()
            ->assertJsonPath('products', []);
    }

    public function test_widget_get_product_tool_ignores_product_of_another_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $productB = $this->createProduct($this->createCategory($b, 'Gömlek', 'gomlek'), 'Beyaz Gömlek', 'beyaz-gomlek');
        $this->mockToolCall('get_product', ['product_id' => $productB->id]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a))
            ->assertOk()
            ->assertJsonPath('products', []);
    }

    public function test_widget_list_categories_tool_returns_only_own_store_roots(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->createCategory($a, 'Kulaklık', 'kulaklik', $this->createCategory($a, 'Elektronik', 'elektronik'));
        $this->createCategory($b, 'Gömlek', 'gomlek', $this->createCategory($b, 'Kadın', 'kadin'));
        $this->mockToolCall('list_categories', []);

        $reply = $this->widgetPost(self::ORIGIN_A, $this->payload($a))->assertOk()->json('reply');

        $this->assertStringContainsString('Elektronik', $reply);
        $this->assertStringNotContainsString('Kadın', $reply);
    }

    // --- Site tarafı (karar 8) ---

    public function test_api_chat_does_not_see_store_catalog(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->createProduct($this->createCategory($a, 'Kulaklık', 'kulaklik'), 'Sony Kulaklık', 'sony-kulaklik');
        $this->mockHarmlessOllama();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/chat', ['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonPath('products', []);
    }

    public function test_site_products_endpoint_lists_only_site_products(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $siteProduct = $this->createProduct($this->createCategory(null, 'Kulaklık', 'site-kulaklik'), 'Site Kulaklık', 'site-kulaklik-1');
        $this->createProduct($this->createCategory($a, 'Kulaklık', 'magaza-kulaklik'), 'Mağaza Kulaklık', 'magaza-kulaklik-1');

        $ids = collect($this->getJson('/api/products')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$siteProduct->id], $ids);
    }

    public function test_site_categories_endpoint_lists_only_site_categories(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $siteRoot = $this->createCategory(null, 'Elektronik', 'site-elektronik');
        $this->createCategory($a, 'Kadın', 'ornek-kategori-1');

        $ids = collect($this->getJson('/api/categories')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$siteRoot->id], $ids);
    }

    // --- Yardımcılar ---

    private function createStore(string $label, string $origin): Store
    {
        $store = Store::create([
            'name' => "Mağaza {$label}",
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
        ]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }

    // $store null → sitenin kataloğu.
    private function createCategory(?Store $store, string $name, string $slug, ?Category $parent = null): Category
    {
        return Category::create([
            'store_id' => $store?->id,
            'name' => $name,
            'slug' => $slug,
            'parent_id' => $parent?->id,
            'is_active' => true,
        ]);
    }

    private function createProduct(
        Category $category,
        string $name,
        string $slug,
        string $brand = 'Test',
        string $color = 'Siyah'
    ): Product {
        return Product::create([
            'store_id' => $category->store_id,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => $slug,
            'description' => $name,
            'price' => 2500,
            'stock' => 5,
            'brand' => $brand,
            'color' => $color,
            'is_active' => true,
        ]);
    }

    private function payload(Store $store, array $overrides = []): array
    {
        return array_merge([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => 'merhaba',
        ], $overrides);
    }

    private function widgetPost(string $origin, array $payload): TestResponse
    {
        return $this->postJson('/api/widget/chat', $payload, ['Origin' => $origin]);
    }

    private function mockToolCall(string $name, array $arguments): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($name, $arguments): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [['function' => ['name' => $name, 'arguments' => $arguments]]],
                ],
            ]);
        });
    }

    private function mockHarmlessOllama(): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
            ]);
        });
    }
}