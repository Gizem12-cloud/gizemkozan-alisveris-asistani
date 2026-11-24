<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Category;
use App\Models\ChatConversation;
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

class WidgetChatTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN_A = 'https://magaza-a.test';
    private const ORIGIN_B = 'https://magaza-b.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    // --- Mağaza kimliği ---

    public function test_request_without_store_key_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockOllamaNeverCalled();
        $payload = $this->payload($a);
        unset($payload['store_key']);

        $this->widgetPost(self::ORIGIN_A, $payload)->assertForbidden();
        $this->assertSame(0, ChatConversation::count());
    }

    public function test_request_with_unknown_store_key_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockOllamaNeverCalled();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['store_key' => 'st_boyle_bir_magaza_yok']))
            ->assertForbidden();
    }

    public function test_store_key_used_from_another_stores_origin_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->createStore('B', self::ORIGIN_B);
        $this->mockOllamaNeverCalled();

        // A'nın izleme kodu B'nin sayfasına kopyalanmış gibi.
        $this->widgetPost(self::ORIGIN_B, $this->payload($a))->assertForbidden();
    }

    public function test_request_without_origin_header_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockOllamaNeverCalled();

        $this->postJson('/api/widget/chat', $this->payload($a))->assertForbidden();
    }

    public function test_inactive_store_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A, isActive: false);
        $this->mockOllamaNeverCalled();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a))->assertForbidden();
    }

    public function test_context_with_unexpected_personal_fields_is_rejected(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockOllamaNeverCalled();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'context' => ['logged_in' => true, 'email' => 'musteri@example.com'],
        ]))->assertUnprocessable();
    }

    // --- Sohbetin mağazaya ve ziyaretçiye bağlanması ---

    public function test_valid_request_creates_conversation_bound_to_store_and_visitor(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockHarmlessOllama();

        $response = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']));

        $response->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('actions', []);

        $conversation = ChatConversation::findOrFail($response->json('conversation_id'));
        $this->assertTrue($conversation->store->is($a));
        $this->assertSame(self::VISITOR, $conversation->visitor_id);
        $this->assertNull($conversation->user_id);
    }

    public function test_conversation_of_store_a_cannot_be_continued_from_store_b(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->mockHarmlessOllama();

        $conversationId = $this->widgetPost(self::ORIGIN_A, $this->payload($a))->json('conversation_id');

        $this->widgetPost(self::ORIGIN_B, $this->payload($b, ['conversation_id' => $conversationId]))
            ->assertNotFound();

        // B'den gelen mesaj A'nın sohbetine yazılmadı (kullanıcı + asistan = 2).
        $this->assertSame(2, ChatConversation::findOrFail($conversationId)->messages()->count());
    }

    public function test_same_visitor_id_in_two_stores_gets_separate_conversations(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $b = $this->createStore('B', self::ORIGIN_B);
        $this->mockHarmlessOllama();

        $fromA = $this->widgetPost(self::ORIGIN_A, $this->payload($a))->json('conversation_id');
        $fromB = $this->widgetPost(self::ORIGIN_B, $this->payload($b))->json('conversation_id');

        $this->assertNotSame($fromA, $fromB);
        $this->assertTrue(ChatConversation::findOrFail($fromA)->store->is($a));
        $this->assertTrue(ChatConversation::findOrFail($fromB)->store->is($b));
    }

    public function test_conversation_of_another_visitor_in_same_store_is_not_found(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockHarmlessOllama();

        $conversationId = $this->widgetPost(self::ORIGIN_A, $this->payload($a))->json('conversation_id');

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'visitor_id' => '5b7d1e2f-8c3a-4d6b-9e0f-1a2b3c4d5e6f',
            'conversation_id' => $conversationId,
        ]))->assertNotFound();
    }

    public function test_widget_conversation_is_not_accessible_from_api_chat(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockHarmlessOllama();
        $widgetConversationId = $this->widgetPost(self::ORIGIN_A, $this->payload($a))->json('conversation_id');

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/chat', ['message' => 'merhaba', 'conversation_id' => $widgetConversationId])
            ->assertNotFound();
    }

    public function test_site_conversation_is_not_accessible_from_widget(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $siteConversation = ChatConversation::create(['user_id' => User::factory()->create()->id]);
        $this->mockOllamaNeverCalled();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['conversation_id' => $siteConversation->id]))
            ->assertNotFound();
    }

    // --- Tarayıcı araçları sadece widget yolunda ---

    public function test_cart_question_returns_get_cart_action_instead_of_reading_server_cart(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockOllamaNeverCalled();

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'message' => 'sepetimde ne var',
            'context' => ['cart' => ['count' => 2, 'total' => 1500]],
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'actions')
            ->assertJsonPath('actions.0.type', 'get_cart');
    }

    public function test_add_to_cart_becomes_action_for_product_shown_in_this_conversation(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id, 'quantity' => 1]);

        $first = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']));
        $first->assertJsonPath('products.0.id', $product->id);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'conversation_id' => $first->json('conversation_id'),
            'message' => 'evet, o olsun',
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'actions')
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('actions.0.product_id', $product->id)
            ->assertJsonPath('actions.0.quantity', 1);

        $this->assertSame(0, CartItem::count()); // sunucu sepetine yazılmadı
    }

    public function test_add_to_cart_for_product_shown_only_in_another_conversation_returns_no_action(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']))
            ->assertJsonPath('products.0.id', $product->id);

        // Yeni sohbet (conversation_id yok): ürün burada hiç gösterilmedi.
        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'evet, o olsun']))
            ->assertOk()
            ->assertJsonPath('actions', []);
    }

    public function test_api_chat_still_executes_add_to_cart_on_server_without_actions(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->createProduct($this->headphones( ), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id, 'quantity' => 1]);

        $this->postJson('/api/chat', ['message' => 'bunu sepete ekle'])
            ->assertOk()
            ->assertJsonMissingPath('actions');

        $this->assertSame(1, CartItem::count());
    }
    public function test_add_to_cart_for_id_fetched_only_via_get_product_in_same_turn_returns_no_action(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        // Model hiç gösterilmemiş bir ID'yi önce get_product'la "doğrulayıp" sonra sepete eklemeye çalışıyor.
        $this->mockToolCalls([
            ['get_product', ['product_id' => $product->id]],
            ['add_to_cart', ['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'evet, o olsun']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id) // get_product gerçekten çalıştı
            ->assertJsonPath('actions', []);

        $this->assertSame(0, CartItem::count());
    }

    public function test_add_to_cart_for_product_found_by_search_products_in_same_turn_becomes_action(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $headphones = $this->headphones($a);
        $product = $this->createProduct($headphones, 'Sony Kablosuz Kulaklık');
        $this->mockToolCalls([
            ['search_products', ['category_id' => $headphones->id]],
            ['add_to_cart', ['product_id' => $product->id]],
        ]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'evet, o olsun']))
            ->assertOk()
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonCount(1, 'actions')
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('actions.0.product_id', $product->id)
            ->assertJsonPath('actions.0.quantity', 1);

        $this->assertSame(0, CartItem::count());
    }

    public function test_remove_from_cart_for_product_not_shown_in_this_conversation_returns_no_action(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('remove_from_cart', ['product_id' => $product->id]);

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'onu çıkarır mısın']))
            ->assertOk()
            ->assertJsonPath('actions', []);
    }

    public function test_remove_from_cart_becomes_action_for_product_shown_in_this_conversation(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('remove_from_cart', ['product_id' => $product->id]);

        $conversationId = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']))
            ->json('conversation_id');

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'conversation_id' => $conversationId,
            'message' => 'onu çıkarır mısın',
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'actions')
            ->assertJsonPath('actions.0.type', 'remove_from_cart')
            ->assertJsonPath('actions.0.product_id', $product->id);
    }

    public function test_add_to_cart_with_zero_quantity_returns_no_action(): void
    {
        $this->assertAddToCartQuantityRejected(0);
    }

    public function test_add_to_cart_with_quantity_above_ten_returns_no_action(): void
    {
        $this->assertAddToCartQuantityRejected(11);
    }
    // --- CORS ---

    public function test_preflight_from_registered_store_origin_is_allowed(): void
    {
        $this->createStore('A', self::ORIGIN_A);

        $response = $this->options('/api/widget/chat', [], $this->preflightHeaders(self::ORIGIN_A));

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN_A);
        $this->assertStringContainsString(
            'ngrok-skip-browser-warning',
            strtolower((string) $response->headers->get('Access-Control-Allow-Headers'))
        );
    }

    public function test_preflight_from_unregistered_origin_gets_no_allow_origin_header(): void
    {
        $this->createStore('A', self::ORIGIN_A);

        $this->options('/api/widget/chat', [], $this->preflightHeaders('https://baska-site.test'))
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_site_api_cors_is_unchanged_for_any_origin(): void
    {
        $this->getJson('/api/categories', ['Origin' => 'http://localhost:5173'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    // --- Throttle ---

    public function test_widget_requests_are_throttled_per_visitor(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->mockHarmlessOllama();

        for ($i = 0; $i < 20; $i++) {
            $this->widgetPost(self::ORIGIN_A, $this->payload($a))->assertOk();
        }

        $this->widgetPost(self::ORIGIN_A, $this->payload($a))
            ->assertTooManyRequests()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN_A); // widget 429'u okuyabilsin
    }

    // --- widget.js rotası (Tur 0 kararı: B yöntemi, loader fetch ile çeker) ---

    public function test_widget_script_is_served_as_javascript_with_cors_for_registered_origin(): void
    {
        $this->createStore('A', self::ORIGIN_A);
        $this->fakeWidgetScript('console.log("tsoftchat");');

        $response = $this->get('/api/widget/widget.js', ['Origin' => self::ORIGIN_A]);

        $response->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN_A)
            ->assertSee('console.log("tsoftchat");', false);
        $this->assertStringContainsString('javascript', (string) $response->headers->get('Content-Type'));
    }

    public function test_widget_script_preflight_allows_get_with_ngrok_header_from_registered_origin(): void
    {
        $this->createStore('A', self::ORIGIN_A);

        $response = $this->options('/api/widget/widget.js', [], [
            'Origin' => self::ORIGIN_A,
            'Access-Control-Request-Method' => 'GET',
            'Access-Control-Request-Headers' => 'ngrok-skip-browser-warning',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN_A);
        $this->assertStringContainsString('GET', (string) $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString(
            'ngrok-skip-browser-warning',
            strtolower((string) $response->headers->get('Access-Control-Allow-Headers'))
        );
    }

    // --- Yardımcılar ---

    private function createStore(string $label, string $origin, bool $isActive = true): Store
    {
        $store = Store::create([
            'name' => "Mağaza {$label}",
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => $isActive,
        ]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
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

    private function preflightHeaders(string $origin): array
    {
        return [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,ngrok-skip-browser-warning',
        ];
    }

    // Gerçek build çıktısı (storage/app/widget/widget.js) testte yok; geçici dosya kullanılır.
    private function fakeWidgetScript(string $code): void
    {
        $path = tempnam(sys_get_temp_dir(), 'widget');
        file_put_contents($path, $code);
        config(['services.widget.script_path' => $path]);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
    }


    // Ürün gösterilmiş bir sohbette, sınır dışı adetle add_to_cart.
    private function assertAddToCartQuantityRejected(int $quantity): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($this->headphones($a), 'Sony Kablosuz Kulaklık');
        $this->mockToolCall('add_to_cart', ['product_id' => $product->id, 'quantity' => $quantity]);

        $conversationId = $this->widgetPost(self::ORIGIN_A, $this->payload($a, ['message' => 'kulaklık arıyorum']))
            ->json('conversation_id');

        $this->widgetPost(self::ORIGIN_A, $this->payload($a, [
            'conversation_id' => $conversationId,
            'message' => 'evet, o olsun',
        ]))
            ->assertOk()
            ->assertJsonPath('actions', []);
    }

    private function mockToolCall(string $name, array $arguments): void
    {
        $this->mockToolCalls([[$name, $arguments]]);
    }

    // Tek Ollama cevabında birden fazla araç çağrısı: [[ad, argümanlar], ...].
    private function mockToolCalls(array $calls): void
    {
        $toolCalls = array_map(
            fn (array $call) => ['function' => ['name' => $call[0], 'arguments' => $call[1]]],
            $calls
        );

        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($toolCalls): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls],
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
    private function headphones(?Store $store = null): Category
    {
        return Category::create([
            'store_id' => $store?->id,
            'name' => 'Kulaklık',
            'slug' => 'kulaklik',
            'is_active' => true,
        ]);
    }

    private function createProduct(Category $category, string $name): Product
    {
        return Product::create([
            'store_id' => $category->store_id, // ürün, kategorisinin mağazasında
            'category_id' => $category->id,
            'name' => $name,
            'slug' => str($name)->slug(),
            'description' => $name,
            'price' => 2500,
            'stock' => 5,
            'brand' => 'Test',
            'color' => 'Siyah',
            'is_active' => true,
        ]);
    }
}