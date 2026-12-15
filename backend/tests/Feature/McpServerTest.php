<?php

namespace Tests\Feature;

use App\Mcp\Servers\MagazaServer;
use App\Mcp\Tools\AnalitikEnCokBakilan;
use App\Mcp\Tools\AnalitikSepeteEklenen;
use App\Mcp\Tools\AnalitikSikKonular;
use App\Mcp\Tools\AnalitikSonucsuzAramalar;
use App\Mcp\Tools\KategoriAgaci;
use App\Mcp\Tools\MagazaBilgisiAra;
use App\Mcp\Tools\UrunAra;
use App\Mcp\Tools\UrunDetay;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\WidgetEvent;
use App\Tenancy\StoreContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

// Mimari revizyon 6 (2026-11-24): yerel MCP sunucusu (laravel/mcp) — 8 salt okuma aracı, hepsi mağaza bazlı; analitikler SQL'de
// TOPLU (ziyaretçi / sohbet kimliği, tek kişinin cümlesi dönmez). Gerçek T-Soft'a ve Ollama'ya gidilmez.
class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private const VISITORS = ['0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90', '1f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a91', '2f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a92'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-24 12:00:00');
        config(['services.ai.rag.min_similarity' => 0.1, 'services.mcp.default_store' => null, 'services.mcp.min_group' => 2]);
    }

    public function test_server_lists_eight_read_only_tools(): void
    {
        MagazaServer::tools()->assertRegistered([UrunAra::class, UrunDetay::class, KategoriAgaci::class, MagazaBilgisiAra::class,
            AnalitikEnCokBakilan::class, AnalitikSepeteEklenen::class, AnalitikSonucsuzAramalar::class, AnalitikSikKonular::class]);
        foreach ([new UrunAra, new UrunDetay, new KategoriAgaci, new MagazaBilgisiAra, new AnalitikEnCokBakilan, new AnalitikSepeteEklenen,
            new AnalitikSonucsuzAramalar, new AnalitikSikKonular] as $tool) {
            $this->assertTrue($tool->toArray()['annotations']['readOnlyHint'] ?? false, $tool->name());
        }
        $this->assertSame('urun_ara', (new UrunAra)->name());
    }

    public function test_product_search_returns_only_the_given_stores_products(): void
    {
        [$a, $b] = [$this->store('A'), $this->store('B')];
        $own = $this->product($a, 'Keten Gömlek');
        $this->product($b, 'Keten Gömlek');
        $this->product($this->store('C'), 'Keten Gömlek'); // eskiden site ürünü (store_id NULL); site ayrıldı (2026-12-15)

        $response = MagazaServer::tool(UrunAra::class, ['magaza' => $a->id, 'sorgu' => 'keten']);

        $response->assertOk()->assertHasNoErrors()->assertStructuredContentPath('urun_sayisi', 1)->assertStructuredContentPath('urunler.0.id', $own->id);
        $this->assertTrue(app(StoreContext::class)->isNone());
    }

    public function test_store_is_required_active_and_can_come_from_default(): void
    {
        $a = $this->store('A');
        $this->product($a, 'Keten Gömlek');

        MagazaServer::tool(UrunAra::class, ['sorgu' => 'keten'])->assertHasErrors(['magaza parametresi gerekli']);
        $a->update(['is_active' => false]);
        MagazaServer::tool(UrunAra::class, ['magaza' => $a->id, 'sorgu' => 'keten'])->assertHasErrors(['aktif değil']);
        $a->update(['is_active' => true]);
        config(['services.mcp.default_store' => $a->id]);
        MagazaServer::tool(UrunAra::class, ['sorgu' => 'keten'])->assertHasNoErrors()->assertStructuredContentPath('urun_sayisi', 1);
        MagazaServer::tool(AnalitikEnCokBakilan::class, ['magaza' => $a->id, 'gun' => 0])->assertHasErrors(['Geçersiz parametre']);
    }

    public function test_product_detail_of_another_store_is_not_found(): void
    {
        [$a, $b] = [$this->store('A'), $this->store('B')];
        $other = $this->product($b, 'Polar Mont');
        $own = $this->product($a, 'Kaban Mont');
        $own->variants()->create(['external_id' => 'v1', 'options' => [['name' => 'Beden', 'value' => 'M']], 'in_stock' => false, 'price' => 950]);

        MagazaServer::tool(UrunDetay::class, ['magaza' => $a->id, 'urun_id' => $other->id])->assertHasErrors(['Bu mağazada böyle bir ürün yok']);
        MagazaServer::tool(UrunDetay::class, ['magaza' => $a->id, 'urun_id' => $own->id])
            ->assertHasNoErrors()
            ->assertStructuredContentPath('ad', 'Kaban Mont')
            ->assertStructuredContentPath('varyantlar.0.secenekler.Beden', 'M')
            ->assertStructuredContentPath('varyantlar.0.stokta', false)
            ->assertStructuredContentPath('varyantlar.0.fiyat', 950);
    }

    public function test_category_tree_counts_active_in_stock_products_including_children(): void
    {
        $a = $this->store('A');
        $women = Category::create(['store_id' => $a->id, 'name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $shirt = Category::create(['store_id' => $a->id, 'name' => 'Gömlek', 'slug' => 'gomlek', 'parent_id' => $women->id, 'is_active' => true]);
        $this->product($a, 'Keten Gömlek', $shirt);
        $this->product($a, 'Saten Gömlek', $shirt);
        $this->product($a, 'Biten Gömlek', $shirt, stock: 0);

        MagazaServer::tool(KategoriAgaci::class, ['magaza' => $a->id])
            ->assertStructuredContentPath('kategoriler.0.ad', 'Kadın')
            ->assertStructuredContentPath('kategoriler.0.urun_sayisi', 2)
            ->assertStructuredContentPath('kategoriler.0.alt.0.ad', 'Gömlek');
    }

    public function test_store_info_search_returns_chunks_with_source_or_not_found(): void
    {
        $a = $this->store('A', platform: 'json', catalog: 'database/catalogs/demo-giyim.json');
        MagazaServer::tool(MagazaBilgisiAra::class, ['magaza' => $a->id, 'soru' => 'iade süresi'])->assertHasErrors(['store:docs-sync']);
        $this->artisan('store:docs-sync', ['store' => $a->id])->assertSuccessful();

        MagazaServer::tool(MagazaBilgisiAra::class, ['magaza' => $a->id, 'soru' => 'iade süresi kaç gün'])
            ->assertStructuredContentPath('bulundu', true)
            ->assertStructuredContentPath('parcalar.0.sayfa', 'Garanti ve İade Koşulları')
            ->assertSee('14 gün');
        MagazaServer::tool(MagazaBilgisiAra::class, ['magaza' => $a->id, 'soru' => 'yurtdışına gönderim var mı'])
            ->assertStructuredContentPath('bulundu', false);
    }

    public function test_most_viewed_and_cart_analytics_are_aggregated_per_store_and_period(): void
    {
        [$a, $b] = [$this->store('A'), $this->store('B')];
        $coat = $this->product($a, 'Kaban Mont');
        $shirt = $this->product($a, 'Keten Gömlek');
        $otherStore = $this->product($b, 'Polar Mont');
        $this->event($a, 'product_view', $coat, self::VISITORS[0], 1);
        $this->event($a, 'product_view', $coat, self::VISITORS[0], 2);
        $this->event($a, 'product_view', $coat, self::VISITORS[1], 3);
        $this->event($a, 'product_view', $shirt, self::VISITORS[2], 4);
        $this->event($a, 'product_view', $shirt, self::VISITORS[2], 40); // aralık dışında
        $this->event($b, 'product_view', $otherStore, self::VISITORS[0], 1);
        $this->event($a, 'add_to_cart', $coat, self::VISITORS[0], 1, quantity: 2);
        $this->event($a, 'add_to_cart', $coat, self::VISITORS[1], 1, quantity: 1);

        $views = MagazaServer::tool(AnalitikEnCokBakilan::class, ['magaza' => $a->id, 'gun' => 30]);
        $views->assertStructuredContentPath('urunler', [
            ['urun_id' => $coat->id, 'ad' => 'Kaban Mont', 'kategori' => 'Genel', 'goruntulenme' => 3, 'ziyaretci' => 2],
            ['urun_id' => $shirt->id, 'ad' => 'Keten Gömlek', 'kategori' => 'Genel', 'goruntulenme' => 1, 'ziyaretci' => 1],
        ]);
        $views->assertDontSee(self::VISITORS[0]);

        MagazaServer::tool(AnalitikSepeteEklenen::class, ['magaza' => $a->id, 'baslangic' => '2026-11-01', 'bitis' => '2026-11-24'])
            ->assertStructuredContentPath('urunler.0.ekleme', 2)
            ->assertStructuredContentPath('urunler.0.adet', 3)
            ->assertStructuredContentPath('urunler.0.ziyaretci', 2);
    }

    public function test_searches_without_results_need_two_conversations_and_are_masked(): void
    {
        $a = $this->store('A');
        $this->chatPair($a, 'kırmızı bot', 'Bu kriterlere uygun stokta bir ürün bulamadım. Aramanı biraz genişletmek ister misin?');
        $this->chatPair($a, 'kırmızı bot', 'Bu kriterlere uygun stokta bir ürün bulamadım. Aramanı biraz genişletmek ister misin?');
        $this->chatPair($a, 'tek kişinin özel cümlesi', 'Bu kriterlere uygun stokta bir ürün bulamadım. Aramanı biraz genişletmek ister misin?');
        $this->chatPair($a, 'kaban mont', 'Kriterlerine uygun stoktaki ürünleri buldum.', products: [1]);
        // Mağaza arama kutusu: 2 ziyaretçi "pijama" arayıp ürüne bakmadı; "kaban" arayan ürüne baktı.
        $coat = $this->product($a, 'Kaban Mont');
        foreach ([0, 1] as $i) {
            $this->event($a, 'search', null, self::VISITORS[$i], 2, query: 'pijama');
        }
        $session = $this->event($a, 'search', null, self::VISITORS[2], 2, query: 'kaban')->session_key;
        $this->event($a, 'product_view', $coat, self::VISITORS[2], 2, session: $session, minutesLater: 1);
        $this->event($a, 'search', null, self::VISITORS[0], 2, query: 'kaban'); // tek ziyaretçi kaldı → eşik altı

        $response = MagazaServer::tool(AnalitikSonucsuzAramalar::class, ['magaza' => $a->id]);

        $response->assertStructuredContentPath('sohbet', [['soz' => 'kırmızı bot', 'kez' => 2, 'sohbet' => 2]])
            ->assertStructuredContentPath('magaza_aramasi', [['soz' => 'pijama', 'kez' => 2, 'ziyaretci' => 2]])
            ->assertDontSee('tek kişinin');
    }

    public function test_frequent_topics_count_user_messages_by_topic_without_text(): void
    {
        [$a, $b] = [$this->store('A'), $this->store('B')];
        $category = Category::create(['store_id' => $a->id, 'name' => 'Gömlek', 'slug' => 'gomlek', 'is_active' => true]);
        $this->chatPair($a, 'kargom ne zaman gelir', 'x');
        $this->chatPair($a, 'kargo ücreti ne kadar', 'x');
        $this->chatPair($a, 'beyaz gömleği göster', 'x');
        $this->chatPair($b, 'kargo nerede', 'x');

        $response = MagazaServer::tool(AnalitikSikKonular::class, ['magaza' => $a->id, 'gun' => 7]);

        $response->assertStructuredContentPath('toplam_mesaj', 3)
            ->assertStructuredContentPath('toplam_sohbet', 3)
            ->assertStructuredContentPath('konular.0', ['konu' => 'Kargo / teslimat', 'tur' => 'konu', 'mesaj' => 2, 'sohbet' => 2])
            ->assertStructuredContentPath('konular.1', ['konu' => 'Gömlek', 'tur' => 'kategori', 'mesaj' => 1, 'sohbet' => 1])
            ->assertDontSee('kargom ne zaman');
        $this->assertNotNull($category);
    }

    private function chatPair(Store $store, string $user, string $assistant, ?array $products = null): void
    {
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => (string) Str::uuid()]);
        $conversation->messages()->create(['role' => 'user', 'content' => $user]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => $assistant, 'product_ids' => $products]);
    }

    private function event(Store $store, string $type, ?Product $product, string $visitor, int $daysAgo, int $quantity = 1, ?string $query = null,
        ?string $session = null, int $minutesLater = 0): WidgetEvent
    {
        return WidgetEvent::create([
            'store_id' => $store->id, 'visitor_id' => $visitor, 'session_key' => $session ?? (string) Str::uuid(), 'type' => $type,
            'product_id' => $product?->id, 'product_external_id' => $product?->external_id, 'quantity' => $type === 'add_to_cart' ? $quantity : null,
            'search_query' => $query, 'occurred_at' => now()->subDays($daysAgo)->addMinutes($minutesLater),
        ]);
    }

    private function product(?Store $store, string $name, ?Category $category = null, int $stock = 1): Product
    {
        $category ??= Category::firstOrCreate(['store_id' => $store?->id, 'slug' => 'genel'], ['name' => 'Genel', 'is_active' => true]);

        return Product::create([
            'store_id' => $store?->id, 'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4),
            'price' => 500, 'stock' => $stock, 'is_active' => true, 'external_id' => $store ? (string) Str::uuid() : null,
        ]);
    }

    private function store(string $name, string $platform = 'tsoft', ?string $catalog = null): Store
    {
        return Store::create(['name' => 'Mağaza '.$name, 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => $platform, 'catalog_url' => $catalog]);
    }
}
