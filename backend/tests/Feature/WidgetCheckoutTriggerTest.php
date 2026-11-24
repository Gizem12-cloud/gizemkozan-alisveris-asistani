<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Search\ProductNameQuery;
use App\Services\CheckoutIntent;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Sohbetten sipariş akışı, Tur B — tetik: müşteri siparişi tamamlamak istiyorsa kod tanır (model yok) ve widget'a
// start_checkout eylemi döner; sipariş hazırlığını widget yürütür. Belirli bir ürünü gösteren "satın al" cümleleri
// sepete ekleme olarak kalır (06 Tur 7). /api/chat değişmez. Hafıza (state) bu turda değişmez.
class WidgetCheckoutTriggerTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public static function checkoutPhrases(): array
    {
        return [
            'siparişi tamamla' => ['siparişi tamamla'],
            'alışverişi tamamlamak istiyorum' => ['alışverişi tamamlamak istiyorum'],
            'siparişimi tamamlar mısın' => ['siparişimi tamamlar mısın'],
            'ödemeye geç' => ['ödemeye geç'],
            'ödeme yapmak istiyorum' => ['ödeme yapmak istiyorum'],
            'sepeti onayla' => ['sepeti onayla'],
            'satın almak istiyorum' => ['satın almak istiyorum'],
            'Satın alayım' => ['Satın alayım'],
        ];
    }

    #[DataProvider('checkoutPhrases')]
    public function test_checkout_phrase_starts_checkout_in_the_widget(string $message): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Lina Saten Gömlek');
        $this->forbidOllama();

        $response = $this->widgetPost($store, $message)
            ->assertOk()
            ->assertJsonPath('actions', [['type' => 'start_checkout']])
            ->assertJsonPath('reply', CheckoutIntent::REPLY)
            ->assertJsonPath('products', []);

        // Hafıza değişmez: istek ürün aramasının sinyali değil.
        $this->assertNull(ChatConversation::find($response->json('conversation_id'))->context);
    }

    public static function notCheckoutPhrases(): array
    {
        return [
            'ödeme yöntemi sorusu' => ['kapıda ödeme yapabilir miyim'],
            'durum sorusu' => ['siparişim tamamlandı mı'],
            'olumsuz' => ['satın almak istemiyorum'],
            'tavsiye' => ['sence satın alsam mı'],
            // İnceleme raporundaki yanlış tetiklenen cümleler (tam hâlleri, 2026-11-22).
            'rapor: ödeme yaptım ama sipariş gelmedi' => ['ödeme yaptım ama sipariş gelmedi'],
            'rapor: ödeme adımında hata alıyorum' => ['ödeme adımında hata alıyorum'],
            'rapor: sepeti onaylamadan önce kargo ücreti ne kadar' => ['sepeti onaylamadan önce kargo ücreti ne kadar'],
            'rapor: ödeme yapmadan önce iade şartlarını öğrenmek istiyorum' => ['ödeme yapmadan önce iade şartlarını öğrenmek istiyorum'],
            // İnceleme (2026-10-21): aynı kategorilerden ek cümleler.
            'geçmiş zaman (ödeme yaptım)' => ['ödeme yaptım ama sipariş görünmüyor'],
            'geçmiş zaman (-dım)' => ['siparişi tamamladım'],
            '-madan + öğrenmek' => ['ödeme yapmadan önce kargo ücretini öğrenmek istiyorum'],
            'yapamama (-amadım)' => ['ödemeye geçemedim'],
            'şikâyet (hata alıyorum)' => ['ödeme yaparken hata alıyorum'],
            'soru (ne kadar) + -meden' => ['kargo ne kadar, ödemeye geçmeden bilmek istiyorum'],
            'geçmiş satın alma' => ['satın aldım ama gelmedi'],
        ];
    }

    #[DataProvider('notCheckoutPhrases')]
    public function test_questions_and_negations_do_not_start_checkout(string $message): void
    {
        $store = $this->createStore();
        $this->mockHarmlessOllama();

        $actions = $this->widgetPost($store, $message)->assertOk()->json('actions');

        $this->assertNotContains(['type' => 'start_checkout'], $actions);
    }

    public function test_buying_a_pointed_shown_product_stays_add_to_cart(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu satın almak istiyorum', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $mont->id);
    }

    // İnceleme raporundaki cümle: "bunu sepete ekle ve ödemeye geç" — önce ekleme, sonra sipariş kartı (sıra önemli).
    public function test_add_to_cart_and_checkout_runs_add_first_then_checkout(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle ve ödemeye geç', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [
                ['type' => 'cart_add', 'product_id' => $mont->id, 'variant_id' => null, 'quantity' => 1],
                ['type' => 'start_checkout'],
            ]);
    }

    public function test_add_to_cart_and_checkout_without_a_target_does_not_start_checkout(): void
    {
        $store = $this->createStore();
        $this->forbidOllama();

        $actions = $this->widgetPost($store, 'sepete ekle ve ödemeye geç')->assertOk()->json('actions');

        $this->assertNotContains(['type' => 'start_checkout'], $actions);
    }

    public function test_buying_on_a_product_page_stays_add_to_cart(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->forbidOllama();

        $this->widgetPost($store, 'satın almak istiyorum', null, [
            'page_type' => 'product',
            'product' => ['id' => '780', 'name' => 'Kaban Mont', 'price' => 799],
        ])
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $mont->id);
    }

    public function test_buying_a_named_product_stays_add_to_cart(): void
    {
        $store = $this->createStore();
        $urun7 = $this->createProduct($store, $this->category($store, 'Gömlek'), '777', 'Örnek Ürün 7');
        $this->forbidOllama();

        $this->widgetPost($store, 'ürün 7 yi satın almak istiyorum')
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $urun7->id);
    }

    public function test_buying_with_a_category_search_is_not_checkout(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->mockHarmlessOllama();

        $actions = $this->widgetPost($store, 'mont satın almak istiyorum')->assertOk()->json('actions');

        $this->assertNotContains(['type' => 'start_checkout'], $actions);
    }

    public function test_order_request_without_product_stays_in_add_to_cart_branch(): void
    {
        // Geliştirme setinde "sipariş vermek istiyorum" sepete ekleme isteği olarak bekleniyor (06 Tur 7).
        $store = $this->createStore();
        $this->forbidOllama();

        $actions = $this->widgetPost($store, 'sipariş vermek istiyorum')->assertOk()->json('actions');

        $this->assertNotContains(['type' => 'start_checkout'], $actions);
    }

    public function test_site_chat_is_unchanged(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->mockHarmlessOllama();

        $this->postJson('/api/chat', ['message' => 'siparişi tamamla'])
            ->assertOk()
            ->assertJsonMissingPath('actions');
    }

    public function test_satin_before_buy_verb_is_not_a_product_name_part(): void
    {
        // "satın" katalogdaki "Saten"e uyuyordu (2026-10-21); fiil öbeğinde ad parçası değil.
        $this->assertNotContains('satin', ProductNameQuery::fromMessage('bunu satın almak istiyorum')->tokens());
        $this->assertNotContains('satin', ProductNameQuery::fromMessage('Satın alayım')->tokens());
        // Tek başına (ör. İngilizce kumaş adı) ad parçası olarak kalır.
        $this->assertContains('satin', ProductNameQuery::fromMessage('satin bluz')->tokens());
    }

    private function widgetPost(Store $store, string $message, ?int $conversationId = null, ?array $context = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'conversation_id' => $conversationId,
            'message' => $message,
            'context' => $context,
        ], fn ($value) => $value !== null), ['Origin' => $store->origins()->value('origin')]);
    }

    private function createStore(): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }

    private function category(Store $store, string $name): Category
    {
        return Category::create(['store_id' => $store->id, 'name' => $name, 'slug' => Str::slug($name), 'is_active' => true]);
    }

    private function createProduct(Store $store, Category $category, string $externalId, string $name): Product
    {
        return Product::create([
            'store_id' => $store->id,
            'external_id' => $externalId,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => $name,
            'price' => 799,
            'stock' => 1,
            'brand' => 'T-Soft',
            'is_active' => true,
        ]);
    }

    private function shown(Store $store, array $products): int
    {
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'ürün göster']);
        $conversation->messages()->create([
            'role' => 'assistant',
            'content' => 'Kriterlerine uygun stoktaki ürünleri buldum.',
            'product_ids' => array_map(fn (Product $product) => $product->id, $products),
        ]);

        return $conversation->id;
    }

    private function forbidOllama(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    private function mockHarmlessOllama(): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
            ]);
        });
    }
}
