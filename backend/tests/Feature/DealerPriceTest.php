<?php

namespace Tests\Feature;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSnapshot;
use App\Catalog\CategoryData;
use App\Catalog\ProductData;
use App\Catalog\Tsoft\TsoftCatalogSource;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi 7c-2 (Gizem'in kararı, 2026-12-01): bayi girişine bağlı fiyat. T-Soft ürün sayfasının ana ürün bloğundaki bayi
// girişi uyarısı → products.price_requires_login. İşaretli üründe kartta fiyat yok (null) ve not; sohbetten / modelin
// add_to_cart'ıyla sepete eklenmez; modele giden ürün listesinde fiyat yok; fiyat süzgeci ve fiyat sıralaması dışarıda
// bırakır. Fiyatı 0 / boş ürün de kartta fiyatsız, süzgeç ve sıralamaya girmez. Site kartı ve json mağaza etkilenmez.
class DealerPriceTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-bayi.test';

    private const VISITOR = '9d8c7b6a-5f4e-4d3c-8b2a-1f0e9d8c7b60';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    // Demo mağaza sayfalarının (777 bayi, 771 normal, 778 tanıtım) sadeleştirilmiş fikstürü: 771 ve 778'de uyarı yalnız
    // "ilgili ürünler" kaydırıcısındaki 777 kartında (ana bloğun dışında).
    public function test_dealer_marker_is_read_only_from_the_main_product_block(): void
    {
        $related = '<div class="swiper"><div data-qa="product-vendor"> Ürün fiyatını görmek için <a href=\'/bayi-girisi-sayfasi\'>Bayi Girişi</a> yapınız </div></div>';
        $page = fn (string $main) => '<html><body><h1 id="product-title">Ürün</h1>'.$main
            .'<input type="hidden" id="product-id" value="1">'.$related
            .'<script>var t={"vendor_message":"Ürün fiyatını görmek için <a href=\'%LINK%\'>Bayi Girişi<\/a> yapınız"}</script></body></html>';

        $this->assertTrue(TsoftCatalogSource::priceRequiresLogin($page('<div class="w-full"> Ürün fiyatını görmek için <a href=\'/bayi-girisi-sayfasi\' class=\'\'>Bayi Girişi</a> yapınız </div>')));
        $this->assertFalse(TsoftCatalogSource::priceRequiresLogin($page('<input type="hidden" id="product-price" value="415.83">')));
        $this->assertFalse(TsoftCatalogSource::priceRequiresLogin($page('')));
        $this->assertFalse(TsoftCatalogSource::priceRequiresLogin('<html><body>sayfa bozuk</body></html>'));
    }

    public function test_importer_sets_flag_keeps_previous_value_when_page_unread_and_new_product_gets_false(): void
    {
        $store = $this->createStore();
        $importer = app(CatalogImporter::class);
        $category = new CategoryData('c1', 'Gömlek', 'gomlek', null, true);
        $snapshot = fn (?bool $dealer, ?bool $other) => new CatalogSnapshot([$category], [
            new ProductData('777', 'Örnek Ürün 7', 'ornek-urun-7', 'c1', '2999.00', null, null, null, true, [], '/ornek-urun-7', false, $dealer),
            new ProductData('779', 'Yeni Ürün', 'yeni', 'c1', '499.00', null, null, null, true, [], '/yeni', false, $other),
        ]);

        $result = $importer->import($store, $snapshot(true, false));
        $this->assertSame(1, $result['price_requires_login']);
        $this->assertTrue(Product::where('external_id', '777')->value('price_requires_login'));

        // Sayfa okunamadı: mevcut ürün önceki değerini korur.
        $importer->import($store, $snapshot(null, null));
        $this->assertTrue(Product::where('external_id', '777')->value('price_requires_login'));
        $this->assertFalse(Product::where('external_id', '779')->value('price_requires_login'));

        Product::where('external_id', '779')->delete();
        $importer->import($store, $snapshot(null, null));
        $this->assertFalse(Product::where('external_id', '779')->value('price_requires_login'));
    }

    public function test_json_store_is_never_flagged(): void
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertGreaterThan(0, Product::where('store_id', $store->id)->count());
        $this->assertSame(0, Product::where('store_id', $store->id)->where('price_requires_login', true)->count());
    }

    public function test_card_fields_for_dealer_zero_and_normal_products_and_site_card_unchanged(): void
    {
        $store = $this->createStore();
        [$dealer, $zero, $normal] = $this->products($store);
        $site = Product::create(['category_id' => $dealer->category_id, 'name' => 'Site Ürünü', 'slug' => 'site-'.Str::random(4), 'price' => 0, 'stock' => 1, 'is_active' => true]);

        $cards = app(StoreContext::class)->run($store, fn () => app(ChatTools::class)->forStore($store)->productCardsByIds([$dealer->id, $zero->id, $normal->id]));

        $this->assertNull($cards[$dealer->id]['price']);
        $this->assertTrue($cards[$dealer->id]['price_requires_login']);
        $this->assertSame([null], array_column($cards[$dealer->id]['variants'], 'price'));
        $this->assertNull($cards[$zero->id]['price']);
        $this->assertArrayNotHasKey('price_requires_login', $cards[$zero->id]);
        $this->assertSame('699.00', (string) $cards[$normal->id]['price']);
        $this->assertArrayNotHasKey('price_requires_login', $cards[$normal->id]);

        $siteCards = app(StoreContext::class)->runAsSite(fn () => app(ChatTools::class)->forStore(null)->productCardsByIds([$site->id]));
        $this->assertSame('0.00', (string) $siteCards[$site->id]['price']);
        $this->assertArrayNotHasKey('price_requires_login', $siteCards[$site->id]);
    }

    public function test_adding_from_chat_and_model_add_to_cart_give_the_dealer_reply_without_action(): void
    {
        $store = $this->createStore();
        [$dealer] = $this->products($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->chat($store, 'bunu sepete ekle', $this->shown($store, [$dealer]))
            ->assertOk()
            ->assertJsonPath('reply', ChatTools::PRICE_REQUIRES_LOGIN_REPLY)
            ->assertJsonPath('actions', []);

        $action = app(StoreContext::class)->run($store, fn () => app(ChatTools::class)->forStore($store)->browserAction('add_to_cart', ['product_id' => $dealer->id, 'quantity' => 1], [$dealer->id]));
        $this->assertNull($action['action']);
        $this->assertSame(ChatTools::PRICE_REQUIRES_LOGIN_REPLY, $action['reply']);
    }

    public function test_price_filter_and_cheapest_skip_products_without_price(): void
    {
        $store = $this->createStore();
        [$dealer, $zero, $normal] = $this->products($store);

        $found = app(StoreContext::class)->run($store, fn () => app(ChatTools::class)->forStore($store)->execute('search_products', ['max_price' => 5000], null));
        $this->assertSame([$normal->id], array_column($found['products'], 'id'));

        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
        $conversation = $this->shown($store, [$dealer, $zero, $normal]);
        $this->chat($store, 'bunların en ucuzu', $conversation)->assertOk()->assertJsonPath('products.0.id', $normal->id);
        $this->chat($store, 'bunların en pahalısı', $conversation)->assertOk()->assertJsonPath('products.0.id', $normal->id);
    }

    public function test_model_gets_shown_products_without_hidden_price(): void
    {
        $store = $this->createStore();
        [$dealer, , $normal] = $this->products($store);
        $system = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$system): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$system) {
                $system = $messages[0]['content'];

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam.']];
            });
        });

        $this->chat($store, 'bugün hava nasıl', $this->shown($store, [$dealer, $normal]))->assertOk();

        preg_match('/Bu sohbette gösterilen ürünler \(JSON\): (\[.*\])/u', (string) $system, $match);
        $shown = array_column(json_decode($match[1], true), null, 'id');
        $this->assertArrayNotHasKey('price', $shown[$dealer->id]);
        $this->assertSame('699.00', (string) $shown[$normal->id]['price']);
        $this->assertStringNotContainsString('2999', (string) $system);
    }

    /** @return array{Product, Product, Product} bayi (2999, işaretli, varyantlı), fiyatı 0, normal (699) */
    private function products(Store $store): array
    {
        $category = Category::create(['store_id' => $store->id, 'name' => 'Gömlek', 'slug' => 'gomlek-'.Str::random(4), 'is_active' => true]);
        $make = fn (string $name, string $price, bool $dealer, string $external) => Product::create(['store_id' => $store->id, 'category_id' => $category->id,
            'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(3), 'price' => $price, 'stock' => 1, 'is_active' => true,
            'external_id' => $external, 'price_requires_login' => $dealer]);

        $dealer = $make('Örnek Ürün 7 - Bayi & Tanıtım Ürünü', '2999.00', true, '777');
        $dealer->variants()->create(['external_id' => '777-1', 'in_stock' => true, 'options' => [['name' => 'Beden', 'value' => 'M']]]);

        return [$dealer, $make('Sıfır Fiyatlı Ürün', '0.00', false, '800'), $make('Örnek Ürün 1', '699.00', false, '771')];
    }

    private function shown(Store $store, array $products): int
    {
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'ürün göster']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => array_map(fn (Product $p) => $p->id, $products)]);

        return $conversation->id;
    }

    private function chat(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }

    private function createStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
