<?php

namespace Tests\Feature;

use App\Chat\ProductTalk;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\CheckoutIntent;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Mimari revizyon 7 (2026-11-24): STATE.md → "Açık sorunlar — demo kontrolü 24 Kasım" içinden backend'de çözülenler.
// A1 / A3 (odak sırası, kesin olmayan odakta onay): WidgetAddToCartIntentTest. Burada A2, A5, A6, A7, B6.
class DemoIssuesTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    // A2: ekli ad ("pantolonun") + başka bir ürünün adında da geçen renk ("Örnek Ürün 6 (Siyah)") ad aramasını tıkamaz.
    public function test_suffixed_product_name_with_color_word_finds_the_product_and_adds_variant(): void
    {
        $store = $this->createStore();
        $pants = $this->product($store, 'Rota Erkek Kumaş Klasik Pantolon', [['Renk' => 'Siyah', 'Beden' => 'M'], ['Renk' => 'Siyah', 'Beden' => 'L']]);
        $this->product($store, 'Örnek Ürün 6 – İlişkili Ürün (Siyah)', [['Renk' => 'Siyah', 'Beden' => 'M']]);

        $this->chat($store, 'erkek kumaş klasik pantolonun siyah rengini medium bedenine ekle')
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $pants->id)
            ->assertJsonPath('actions.0.variant_id', $pants->external_id.'-0');
    }

    // A5: varyant değeri adda zaten geçiyorsa tekrar yazılmaz.
    public function test_variant_value_already_in_the_name_is_not_repeated(): void
    {
        $this->assertSame('M', ProductTalk::variantLabel('Örnek Ürün 6 – İlişkili Ürün (Siyah)', [['name' => 'Renk', 'value' => 'Siyah'], ['name' => 'Beden', 'value' => 'M']]));
        $this->assertSame('Siyah, M', ProductTalk::variantLabel('Kaban Mont', [['name' => 'Renk', 'value' => 'Siyah'], ['name' => 'Beden', 'value' => 'M']]));

        $store = $this->createStore();
        $product = $this->product($store, 'Örnek Ürün 6 – İlişkili Ürün (Siyah)', [['Renk' => 'Siyah', 'Beden' => 'M']]);
        $conversation = $this->shown($store, [$product]);

        $this->chat($store, 'M beden sepete ekle', $conversation)
            ->assertJsonPath('reply', 'Örnek Ürün 6 – İlişkili Ürün (Siyah) (M) ×1 sepetine ekleniyor.');
    }

    // A6: bulunamayan addaki beden ("medium") bir sonraki denemeye taşınır — beden tekrar sorulmaz.
    public function test_option_from_a_failed_attempt_is_carried_to_the_next(): void
    {
        $store = $this->createStore();
        $coat = $this->product($store, 'Kaban Mont', [['Renk' => 'Siyah', 'Beden' => 'M'], ['Renk' => 'Siyah', 'Beden' => 'L']]);

        $first = $this->chat($store, 'olmayan ürünadı medium ekle');
        $first->assertJsonPath('reply', 'Hangi ürünü eklemek istersin? Ürünün adını yazarsan bulup gösteririm.');

        $this->chat($store, 'kaban mont ekle', $first->json('conversation_id'))
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.variant_id', $coat->external_id.'-0');
    }

    // A7: komutlarda 1-2 harflik yazım hatası.
    public function test_checkout_command_with_typos_starts_checkout(): void
    {
        $this->assertSame('tamamla', CheckoutIntent::corrected('tmamala'));
        $this->assertSame('tamamla', CheckoutIntent::corrected('tamamal'));
        $this->assertSame('siparisi', CheckoutIntent::corrected('siaprisi'));
        $this->assertSame('tamam', CheckoutIntent::corrected('tamam')); // "tamam" komut değil
        $this->assertSame('pantolon', CheckoutIntent::corrected('pantolon'));

        $store = $this->createStore();
        $this->chat($store, 'siparişi tmamala')
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'start_checkout')
            ->assertJsonPath('reply', CheckoutIntent::REPLY);
    }

    public function test_yes_no_answers_tolerate_small_typos(): void
    {
        $this->assertTrue(ProductTalk::yesNo('evet'));
        $this->assertTrue(ProductTalk::yesNo('evt'));
        $this->assertTrue(ProductTalk::yesNo('Evet, ekle'));
        $this->assertFalse(ProductTalk::yesNo('hayır'));
        $this->assertFalse(ProductTalk::yesNo('vazgeçtim'));
        $this->assertNull(ProductTalk::yesNo('kırmızı olanı göster bana lütfen hemen'));
    }

    // B6: widget.js önbellekte kalabilir ama her kullanımda sunucuya sorulur (ETag); değişmediyse 304.
    public function test_widget_script_is_revalidated_with_etag(): void
    {
        $path = storage_path('framework/testing/widget-'.Str::random(6).'.js');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'console.log("v1");');
        config(['services.widget.script_path' => $path]);

        try {
            $first = $this->get('/api/widget/widget.js')->assertOk();
            $this->assertStringContainsString('no-cache', $first->headers->get('Cache-Control'));
            $etag = $first->headers->get('ETag');
            $this->assertNotEmpty($etag);

            $this->get('/api/widget/widget.js', ['If-None-Match' => $etag])->assertStatus(304);

            File::put($path, 'console.log("v2");');
            $this->get('/api/widget/widget.js', ['If-None-Match' => $etag])->assertOk()->assertSee('v2', false);
        } finally {
            File::delete($path);
        }
    }

    private function chat(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter(['store_key' => $store->public_key, 'visitor_id' => self::VISITOR,
            'message' => $message, 'conversation_id' => $conversationId]), ['Origin' => self::ORIGIN]);
    }

    private function shown(Store $store, array $products): int
    {
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'ürün göster']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => array_map(fn (Product $p) => $p->id, $products)]);

        return $conversation->id;
    }

    /** @param list<array<string, string>> $variants */
    private function product(Store $store, string $name, array $variants): Product
    {
        $category = Category::firstOrCreate(['store_id' => $store->id, 'slug' => 'giyim'], ['name' => 'Giyim', 'is_active' => true]);
        $product = Product::create(['store_id' => $store->id, 'category_id' => $category->id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(3),
            'price' => 999, 'stock' => 1, 'is_active' => true, 'external_id' => (string) random_int(1000, 9999)]);
        foreach ($variants as $index => $options) {
            $product->variants()->create(['external_id' => $product->external_id.'-'.$index, 'in_stock' => true,
                'options' => array_map(fn ($key, $value) => ['name' => $key, 'value' => $value], array_keys($options), $options)]);
        }

        return $product;
    }

    private function createStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
