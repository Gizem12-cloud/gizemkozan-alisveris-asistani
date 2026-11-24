<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Sohbet içi son onay bayrağı (2026-11-24, madde 16): WIDGET_IN_CHAT_ORDER (services.widget.in_chat_order) widget'a sohbet
// ve karşılama cevaplarında 'features.in_chat_order' olarak gider. VARSAYILAN KAPALI — canlıda açmak için mentor / hukuk
// onayı gerekir. Kartla ödeme bayraktan bağımsız olarak her zaman mağazanın ödeme sayfasında (widget'ta).
class WidgetFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    public function test_in_chat_order_is_off_by_default_in_chat_and_welcome_responses(): void
    {
        $store = $this->createStore();

        $this->assertFalse(config('services.widget.in_chat_order'));
        $this->chat($store, 'sepetimde ne var')->assertOk()->assertJsonPath('features.in_chat_order', false);
        $this->welcome($store)->assertOk()->assertJsonPath('features.in_chat_order', false);
    }

    public function test_flag_turned_on_reaches_the_widget(): void
    {
        config(['services.widget.in_chat_order' => true]);
        $store = $this->createStore();

        $this->chat($store, 'sepetimde ne var')->assertOk()->assertJsonPath('features.in_chat_order', true);
        $this->welcome($store)->assertOk()->assertJsonPath('features.in_chat_order', true);
    }

    private function chat(Store $store, string $message): TestResponse
    {
        return $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => $message,
        ], ['Origin' => self::ORIGIN]);
    }

    private function welcome(Store $store): TestResponse
    {
        return $this->postJson('/api/widget/recommendations', [
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'limit' => 3,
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
