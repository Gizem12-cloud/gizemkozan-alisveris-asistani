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

    // Mimari revizyon 0 (2026-11-24): test yerel ortam değişkenine bağlı kalmasın (yerelde WIDGET_IN_CHAT_ORDER=true iken
    // kırmızı oluyordu). Varsayılan, değişken HİÇ yokken config/services.php'nin verdiği değerdir; cevap testi ise
    // bayrağı kendisi kapatır.
    public function test_config_default_is_off_when_the_environment_variable_is_absent(): void
    {
        $name = 'WIDGET_IN_CHAT_ORDER';
        $saved = ['getenv' => getenv($name), 'env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null];

        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);

        try {
            $services = require config_path('services.php');
            $this->assertFalse($services['widget']['in_chat_order']);
        } finally {
            if ($saved['getenv'] !== false) {
                putenv($name.'='.$saved['getenv']);
            }
            if ($saved['env'] !== null) {
                $_ENV[$name] = $saved['env'];
            }
            if ($saved['server'] !== null) {
                $_SERVER[$name] = $saved['server'];
            }
        }
    }

    public function test_in_chat_order_off_reaches_chat_and_welcome_responses(): void
    {
        config(['services.widget.in_chat_order' => false]);
        $store = $this->createStore();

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
