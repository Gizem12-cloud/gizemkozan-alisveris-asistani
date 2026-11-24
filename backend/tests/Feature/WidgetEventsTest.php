<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\WidgetEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// Sprint Bölüm 3: POST /api/widget/events. Mağaza + Origin doğrulaması ve hız sınırı diğer widget uçlarıyla aynı;
// sendBeacon'ın text/plain gövdesi kabul; ürün/kategori kimlikleri sadece bu mağazanın kayıtlarına çözülür;
// 30 dk hareketsizlikte yeni ziyaret; giriş yapınca önceki olaylar üyeye bağlanır; kişisel veri tutulmaz.
class WidgetEventsTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-22 12:00:00');
    }

    public function test_batch_is_stored_with_store_scoped_product_and_category(): void
    {
        $store = $this->createStore();
        $other = $this->createStore('https://magaza-b.test');
        $category = $this->category($store, '346');
        $product = $this->product($store, $category, '780', 1299.90);
        $this->product($other, $this->category($other, '999'), '781', 10); // başka mağazanın 781'i çözülmez

        $this->eventsPost($store, [
            ['type' => 'category_view', 'at' => $this->ms(), 'page_type' => 'category', 'category_id' => '346'],
            ['type' => 'product_view', 'at' => $this->ms(), 'page_type' => 'product', 'product_id' => '780', 'product_code' => 'T780'],
            ['type' => 'add_to_cart', 'at' => $this->ms(), 'product_id' => '781', 'quantity' => 2],
        ])->assertNoContent();

        $events = WidgetEvent::orderBy('id')->get();
        $this->assertCount(3, $events);
        $this->assertSame($category->id, $events[0]->category_id);
        $this->assertSame($product->id, $events[1]->product_id);
        $this->assertSame($category->id, $events[1]->category_id);
        $this->assertSame('1299.90', $events[1]->price);
        $this->assertNull($events[2]->product_id);
        $this->assertSame('781', $events[2]->product_external_id);
        $this->assertSame(2, $events[2]->quantity);
        $this->assertSame($events[0]->session_key, $events[2]->session_key);
    }

    public function test_beacon_text_plain_body_is_accepted(): void
    {
        $store = $this->createStore();
        $body = json_encode($this->payload($store, [['type' => 'page_view', 'at' => $this->ms(), 'page_type' => 'home']]));

        $this->call('POST', '/api/widget/events', [], [], [], [
            'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
            'HTTP_ORIGIN' => self::ORIGIN,
        ], $body)->assertNoContent();

        $this->assertSame(1, WidgetEvent::count());
    }

    public function test_unregistered_origin_and_unknown_fields_are_rejected(): void
    {
        $store = $this->createStore();

        $this->postJson('/api/widget/events', $this->payload($store, [['type' => 'page_view', 'at' => $this->ms()]]),
            ['Origin' => 'https://baska-site.test'])->assertForbidden();

        // Kişisel veri sızarsa sessizce atılmaz: 422.
        $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(), 'email' => 'ali@ornek.com']])->assertStatus(422);
        $this->eventsPost($store, [['type' => 'mouse_move', 'at' => $this->ms()]])->assertStatus(422);
        $this->assertSame(0, WidgetEvent::count());
    }

    public function test_new_visit_starts_after_thirty_minutes_of_inactivity(): void
    {
        $store = $this->createStore();

        $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(-90), 'page_type' => 'home']]);
        $this->eventsPost($store, [
            ['type' => 'page_view', 'at' => $this->ms(-70), 'page_type' => 'category'], // 20 dk sonra: aynı ziyaret
            ['type' => 'page_view', 'at' => $this->ms(-5), 'page_type' => 'product'],   // 65 dk sonra: yeni ziyaret
        ]);

        $keys = WidgetEvent::orderBy('occurred_at')->pluck('session_key')->all();
        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[1], $keys[2]);
    }

    public function test_browser_clock_skew_is_corrected(): void
    {
        $store = $this->createStore();
        // Tarayıcının saati 2 saat ileri: olay "şimdi"den 1 dk önce olmuş.
        $browserNow = now()->addHours(2)->getTimestampMs();

        $this->postJson('/api/widget/events', [
            ...$this->payload($store, [['type' => 'page_view', 'at' => $browserNow - 60_000, 'page_type' => 'home']]),
            'sent_at' => $browserNow,
        ], ['Origin' => self::ORIGIN])->assertNoContent();

        $this->assertEquals(now()->subMinute()->getTimestamp(), WidgetEvent::first()->occurred_at->getTimestamp());
    }

    public function test_search_text_that_looks_personal_is_not_stored(): void
    {
        $store = $this->createStore();

        $this->eventsPost($store, [
            ['type' => 'search', 'at' => $this->ms(), 'query' => 'kırmızı elbise'],
            ['type' => 'search', 'at' => $this->ms(), 'query' => 'ali@ornek.com'],
            ['type' => 'search', 'at' => $this->ms(), 'query' => '0532 123 45 67'],
        ])->assertNoContent();

        $this->assertSame(['kırmızı elbise', null, null], WidgetEvent::orderBy('id')->pluck('search_query')->all());
    }

    public function test_previous_visitor_events_and_chats_are_linked_on_login(): void
    {
        config(['services.widget.trust_member_id' => true]); // bayrak açıkken davranış (imzalı üye kimliği gelince)
        $store = $this->createStore();
        $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(-10), 'page_type' => 'home']]);
        $chat = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);

        $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(), 'page_type' => 'product']], memberId: '1234')
            ->assertNoContent();

        $this->assertSame(['1234', '1234'], WidgetEvent::orderBy('id')->pluck('member_id')->all());
        $this->assertSame('1234', $chat->fresh()->member_id);
    }

    public function test_events_have_their_own_rate_limit(): void
    {
        $store = $this->createStore();

        for ($i = 0; $i < 30; $i++) {
            $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(), 'page_type' => 'home']])->assertNoContent();
        }

        $this->eventsPost($store, [['type' => 'page_view', 'at' => $this->ms(), 'page_type' => 'home']])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_batch_size_is_limited(): void
    {
        $store = $this->createStore();
        $events = array_fill(0, 51, ['type' => 'page_view', 'at' => $this->ms()]);

        $this->eventsPost($store, $events)->assertStatus(422);
    }

    private function ms(int $minutes = 0): int
    {
        return now()->addMinutes($minutes)->getTimestampMs();
    }

    private function payload(Store $store, array $events, ?string $memberId = null): array
    {
        return array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'member_id' => $memberId,
            'sent_at' => $this->ms(),
            'events' => $events,
        ], fn ($value) => $value !== null);
    }

    private function eventsPost(Store $store, array $events, ?string $memberId = null): TestResponse
    {
        return $this->postJson('/api/widget/events', $this->payload($store, $events, $memberId),
            ['Origin' => $store->origins()->value('origin')]);
    }

    private function createStore(string $origin = self::ORIGIN): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }

    private function category(Store $store, string $externalId): Category
    {
        return Category::create([
            'store_id' => $store->id, 'external_id' => $externalId, 'name' => 'Gömlek', 'slug' => 'gomlek-'.$externalId, 'is_active' => true,
        ]);
    }

    private function product(Store $store, Category $category, string $externalId, float $price): Product
    {
        return Product::create([
            'store_id' => $store->id, 'external_id' => $externalId, 'category_id' => $category->id, 'name' => "Ürün {$externalId}",
            'slug' => "urun-{$externalId}", 'description' => 'x', 'price' => $price, 'stock' => 1, 'brand' => 'Nehir', 'is_active' => true,
        ]);
    }
}
