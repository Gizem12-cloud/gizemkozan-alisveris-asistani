<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Sprint Bölüm 1: aynı sohbette önceki filtreler ve gösterilen sonuçlar korunur. Çanta kartlarından sonra
// "bin lira altı olanlar" önceki kategoriye uygulanır (hafıza), "onlardan siyah olanı" ve "bunların en ucuzu"
// gösterilen kartlar üzerinde çalışır (renk varyantta da aranır). Model hiç çağrılmaz.
class WidgetFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_spoken_price_after_bag_cards_applies_to_the_previous_category(): void
    {
        [$store, $bags] = $this->bagStore();
        $this->forbidOllama();

        $id = $this->widgetPost($store, 'çanta bakıyorum')->assertOk()->assertJsonCount(3, 'products')->json('conversation_id');

        $response = $this->widgetPost($store, 'bin lira altı olanlar', $id)->assertOk();

        $this->assertSame([$bags['kanvas']->id], array_column($response->json('products'), 'id'));
        $this->assertStringContainsString('1000 TL altı', $response->json('reply'));
        $this->assertSame(1000.0, (float) ChatConversation::find($id)->context['max_price']);
    }

    public function test_color_follow_up_filters_shown_cards_including_variant_colors(): void
    {
        [$store, $bags] = $this->bagStore();
        $this->forbidOllama();
        $id = $this->widgetPost($store, 'çanta bakıyorum')->json('conversation_id');

        // Deri ve zincir çantanın rengi sadece varyantta (çok renkli ürün, products.color boş).
        $response = $this->widgetPost($store, 'onlardan siyah olanı', $id)->assertOk();

        $this->assertSame([$bags['deri']->id, $bags['zincir']->id], array_column($response->json('products'), 'id'));
        $this->assertStringContainsString('siyah', $response->json('reply'));
        // Hafıza: renk sonraki turlar için tutulur ve kartta hazır seçili gelir.
        $this->assertSame('Siyah', ChatConversation::find($id)->context['color']);
        $response->assertJsonPath('products.0.preselected', ['Renk' => 'Siyah']);
    }

    public function test_cheapest_and_most_expensive_of_shown_cards(): void
    {
        [$store, $bags] = $this->bagStore();
        $this->forbidOllama();
        $id = $this->widgetPost($store, 'çanta bakıyorum')->json('conversation_id');

        $cheapest = $this->widgetPost($store, 'bunların en ucuzu', $id)->assertOk();
        $this->assertSame([$bags['kanvas']->id], array_column($cheapest->json('products'), 'id'));
        $this->assertStringContainsString('en ucuzu', $cheapest->json('reply'));
        $this->assertStringContainsString('899,90 TL', $cheapest->json('reply'));

        // Son gösterilen artık tek kart; en pahalı da o.
        $this->widgetPost($store, 'çanta bakıyorum', $id);
        $this->widgetPost($store, 'en pahalısı hangisi', $id)
            ->assertOk()
            ->assertJsonPath('products.0.id', $bags['deri']->id);
    }

    public function test_full_conversation_keeps_price_then_color_then_cheapest(): void
    {
        [$store, $bags] = $this->bagStore();
        $this->forbidOllama();
        $id = $this->widgetPost($store, 'çanta bakıyorum')->json('conversation_id');

        $this->widgetPost($store, 'bin beş yüz liradan ucuz olanlar', $id)->assertOk();
        $siyah = $this->widgetPost($store, 'bunlardan siyah olanı', $id)->assertOk();
        // 1500 altındakiler: kanvas (899,90, krem) ve zincir (1299,90, siyah varyant).
        $this->assertSame([$bags['zincir']->id], array_column($siyah->json('products'), 'id'));

        $context = ChatConversation::find($id)->context;
        $this->assertSame(1500.0, (float) $context['max_price']);
        $this->assertSame('Siyah', $context['color']);
    }

    public function test_follow_up_without_matching_shown_card_falls_back_to_search(): void
    {
        [$store] = $this->bagStore();
        $this->forbidOllama();
        $id = $this->widgetPost($store, 'çanta bakıyorum')->json('conversation_id');

        // Lacivert katalogda bir renk (berenin rengi) ama gösterilen çantalarda yok: hafızadaki kategoriyle bugünkü
        // arama çalışır (ürün bulunamadı cevabı).
        $response = $this->widgetPost($store, 'onlardan lacivert olanı', $id)->assertOk();

        $response->assertJsonCount(0, 'products');
        $this->assertStringContainsString('bulamadım', $response->json('reply'));
    }

    public function test_color_only_in_variants_is_recognised_from_shown_cards(): void
    {
        [$store, $bags] = $this->bagStore();
        $this->forbidOllama();
        $id = $this->widgetPost($store, 'çanta bakıyorum')->json('conversation_id');

        // "Mor" hiçbir ürünün rengi değil (sadece zincir çantanın varyantı): kartlardan tanınır, hazır seçili gelir,
        // hafızaya yazılmaz.
        $response = $this->widgetPost($store, 'bunlardan moru var mı', $id)->assertOk();

        $this->assertSame([$bags['zincir']->id], array_column($response->json('products'), 'id'));
        $response->assertJsonPath('products.0.preselected', ['Renk' => 'Mor']);
        $this->assertNull(ChatConversation::find($id)->context['color']);
    }

    public function test_superlative_without_shown_cards_is_not_answered_from_cards(): void
    {
        [$store] = $this->bagStore();
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->once()->andReturn(['message' => ['role' => 'assistant', 'content' => 'Merhaba']]);
        });

        // İlk mesaj: gösterilmiş kart yok → bu dal karar vermez, akış bugünkü gibi modele gider.
        $this->widgetPost($store, 'en ucuzu hangisi')->assertOk()->assertJsonCount(0, 'products');
    }

    // Aksesuar > Çanta: deri (1899,90; Siyah/Kahverengi varyant, renk boş), kanvas (899,90; Krem),
    // zincir (1299,90; Mor ve Siyah varyant, renk boş). Aksesuar > Şapka: bere (Lacivert), hasır şapka (Siyah) —
    // renk sözlüğü products.color'dan: Lacivert, Siyah, Krem (Mor ve Kahverengi sadece varyantta).
    private function bagStore(): array
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        $aksesuar = Category::create(['store_id' => $store->id, 'name' => 'Aksesuar', 'slug' => 'aksesuar', 'is_active' => true]);
        $canta = Category::create(['store_id' => $store->id, 'name' => 'Çanta', 'slug' => 'canta', 'parent_id' => $aksesuar->id, 'is_active' => true]);
        $sapka = Category::create(['store_id' => $store->id, 'name' => 'Şapka', 'slug' => 'sapka', 'parent_id' => $aksesuar->id, 'is_active' => true]);
        $this->product($store, $sapka, '900', 'Yün Bere', 299.90, 'Lacivert');
        $this->product($store, $sapka, '904', 'Hasır Şapka', 349.90, 'Siyah');

        $deri = $this->product($store, $canta, '901', 'Deri Omuz Çantası', 1899.90, null);
        $this->variant($deri, '9011', 'Siyah');
        $this->variant($deri, '9012', 'Kahverengi');
        $kanvas = $this->product($store, $canta, '902', 'Kanvas Sırt Çantası', 899.90, 'Krem');
        $zincir = $this->product($store, $canta, '903', 'Zincir Askılı Çanta', 1299.90, null);
        $this->variant($zincir, '9031', 'Mor');
        $this->variant($zincir, '9032', 'Siyah');

        return [$store, ['deri' => $deri, 'kanvas' => $kanvas, 'zincir' => $zincir]];
    }

    private function product(Store $store, Category $category, string $externalId, string $name, float $price, ?string $color): Product
    {
        return Product::create([
            'store_id' => $store->id,
            'external_id' => $externalId,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => $name,
            'price' => $price,
            'stock' => 1,
            'brand' => 'Nehir',
            'color' => $color,
            'is_active' => true,
        ]);
    }

    private function variant(Product $product, string $externalId, string $color): void
    {
        $product->variants()->create([
            'external_id' => $externalId,
            'options' => [['name' => 'Renk', 'value' => $color]],
            'in_stock' => true,
            'price' => null,
        ]);
    }

    private function widgetPost(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'conversation_id' => $conversationId,
            'message' => $message,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }

    private function forbidOllama(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }
}
