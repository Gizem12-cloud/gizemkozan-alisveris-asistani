<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Services\CheckoutIntent;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G7b (2026-12-01): "sipariş" (ekli biçimleriyle) ve işlem fiili (ver, tamamla, oluştur, bitir, geç, onayla) birlikte
// geçince sipariş kartı açılır (model çağrılmaz). Dışlamalar aynen: geçmiş zaman, -madan / -meden, yapamama, şikâyet ve soru.
// "sipariş vermek istiyorum" bugünkü gibi sepete ekleme dalında kalır (WidgetCheckoutTriggerTest).
class CheckoutOrderVerbTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-siparis.test';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
    }

    public function test_order_with_an_action_verb_opens_the_checkout_card(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        foreach (['siparişi ver', 'siparişimi oluştur', 'siparişi bitirelim', 'siparişe geçelim', 'siparişi verir misin', 'siparişimi onaylayabilir misin'] as $message) {
            $this->chat($message)->assertOk()
                ->assertJsonPath('reply', CheckoutIntent::REPLY)
                ->assertJsonPath('actions', [['type' => 'start_checkout']]);
        }
    }

    public function test_exclusions_still_apply(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Yardımcı olayım.'],
        ]));

        foreach (['siparişi verdim ama gelmedi', 'sipariş vermeden önce kargo ücretini öğrenmek istiyorum', 'siparişi veremiyorum',
            'siparişim gecikiyor', 'siparişim gece gelir mi', 'siparişi nasıl veririm', 'siparişi verme'] as $message) {
            $this->assertNotContains(['type' => 'start_checkout'], $this->chat($message)->assertOk()->json('actions') ?? [], $message);
        }
    }

    private function chat(string $message): TestResponse
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $this->store->public_key,
            'visitor_id' => '7a8b9c0d-1e2f-4a3b-8c4d-5e6f7a8b9c01', 'message' => $message], ['Origin' => self::ORIGIN]);
    }
}
