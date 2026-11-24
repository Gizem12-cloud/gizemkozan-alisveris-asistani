<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Profile\Recommendations;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Karşılamadaki ürünler (Tur A → birleştirme, 2026-11-22): widget tek yoldan, öneri servisinden alır
// (POST /api/widget/recommendations → Recommendations::forIdentity). Profil yoksa popüler; olay da yoksa en yeni
// ürünler "Yeni gelenlerden" etiketiyle. Eski /api/widget/welcome ucu ve WelcomeProducts kaldırıldı (aynı işi yapan iki
// yol kalmasın). Sohbet oluşturulmaz, model çağrılmaz; istekte kişisel veri yok.
class WidgetWelcomeTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_without_events_welcome_shows_three_newest_in_stock_products_of_this_store_labelled_new(): void
    {
        $store = $this->createStore();
        $other = $this->createStore('https://magaza-b.test');
        $category = $this->category($store);
        $this->createProduct($store, $category, '701', 'Eski Ürün');
        $second = $this->createProduct($store, $category, '702', 'İkinci Ürün');
        $third = $this->createProduct($store, $category, '703', 'Üçüncü Ürün');
        $this->createProduct($store, $category, '704', 'Tükenmiş Ürün', ['stock' => 0]);
        $this->createProduct($store, $category, '705', 'Pasif Ürün', ['is_active' => false]);
        $newest = $this->createProduct($store, $category, '706', 'Yeni Ürün');
        $this->createProduct($other, $this->category($other), '707', 'Başka Mağazanın Ürünü');
        $this->forbidOllama();

        $response = $this->welcome($store)->assertOk()->assertJsonPath('platform', 'tsoft')->assertJsonPath('source', 'popular');

        $ids = array_column($response->json('products'), 'id');
        $this->assertSame([$newest->id, $third->id, $second->id], $ids);
        foreach ($ids as $id) {
            $this->assertSame(Recommendations::REASON_NEW, $response->json("reasons.{$id}"));
        }
    }

    public function test_cards_are_store_cards_with_cart_fields(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, $this->category($store), '780', 'Kanvas Sırt Çantası');
        $product->variants()->create([
            'external_id' => '801',
            'options' => [['name' => 'Renk', 'value' => 'Krem']],
            'in_stock' => true,
            'price' => null,
        ]);
        $this->forbidOllama();

        $this->welcome($store)
            ->assertOk()
            ->assertJsonPath('products.0.external_id', '780')
            ->assertJsonPath('products.0.variants.0.id', '801');
    }

    public function test_empty_catalog_returns_no_products(): void
    {
        $store = $this->createStore();
        $this->forbidOllama();

        $this->welcome($store)->assertOk()->assertJsonPath('products', []);
    }

    public function test_does_not_create_a_conversation(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store), '701', 'Ürün');
        $this->forbidOllama();

        $this->welcome($store)->assertOk();

        $this->assertSame(0, ChatConversation::count());
    }

    public function test_old_welcome_endpoint_is_removed(): void
    {
        $store = $this->createStore();

        $this->postJson('/api/widget/welcome', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR], ['Origin' => self::ORIGIN])
            ->assertNotFound();
    }

    public function test_invalid_visitor_id_is_rejected(): void
    {
        $store = $this->createStore();
        $this->forbidOllama();

        $this->postJson('/api/widget/recommendations', ['store_key' => $store->public_key, 'visitor_id' => 'abc'], ['Origin' => self::ORIGIN])
            ->assertUnprocessable();
    }

    private function welcome(Store $store): TestResponse
    {
        return $this->postJson(
            '/api/widget/recommendations',
            ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'limit' => 3],
            ['Origin' => $store->origins()->value('origin')]
        );
    }

    private function createStore(string $origin = self::ORIGIN): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }

    private function category(Store $store): Category
    {
        return Category::create([
            'store_id' => $store->id,
            'name' => 'Çanta',
            'slug' => 'canta-'.Str::random(4),
            'is_active' => true,
        ]);
    }

    private function createProduct(Store $store, Category $category, string $externalId, string $name, array $attributes = []): Product
    {
        return Product::create(array_merge([
            'store_id' => $store->id,
            'external_id' => $externalId,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.$externalId,
            'description' => $name,
            'price' => 899.90,
            'stock' => 1,
            'brand' => 'Nehir',
            'is_active' => true,
        ], $attributes));
    }

    private function forbidOllama(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }
}
