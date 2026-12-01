<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatTrace;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Gece işi T5 (2026-12-01): /api/widget/chat'te kişisel veri (e-posta, telefon, T.C., kart) içeren mesaj her dal türünde
// (ürün araması, sepet sorusu, sipariş niyeti, RAG, model yolu) kayda, modele ve chat_traces'e maskeli gider; hafızaya
// (conversation.context) da ham hâli yazılmaz. Gerçek Ollama'ya ve gerçek mağazaya gidilmez.
class WidgetPersonalDataBranchesTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-pd.test';

    private const VISITOR = '3a1f6c2e-8b4d-4e7a-9c1b-5d2e8f3a7b60';

    private const SUFFIX = ', e-postam ayse@ornek.com, telefonum 0532 123 45 67, tc 10000000146, kart 4111 1111 1111 1111';

    private const SECRETS = ['ayse@ornek.com', '0532 123 45 67', '5321234567', '10000000146', '4111 1111 1111 1111', '4111111111111111'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ai.rag.min_similarity' => 0.1]);
    }

    /** @return array<string, array{string, string}> */
    public static function branches(): array
    {
        return [
            'ürün araması' => ['erkek mont göster', 'products'],
            'sepet sorusu' => ['sepetimde ne var', 'get_cart'],
            'sipariş niyeti' => ['siparişi tamamla', 'start_checkout'],
            'RAG' => ['iade süresi kaç gün', 'sources'],
            'model yolu' => ['bugün hava nasıl', 'model'],
        ];
    }

    #[DataProvider('branches')]
    public function test_personal_data_is_masked_in_every_branch(string $message, string $branch): void
    {
        $store = $this->syncedStore();
        $sent = [];
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$sent) {
                $sent[] = json_encode($messages, JSON_UNESCAPED_UNICODE);

                return ['message' => ['role' => 'assistant', 'content' => 'Ürünü 14 gün içinde iade edebilirsin.']];
            });
        });

        $response = $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message.self::SUFFIX], ['Origin' => self::ORIGIN])->assertOk();

        // Dal gerçekten bu dal mı.
        match ($branch) {
            'products' => $this->assertNotEmpty($response->json('products')),
            'get_cart', 'start_checkout' => $this->assertContains($branch, array_column($response->json('actions'), 'type')),
            'sources' => $this->assertNotEmpty($response->json('sources')),
            'model' => $this->assertNotEmpty($sent),
        };

        $user = ChatMessage::acrossStores()->where('role', 'user')->value('content');
        $this->assertStringContainsString('[e-posta gizlendi]', $user);
        $this->assertStringContainsString('[telefon gizlendi]', $user);
        $this->assertStringContainsString('[kimlik no gizlendi]', $user);
        $this->assertStringContainsString('[kart no gizlendi]', $user);

        $stored = json_encode([
            ChatMessage::acrossStores()->pluck('content'),
            ChatTrace::acrossStores()->pluck('input_summary'),
            ChatConversation::acrossStores()->pluck('context'),
            $sent,
        ], JSON_UNESCAPED_UNICODE);
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $stored, "ham kişisel veri: {$secret}");
        }
    }

    private function syncedStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();
        $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();

        return $store;
    }
}
