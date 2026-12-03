<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G2 (2026-12-01): ürün fiyat sorusu ("X kaç para", "X'in fiyatı ne", "X ne kadar", "X kaça", "bu ne kadar") ürün
// kartı + fiyatla cevaplanır, model çağrılmaz; adı olmayan fiyat sorusu ("kargo ne kadar") mağaza bilgisine gider.
// Ürün listesi döndüren arama kararlı sırayla (ürün id'si artan) döner.
class PriceQuestionTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-g2.test';

    private const VISITOR = '2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent', 'services.ai.rag.min_similarity' => 0.1]);
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('catalog:sync', ['store' => $this->store->id])->assertSuccessful();
        $this->artisan('store:docs-sync', ['store' => $this->store->id])->assertSuccessful();
    }

    public function test_named_product_price_questions_show_the_card_without_the_model(): void
    {
        $this->forbidModel();
        $bag = $this->product('Nehir Kanvas Sırt Çantası');
        $expected = 'Nehir Kanvas Sırt Çantası: '.$this->priceText($bag->price).'.';

        foreach (['Nehir Kanvas Sırt Çantası kaç para', "Kanvas sırt çantası'nın fiyatı ne", 'kanvas sırt çantası ne kadar', 'kanvas sırt çantası kaça?'] as $message) {
            $response = $this->chat($message)->assertOk();
            $this->assertSame($expected, $response->json('reply'), $message);
            $this->assertSame([$bag->id], array_column($response->json('products'), 'id'), $message);
        }
    }

    public function test_price_question_without_a_name_uses_the_single_focused_product(): void
    {
        $this->forbidModel();
        $coat = $this->product('%softshell%');
        $conversation = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'softshell mont']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => [$coat->id]]);

        $response = $this->chat('bunun fiyatı ne', $conversation->id)->assertOk();

        $this->assertSame($coat->name.': '.$this->priceText($coat->price).'.', $response->json('reply'));
        $this->assertSame([$coat->id], array_column($response->json('products'), 'id'));
    }

    public function test_dealer_product_price_is_not_told(): void
    {
        $this->forbidModel();
        $bag = $this->product('Nehir Kanvas Sırt Çantası');
        $bag->update(['price_requires_login' => true]);

        $this->chat('kanvas sırt çantası kaç para')->assertOk()
            ->assertJsonPath('reply', 'Fiyatı görmek için bayi girişi gerekiyor.')
            ->assertJsonPath('products.0.id', $bag->id);
    }

    public function test_price_question_without_a_product_name_goes_to_store_info(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'BULAMADIM'],
        ]));

        $response = $this->chat('kargo ne kadar')->assertOk();

        $this->assertNotEmpty($response->json('sources'));
        $this->assertSame([], $response->json('products') ?? []);
    }

    public function test_unknown_name_and_ambiguous_name_are_not_price_answers(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Yardımcı olayım.'],
        ]));

        foreach (['çorap ne kadar', 'mont ne kadar'] as $message) {
            $this->assertStringNotContainsString(' TL.', (string) $this->chat($message)->json('reply'), $message);
        }
    }

    public function test_search_results_come_in_a_stable_order(): void
    {
        $ids = app(StoreContext::class)->run($this->store, function (): array {
            $tools = app(ChatTools::class)->forStore($this->store);
            $first = array_column($tools->execute('search_products', ['query' => 'kadın'])['products'], 'id');
            $second = array_column($tools->execute('search_products', ['query' => 'kadın'])['products'], 'id');
            $this->assertSame($first, $second);

            return $first;
        });

        $sorted = $ids;
        sort($sorted);
        $this->assertNotSame([], $ids);
        $this->assertSame($sorted, $ids);
    }

    private function forbidModel(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    private function priceText(mixed $value): string
    {
        $number = (float) $value;

        return (floor($number) === $number ? number_format($number, 0, ',', '.') : number_format($number, 2, ',', '.')).' TL';
    }

    private function product(string $name): Product
    {
        return Product::acrossStores()->where('store_id', $this->store->id)->where('name', 'ilike', $name)->firstOrFail();
    }

    private function chat(string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }
}
