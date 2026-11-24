<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\ChatTools;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Yazılı / sesli komutla ürün işlemleri (Gizem'in demo konuşması, 2026-11-23 gece): odak ürün, seçenek / stok sorusu,
// metinden seçenekle sepete ekleme, eksik seçenek sorusu (buton seçenekleriyle), "Hangisini ekleyeyim?" ve cevabı.
// Model hiç çağrılmaz.
class WidgetProductTalkTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    private Store $store;

    private Product $klasik;

    private Product $jogger;

    private Product $chino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::create([
            'name' => 'Mağaza A', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true, 'platform' => 'tsoft',
        ]);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
        $category = Category::create(['store_id' => $this->store->id, 'name' => 'Pantolon', 'slug' => 'pantolon', 'is_active' => true]);

        // Demo mağazadaki gibi: Siyah / Gri / Lacivert × S-XL; Siyah S stokta yok.
        $this->klasik = $this->product($category, 'RT-0011', 'Rota Erkek Kumaş Klasik Pantolon', 1099.90);
        foreach (['Siyah', 'Gri', 'Lacivert'] as $color) {
            foreach (['S', 'M', 'L', 'XL'] as $size) {
                $this->variant($this->klasik, "RT-0011-{$color}-{$size}", ['Renk' => $color, 'Beden' => $size], ! ($color === 'Siyah' && $size === 'S'));
            }
        }
        $this->jogger = $this->product($category, 'RT-0012', 'Rota Erkek Jogger Pantolon', 749.90);
        foreach (['Gri', 'Siyah'] as $color) {
            foreach (['M', 'L'] as $size) {
                $this->variant($this->jogger, "RT-0012-{$color}-{$size}", ['Renk' => $color, 'Beden' => $size]);
            }
        }
        $this->chino = $this->product($category, 'RT-0010', 'Rota Erkek Chino Pantolon', 899.90);
        $this->variant($this->chino, 'RT-0010-BEJ-M', ['Renk' => 'Bej', 'Beden' => 'M']);
        $this->variant($this->chino, 'RT-0010-BEJ-L', ['Renk' => 'Bej', 'Beden' => 'L']);

        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    // --- Seçenek / stok sorusu (madde 1) ---

    public function test_color_missing_from_the_focused_product_lists_available_colors(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('pembe rengi yok mu', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Bu üründe pembe yok; mevcut renkler: Siyah, Gri, Lacivert.')
            ->assertJsonPath('products.0.id', $this->klasik->id)
            ->assertJsonPath('actions', []);
    }

    public function test_size_question_answers_from_stock(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('M bedeni var mı', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Evet, M stokta. Stoktaki renkler: Siyah, Gri, Lacivert. İstersen "sepete ekle" de, ekleyeyim.')
            ->assertJsonPath('products.0.preselected', ['Beden' => 'M']);

        // Siyah S stokta yok: söylenir, Siyah için stoktaki bedenler önerilir.
        $this->say('siyah S kaldı mı', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Siyah / S şu an stokta yok; Siyah için stoktaki bedenler: M, L, XL.');
    }

    public function test_question_about_shown_cards_lists_the_ones_that_have_it(): void
    {
        $conversation = $this->shown([$this->chino, $this->klasik, $this->jogger]);

        $response = $this->say('siyahı var mı', $conversation)->assertOk();
        $this->assertSame([$this->klasik->id, $this->jogger->id], array_column($response->json('products'), 'id'));
        $this->assertSame(['Renk' => 'Siyah'], $response->json('products.0.preselected'));
    }

    // --- Metinden sepete ekleme (madde 2-3) ---

    public function test_spoken_color_and_size_add_the_focused_product_directly(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $response = $this->say('lacivert renk small beden ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $this->klasik->id, 'variant_id' => 'RT-0011-Lacivert-S', 'quantity' => 1,
            ]]);
        $this->assertSame('Rota Erkek Kumaş Klasik Pantolon (Lacivert, S) ×1 sepetine ekleniyor.', $response->json('reply'));
        // Yeni arama yapılmadı: ürün aynı.
        $this->assertSame([$this->klasik->id], array_column($response->json('products'), 'id'));
    }

    public function test_quantity_and_large_alias(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('2 tane gri large sepete at', $conversation)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.variant_id', 'RT-0011-Gri-L')
            ->assertJsonPath('actions.0.quantity', 2);
    }

    public function test_missing_option_is_asked_with_buttons_and_answer_completes_the_add(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('medium bedenini sepete ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Rota Erkek Kumaş Klasik Pantolon: M seçili. Hangi renk: Siyah, Gri, Lacivert?')
            ->assertJsonPath('products.0.preselected', ['Beden' => 'M'])
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('question.options', [['label' => 'Siyah'], ['label' => 'Gri'], ['label' => 'Lacivert']]);

        // Butona basmak ya da yazmak / söylemek aynı.
        $this->say('Siyah', $conversation)
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $this->klasik->id, 'variant_id' => 'RT-0011-Siyah-M', 'quantity' => 1,
            ]]);
    }

    public function test_plain_add_asks_the_first_option(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('sepete ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Rota Erkek Kumaş Klasik Pantolon için hangi renk: Siyah, Gri, Lacivert?')
            ->assertJsonPath('actions.0.type', 'add_to_cart');
    }

    public function test_out_of_stock_combination_offers_in_stock_alternatives(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('siyah small ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Siyah / S şu an stokta yok; Siyah için stoktaki bedenler: M, L, XL.')
            ->assertJsonPath('products.0.preselected', ['Renk' => 'Siyah'])
            ->assertJsonPath('question.options', [['label' => 'M'], ['label' => 'L'], ['label' => 'XL']]);

        $this->say('L olsun', $conversation)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.variant_id', 'RT-0011-Siyah-L');
    }

    public function test_color_missing_from_the_product_in_an_add_command(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('pembe M ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Bu üründe pembe yok; mevcut renkler: Siyah, Gri, Lacivert. Hangisini istersin?')
            ->assertJsonPath('products.0.preselected', ['Beden' => 'M']);
    }

    // --- Odak (madde 2) ---

    public function test_several_cards_ask_which_one_and_ordinal_answer_continues(): void
    {
        $conversation = $this->shown([$this->chino, $this->klasik]);

        $this->say('M beden sepete ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Hangisini ekleyeyim? 1) Rota Erkek Chino Pantolon 2) Rota Erkek Kumaş Klasik Pantolon')
            ->assertJsonPath('question.options', [['label' => 'Rota Erkek Chino Pantolon'], ['label' => 'Rota Erkek Kumaş Klasik Pantolon']])
            ->assertJsonPath('actions', []);

        // "ikincisi": önceki mesajdaki M ile Kumaş Klasik; renk sorulur.
        $this->say('ikincisi', $conversation)
            ->assertOk()
            ->assertJsonPath('products.0.id', $this->klasik->id)
            ->assertJsonPath('products.0.preselected', ['Beden' => 'M']);
    }

    public function test_button_label_and_plain_number_pick_the_product(): void
    {
        $conversation = $this->shown([$this->chino, $this->klasik]);
        $this->say('sepete ekle', $conversation)->assertOk();

        // Chino'nun tek rengi var (Bej): sadece beden sorulur.
        $this->say('Rota Erkek Chino Pantolon', $conversation)
            ->assertOk()
            ->assertJsonPath('reply', 'Rota Erkek Chino Pantolon: Bej seçili. Hangi beden: M, L?');

        $other = $this->shown([$this->chino, $this->klasik]);
        $this->say('sepete ekle', $other)->assertOk();
        $this->say('2', $other)->assertOk()->assertJsonPath('products.0.id', $this->klasik->id);
    }

    public function test_ordinal_refers_to_the_last_list_even_after_a_single_answer(): void
    {
        $conversation = $this->shown([$this->chino, $this->klasik, $this->jogger]);
        $this->assistantShows($conversation, [$this->klasik]);

        $this->say('en ucuzunu gri L ekle', $conversation)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $this->jogger->id)
            ->assertJsonPath('actions.0.variant_id', 'RT-0012-Gri-L');
    }

    public function test_card_selected_in_the_widget_is_the_focus_and_its_choices_are_kept(): void
    {
        $conversation = $this->shown([$this->chino, $this->klasik]);

        // Müşteri Kumaş Klasik'in kartında Gri'yi seçti, sonra "M ekle" dedi.
        $this->say('M ekle', $conversation, ['focus' => ['product_id' => $this->klasik->id, 'options' => ['Renk' => 'Gri']]])
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.variant_id', 'RT-0011-Gri-M');
    }

    public function test_focus_outside_this_conversation_is_ignored(): void
    {
        $conversation = $this->shown([$this->chino, $this->jogger]);

        $this->say('M ekle', $conversation, ['focus' => ['product_id' => $this->klasik->id]])
            ->assertOk()
            ->assertJsonPath('actions', []);
        $this->assertStringContainsString('Hangisini', $this->lastReply($conversation));
    }

    public function test_product_page_missing_from_catalog_falls_back_to_the_chat_focus(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('pembe rengi yok mu', $conversation, ['page_type' => 'product', 'product' => ['id' => 'YOK-1', 'name' => 'Başka ürün']])
            ->assertOk()
            ->assertJsonPath('reply', 'Bu üründe pembe yok; mevcut renkler: Siyah, Gri, Lacivert.');
    }

    public function test_unrelated_message_drops_the_pending_question(): void
    {
        $conversation = $this->shown([$this->klasik]);
        $this->say('sepete ekle', $conversation)->assertOk();

        $this->say('sepetimde ne var', $conversation)->assertOk()->assertJsonPath('actions', [['type' => 'get_cart']]);
        $this->assertArrayNotHasKey('pending_choice', ChatConversation::find($conversation)->context ?? []);
    }

    public function test_unknown_focus_context_key_is_rejected(): void
    {
        $conversation = $this->shown([$this->klasik]);

        $this->say('M ekle', $conversation, ['focus' => ['product_id' => $this->klasik->id, 'email' => 'a@b.c']])->assertStatus(422);
    }

    // --- Niyet (madde 2: "ekle" tek başına) ---

    public function test_add_verb_alone_is_an_add_request_but_not_passive_or_favorites(): void
    {
        $tools = app(ChatTools::class);

        $this->assertTrue($tools->addToCartIntent('siyah renk small beden ekle')['explicit']);
        $this->assertTrue($tools->addToCartIntent('M bedeni ekler misin')['explicit']);
        $this->assertNull($tools->addToCartIntent('en son eklenen ürünler'));
        $this->assertNull($tools->addToCartIntent('ekledim ama görünmüyor'));
        $this->assertNull($tools->addToCartIntent('bunu favorilere ekle'));
        $this->assertNull($tools->addToCartIntent('bunu ekleme'));
    }

    // --- Yardımcılar ---

    private function product(Category $category, string $externalId, string $name, float $price): Product
    {
        return Product::create([
            'store_id' => $this->store->id, 'external_id' => $externalId, 'category_id' => $category->id, 'name' => $name,
            'slug' => Str::slug($name), 'description' => $name, 'price' => $price, 'stock' => 1, 'brand' => 'Rota', 'is_active' => true,
        ]);
    }

    private function variant(Product $product, string $externalId, array $options, bool $inStock = true): void
    {
        $product->variants()->create([
            'external_id' => $externalId,
            'options' => array_map(fn ($name, $value) => ['name' => $name, 'value' => $value], array_keys($options), array_values($options)),
            'in_stock' => $inStock,
            'price' => null,
        ]);
    }

    private function shown(array $products): int
    {
        $conversation = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => self::VISITOR]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'erkek pantolon']);
        $this->assistantShows($conversation->id, $products);

        return $conversation->id;
    }

    private function assistantShows(int $conversationId, array $products): void
    {
        ChatConversation::find($conversationId)->messages()->create([
            'role' => 'assistant',
            'content' => 'Kriterlerine uygun stoktaki ürünleri buldum.',
            'product_ids' => array_map(fn (Product $product) => $product->id, $products),
        ]);
    }

    private function lastReply(int $conversationId): string
    {
        return (string) ChatConversation::find($conversationId)->messages()->where('role', 'assistant')->latest('id')->value('content');
    }

    private function say(string $message, int $conversationId, ?array $context = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => self::VISITOR,
            'conversation_id' => $conversationId,
            'message' => $message,
            'context' => $context,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }
}
