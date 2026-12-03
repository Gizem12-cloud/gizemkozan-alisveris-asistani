<?php

namespace Tests\Feature;

use App\Chat\IntentRouter;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G8 (2026-12-01): widget turunda cevabı veren dalın adı asistan mesajına (chat_messages.route) yazılır; öncelik
// kuralları IntentRouter::RULES'ta tek listede, gerekçeleriyle; chat:catalog-eval cümleleri widget yolundan geçirir ve
// hiçbir kayıt bırakmaz.
class IntentRouterRouteTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-route.test';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ai.rag.min_similarity' => 0.1]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Ürünü teslim aldığın tarihten itibaren 14 gün içinde iade edebilirsin.'],
        ]));
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('catalog:sync', ['store' => $this->store->id])->assertSuccessful();
        $this->artisan('store:docs-sync', ['store' => $this->store->id])->assertSuccessful();
    }

    public function test_answering_branch_is_recorded_on_the_assistant_message(): void
    {
        config(['services.chat.router' => 'intent']);

        $routes = [];
        foreach (['siparişi tamamla', 'iade süresi kaç gün', 'kanvas sırt çantası kaç para', 'erkek mont', 'bugün hava nasıl'] as $message) {
            $id = $this->chat($message)->assertOk()->json('conversation_id');
            $routes[$message] = ChatMessage::acrossStores()->where('conversation_id', $id)->where('role', 'assistant')->value('route');
        }

        $this->assertSame([
            'siparişi tamamla' => 'siparis',
            'iade süresi kaç gün' => 'magaza_bilgisi',
            'kanvas sırt çantası kaç para' => 'fiyat_sorusu',
            'erkek mont' => 'kategori',
            'bugün hava nasıl' => 'model',
        ], $routes);
        $this->assertSame(0, ChatMessage::acrossStores()->where('role', 'user')->whereNotNull('route')->count());
    }

    public function test_legacy_route_does_not_record(): void
    {
        config(['services.chat.router' => 'legacy']);
        $id = $this->chat('siparişi tamamla')->assertOk()->json('conversation_id');

        $this->assertNull(ChatMessage::acrossStores()->where('conversation_id', $id)->where('role', 'assistant')->value('route'));
    }

    public function test_priority_rules_are_one_ordered_list_with_reasons(): void
    {
        $this->assertSame(['pendingChoice', 'checkoutIntent', 'cartQuestion', 'storeInfo', 'cartRemove', 'advice', 'addToCart', 'priceQuestion',
            'availability', 'shownFollowUp', 'mergeState', 'genderSemantic', 'decideNextStep', 'categoryWithFilter', 'categoryList',
            'brandWithFilter', 'generalSemantic', 'model'], array_keys(IntentRouter::RULES));
        foreach (IntentRouter::RULES as $step => [$route, $reason]) {
            $this->assertTrue(method_exists(IntentRouter::class, $step), $step);
            $this->assertNotSame('', trim($reason), $step);
            $this->assertTrue($route === null || preg_match('/^[a-z_]{3,32}$/', $route) === 1, $step);
        }
    }

    public function test_eval_goes_through_the_router_and_leaves_no_records(): void
    {
        $path = sys_get_temp_dir().'/cumleler-'.Str::lower(Str::random(8)).'.json';
        File::put($path, json_encode([
            ['message' => 'siparişi ver', 'expect' => ['checkout' => true]],
            ['message' => 'iade süresi kaç gün', 'expect' => ['store_info' => true, 'store_info_page' => 'İade']],
            ['message' => 'Nehir Kanvas Sırt Çantası kaç para', 'expect' => ['price_question' => true]],
        ], JSON_UNESCAPED_UNICODE));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
        $conversations = ChatConversation::acrossStores()->count();

        $this->artisan('chat:catalog-eval', ['store' => $this->store->id, 'file' => $path])
            ->expectsOutputToContain('YANLIŞ: 0')
            ->assertSuccessful();

        $this->assertSame($conversations, ChatConversation::acrossStores()->count());
    }

    private function chat(string $message)
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $this->store->public_key,
            'visitor_id' => '8b9c0d1e-2f3a-4b4c-9d5e-6f7a8b9c0d12', 'message' => $message], ['Origin' => self::ORIGIN]);
    }
}
