<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use App\Profile\ProfileContextText;
use App\Profile\Recommendations;
use App\Profile\VisitorProfiles;
use App\Services\OllamaClient;
use App\Widget\WidgetIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Sprint Bölüm 4: olaylardan ziyaretçi/üye profili, kısa bağlam metni (modele), profile göre öneri (karşılama),
// bütçe önerisi. Kişisel veri yok; üye kimliği doğrulanmadığı için ürün düzeyindeki öneriler sadece aynı tarayıcıdan.
class VisitorProfileTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';
    private const OTHER_DEVICE = '6b1c3f0e-2d4a-4e5b-8c7d-9a0b1c2d3e4f';

    private Store $store;

    /** @var array<string, Product> */
    private array $products = [];

    private Category $canta;

    private Category $tisort;

    /** @var array<string, string> test ziyaret adı → session_key */
    private array $sessions = [];

    private ?int $conversationId = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-22 12:00:00');
        $this->catalog();
    }

    public function test_profile_separates_this_visit_from_previous_visits(): void
    {
        // Önceki ziyaret (2 gün önce): tişörtlere baktı. Bu ziyaret (şimdi): deri çantaya baktı.
        $this->event('category_view', -2880, ['category_id' => $this->tisort->id], session: 'eski');
        $this->event('product_view', -2879, ['product' => 'tisort_lina'], session: 'eski');
        $this->event('product_view', -2878, ['product' => 'tisort_mavera'], session: 'eski');
        $this->event('product_view', -2, ['product' => 'deri'], session: 'yeni');

        $summary = app(VisitorProfiles::class)->refresh($this->identity())->summary;

        $this->assertSame('Deri Omuz Çantası', $summary['this_visit']['products'][0]['name']);
        $this->assertSame('Kadın > Üst Giyim > Tişört', $summary['previous']['categories'][0]['path']);
        $this->assertSame(['min' => 300, 'max' => 650], $summary['previous']['price_range']);
        $this->assertSame(2, $summary['visits']);

        $text = ProfileContextText::from($summary);
        $this->assertStringContainsString('Bu ziyarette: Deri Omuz Çantası ürününe baktı (az önce)', $text);
        $this->assertStringContainsString('Önceki ziyaretlerde (1 ziyaret', $text);
        $this->assertStringContainsString('Kadın > Üst Giyim > Tişört', $text);
        $this->assertStringContainsString('300-650 TL aralığında', $text);
        $this->assertLessThanOrEqual(ProfileContextText::MAX_CHARS, mb_strlen($text));

        // Ziyaret bittikten 1 saat sonra "bu ziyaret" yok, hepsi önceki ziyaretler.
        Carbon::setTestNow(now()->addHour());
        $this->assertStringNotContainsString('Bu ziyarette', ProfileContextText::from($summary));
    }

    public function test_added_but_not_ordered_products_are_abandoned_and_order_closes_them(): void
    {
        $this->event('add_to_cart', -60, ['product' => 'deri', 'quantity' => 1]);
        $this->event('add_to_cart', -50, ['product' => 'kanvas', 'quantity' => 1]);
        $this->event('order_complete', -40, ['product' => 'kanvas', 'quantity' => 1]);

        $summary = app(VisitorProfiles::class)->refresh($this->identity())->summary;

        $this->assertSame(['NH-0001'], array_column($summary['abandoned'], 'external_id'));
        $this->assertSame([$this->products['kanvas']->id], $summary['purchased']);
        $this->assertStringContainsString('Sepete ekleyip almadığı: NH-0001 (Deri Omuz Çantası)', ProfileContextText::from($summary));
    }

    public function test_events_endpoint_refreshes_profile_and_login_merges_visitor_profile(): void
    {
        config(['services.widget.trust_member_id' => true]); // bayrak açıkken davranış (imzalı üye kimliği gelince)
        $this->eventsPost([['type' => 'product_view', 'at' => now()->getTimestampMs(), 'product_id' => 'NH-0001']])->assertNoContent();
        $this->assertNotNull(VisitorProfile::where('profile_key', 'visitor:'.self::VISITOR)->first());

        $this->eventsPost([['type' => 'product_view', 'at' => now()->getTimestampMs(), 'product_id' => 'NH-0002']], memberId: '1234')
            ->assertNoContent();

        $this->assertNull(VisitorProfile::where('profile_key', 'visitor:'.self::VISITOR)->first());
        $member = VisitorProfile::where('profile_key', 'member:1234')->first();
        $this->assertSame(2, $member->events_count);
        $this->assertNotNull($member->context_text);
    }

    public function test_without_profile_recommendations_are_popular_products(): void
    {
        // Başka ziyaretçiler en çok kanvas çantaya baktı.
        foreach (range(1, 3) as $i) {
            $this->event('product_view', -$i, ['product' => 'kanvas'], visitor: (string) Str::uuid());
        }

        $result = app(Recommendations::class)->forIdentity($this->identity(), 3);

        $this->assertSame('popular', $result['source']);
        $this->assertCount(3, $result['products']);
        $this->assertSame($this->products['kanvas']->id, $result['products'][0]['id']);
        $this->assertSame(Recommendations::REASON_POPULAR, $result['reasons'][$this->products['kanvas']->id]);
    }

    public function test_profile_recommendations_abandoned_first_then_interest_in_price_range(): void
    {
        $this->event('product_view', -30, ['product' => 'tisort_lina']);
        $this->event('add_to_cart', -29, ['product' => 'tisort_lina', 'quantity' => 1]);
        $this->event('product_view', -28, ['product' => 'tisort_mavera']);
        app(VisitorProfiles::class)->refresh($this->identity());

        $result = app(Recommendations::class)->forIdentity($this->identity(), 3);
        $ids = array_column($result['products'], 'id');

        $this->assertSame('profile', $result['source']);
        $this->assertSame($this->products['tisort_lina']->id, $ids[0]);
        $this->assertSame(Recommendations::REASON_ABANDONED, $result['reasons'][$ids[0]]);
        // İlgi kategorisinden, fiyat aralığında, sevdiği marka (Lina) önde ve bakılmamış: yeni Lina tişört.
        $this->assertSame($this->products['tisort_lina_yeni']->id, $ids[1]);
        $this->assertSame(Recommendations::REASON_INTEREST, $result['reasons'][$ids[1]]);
        // Aralık dışındaki pahalı tişört önerilmez.
        $this->assertNotContains($this->products['tisort_pahali']->id, $ids);
    }

    public function test_member_products_from_another_device_are_not_recommended_by_name(): void
    {
        // Üye telefonda deri çantayı sepete ekleyip bırakmış, kanvas çantaya bakmış; dizüstünde (bu tarayıcı) aynı üye.
        $this->event('add_to_cart', -60, ['product' => 'deri', 'quantity' => 1], visitor: self::OTHER_DEVICE, member: '1234');
        $this->event('product_view', -59, ['product' => 'kanvas'], visitor: self::OTHER_DEVICE, member: '1234');
        $identity = $this->identity('1234');
        app(VisitorProfiles::class)->refresh($identity);

        $result = app(Recommendations::class)->forIdentity($identity, 3);
        $ids = array_column($result['products'], 'id');

        // Telefondaki ürünler adıyla (sepette bıraktığın, son baktığın, hatta popüler) önerilmez.
        $this->assertNotContains(Recommendations::REASON_ABANDONED, $result['reasons']);
        $this->assertNotContains($this->products['deri']->id, $ids);
        $this->assertNotContains($this->products['kanvas']->id, $ids);
        // Tercih (Aksesuar > Çanta, 900-1900 TL) taşınır: aynı kategoriden başka çanta.
        $this->assertSame(Recommendations::REASON_INTEREST, $result['reasons'][$this->products['zincir']->id] ?? null);
    }

    public function test_recommendations_endpoint_returns_cards_and_reasons(): void
    {
        $this->postJson('/api/widget/recommendations', ['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR],
            ['Origin' => self::ORIGIN])
            ->assertOk()
            ->assertJsonPath('source', 'popular')
            ->assertJsonPath('platform', 'tsoft')
            ->assertJsonCount(3, 'products')
            ->assertJsonStructure(['products' => [['id', 'name', 'price', 'external_id']], 'reasons']);

        $this->postJson('/api/widget/recommendations', ['store_key' => $this->store->public_key, 'visitor_id' => self::VISITOR],
            ['Origin' => 'https://baska-site.test'])->assertForbidden();
    }

    public function test_model_gets_profile_context_text(): void
    {
        $this->event('product_view', -1, ['product' => 'deri']);
        app(VisitorProfiles::class)->refresh($this->identity());
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent = $messages;

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam']];
            });
        });

        $this->chatPost('teşekkürler')->assertOk();

        $this->assertStringContainsString('Müşteri hakkında bildiklerimiz', $sent[0]['content']);
        $this->assertStringContainsString('Deri Omuz Çantası ürününe baktı (az önce)', $sent[0]['content']);
    }

    public function test_budget_from_profile_is_suggested_not_applied(): void
    {
        // İpucu en az 3 farklı ürünün fiyatına dayanır (2026-11-23).
        $this->event('product_view', -11, ['product' => 'tisort_mavera']);
        $this->event('product_view', -10, ['product' => 'kanvas']);
        $this->event('product_view', -9, ['product' => 'zincir']);
        app(VisitorProfiles::class)->refresh($this->identity());
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chatPost('çanta bakıyorum')->assertOk();
        // Süzgeç uygulanmadı: aralık dışındaki deri çanta da listede.
        $this->assertContains($this->products['deri']->id, array_column($response->json('products'), 'id'));
        $this->assertStringContainsString('Genelde 650-1300 TL arası ürünlere bakıyorsun', $response->json('reply'));

        $withBudget = $this->chatPost('bin lira altı çanta')->assertOk();
        $this->assertStringNotContainsString('Genelde', $withBudget->json('reply'));
    }

    public function test_budget_hint_needs_at_least_three_products(): void
    {
        // İki farklı ürün (biri iki kez bakıldı): az veri → ipucu yok.
        $this->event('product_view', -10, ['product' => 'kanvas']);
        $this->event('product_view', -9, ['product' => 'zincir']);
        $this->event('product_view', -8, ['product' => 'zincir']);
        $summary = app(VisitorProfiles::class)->refresh($this->identity())->summary;
        $this->assertSame(2, $summary['overall']['price_products']);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chatPost('çanta bakıyorum')->assertOk();
        $this->assertNotEmpty($response->json('products'));
        $this->assertStringNotContainsString('Genelde', $response->json('reply'));
    }

    public function test_budget_hint_is_not_a_single_number(): void
    {
        // Üç farklı ürün ama hepsi 1300'e yuvarlanıyor: "Genelde 1300-1300 TL arası" gösterilmez.
        foreach (['zincir_mini' => 1290.00, 'zincir_maxi' => 1310.00] as $key => $price) {
            $this->products[$key] = Product::create([
                'store_id' => $this->store->id, 'external_id' => strtoupper($key), 'category_id' => $this->canta->id, 'name' => "Zincir Çanta {$key}",
                'slug' => Str::slug($key), 'description' => $key, 'price' => $price, 'stock' => 1, 'brand' => 'Nehir', 'is_active' => true,
            ]);
        }
        // İki gün önceki ziyaret: modele giden metinde "önceki ziyaretler" satırı.
        $this->event('product_view', -2880, ['product' => 'zincir'], session: 'eski');
        $this->event('product_view', -2879, ['product' => 'zincir_mini'], session: 'eski');
        $this->event('product_view', -2878, ['product' => 'zincir_maxi'], session: 'eski');
        $summary = app(VisitorProfiles::class)->refresh($this->identity())->summary;
        $this->assertSame(['min' => 1300, 'max' => 1300], $summary['overall']['price_range']);
        $this->assertSame(3, $summary['overall']['price_products']);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chatPost('çanta bakıyorum')->assertOk();
        $this->assertStringNotContainsString('Genelde', $response->json('reply'));
        $this->assertStringNotContainsString('1300-1300', $response->json('reply'));

        // Modele giden kısa metinde de tek sayı aralık gibi yazılmaz.
        $text = ProfileContextText::from($summary);
        $this->assertStringNotContainsString('1300-1300', $text);
        $this->assertStringContainsString("yaklaşık 1300 TL'lik ürünler inceledi", $text);
    }

    // Kadın > Üst Giyim > Tişört (Lina 299,90 / Lina 399,90 yeni / Mavera 649,90 / Lina 2499,90 pahalı) ve
    // Aksesuar > Çanta (Nehir deri 1899,90 / kanvas 899,90 / zincir 1299,90).
    private function catalog(): void
    {
        $this->store = Store::create([
            'name' => 'Mağaza A', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true, 'platform' => 'tsoft',
        ]);
        $this->store->origins()->create(['origin' => self::ORIGIN]);

        $kadin = $this->category('Kadın');
        $ust = $this->category('Üst Giyim', $kadin);
        $this->tisort = $this->category('Tişört', $ust);
        $aksesuar = $this->category('Aksesuar');
        $this->canta = $this->category('Çanta', $aksesuar);

        foreach ([
            'tisort_lina' => [$this->tisort, 'LN-0001', 'Lina Basic Tişört', 'Lina', 299.90],
            'tisort_mavera' => [$this->tisort, 'MV-0001', 'Mavera Çizgili Tişört', 'Mavera', 649.90],
            'tisort_pahali' => [$this->tisort, 'LN-0003', 'Lina İpek Tişört', 'Lina', 2499.90],
            'tisort_lina_yeni' => [$this->tisort, 'LN-0002', 'Lina Oversize Tişört', 'Lina', 399.90],
            'deri' => [$this->canta, 'NH-0001', 'Deri Omuz Çantası', 'Nehir', 1899.90],
            'kanvas' => [$this->canta, 'NH-0002', 'Kanvas Sırt Çantası', 'Nehir', 899.90],
            'zincir' => [$this->canta, 'NH-0003', 'Zincir Askılı Çanta', 'Nehir', 1299.90],
        ] as $key => [$category, $external, $name, $brand, $price]) {
            $this->products[$key] = Product::create([
                'store_id' => $this->store->id, 'external_id' => $external, 'category_id' => $category->id, 'name' => $name,
                'slug' => Str::slug($name), 'description' => $name, 'price' => $price, 'stock' => 1, 'brand' => $brand, 'is_active' => true,
            ]);
        }
    }

    private function category(string $name, ?Category $parent = null): Category
    {
        return Category::create([
            'store_id' => $this->store->id, 'external_id' => Str::slug($name).'-'.Str::random(3), 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4), 'parent_id' => $parent?->id, 'is_active' => true,
        ]);
    }

    // Olay doğrudan tabloya (zaman ve oturum testte belli). $attrs['product']: ürün anahtarı.
    private function event(string $type, int $minutes, array $attrs = [], string $session = 'ziyaret', string $visitor = self::VISITOR, ?string $member = null): void
    {
        $product = isset($attrs['product']) ? $this->products[$attrs['product']] : null;
        unset($attrs['product']);

        WidgetEvent::create([
            'store_id' => $this->store->id,
            'visitor_id' => $visitor,
            'member_id' => $member,
            'session_key' => $this->sessions[$visitor.$session] ??= (string) Str::uuid(),
            'type' => $type,
            'product_external_id' => $product?->external_id,
            'product_id' => $product?->id,
            'category_id' => $attrs['category_id'] ?? $product?->category_id,
            'price' => $product?->price,
            'occurred_at' => now()->addMinutes($minutes),
            ...array_diff_key($attrs, ['category_id' => true]),
        ]);
    }

    private function identity(?string $member = null): WidgetIdentity
    {
        return new WidgetIdentity($this->store, self::VISITOR, $member);
    }

    private function eventsPost(array $events, ?string $memberId = null): TestResponse
    {
        return $this->postJson('/api/widget/events', array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => self::VISITOR,
            'member_id' => $memberId,
            'sent_at' => now()->getTimestampMs(),
            'events' => $events,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }

    private function chatPost(string $message): TestResponse
    {
        $response = $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => self::VISITOR,
            'conversation_id' => $this->conversationId,
            'message' => $message,
        ]), ['Origin' => self::ORIGIN]);

        $this->conversationId = $response->json('conversation_id');

        return $response;
    }
}
