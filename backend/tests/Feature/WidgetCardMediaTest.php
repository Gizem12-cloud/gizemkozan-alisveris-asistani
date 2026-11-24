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

// 06 Tur 5b: widget kartında ürün fotoğrafı, ürün sayfası bağlantısı ve "ürün sayfasında seç" bayrağı (kararlar M, K).
// Site kartı (/api/chat) değişmez.
class WidgetCardMediaTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_store_card_includes_image_and_product_page_url(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, '774', [
            'image_url' => 'https://public.tsoftstatic.com/Data/K/D77/755.webp',
            'page_url' => '/ornek-urun-3-sari',
        ]);
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.external_id', '774')
            ->assertJsonPath('products.0.image_url', 'https://public.tsoftstatic.com/Data/K/D77/755.webp')
            ->assertJsonPath('products.0.url', '/ornek-urun-3-sari')
            ->assertJsonPath('products.0.requires_product_page', false);
    }

    public function test_store_card_says_when_selection_is_made_on_product_page(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, '780', ['page_url' => '/ornek-urun-9', 'requires_product_page' => true]);
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.requires_product_page', true)
            ->assertJsonPath('products.0.url', '/ornek-urun-9');
    }

    public function test_json_store_card_has_no_image_or_page_url(): void
    {
        $store = $this->createStore('json');
        $this->createProduct($store, 'LN-0001');
        $this->mockHarmlessOllama();

        $card = $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.requires_product_page', false)
            ->json('products.0');

        // Kurgusal ürün: alanlar var ama boş; widget gri kutu gösterir, adı bağlantısız yazar.
        $this->assertArrayHasKey('image_url', $card);
        $this->assertArrayHasKey('url', $card);
        $this->assertNull($card['image_url']);
        $this->assertNull($card['url']);
    }

    public function test_site_card_has_no_media_fields(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->createProduct(null, null, ['image_url' => 'https://images.pexels.com/photos/1/kulaklik.jpg']);
        $this->mockHarmlessOllama();

        $this->postJson('/api/chat', ['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonPath('products.0.name', 'Sony Kulaklık')
            ->assertJsonMissingPath('products.0.image_url')
            ->assertJsonMissingPath('products.0.url')
            ->assertJsonMissingPath('products.0.requires_product_page');
    }

    public function test_add_to_cart_for_product_page_product_points_to_product_page(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '780', ['page_url' => '/ornek-urun-9', 'requires_product_page' => true]);
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id, 'quantity' => 1]);

        $conversationId = $this->widgetPost($store, 'kulaklık arıyorum')->json('conversation_id');
      $response = $this->widgetPost($store, 'evet, o olsun', $conversationId);

        // Onay kartı yine gelir (karar 6) ama butonu "Ürün sayfasında seç"; cevap da bunu söyler.
        $response->assertOk()
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.requires_product_page', true);
        $this->assertStringContainsString('ürün sayfasında', $response->json('reply'));
        $this->assertStringNotContainsString('"Sepete ekle"ye bastığında', $response->json('reply'));
    }

    private function createStore(string $platform = 'tsoft'): Store
    {
        $store = Store::create([
            'name' => 'Mağaza A',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => $platform,
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }

    // $store null → sitenin kataloğu. $attributes: image_url, page_url, requires_product_page gibi ek alanlar.
    private function createProduct(?Store $store, ?string $externalId, array $attributes = []): Product
    {
        $category = Category::create([
            'store_id' => $store?->id,
            'name' => 'Kulaklık',
            'slug' => 'kulaklik',
            'is_active' => true,
        ]);

        return Product::create(array_merge([
            'store_id' => $store?->id,
            'external_id' => $externalId,
            'category_id' => $category->id,
            'name' => 'Sony Kulaklık',
            'slug' => 'sony-kulaklik',
            'description' => 'Sony Kulaklık',
            'price' => 2500,
            'stock' => 1,
            'brand' => 'Sony',
            'is_active' => true,
        ], $attributes));
    }

    private function widgetPost(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'conversation_id' => $conversationId,
            'message' => $message,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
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