<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\CheckoutIntent;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// H1 (2026-12-15, demo mağaza): ana sayfada, sepette ürün varken "sipariş ver" → "Hangi ürünü eklemek istersin?" (sipariş
// kartı açılmadı). "sipariş" + "ver" sepete ekleme dalının da açık isteği olduğu için mesaj önce o dala gidiyordu. Gizem
// onaylı: sepet doluyken (widget'ın sayfa bağlamı context.cart.count > 0) hedef ürünü olmayan "sipariş ver / vereyim /
// verelim / vermek istiyorum" sipariş kartını açar; sepet boşsa ya da bilinmiyorsa bugünkü davranış. Dışlamalar aynen.
class CheckoutFilledCartTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-dolu-sepet.test';

    private const ADD_QUESTION = 'Hangi ürünü eklemek istersin? Ürünün adını yazarsan bulup gösteririm.';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
    }

    public static function orderPhrases(): array
    {
        return [
            'sipariş ver' => ['sipariş ver'],
            'sipariş vereyim' => ['sipariş vereyim'],
            'sipariş verelim' => ['sipariş verelim'],
            'sipariş vermek istiyorum' => ['sipariş vermek istiyorum'],
        ];
    }

    #[DataProvider('orderPhrases')]
    public function test_with_a_filled_cart_order_phrase_opens_the_checkout_card(string $message): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->chat($message, ['cart' => ['count' => 2, 'total' => 1599.8]])->assertOk()
            ->assertJsonPath('reply', CheckoutIntent::REPLY)
            ->assertJsonPath('actions', [['type' => 'start_checkout']])
            ->assertJsonPath('products', []);
    }

    #[DataProvider('orderPhrases')]
    public function test_with_an_empty_or_unknown_cart_the_add_to_cart_question_stays(string $message): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        foreach ([['cart' => ['count' => 0]], null] as $context) {
            $response = $this->chat($message, $context)->assertOk();
            $this->assertNotContains(['type' => 'start_checkout'], $response->json('actions') ?? [], $message);
            $this->assertSame(self::ADD_QUESTION, $response->json('reply'), $message);
        }
    }

    public function test_exclusions_still_apply_with_a_filled_cart(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Yardımcı olayım.'],
        ]));

        foreach (['sipariş vermeden önce kargo ücretini öğrenmek istiyorum', 'siparişi verdim ama gelmedi', 'siparişi veremiyorum',
            'sipariş vereyim mi', 'sipariş nasıl veririm', 'sipariş vermiyorum'] as $message) {
            $actions = $this->chat($message, ['cart' => ['count' => 3]])->assertOk()->json('actions') ?? [];
            $this->assertNotContains(['type' => 'start_checkout'], $actions, $message);
        }
    }

    public function test_a_named_product_is_added_first_even_with_a_filled_cart(): void
    {
        // Mesaj kendi hedefini gösteriyor: bugünkü sıra (önce sepete ekleme, ardından kart).
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
        $category = Category::create(['store_id' => $this->store->id, 'name' => 'Mont', 'slug' => 'mont', 'is_active' => true]);
        Product::create([
            'store_id' => $this->store->id, 'external_id' => '780', 'category_id' => $category->id, 'name' => 'Kaban Mont',
            'slug' => 'kaban-mont', 'description' => 'Kaban Mont', 'price' => 799, 'stock' => 1, 'brand' => 'T-Soft', 'is_active' => true,
        ]);

        $actions = $this->chat('kaban mont sipariş vermek istiyorum', ['cart' => ['count' => 2]])->assertOk()->json('actions');

        $this->assertSame('cart_add', $actions[0]['type'] ?? null);
        $this->assertContains(['type' => 'start_checkout'], $actions);
    }

    private function chat(string $message, ?array $context = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f',
            'message' => $message,
            'context' => $context,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }
}
