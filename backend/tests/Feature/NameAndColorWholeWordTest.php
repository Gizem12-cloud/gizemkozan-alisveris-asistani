<?php

namespace Tests\Feature;

use App\Chat\StoreInfo;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Search\ProductNameQuery;
use App\Search\ProductNameSearch;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G1 (2026-12-01): ad aramasında ekten arındırılmış kök yalnız tam kelime, kelime başı eşleşmesi en az 4 harfli
// parçayla ("kapıda" → "kap" Kapüşonlu'ya uymaz; "botu" → Bot); mağaza bilgisi konu sözleri sepete ekleme / odak ad
// aramasında ad parçası değil; renk eşleştirmesi kelime içinde aramaz (tam kelime + ek atma, tamlama denetimi).
class NameAndColorWholeWordTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-g1.test';

    private const VISITOR = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent', 'services.ai.rag.min_similarity' => 0.1]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Tamam.'],
        ]));
        $this->store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('catalog:sync', ['store' => $this->store->id])->assertSuccessful();
        $this->artisan('store:docs-sync', ['store' => $this->store->id])->assertSuccessful();
    }

    public function test_payment_words_do_not_pick_another_product_when_adding_the_shown_one(): void
    {
        $shown = $this->product('%softshell%');
        $response = $this->chat('kapıda ödeme ile bunu sepete ekle', $this->shownConversation($shown))->assertOk();

        $productIds = array_merge(array_column($response->json('actions') ?? [], 'product_id'), array_column($response->json('products') ?? [], 'id'));
        $this->assertNotSame([], $productIds, 'gösterilen ürün için ekleme ya da onay bekleniyor: '.$response->json('reply'));
        $this->assertSame([$shown->id], array_values(array_unique($productIds)));
        $this->assertStringNotContainsStringIgnoringCase('Kapüşonlu', (string) $response->json('reply'));
    }

    public function test_stripped_stem_matches_only_a_whole_word(): void
    {
        $this->assertFalse(ProductNameQuery::fromMessage('kapıda')->matches('Kuzey Kadın Su Geçirmez Kapüşonlu Mont'));
        $this->assertFalse(ProductNameQuery::fromMessage('kışın')->matches('Lina Kadın Kısa Puf Mont'));
        $this->assertTrue(ProductNameQuery::fromMessage('Kanvas botu ekle')->matches('Kanvas Bot'));
        $this->assertTrue(ProductNameQuery::fromMessage('keten gömleği')->matches('Lina Kadın Keten Oversize Gömlek'));
        // En az 4 harfli parça yazıldığı hâliyle kelime başı olabilir.
        $this->assertTrue(ProductNameQuery::fromMessage('kapüşon')->matches('Kuzey Kadın Su Geçirmez Kapüşonlu Mont'));
        // Sayılar bugünkü gibi tam kelime.
        $this->assertTrue(ProductNameQuery::fromMessage('ürün 7 yi')->matches('Örnek Ürün 7'));
        $this->assertFalse(ProductNameQuery::fromMessage('ürün 7 yi')->matches('Örnek Ürün 17'));
    }

    public function test_database_name_search_uses_the_same_rule(): void
    {
        $search = app(ProductNameSearch::class);
        $bot = $this->product('Kuzey Kadın Bağcıklı Deri Bot');

        $this->assertSame([], $search->find($this->store, $search->knownTokens($this->store, ProductNameQuery::fromMessage('kapıda'))));
        $this->assertContains($bot->id, $search->find($this->store, ProductNameQuery::fromMessage('deri botu')));
        $this->assertNotSame([], $search->find($this->store, ProductNameQuery::fromMessage('kapüşon')));
    }

    public function test_store_topic_words_are_not_name_parts(): void
    {
        $this->assertSame(['kapida', 'odeme'], StoreInfo::topicWords('kapıda ödeme ile bunu sepete ekle'));
        $this->assertSame(['kargo'], StoreInfo::topicWords('kargo pantolonu sepete ekle'));
        $this->assertSame([], StoreInfo::topicWords('kanvas botu ekle'));
    }

    public function test_color_is_matched_as_a_whole_word_with_suffixes(): void
    {
        $colors = app(StoreContext::class)->run($this->store, function (): array {
            $tools = app(ChatTools::class)->forStore($this->store);
            $color = fn (string $message) => $tools->extractFilters($message)['color'];

            return [
                'el kremi' => $color('el kremi'),
                'yüz kremi' => $color('yüz kremi'),
                'kremi var mı' => $color('kremi var mı'),
                'bu kremi ekle' => $color('bu kremi ekle'),
                'siyahı var mı' => $color('siyahı var mı'),
                'montun siyahı' => $color('montun siyahı'),
                'krem rengi kazak' => $color('krem rengi kazak'),
                'griplerde' => $color('griplerde'),
                'morumsu' => $color('morumsu'),
            ];
        });

        $this->assertSame([
            'el kremi' => null,
            'yüz kremi' => null,
            'kremi var mı' => 'Krem',
            'bu kremi ekle' => 'Krem',
            'siyahı var mı' => 'Siyah',
            'montun siyahı' => 'Siyah',
            'krem rengi kazak' => 'Krem',
            'griplerde' => null,
            'morumsu' => null,
        ], $colors);
    }

    private function product(string $name): Product
    {
        return Product::acrossStores()->where('store_id', $this->store->id)->where('name', 'ilike', $name)->firstOrFail();
    }

    private function shownConversation(Product $product): int
    {
        $conversation = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'mont göster']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => [$product->id]]);

        return $conversation->id;
    }

    private function chat(string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }
}
