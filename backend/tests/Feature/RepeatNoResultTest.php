<?php

namespace Tests\Feature;

use App\Http\Controllers\ChatController;
use App\Mcp\StoreAnalytics;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi 7c-1 (A10, 2026-12-01): aynı "bulamadım" cevabı art arda tekrarlanıyordu. Bir önceki bot cevabı da bir
// "sonuç yok" cevabıysa (StoreAnalytics::NO_RESULT_REPLIES) aynı metin tekrarlanmaz: "Bunu da bulamadım. Şu kategorilere
// bakabilirsin:" + stoklu ürünü en çok olan en fazla 4 yaprak kategori (cinsiyet biliniyorsa o cinsiyettekiler); kart yok.
class RepeatNoResultTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-rn.test';

    private const VISITOR = '5b3c1d7e-2a4f-4b6c-8d9e-0f1a2b3c4d50';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_second_no_result_in_a_row_offers_popular_leaf_categories_without_cards(): void
    {
        $store = $this->catalogStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'search_products', 'arguments' => ['query' => 'qqzzxx']]]]],
        ]));

        $first = $this->chat($store, 'bana bir şey önerir misin');
        $this->assertStringStartsWith('Bu kriterlere uygun stokta bir ürün bulamadım', $first->json('reply'));

        $second = $this->chat($store, 'başka bir şey önerir misin', $first->json('conversation_id'));
        $second->assertOk()->assertJsonPath('reply', ChatController::REPEAT_NO_RESULT)->assertJsonPath('products', []);
        $this->assertSame(['Erkek Mont', 'Kadın Gömlek', 'Kadın Etek', 'Erkek Gömlek'], array_column($second->json('question.options'), 'label'));
        $this->assertTrue(StoreAnalytics::isNoResultReply($second->json('reply')));
    }

    public function test_first_no_result_is_unchanged(): void
    {
        $store = $this->catalogStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()->andReturn([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'search_products', 'arguments' => ['query' => 'qqzzxx']]]]],
        ]));

        $this->chat($store, 'bana bir şey önerir misin')
            ->assertJsonPath('reply', 'Bu kriterlere uygun stokta bir ürün bulamadım. Aramanı biraz genişletmek ister misin?');
    }

    public function test_popular_leaves_follow_known_gender_and_skip_out_of_stock(): void
    {
        $store = $this->catalogStore();
        $tools = app(ChatTools::class)->forStore($store);

        $this->assertSame(['Mont', 'Gömlek'], $tools->popularLeafCategoryLabels('erkek'));
        $this->assertSame(['Gömlek', 'Etek'], $tools->popularLeafCategoryLabels('kadin'));
        $this->assertSame(['Erkek Mont', 'Kadın Gömlek'], $tools->popularLeafCategoryLabels(null, 2));
    }

    private function chat(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }

    // Kadın > Gömlek (2 stoklu), Kadın > Etek (1 stoklu), Kadın > Ceket (0 stoklu), Erkek > Mont (3), Erkek > Gömlek (1). Eşitlikte kategori kimliği sırası.
    private function catalogStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);
        $tree = [
            'Kadın' => ['Gömlek' => [1, 1], 'Etek' => [1, 0], 'Ceket' => [0]],
            'Erkek' => ['Mont' => [1, 1, 1], 'Gömlek' => [1]],
        ];
        foreach ($tree as $root => $leaves) {
            $parent = Category::create(['store_id' => $store->id, 'name' => $root, 'slug' => Str::slug($root).'-'.Str::random(3), 'is_active' => true]);
            foreach ($leaves as $leaf => $stocks) {
                $category = Category::create(['store_id' => $store->id, 'parent_id' => $parent->id, 'name' => $leaf, 'slug' => Str::slug($leaf).'-'.Str::random(4), 'is_active' => true]);
                foreach ($stocks as $i => $stock) {
                    Product::create(['store_id' => $store->id, 'category_id' => $category->id, 'name' => "{$root} {$leaf} {$i}", 'slug' => Str::random(8),
                        'price' => 500, 'stock' => $stock, 'is_active' => true, 'external_id' => (string) random_int(10000, 99999)]);
                }
            }
        }

        return $store;
    }
}
