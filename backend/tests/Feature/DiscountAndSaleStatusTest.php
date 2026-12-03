<?php

namespace Tests\Feature;

use App\Catalog\CatalogImporter;
use App\Catalog\CatalogSnapshot;
use App\Catalog\CategoryData;
use App\Catalog\ProductData;
use App\Catalog\Tsoft\TsoftCatalogSource;
use App\Catalog\VariantData;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G3 (2026-12-01): ürün sayfasından indirimli fiyat (ürün ve varyant) ve satışa kapalı ürün. Fikstürler demo
// mağazanın v4 temasındaki işaretlerin sadeleştirilmiş hâli (771 ld+json üstü çizili fiyat, 779 seçili varyantın
// data-price / data-not-discounted farkı, 783 "Sepette" / havale indirimi — ürün indirimi değil, 778 fiyatsız ve
// sepete eklesiz ana blok, 777 bayi uyarısı).
class DiscountAndSaleStatusTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-indirim.test';

    private const VISITOR = '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent']);
    }

    public function test_product_page_markers(): void
    {
        $p771 = $this->page('771', '<span data-toggle="price-not-discounted-vat">699,00</span><span data-toggle="price-sell-vat">499,00</span>'
            .'<button data-toggle="add-to-cart">Sepete Ekle</button>', ldPrice: '499.00', strike: '699.00');
        $this->assertSame('499.00', TsoftCatalogSource::productDiscount($p771, '771', '699.00'));
        $this->assertSame([], TsoftCatalogSource::variantDiscounts($p771, '771'));
        $this->assertFalse(TsoftCatalogSource::notForSale($p771));

        $p779 = $this->page('779', '<span data-toggle="price-sell-vat">8.999,00</span><button data-toggle="add-to-cart">Sepete Ekle</button>'
            .$this->variant('779', '761', '7499.16666667', '8332.5', selected: true)
            .$this->variant('779', '774', '6665.83333333', '8332.5')
            .$this->variant('779', '763', '8332.5', '8332.5')
            .$this->variant('780', '900', '10', '20'), ldPrice: '8999.00');
        $this->assertSame('8999.00', TsoftCatalogSource::productDiscount($p779, '779', '9999.00'));
        $this->assertSame(['761' => '8999.00', '774' => '7999.00'], TsoftCatalogSource::variantDiscounts($p779, '779'));

        // Sayfada görünmeyen varyant: kendi fiyatı yok ya da ürünün liste fiyatına eşitse ürünün indirimi, değilse yok.
        $page = ['read' => true, 'product_discount' => '8999.00', 'variant_discounts' => ['761' => '8999.00'], 'page_variants' => ['761', '763']];
        $this->assertNull(TsoftCatalogSource::variantDiscount('763', '9999.00', '9999.00', $page));
        $this->assertSame('8999.00', TsoftCatalogSource::variantDiscount('761', '9999.00', '9999.00', $page));
        $this->assertSame('8999.00', TsoftCatalogSource::variantDiscount('999', '9999.00', '9999.00', $page));
        $this->assertSame('8999.00', TsoftCatalogSource::variantDiscount('998', null, '9999.00', $page));
        $this->assertNull(TsoftCatalogSource::variantDiscount('997', '12599.00', '9999.00', $page));

        // 783: "Sepette 90" ve havale fiyatı (data-mop) ödeme yöntemine bağlı; fiyat ve varyant fiyatı aynı → indirim yok.
        $p783 = $this->page('783', '<span data-toggle="price-sell-vat">100,00</span> Sepette <span data-percent="10" data-toggle="price-numeric1">90,00</span>'
            .'Havale fiyatı: <span data-toggle="price-money-order-vat">90,00</span><button data-toggle="add-to-cart">Sepete Ekle</button>'
            .$this->variant('783', '830', '83.33333333', '83.33333333', selected: true, mop: '-10'), ldPrice: '100.00');
        $this->assertNull(TsoftCatalogSource::productDiscount($p783, '783', '100.00'));
        $this->assertSame([], TsoftCatalogSource::variantDiscounts($p783, '783'));

        $p778 = $this->page('778', '<div>Daha Fazla Gömlek</div>');
        $this->assertTrue(TsoftCatalogSource::notForSale($p778));
        $p777 = $this->page('777', '<div> Ürün fiyatını görmek için <a href="/bayi-girisi-sayfasi">Bayi Girişi</a> yapınız </div>');
        $this->assertFalse(TsoftCatalogSource::notForSale($p777));
        $this->assertTrue(TsoftCatalogSource::priceRequiresLogin($p777));
        $this->assertFalse(TsoftCatalogSource::notForSale('<html><body>sayfa bozuk</body></html>'));
    }

    public function test_importer_keeps_previous_values_when_page_is_unread_and_new_product_is_plain(): void
    {
        $store = $this->store('tsoft');
        $importer = app(CatalogImporter::class);
        $category = new CategoryData('c1', 'Gömlek', 'gomlek', null, true);
        $snapshot = fn (?string $discount, bool $known, ?bool $closed, ?string $variantDiscount) => new CatalogSnapshot([$category], [
            new ProductData('771', 'Örnek Ürün 1', 'ornek-urun-1', 'c1', '699.00', null, null, null, true,
                [new VariantData('771-1', [['name' => 'Beden', 'value' => 'M']], true, null, $variantDiscount)],
                '/ornek-urun-1', false, false, $discount, $known, $closed),
        ]);

        $result = $importer->import($store, $snapshot('499.00', true, true, '450.00'));
        $this->assertSame(1, $result['not_for_sale']);
        $this->assertSame(1, $result['discounted']);
        $product = Product::where('external_id', '771')->sole();
        $this->assertSame('499.00', (string) $product->discount_price);
        $this->assertTrue($product->not_for_sale);
        $this->assertSame('450.00', (string) $product->variants()->value('discount_price'));

        // Sayfa okunamadı: mevcut ürün ve varyant önceki değeri korur.
        $importer->import($store, $snapshot(null, false, null, null));
        $product->refresh();
        $this->assertSame('499.00', (string) $product->discount_price);
        $this->assertTrue($product->not_for_sale);
        $this->assertSame('450.00', (string) $product->variants()->value('discount_price'));

        // Yeni ürün, sayfa okunamadı: indirimsiz ve satışta.
        $product->variants()->delete();
        $product->delete();
        $importer->import($store, $snapshot(null, false, null, null));
        $product = Product::where('external_id', '771')->sole();
        $this->assertNull($product->discount_price);
        $this->assertFalse($product->not_for_sale);
        $this->assertNull($product->variants()->value('discount_price'));
    }

    public function test_json_catalog_uses_discount_field_when_present(): void
    {
        $path = sys_get_temp_dir().'/katalog-'.Str::lower(Str::random(12)).'.json';
        File::put($path, json_encode(['categories' => [['id' => 'kadin', 'name' => 'Kadın', 'parent' => null]], 'products' => [
            ['id' => 'A', 'name' => 'İndirimli Ürün', 'category' => 'kadin', 'brand' => null, 'price' => '200.00', 'discount_price' => '150.00', 'stock' => 3],
            ['id' => 'B', 'name' => 'Normal Ürün', 'category' => 'kadin', 'brand' => null, 'price' => '100.00', 'stock' => 3],
        ]], JSON_UNESCAPED_UNICODE));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));
        Http::fake([]);
        $store = Store::create(['name' => 'Yerel', 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'json', 'catalog_url' => $path]);

        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();

        $this->assertSame('150.00', (string) Product::where('store_id', $store->id)->where('external_id', 'A')->value('discount_price'));
        $this->assertNull(Product::where('store_id', $store->id)->where('external_id', 'B')->value('discount_price'));
    }

    public function test_cards_carry_discount_and_not_for_sale(): void
    {
        $store = $this->store('tsoft');
        [$discounted, $variantDiscounted, $closed, $plain] = $this->products($store);

        $cards = $this->tools($store, fn (ChatTools $tools) => $tools->productCardsByIds([$discounted->id, $variantDiscounted->id, $closed->id, $plain->id]));

        $this->assertSame('699.00', (string) $cards[$discounted->id]['price']);
        $this->assertSame('499.00', (string) $cards[$discounted->id]['discount_price']);
        $this->assertSame(['8999.00', null], array_map(fn ($v) => $v['discount_price'] ?? null, $cards[$variantDiscounted->id]['variants']));
        $this->assertNull($cards[$closed->id]['price']);
        $this->assertTrue($cards[$closed->id]['not_for_sale']);
        $this->assertSame([null], array_column($cards[$closed->id]['variants'], 'price'));
        $this->assertArrayNotHasKey('discount_price', $cards[$plain->id]);
        $this->assertArrayNotHasKey('not_for_sale', $cards[$plain->id]);
    }

    public function test_adding_not_for_sale_product_from_chat_and_model_is_refused(): void
    {
        $store = $this->store('tsoft');
        [, , $closed] = $this->products($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->chat($store, 'bunu sepete ekle', $this->shown($store, [$closed]))->assertOk()
            ->assertJsonPath('reply', 'Bu ürün şu an satışta değil; sepete eklenemiyor.')
            ->assertJsonPath('actions', []);

        $action = $this->tools($store, fn (ChatTools $tools) => $tools->browserAction('add_to_cart', ['product_id' => $closed->id, 'quantity' => 1], [$closed->id]));
        $this->assertNull($action['action']);
        $this->assertSame('Bu ürün şu an satışta değil; sepete eklenemiyor.', $action['reply']);
    }

    public function test_price_questions_for_discounted_and_not_for_sale_products(): void
    {
        $store = $this->store('tsoft');
        [$discounted, , $closed] = $this->products($store);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->chat($store, 'Örnek Ürün 1 kaç para')->assertOk()
            ->assertJsonPath('reply', 'Örnek Ürün 1: 499 TL (liste fiyatı 699 TL).')
            ->assertJsonPath('products.0.id', $discounted->id);
        $this->chat($store, 'Örnek Ürün 8 ne kadar')->assertOk()
            ->assertJsonPath('reply', 'Bu ürün şu an satışta değil.')
            ->assertJsonPath('products.0.id', $closed->id);
    }

    public function test_price_filter_sorting_and_model_list_use_the_effective_price(): void
    {
        $store = $this->store('tsoft');
        [$discounted, $variantDiscounted, $closed, $plain] = $this->products($store);

        // 699 liste / 499 indirimli ürün 520 TL altında (normal 549 değil); satışa kapalı (999) hiçbir fiyat süzgecine girmez.
        $found = $this->tools($store, fn (ChatTools $tools) => $tools->execute('search_products', ['max_price' => 520]));
        $this->assertSame([$discounted->id], array_column($found['products'], 'id'));
        $found = $this->tools($store, fn (ChatTools $tools) => $tools->execute('search_products', ['min_price' => 1]));
        $this->assertNotContains($closed->id, array_column($found['products'], 'id'));

        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
        $conversation = $this->shown($store, [$plain, $discounted, $closed]);
        // 549 (normal) ile 499 (indirimli): en ucuzu indirimli olan; satışa kapalı sıralamaya girmez.
        $this->chat($store, 'bunların en ucuzu', $conversation)->assertOk()->assertJsonPath('products.0.id', $discounted->id);
        $this->chat($store, 'bunların en pahalısı', $this->shown($store, [$plain, $discounted, $closed]))->assertOk()->assertJsonPath('products.0.id', $plain->id);

        $system = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$system): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$system) {
                $system = $messages[0]['content'];

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam.']];
            });
        });
        $this->chat($store, 'bugün hava nasıl', $this->shown($store, [$discounted, $closed, $variantDiscounted]))->assertOk();
        preg_match('/Bu sohbette gösterilen ürünler \(JSON\): (\[.*\])/u', (string) $system, $match);
        $shown = array_column(json_decode($match[1], true), null, 'id');
        $this->assertSame('499.00', (string) $shown[$discounted->id]['price']);
        $this->assertArrayNotHasKey('price', $shown[$closed->id]);
    }

    // --- Yardımcılar ---

    private function page(string $id, string $main, ?string $ldPrice = null, ?string $strike = null): string
    {
        $offer = ['@type' => 'Offer', 'price' => $ldPrice] + ($strike !== null ? ['priceSpecification' => ['@type' => 'UnitPriceSpecification',
            'priceType' => 'https://schema.org/StrikethroughPrice', 'price' => $strike, 'priceCurrency' => 'TRY']] : []);
        $ld = $ldPrice !== null ? '<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => [['@type' => 'Product', 'offers' => $offer]]]).'</script>' : '';

        return '<html><body><h1 id="product-title">Ürün</h1>'.$main.'<input type="hidden" id="product-id" value="'.$id.'">'
            .'<div class="related"><span data-toggle="price-sell-vat">1,00</span><button data-toggle="add-to-cart">Sepete Ekle</button></div>'.$ld.'</body></html>';
    }

    private function variant(string $productId, string $variantId, string $price, string $notDiscounted, bool $selected = false, string $mop = '0'): string
    {
        return "<div \tdata-id=\"24\" data-subproduct-id=\"{$variantId}\" data-pid=\"{$productId}\"\n\tdata-target=\"{$productId}583\" data-price=\"{$price}\" data-stock=\"1\"\n"
            ."\tdata-mop=\"{$mop}\" data-vat=\"20\" data-not-discounted=\"{$notDiscounted}\"\n".($selected ? "\t\t\tselected\n" : '')."\tclass=\"flex\">Seçenek</div>";
    }

    /** @return array{Product, Product, Product, Product} indirimli (699 / 499), varyant indirimli (9999; 761 → 8999), satışa kapalı (999), normal (549) */
    private function products(Store $store): array
    {
        $category = Category::create(['store_id' => $store->id, 'name' => 'Gömlek', 'slug' => 'gomlek-'.Str::random(4), 'is_active' => true]);
        $make = fn (string $name, string $price, string $external, array $extra = []) => Product::create(['store_id' => $store->id, 'category_id' => $category->id,
            'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(3), 'price' => $price, 'stock' => 1, 'is_active' => true, 'external_id' => $external] + $extra);

        $discounted = $make('Örnek Ürün 1', '699.00', '771', ['discount_price' => '499.00']);
        $variantDiscounted = $make('Örnek Ürün 2 - Alt Ürün', '9999.00', '779');
        $variantDiscounted->variants()->create(['external_id' => '761', 'in_stock' => true, 'price' => '9999.00', 'discount_price' => '8999.00', 'options' => [['name' => 'Renk', 'value' => 'Mavi']]]);
        $variantDiscounted->variants()->create(['external_id' => '763', 'in_stock' => true, 'price' => '9999.00', 'options' => [['name' => 'Renk', 'value' => 'Beyaz']]]);
        $closed = $make('Örnek Ürün 8 - Tanıtım Ürünü', '999.00', '778', ['not_for_sale' => true]);
        $closed->variants()->create(['external_id' => '778-1', 'in_stock' => true, 'options' => [['name' => 'Beden', 'value' => 'M']]]);

        return [$discounted, $variantDiscounted, $closed, $make('Örnek Ürün 12', '549.00', '772')];
    }

    private function tools(Store $store, callable $callback): mixed
    {
        return app(StoreContext::class)->run($store, fn () => $callback(app(ChatTools::class)->forStore($store)));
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

    private function store(string $platform): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => $platform]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
