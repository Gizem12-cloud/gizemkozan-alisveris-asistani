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

// 06: widget kartında sepete ekleme verisi (varyantlar, platform, hazır seçili renk) ve sohbetten gelen sepet
// aksiyonlarının dürüst cevabı. Sepet işlemi tarayıcıda; backend sadece veri verir.
class WidgetCartCardTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_store_product_card_includes_external_id_and_variants(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '774');
        $this->addVariant($product, '811', ['Renk' => 'Siyah', 'Beden' => 'S']);
        $this->addVariant($product, '812', ['Renk' => 'Siyah', 'Beden' => 'M'], inStock: false, price: '2799.90');
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.external_id', '774')
            ->assertJsonCount(2, 'products.0.variants')
            ->assertJsonPath('products.0.variants.0.id', '811')
            ->assertJsonPath('products.0.variants.0.options', [
                ['name' => 'Renk', 'value' => 'Siyah'],
                ['name' => 'Beden', 'value' => 'S'],
            ])
            ->assertJsonPath('products.0.variants.0.in_stock', true)
            ->assertJsonPath('products.0.variants.1.id', '812')
            ->assertJsonPath('products.0.variants.1.in_stock', false)
            ->assertJsonPath('products.0.variants.1.price', '2799.90');
    }

    public function test_variant_without_own_price_gets_product_price(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '774');
        $this->addVariant($product, '811', ['Beden' => 'S']);
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.variants.0.price', '2500.00');
    }

    public function test_store_product_without_variants_has_empty_variant_list(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, '771');
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'kulaklık arıyorum')
            ->assertOk()
            ->assertJsonPath('products.0.external_id', '771')
            ->assertJsonPath('products.0.variants', []);
    }

    public function test_site_product_card_has_no_variant_fields(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->createProduct(null, null);
        $this->mockHarmlessOllama();

        $this->postJson('/api/chat', ['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonMissingPath('products.0.external_id')
            ->assertJsonMissingPath('products.0.variants')
            ->assertJsonMissingPath('platform');
    }

    public function test_widget_response_includes_store_platform(): void
    {
        $store = $this->createStore(); // varsayılan platform: tsoft
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'merhaba')
            ->assertOk()
            ->assertJsonPath('platform', 'tsoft');
    }

    public function test_widget_response_platform_follows_store_record(): void
    {
        $store = $this->createStore('json');
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'merhaba')
            ->assertOk()
            ->assertJsonPath('platform', 'json');
    }

    public function test_card_preselects_color_from_message(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '776', color: 'Siyah');
        $this->addVariant($product, '820', ['Renk' => 'Siyah', 'Beden' => 'S']);
        $this->addVariant($product, '821', ['Renk' => 'Siyah', 'Beden' => 'M']);
        $this->mockHarmlessOllama();

        $this->widgetPost($store, 'siyah kulaklık')
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.preselected', ['Renk' => 'Siyah']);
    }

    public function test_add_to_cart_action_comes_with_card_and_does_not_claim_added(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '774');
        $this->addVariant($product, '811', ['Beden' => 'S']);
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id, 'quantity' => 2]);

        $conversationId = $this->widgetPost($store, 'kulaklık arıyorum')->json('conversation_id');
        $response = $this->widgetPost($store, 'evet, o olsun', $conversationId);

        $response->assertOk()
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('actions.0.product_id', $product->id)
            ->assertJsonPath('actions.0.variant_id', null)
            ->assertJsonPath('actions.0.quantity', 2)
            // Onay kartı: widget doğrudan eklemez, müşteri karttaki butona basar (karar 6).
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonCount(1, 'products.0.variants');
        $this->assertStringNotContainsString('ekleniyor', $response->json('reply'));
    }

    public function test_remove_from_cart_reply_does_not_claim_removed(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, '774');
        $this->mockToolCall('remove_from_cart', ['product_id' => $product->id]);

        $conversationId = $this->widgetPost($store, 'kulaklık arıyorum')->json('conversation_id');
        $response = $this->widgetPost($store, 'onu çıkarır mısın', $conversationId);

        // 06 sadece sepete ekleme; çıkarma sepet sayfasında (aksiyon bağlantı olarak gösterilir).
        $response->assertOk()->assertJsonPath('actions.0.type', 'remove_from_cart');
        $this->assertStringNotContainsString('çıkarılıyor', $response->json('reply'));
    }

    public function test_context_cart_with_token_field_is_rejected(): void
    {
        $store = $this->createStore();
        $this->mockOllamaNeverCalled();

        // CART_CSRF_TOKEN bizim backend'e hiçbir alanda gelmemeli; gelirse görünür hata (422).
        $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => 'sepetimde ne var',
            'context' => ['cart' => ['count' => 1, 'total' => 799, 'csrfToken' => str_repeat('a', 64)]],
        ], ['Origin' => self::ORIGIN])->assertUnprocessable();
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

    // $store null → sitenin kataloğu.
    private function createProduct(?Store $store, ?string $externalId, ?string $color = null): Product
    {
        $category = Category::create([
            'store_id' => $store?->id,
            'name' => 'Kulaklık',
            'slug' => 'kulaklik',
            'is_active' => true,
        ]);

        return Product::create([
            'store_id' => $store?->id,
            'external_id' => $externalId,
            'category_id' => $category->id,
            'name' => 'Sony Kulaklık',
            'slug' => 'sony-kulaklik',
            'description' => 'Sony Kulaklık',
            'price' => 2500,
            'stock' => 1,
            'brand' => 'Sony',
            'color' => $color,
            'is_active' => true,
        ]);
    }

    // $options sıralı: ['Renk' => 'Siyah', 'Beden' => 'M'].
    private function addVariant(Product $product, string $externalId, array $options, bool $inStock = true, ?string $price = null): void
    {
        $product->variants()->create([
            'external_id' => $externalId,
            'options' => array_map(
                fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                array_keys($options),
                array_values($options)
            ),
            'in_stock' => $inStock,
            'price' => $price,
        ]);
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

    private function mockOllamaNeverCalled(): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('chat');
        });
    }
}