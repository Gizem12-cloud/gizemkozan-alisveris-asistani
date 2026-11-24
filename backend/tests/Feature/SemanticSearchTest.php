<?php

namespace Tests\Feature;

use App\AI\Embeddings\EmbeddingModel;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Fakes\FakeEmbeddingModel;
use Tests\TestCase;

// Mimari revizyon 4 (2026-11-24): pgvector + ürün vektörleri (catalog:embed, hash'e göre sadece değişenler) ve widget'ta
// hibrit anlamsal arama (kapı deterministik: ürün sözlüğü ya da tarif dili; bilinmeyen isim varsa yok). Gömme modeli
// testlerde sahte (Tests\Fakes\FakeEmbeddingModel — kelime torbası); gerçek Ollama'ya gidilmez.
class SemanticSearchTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN_A = 'https://magaza-a.test';

    private const ORIGIN_B = 'https://magaza-b.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Sahte model kelime örtüşmesiyle benzerlik verir; gerçek modelin eşikleri burada anlamsız.
        config(['services.ai.embeddings.min_similarity' => 0.1, 'services.ai.embeddings.min_similarity_keyword' => 0.1,
            'services.ai.embeddings.batch_size' => 2]);
    }

    public function test_catalog_embed_embeds_active_products_in_small_batches_and_skips_unchanged(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $category = $this->category($store, 'Mont');
        foreach (['Sıcak Tutan Polar Mont', 'Su Geçirmez Mont', 'Şişme Mont'] as $name) {
            $this->product($store, $category, $name);
        }
        $this->product($store, $category, 'Pasif Mont', active: false);

        $this->artisan('catalog:embed', ['store' => $store->id])->expectsOutputToContain('3 aktif ürün; 3 gömüldü, 0 değişmedi')->assertSuccessful();
        $this->assertSame(2, $this->fake()->calls); // parti boyutu 2 → 3 ürün 2 istekte

        $this->artisan('catalog:embed', ['store' => $store->id])->expectsOutputToContain('0 gömüldü, 3 değişmedi')->assertSuccessful();
        $this->assertSame(2, $this->fake()->calls); // değişmeyen için model çağrılmadı

        Product::query()->where('name', 'Şişme Mont')->update(['name' => 'Kaz Tüyü Şişme Mont']);
        Product::query()->where('name', 'Su Geçirmez Mont')->update(['is_active' => false]);
        $this->artisan('catalog:embed', ['store' => $store->id])->expectsOutputToContain('2 aktif ürün; 1 gömüldü, 1 değişmedi, 1 vektör silindi')->assertSuccessful();
        $this->assertSame(2, ProductEmbedding::acrossStores()->count());
    }

    public function test_embedding_text_has_name_and_category_path_but_not_price_or_sizes(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $parent = $this->category($store, 'Kadın');
        $leaf = Category::create(['store_id' => $store->id, 'name' => 'Mont', 'slug' => 'mont-'.Str::random(4), 'parent_id' => $parent->id, 'is_active' => true]);
        $product = $this->product($store, $leaf, 'Lina Kısa Puf Mont', brand: 'Lina');
        $product->variants()->create(['external_id' => 'v1', 'options' => [['name' => 'Beden', 'value' => 'XS']], 'in_stock' => true]);

        $this->artisan('catalog:embed', ['store' => $store->id])->assertSuccessful();

        $text = ProductEmbedding::acrossStores()->sole()->text;
        $this->assertSame('Lina Kısa Puf Mont. Kadın > Mont.', $text); // marka adda geçtiği için tekrar yazılmaz
        $this->assertStringNotContainsString('XS', $text);
        $this->assertStringNotContainsString('999', $text);
        $this->assertSame('sahte-bge', ProductEmbedding::acrossStores()->sole()->model);
    }

    public function test_catalog_embed_touches_only_the_given_store(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $this->product($a, $this->category($a, 'Mont'), 'Polar Mont');
        $this->product($b, $this->category($b, 'Mont'), 'Şişme Mont');

        $this->artisan('catalog:embed', ['store' => $a->id])->assertSuccessful();

        $this->assertSame([$a->id], ProductEmbedding::acrossStores()->pluck('store_id')->all());
    }

    public function test_descriptive_query_returns_closest_products_without_calling_the_chat_model(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $category = $this->category($store, 'Dış Giyim');
        $warm = $this->product($store, $category, 'Kalın Polar Mont');
        $this->product($store, $category, 'Hafif Yazlık Şort');
        $this->embed($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, self::ORIGIN_A, 'kışın kalın bir şey');

        $response->assertOk()->assertJsonPath('reply', 'Anlattığına en yakın bulduğum ürünler bunlar.');
        $this->assertSame($warm->id, $response->json('products.0.id'));
    }

    public function test_word_from_product_names_without_category_match_uses_semantic_search(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $category = $this->category($store, 'Şapka');
        $beanie = $this->product($store, $category, 'Unisex Örgü Bere');
        $this->product($store, $category, 'Beyzbol Şapkası');
        $this->embed($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, self::ORIGIN_A, 'bere');

        $this->assertSame($beanie->id, $response->json('products.0.id'));
    }

    public function test_unknown_nouns_small_talk_and_store_topics_go_to_the_model(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $this->product($store, $this->category($store, 'Mont'), 'Kalın Polar Mont');
        $this->embed($store);
        $calls = $this->fake()->calls;
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->times(4)
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'Nasıl yardımcı olabilirim?']]));

        foreach (['çocuğum için oyuncak', 'teşekkürler', 'kargo ne zaman gelir', 'laptop'] as $message) {
            $this->chat($store, self::ORIGIN_A, $message)->assertOk()->assertJsonPath('products', []);
        }

        $this->assertSame($calls, $this->fake()->calls); // kapı kapalı: sorgu vektörü bile gömülmedi
    }

    public function test_semantic_results_respect_gender_price_and_store(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $women = $this->category($a, 'Kadın');
        $men = $this->category($a, 'Erkek');
        $womenCoat = Category::create(['store_id' => $a->id, 'name' => 'Mont', 'slug' => 'kmont', 'parent_id' => $women->id, 'is_active' => true]);
        $menCoat = Category::create(['store_id' => $a->id, 'name' => 'Mont', 'slug' => 'emont', 'parent_id' => $men->id, 'is_active' => true]);
        $this->product($a, $womenCoat, 'Kadın Kalın Polar Mont', price: 900);
        $menCheap = $this->product($a, $menCoat, 'Erkek Kalın Polar Mont', price: 900);
        $this->product($a, $menCoat, 'Erkek Kalın Kaz Tüyü Mont', price: 5000);
        // B mağazasında aynı adlı, daha "benzer" ürün: A'nın cevabına asla girmez.
        $this->product($b, $this->category($b, 'Mont'), 'Erkek Kalın Polar Mont kışın kalın');
        $this->embed($a);
        $this->embed($b);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($a, self::ORIGIN_A, 'erkek için kışın kalın bir şey 1000 tl altı');

        $this->assertSame([$menCheap->id], array_column($response->json('products'), 'id'));
    }

    public function test_store_without_embeddings_never_calls_the_embedding_model(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $this->product($store, $this->category($store, 'Mont'), 'Kalın Polar Mont');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'Nasıl yardımcı olabilirim?']]));

        $this->chat($store, self::ORIGIN_A, 'kışın kalın bir şey')->assertOk();

        $this->assertSame(0, $this->fake()->calls);
    }

    public function test_embedding_failure_falls_back_to_the_model(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $this->product($store, $this->category($store, 'Mont'), 'Kalın Polar Mont');
        $this->embed($store);
        $this->app->singleton(EmbeddingModel::class, fn () => new class implements EmbeddingModel
        {
            public function name(): string
            {
                return 'sahte-bge';
            }

            public function dimensions(): int
            {
                return 1024;
            }

            public function embed(array $texts): array
            {
                throw new RuntimeException('Ollama kapalı');
            }
        });
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'Nasıl yardımcı olabilirim?']]));

        $this->chat($store, self::ORIGIN_A, 'kışın kalın bir şey')->assertOk()->assertJsonPath('products', []);
    }

    public function test_model_search_query_without_keyword_match_falls_back_to_vectors(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $category = $this->category($store, 'Mont');
        $coat = $this->product($store, $category, 'Kalın Polar Mont');
        $this->embed($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()->andReturn([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['function' => ['name' => 'search_products', 'arguments' => ['query' => 'polar kalın']]],
            ]],
        ]));

        // "hediye" bilinmeyen isim → anlamsal kapı kapalı → model. Modelin sorgusu "polar kalın" adda bitişik geçmiyor (ad
        // "Kalın Polar Mont") → kelime araması (ILIKE) boş → vektör yedeği bulur.
        $this->assertSame(0, Product::query()->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') ilike ?", ['%polar kalin%'])->count());
        $response = $this->chat($store, self::ORIGIN_A, 'babam için hediye');

        $this->assertSame([$coat->id], array_column($response->json('products'), 'id'));
    }

    public function test_site_chat_never_uses_semantic_search(): void
    {
        $user = \App\Models\User::factory()->create();
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'Nasıl yardımcı olabilirim?']]));

        $this->postJson('/api/chat', ['message' => 'kışın kalın bir şey'])->assertOk()->assertJsonPath('products', []);

        $this->assertSame(0, $this->fake()->calls);
    }

    public function test_sync_all_embeds_after_sync_and_embedding_failure_does_not_fail_sync(): void
    {
        $store = $this->createStore('A', self::ORIGIN_A);
        $store->update(['platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);

        $this->artisan('catalog:sync-all')->expectsOutputToContain('Vektörler: 74 gömüldü')->assertSuccessful();
        $this->assertSame(74, ProductEmbedding::acrossStores()->count());

        $this->app->singleton(EmbeddingModel::class, fn () => new class implements EmbeddingModel
        {
            public function name(): string
            {
                return 'baska-model';
            }

            public function dimensions(): int
            {
                return 1024;
            }

            public function embed(array $texts): array
            {
                throw new RuntimeException('Ollama kapalı');
            }
        });

        $this->artisan('catalog:sync-all')->expectsOutputToContain('Vektörler güncellenemedi')->assertSuccessful();
        $this->assertSame(74, ProductEmbedding::acrossStores()->count()); // eski vektörler duruyor
    }

    private function fake(): FakeEmbeddingModel
    {
        return app(EmbeddingModel::class);
    }

    private function embed(Store $store): void
    {
        $this->artisan('catalog:embed', ['store' => $store->id])->assertSuccessful();
    }

    private function chat(Store $store, string $origin, string $message): TestResponse
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => $message],
            ['Origin' => $origin]);
    }

    private function category(Store $store, string $name): Category
    {
        return Category::create(['store_id' => $store->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'is_active' => true]);
    }

    private function product(Store $store, Category $category, string $name, float $price = 999, bool $active = true, ?string $brand = null): Product
    {
        return Product::create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4),
            'price' => $price, 'stock' => 1, 'is_active' => $active, 'brand' => $brand, 'external_id' => (string) Str::uuid(),
        ]);
    }

    private function createStore(string $name, string $origin): Store
    {
        $store = Store::create(['name' => 'Mağaza '.$name, 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }
}
