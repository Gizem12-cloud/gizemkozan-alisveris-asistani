<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// "sepetimde ne var" hatası (2026-11-23): cevap sayfa değişkenlerinden (CART_COUNT / CART_TOTAL) "24 ürün, 51632.9 TL"
// diyordu; gerçek sepet 2 ürün, 2.700 TL. Bu değişkenler sayfa yüklenince dolar, sitede ya da başka sekmede yapılan
// değişiklikten sonra bayat kalır. Artık backend'in cevabı rakamsız; adet ve tutarı widget mağazanın o anki sepetinden
// okur (get_cart). Sepet rakamları modele de verilmez.
class WidgetCartReplyTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';
    private const STALE_CART = ['count' => 24, 'total' => 51632.9];

    public function test_cart_question_reply_has_no_numbers_from_the_page(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chatPost($store, 'sepetimde ne var', ['cart' => self::STALE_CART])
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'get_cart');

        $reply = $response->json('reply');
        $this->assertSame('Sepetin:', $reply);
        $this->assertStringNotContainsString('24', $reply);
        $this->assertStringNotContainsString('51632', $reply);
    }

    public function test_cart_question_reply_is_the_same_whatever_the_page_says(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $first = $this->chatPost($store, 'sepetimde ne var', ['cart' => self::STALE_CART])->json('reply');
        $second = $this->chatPost($store, 'sepetimde ne var', ['cart' => ['count' => 2, 'total' => 2700]])->json('reply');

        $this->assertSame($first, $second);
    }

    public function test_cart_numbers_are_not_given_to_the_model_but_page_context_is(): void
    {
        $store = $this->createStore();
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent = $messages;

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam']];
            });
        });

        $this->chatPost($store, 'teşekkürler', [
            'page_type' => 'product',
            'product' => ['id' => '780', 'name' => 'Kaban Mont', 'price' => 799],
            'cart' => self::STALE_CART,
        ])->assertOk();

        $system = $sent[0]['content'];
        $this->assertSame('system', $sent[0]['role']);
        $this->assertStringContainsString('Kaban Mont', $system);
        $this->assertStringNotContainsString('51632', $system);
        $this->assertStringNotContainsString('"cart"', $system);
    }

    private function chatPost(Store $store, string $message, array $context): TestResponse
    {
        return $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => $message,
            'context' => $context,
        ], ['Origin' => self::ORIGIN]);
    }

    private function createStore(): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
