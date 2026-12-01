<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\ChatTrace;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi 8c (2026-12-01): araç çağrısı şema doğrulaması (yalnız intent yolu). Bilinmeyen araç çalıştırılmaz ve
// müşteriye "Bilinmeyen tool" yazılmaz (araç çağrısız sabit metin; guards: tool_not_allowed:<ad>); argümanlar zorlanır
// ("2" → 2), şemada olmayan anahtar atılır (tool_args_coerced); zorunlu alan eksikse model bir kez yeniden çağrılır
// (tool_retry), yine geçersizse araç çalışmaz (tool_args_invalid). Eski yol etkilenmez. "O turda açılmamış araç" kuralı
// mevcut bir testin beklentisini değiştireceği için uygulanmadı (rapor).
class ToolCallValidationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-arac.test';

    private const VISITOR = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c50';

    private const NO_TOOL = 'Sana uygun ürünleri bulmam için kategori, ürün türü, marka veya bütçe tercihini belirtir misin?';

    private Store $store;

    private Product $product;

    /** @var list<array> modele giden mesajlar (çağrı başına) */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent', 'services.ai.retry_delay_ms' => 0]);
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $category = Category::create(['store_id' => $this->store->id, 'name' => 'Mont', 'slug' => 'mont-'.Str::random(4), 'is_active' => true]);
        $this->product = Product::create(['store_id' => $this->store->id, 'category_id' => $category->id, 'name' => 'Kaban Mont', 'slug' => 'kaban-'.Str::random(4),
            'price' => 999, 'stock' => 1, 'is_active' => true, 'external_id' => '901']);
    }

    public function test_numeric_text_arguments_are_coerced_and_recorded(): void
    {
        $this->model([[['add_to_cart', ['product_id' => (string) $this->product->id, 'quantity' => '2']]]]);

        $this->chat('bana bir şey öner', $this->shown())
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('actions.0.product_id', $this->product->id)
            ->assertJsonPath('actions.0.quantity', 2);
        $this->assertSame(['tool_args_coerced'], $this->lastGuards());
    }

    public function test_unknown_keys_are_dropped_and_the_tool_runs(): void
    {
        $this->model([[['search_products', ['query' => 'kaban', 'renk_tonu' => 'koyu']]]]);

        $this->chat('bana bir şey öner')->assertOk()->assertJsonPath('products.0.id', $this->product->id);
        $this->assertSame(['tool_args_coerced'], $this->lastGuards());
    }

    public function test_missing_required_field_retries_once_and_runs_when_the_retry_is_valid(): void
    {
        $this->model([[['add_to_cart', ['quantity' => 1]]], [['add_to_cart', ['product_id' => $this->product->id]]]]);

        $this->chat('bana bir şey öner', $this->shown())->assertOk()->assertJsonPath('actions.0.product_id', $this->product->id);
        $this->assertCount(2, $this->calls);
        $this->assertStringContainsString('şemasına uymuyor', json_encode(end($this->calls), JSON_UNESCAPED_UNICODE));
        $this->assertSame(['tool_retry'], $this->lastGuards());
    }

    public function test_still_invalid_after_retry_gives_the_no_tool_reply(): void
    {
        $this->model([[['add_to_cart', ['quantity' => 'çok']]], [['add_to_cart', []]]]);

        $this->chat('bana bir şey öner', $this->shown())->assertOk()->assertJsonPath('reply', self::NO_TOOL)->assertJsonPath('actions', []);
        $this->assertCount(2, $this->calls);
        $this->assertSame(['tool_retry', 'tool_args_invalid'], $this->lastGuards());
    }

    public function test_unknown_tool_is_not_shown_to_the_customer_and_is_not_retried(): void
    {
        $this->model([[['siparis_ver', ['x' => 1]]]]);

        $response = $this->chat('bana bir şey öner')->assertOk()->assertJsonPath('reply', self::NO_TOOL);
        $this->assertStringNotContainsString('Bilinmeyen tool', (string) $response->json('reply'));
        $this->assertCount(1, $this->calls);
        $this->assertSame(['tool_not_allowed:siparis_ver'], $this->lastGuards());
    }

    public function test_legacy_route_is_unchanged(): void
    {
        config(['services.chat.router' => 'legacy']);
        $this->model([[['siparis_ver', ['x' => 1]]]]);

        $this->chat('bana bir şey öner')->assertOk()->assertJsonPath('reply', 'Bilinmeyen tool: siparis_ver');
        $this->assertNull($this->lastGuards());
    }

    /** @param list<list<array{0: string, 1: array}>> $responses her model çağrısı için araç çağrıları */
    private function model(array $responses): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($responses): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$responses) {
                $this->calls[] = $messages;
                $calls = array_shift($responses) ?? [];

                return ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => array_map(fn (array $c) => ['function' => ['name' => $c[0], 'arguments' => $c[1]]], $calls)]];
            });
        });
    }

    private function shown(): int
    {
        $conversation = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'mont göster']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => [$this->product->id]]);

        return $conversation->id;
    }

    private function lastGuards(): ?array
    {
        return ChatTrace::acrossStores()->orderByDesc('id')->value('guards');
    }

    private function chat(string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }
}
