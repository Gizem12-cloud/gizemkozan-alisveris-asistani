<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi 7a-2 (2026-12-01): sepete ekleme dalının niyet denetimi mesajda sepete ekleme isteği bulursa RAG o mesaj için
// atlanır; zincir bugünkü sırayla sürer. Mağaza bilgisi soruları ("kapıda ödeme var mı", "iade süresi kaç gün") bugünkü
// gibi RAG'a gider. Eski yol değişmez.
class AddToCartSkipsRagTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-rag-sepet.test';

    private const VISITOR = '6e5d4c3b-2a1f-4e0d-9c8b-7a6f5e4d3c20';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent', 'services.ai.rag.min_similarity' => 0.1]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Ürünü 14 gün içinde iade edebilirsin.'],
        ]));
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('catalog:sync', ['store' => $this->store->id])->assertSuccessful();
        $this->artisan('store:docs-sync', ['store' => $this->store->id])->assertSuccessful();
    }

    public function test_add_to_cart_request_with_payment_words_is_not_a_store_question_when_a_product_is_shown(): void
    {
        $response = $this->chat('kapıda ödeme ile bunu sepete ekle', $this->shown())->assertOk();

        $this->assertNull($response->json('sources'));
        $this->assertStringNotContainsString('Kaynak:', (string) $response->json('reply'));
        $types = array_column($response->json('actions') ?? [], 'type');
        $this->assertTrue($types !== [] || $response->json('question') !== null,
            'sepete ekleme ya da onay / seçenek sorusu bekleniyor: '.$response->json('reply'));
    }

    public function test_store_questions_still_go_to_rag(): void
    {
        foreach (['kapıda ödeme var mı', 'iade süresi kaç gün'] as $question) {
            $response = $this->chat($question, $this->shown())->assertOk();
            $this->assertNotEmpty($response->json('sources'), $question);
        }
    }

    public function test_legacy_route_is_unchanged(): void
    {
        config(['services.chat.router' => 'legacy']);

        $this->assertNotEmpty($this->chat('kapıda ödeme ile bunu sepete ekle', $this->shown())->json('sources'));
    }

    private function shown(): int
    {
        $product = Product::acrossStores()->where('store_id', $this->store->id)->where('name', 'ilike', '%softshell%')->firstOrFail();
        $conversation = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'softshell mont göster']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => [$product->id]]);

        return $conversation->id;
    }

    private function chat(string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }
}
