<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use Mockery\MockInterface;
use Tests\TestCase;

// Mimari revizyon 1 (2026-11-24): mağazaya ait bütün modeller tek merkezden (StoreContext + StoreScope) süzülür.
// Mağaza bağlamında store_id NULL (sitenin) satırları ve başka mağazanın satırları görünmez; site bağlamında sadece
// NULL satırlar; bağlam yokken (bakım) filtre yok. Yazımda store_id üst kayıttan / bağlamdan dolar, başka mağazaya
// yazılamaz. Widget istekleri ResolveWidgetStore'un bağlamında çalışır ve bağlam istekten sonra geri alınır.
class StoreContextIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN_A = 'https://magaza-a.test';

    private const ORIGIN_B = 'https://magaza-b.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    /** @var list<class-string<Model>> */
    private const STORE_MODELS = [
        Category::class, Product::class, ProductVariant::class, ChatConversation::class, ChatMessage::class,
        WidgetEvent::class, VisitorProfile::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_store_context_shows_only_that_stores_rows_for_every_store_model(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $this->seedRows($a);
        $this->seedRows($b);
        $this->seedSiteRows();

        app(StoreContext::class)->run($a, function () use ($a): void {
            foreach (self::STORE_MODELS as $model) {
                $this->assertSame([$a->id], $model::query()->pluck('store_id')->unique()->values()->all(), $model);
            }
        });
    }

    public function test_rows_without_store_are_never_visible_in_store_context(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->seedSiteRows();

        app(StoreContext::class)->run($a, function (): void {
            foreach ([Category::class, Product::class, ProductVariant::class, ChatConversation::class, ChatMessage::class] as $model) {
                $this->assertSame(0, $model::query()->count(), $model);
                $this->assertSame(0, $model::query()->whereNull('store_id')->count(), $model);
            }
        });
    }

    public function test_find_by_id_of_another_stores_row_returns_null(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $rowsB = $this->seedRows($b);

        app(StoreContext::class)->run($a, function () use ($rowsB): void {
            foreach ($rowsB as $row) {
                $this->assertNull($row::query()->find($row->getKey()), $row::class);
            }
            // İlişki üzerinden de: B'nin ürününün varyantları A bağlamında görünmez.
            $this->assertCount(0, Product::acrossStores()->find($rowsB[Product::class]->id)->variants);
        });
    }

    public function test_site_context_shows_only_rows_without_store(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->seedRows($a);
        $site = $this->seedSiteRows();

        app(StoreContext::class)->runAsSite(function () use ($site): void {
            foreach ($site as $model => $row) {
                $this->assertSame([$row->getKey()], $model::query()->pluck('id')->all(), $model);
            }
        });
    }

    public function test_no_context_is_unfiltered_and_across_stores_ignores_context(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $this->seedRows($a);
        $this->seedRows($b);
        $this->seedSiteRows();

        $this->assertTrue(app(StoreContext::class)->isNone());
        $this->assertSame(3, Product::query()->count());
        app(StoreContext::class)->run($a, fn () => $this->assertSame(3, Product::acrossStores()->count()));
    }

    public function test_creating_in_store_context_fills_store_id_and_rejects_other_stores(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];

        $category = app(StoreContext::class)->run($a, fn () => Category::create(['name' => 'Gömlek', 'slug' => 'gomlek']));
        $this->assertSame($a->id, $category->store_id);

        $this->expectException(LogicException::class);
        app(StoreContext::class)->run($a, fn () => Category::create(['store_id' => $b->id, 'name' => 'Kazak', 'slug' => 'kazak']));
    }

    public function test_site_context_cannot_write_store_rows(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);

        $this->expectException(LogicException::class);
        app(StoreContext::class)->runAsSite(fn () => Category::create(['store_id' => $a->id, 'name' => 'Gömlek', 'slug' => 'gomlek']));
    }

    public function test_variant_and_message_take_store_from_their_parent(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $product = $this->createProduct($a, 'Mavi Gömlek');
        $conversation = ChatConversation::create(['store_id' => $a->id, 'visitor_id' => self::VISITOR]);

        $variant = ProductVariant::create(['product_id' => $product->id, 'external_id' => 'v1', 'options' => [], 'in_stock' => true]);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'merhaba']);

        $this->assertSame($a->id, $variant->store_id);
        $this->assertSame($a->id, $message->store_id);

        // Site ürününün varyantı ve site sohbetinin mesajı site satırı kalır.
        $siteProduct = $this->createProduct(null, 'Site Gömleği');
        $siteVariant = ProductVariant::create(['product_id' => $siteProduct->id, 'external_id' => 'v2', 'options' => [], 'in_stock' => true]);
        $this->assertNull($siteVariant->store_id);
    }

    public function test_widget_request_runs_in_requesting_stores_context_and_restores_it(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $seen = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$seen): void {
            $mock->shouldReceive('chat')->andReturnUsing(function () use (&$seen) {
                $seen = app(StoreContext::class)->id();

                return ['message' => ['role' => 'assistant', 'content' => 'Merhaba']];
            });
        });

        $this->postJson('/api/widget/chat', ['store_key' => $a->public_key, 'visitor_id' => self::VISITOR, 'message' => 'merhaba'],
            ['Origin' => self::ORIGIN_A])->assertOk();

        $this->assertSame($a->id, $seen);
        $this->assertTrue(app(StoreContext::class)->isNone());
        // Sohbet ve mesajlar istekteki mağazaya yazıldı.
        $this->assertSame([$a->id], ChatMessage::query()->pluck('store_id')->unique()->values()->all());
    }

    public function test_widget_chat_never_shows_site_products_with_the_same_name(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $siteCategory = Category::create(['name' => 'Kulaklık', 'slug' => 'kulaklik', 'is_active' => true]);
        Product::create(['category_id' => $siteCategory->id, 'name' => 'Sony Kulaklık', 'slug' => 'sony', 'price' => 100, 'stock' => 5, 'is_active' => true]);
        $categoryA = Category::create(['store_id' => $a->id, 'name' => 'Kulaklık', 'slug' => 'kulaklik', 'is_active' => true]);
        $productA = Product::create(['store_id' => $a->id, 'category_id' => $categoryA->id, 'name' => 'JBL Kulaklık', 'slug' => 'jbl', 'price' => 100, 'stock' => 1, 'is_active' => true]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->postJson('/api/widget/chat', ['store_key' => $a->public_key, 'visitor_id' => self::VISITOR, 'message' => 'kulaklık arıyorum'],
            ['Origin' => self::ORIGIN_A]);

        $response->assertOk();
        $this->assertSame([$productA->id], array_column($response->json('products'), 'id'));
    }

    public function test_widget_history_of_another_store_is_not_visible_with_same_visitor_id(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $conversationB = ChatConversation::create(['store_id' => $b->id, 'visitor_id' => self::VISITOR]);
        $conversationB->messages()->create(['role' => 'user', 'content' => 'B mağazasındaki mesaj']);

        $this->postJson('/api/widget/history', ['store_key' => $a->public_key, 'visitor_id' => self::VISITOR], ['Origin' => self::ORIGIN_A])
            ->assertOk()
            ->assertJsonCount(0, 'conversations');
        $this->postJson("/api/widget/history/{$conversationB->id}", ['store_key' => $a->public_key, 'visitor_id' => self::VISITOR],
            ['Origin' => self::ORIGIN_A])->assertNotFound();
    }

    public function test_site_endpoints_run_in_site_context(): void
    {
        $a = $this->createStore('A', self::ORIGIN_A);
        $this->createProduct($a, 'Mağaza Gömleği');
        $site = $this->createProduct(null, 'Site Gömleği');

        $ids = collect($this->getJson('/api/products')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$site->id], $ids);
        $this->assertTrue(app(StoreContext::class)->isNone());
    }

    public function test_catalog_sync_command_writes_only_into_the_given_store(): void
    {
        [$a, $b] = [$this->createStore('A', self::ORIGIN_A), $this->createStore('B', self::ORIGIN_B)];
        $a->update(['platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $this->createProduct($b, 'B Gömleği');

        $this->artisan('catalog:sync', ['store' => $a->id])->assertSuccessful();

        $this->assertSame(1, Product::query()->where('store_id', $b->id)->count());
        $this->assertGreaterThan(0, ProductVariant::query()->where('store_id', $a->id)->count());
        $this->assertSame(0, ProductVariant::query()->whereNull('store_id')->count());
        $this->assertTrue(app(StoreContext::class)->isNone());
    }

    /** @return array<class-string<Model>, Model> */
    private function seedRows(Store $store): array
    {
        $product = $this->createProduct($store, 'Ürün '.$store->name);
        $variant = ProductVariant::create(['product_id' => $product->id, 'external_id' => 'v-'.$store->id, 'options' => [], 'in_stock' => true]);
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'merhaba']);
        $event = WidgetEvent::create([
            'store_id' => $store->id, 'visitor_id' => self::VISITOR, 'session_key' => (string) Str::uuid(), 'type' => 'page_view',
            'occurred_at' => now(),
        ]);
        $profile = VisitorProfile::create([
            'store_id' => $store->id, 'profile_key' => 'visitor:'.self::VISITOR, 'visitor_id' => self::VISITOR, 'summary' => [],
        ]);

        return [
            Category::class => $product->category, Product::class => $product, ProductVariant::class => $variant,
            ChatConversation::class => $conversation, ChatMessage::class => $message, WidgetEvent::class => $event,
            VisitorProfile::class => $profile,
        ];
    }

    /** @return array<class-string<Model>, Model> */
    private function seedSiteRows(): array
    {
        $product = $this->createProduct(null, 'Site ürünü');
        $variant = ProductVariant::create(['product_id' => $product->id, 'external_id' => 'v-site', 'options' => [], 'in_stock' => true]);
        $user = User::create(['name' => 'Site Kullanıcısı', 'email' => Str::random(8).'@site.test', 'password' => 'gizli-parola']);
        $conversation = ChatConversation::create(['user_id' => $user->id]);
        $message = $conversation->messages()->create(['role' => 'user', 'content' => 'site mesajı']);

        return [
            Category::class => $product->category, Product::class => $product, ProductVariant::class => $variant,
            ChatConversation::class => $conversation, ChatMessage::class => $message,
        ];
    }

    private function createProduct(?Store $store, string $name): Product
    {
        $slug = Str::slug($name).'-'.Str::random(4);
        $category = Category::create(['store_id' => $store?->id, 'name' => 'Kategori '.$name, 'slug' => $slug, 'is_active' => true]);

        return Product::create([
            'store_id' => $store?->id, 'category_id' => $category->id, 'name' => $name, 'slug' => $slug, 'price' => 100, 'stock' => 3,
            'is_active' => true, 'external_id' => $store !== null ? 'p-'.$slug : null,
        ]);
    }

    private function createStore(string $name, string $origin): Store
    {
        $store = Store::create(['name' => 'Mağaza '.$name, 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }
}
