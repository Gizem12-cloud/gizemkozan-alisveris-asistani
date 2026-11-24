<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class ProductCardStockTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_widget_card_of_store_product_marks_stock_quantity_as_unknown(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, stock: 1);
        $this->mockHarmlessOllama();

        $this->widgetPost($store, ['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.stock_quantity_known', false);
    }

    public function test_api_chat_card_of_site_product_keeps_stock_quantity(): void
    {
        $product = $this->createProduct(null, stock: 7);
        $this->mockHarmlessOllama();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/chat', ['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.stock', 7)
            ->assertJsonPath('products.0.stock_quantity_known', true);
    }

    public function test_widget_get_product_card_marks_stock_quantity_as_unknown(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, stock: 1);
        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($product): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [['function' => ['name' => 'get_product', 'arguments' => ['product_id' => $product->id]]]],
                ],
            ]);
        });

        $this->widgetPost($store, ['message' => 'bu ürünün bilgisi'])
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.stock_quantity_known', false);
    }

    private function createStore(): Store
    {
        $store = Store::create([
            'name' => 'Mağaza A',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }

    // $store null → sitenin kataloğu.
    private function createProduct(?Store $store, int $stock): Product
    {
        $category = Category::create([
            'store_id' => $store?->id,
            'name' => 'Kulaklık',
            'slug' => 'kulaklik',
            'is_active' => true,
        ]);

        return Product::create([
            'store_id' => $store?->id,
            'category_id' => $category->id,
            'name' => 'Sony Kulaklık',
            'slug' => 'sony-kulaklik',
            'description' => 'Sony Kulaklık',
            'price' => 2500,
            'stock' => $stock,
            'brand' => 'Sony',
            'is_active' => true,
        ]);
    }

    private function widgetPost(Store $store, array $overrides): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/widget/chat', array_merge([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
        ], $overrides), ['Origin' => self::ORIGIN]);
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