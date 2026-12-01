<?php

namespace Tests\Feature;

use App\Mcp\StoreAnalytics;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi T6 (2026-12-01): MCP'nin "sonuçsuz aramalar" analitiği cevap metinlerinin başlangıcına bakıyor
// (StoreAnalytics::NO_RESULT_REPLIES). Refaktörde "sonuç yok" metni değişirse analitik sessizce bozulmasın: her biri
// gerçek akıştan üretilir ve listedeki başlangıçlardan biriyle başlamalı.
class NoResultRepliesTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-nr.test';

    private const VISITOR = '7c2e9a1b-4d6f-4a8e-b3c5-1e9f7a2d4b80';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_product_not_found_reply_is_a_no_result_reply(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()->andReturn([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'search_products', 'arguments' => ['query' => 'qqzzxx']]]]],
        ]));

        $this->assertNoResultReply($this->chat($store, 'bana bir şey önerir misin'));
    }

    public function test_name_not_found_reply_is_a_no_result_reply(): void
    {
        $store = $this->createStore();
        $this->product($store, 'Nehir Kanvas Sırt Çantası');
        $this->product($store, 'Mavera Softshell Mont');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, 'nehir softshell sepete ekle');

        $this->assertStringStartsWith('Bu adla bir ürün bulamadım', $response->json('reply'));
        $this->assertNoResultReply($response);
    }

    public function test_not_in_catalog_reply_is_a_no_result_reply(): void
    {
        $store = $this->createStore();
        $this->product($store, 'Mavera Softshell Mont');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, 'bunu sepete ekle', ['page_type' => 'product', 'product' => ['id' => '99999', 'name' => 'Sayfadaki Ürün']]);

        $this->assertStringStartsWith('Bu ürünü kataloğumda bulamadım', $response->json('reply'));
        $this->assertNoResultReply($response);
    }

    private function assertNoResultReply(TestResponse $response): void
    {
        $reply = (string) $response->assertOk()->json('reply');
        $matches = array_filter(StoreAnalytics::NO_RESULT_REPLIES, fn (string $prefix) => str_starts_with($reply, $prefix));
        $this->assertNotEmpty($matches, "NO_RESULT_REPLIES başlangıçlarından biriyle başlamıyor: {$reply}");
    }

    private function chat(Store $store, string $message, ?array $context = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'context' => $context]), ['Origin' => self::ORIGIN]);
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::firstOrCreate(['store_id' => $store->id, 'slug' => 'giyim'], ['name' => 'Giyim', 'is_active' => true]);

        return Product::create(['store_id' => $store->id, 'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(3),
            'price' => 999, 'stock' => 1, 'is_active' => true, 'external_id' => (string) random_int(1000, 9999)]);
    }

    private function createStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
