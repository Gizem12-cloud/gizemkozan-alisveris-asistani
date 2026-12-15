<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// Repo ayırma aşama 2 (2026-12-15): site kataloğu (store_id NULL) ve sitenin /api/chat ucu kalktı. Eskiden mağazasız
// katalogla ya da /api/chat'le kurulan testler bu yardımcıyla bir test mağazasının kataloğunda ve widget ucunda çalışır.
// Testin cümleleri ve beklentileri değişmez; değişen yalnız kurulum ve çağrılan uç.
//   - Her testte bir test mağazası (platform json — yerel test mağazası ve eval'le aynı) ve kayıtlı origin'i kurulur.
//   - Bu testte store_id verilmeden oluşturulan Category / Product / ChatConversation satırları test mağazasına yazılır
//     (açık store_id verilen satırlara dokunulmaz).
//   - widgetChat(): eski postJson('/api/chat', [...]) çağrısının yerine — aynı gövde + mağaza anahtarı + ziyaretçi.
//   - storeTools(): eski new ChatTools() yerine — test mağazasına bağlı ChatTools.
// RefreshDatabase kullanan test sınıflarında kullanılır (setUpUsesTestStore, RefreshDatabase'den sonra çalışır).
trait UsesTestStore
{
    protected Store $testStore;

    protected string $testStoreOrigin = 'https://test-magaza.test';

    protected string $testVisitorId = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

    protected function setUpUsesTestStore(): void
    {
        $this->testStore = Store::create([
            'name' => 'Test Mağazası',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'json',
        ]);
        $this->testStore->origins()->create(['origin' => $this->testStoreOrigin]);

        foreach ([Category::class, Product::class, ChatConversation::class] as $model) {
            $model::creating(function ($row): void {
                if ($row->getAttribute('store_id') === null) {
                    $row->setAttribute('store_id', $this->testStore->id);
                }
            });
        }
    }

    protected function widgetChat(array $payload): TestResponse
    {
        return $this->postJson('/api/widget/chat', [
            'store_key' => $this->testStore->public_key,
            'visitor_id' => $this->testVisitorId,
            ...$payload,
        ], ['Origin' => $this->testStoreOrigin]);
    }

    protected function widgetHistory(int $conversationId): TestResponse
    {
        return $this->postJson("/api/widget/history/{$conversationId}", [
            'store_key' => $this->testStore->public_key,
            'visitor_id' => $this->testVisitorId,
        ], ['Origin' => $this->testStoreOrigin]);
    }

    protected function storeTools(): ChatTools
    {
        return (new ChatTools)->forStore($this->testStore);
    }
}
