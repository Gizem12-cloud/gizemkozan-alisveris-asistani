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

// 06 Tur 7 (karar F, karar 6 güncel): widget'ta sohbetten sepete ekleme isteğini kod tanır, hedef ürünü kod seçer,
// model çağrılmaz. Her şey belliyse doğrudan ekleme eylemi (cart_add: ürün, varyant, adet — tarayıcı uygular);
// biri eksikse onay kartı (add_to_cart). Hedef sırası: mesajdaki ürün adı (gösterilen kartlar > katalog) > ürün
// sayfasındaki ürün > gösterilen kartlar (tür/renkle süzülür) > "Hangi ürünü…?". requires_product_page'e uyulur.
// Tur 8: "sepetten çıkar" sepet listesini açar (get_cart), müşteri × ile çıkarır (karar E).
class WidgetAddToCartIntentTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const ORIGIN_B = 'https://magaza-b.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    // --- Doğrudan ekleme (her şey belli) ---

    public function test_product_page_product_without_variants_is_added_directly(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle', null, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $mont->id, 'variant_id' => null, 'quantity' => 1,
            ]])
            ->assertJsonPath('products.0.id', $mont->id); // hata olursa gösterilecek kart
    }

    public function test_single_shown_product_is_added_with_spoken_quantity(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bundan iki tane sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $mont->id)
            ->assertJsonPath('actions.0.quantity', 2);
        // "Eklendi" ancak mağaza başarılı deyince widget'ta çıkar; backend eklendi demez.
        $this->assertStringNotContainsString('eklendi', mb_strtolower($response->json('reply')));
    }

    public function test_category_word_picks_the_matching_shown_product(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek, $mont]);
        $this->forbidOllama();

        // Tur 4 denemesindeki sorun: "mont" kategori sanılıp ürünler yeniden listeleniyordu.
        $this->widgetPost($store, 'montu sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $mont->id)
            ->assertJsonCount(1, 'products');
    }

    public function test_option_named_in_message_matching_one_in_stock_variant_is_added_directly(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->addVariant($mont, '801', ['Beden' => 'S']);
        $this->addVariant($mont, '802', ['Beden' => 'M']);
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu almak istiyorum ama M var mı?', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $mont->id, 'variant_id' => '802', 'quantity' => 1,
            ]]);
        $this->assertStringContainsString('M', $response->json('reply'));
    }

    // Mimari revizyon 7 (2026-11-24, demo kontrolü A1): eski beklenti "ürün sayfası gösterilen üründen önce" idi; demo
    // kontrolünde bot az önce Kanvas Sırt Çantası'nı göstermişken sayfadaki Zincir Askılı Çanta eklendi. Yeni öncelik
    // (Gizem'in listesi): botun son tek ürünlü cevabı > kartta seçilen > sayfadaki ürün > eski listeler.
    public function test_last_single_product_reply_wins_over_product_page(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle', $conversationId, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $gomlek->id);
    }

    // A3: sohbette başka ürünler (liste) gösterilmişken sayfadaki ürün kesin odak değil → doğrudan eklenmez, onay sorulur;
    // "evet" → eklenir.
    public function test_product_page_after_a_list_asks_for_confirmation_then_adds_on_yes(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $pantolon = $this->createProduct($store, $this->category($store, 'Pantolon'), '772', 'Kumaş Pantolon');
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek, $pantolon]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle', $conversationId, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('reply', 'Kaban Mont ekleyeyim mi?')
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('question.type', 'confirm')
            ->assertJsonPath('question.options.0.label', 'Evet, ekle');

        $this->widgetPost($store, 'evet', $conversationId, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $mont->id);
    }

    public function test_confirmation_answered_no_adds_nothing(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $pantolon = $this->createProduct($store, $this->category($store, 'Pantolon'), '772', 'Kumaş Pantolon');
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek, $pantolon]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle', $conversationId, $this->productPage('780'))->assertJsonPath('question.type', 'confirm');
        $this->widgetPost($store, 'hayır', $conversationId, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('reply', 'Tamam, eklemiyorum. Hangi ürünü istersin?');
    }

    // A3: listeden renkle süzülüp tek kalan ürün ("siyah olanı ekle") kesin değil → onay. (Açık ad — "montu ekle" — kesin.)
    public function test_card_left_after_filtering_the_shown_list_is_confirmed_first(): void
    {
        $store = $this->createStore();
        $category = $this->category($store, 'Mont');
        $black = $this->createProduct($store, $category, '780', 'Kaban Mont', ['color' => 'Siyah']);
        $white = $this->createProduct($store, $category, '781', 'Puf Mont', ['color' => 'Beyaz']);
        $conversationId = $this->shown($store, [$black, $white]);
        $this->forbidOllama();

        $this->widgetPost($store, 'siyah olanı sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('actions.0.product_id', $black->id)
            ->assertJsonPath('question.type', 'confirm');
    }

    // --- Ürün adıyla anma (B) ---

    public function test_product_named_in_message_is_found_among_shown_cards(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $urun1 = $this->createProduct($store, $gomlek, '771', 'Örnek Ürün 1');
        $urun7 = $this->createProduct($store, $gomlek, '777', 'Örnek Ürün 7 - Bayi & Tanıtım Ürünü');
        $conversationId = $this->shown($store, [$urun1, $urun7]);
        $this->forbidOllama();

        // 2026-10-19 elle deneme: model araç çağırmadı, bot "kategori, ürün türü…" diye sordu.
        $this->widgetPost($store, 'ürün 7 yi almak istiyorum', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $urun7->id);
    }

    public function test_name_with_turkish_suffix_matches_shown_card(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek, $mont]);
        $this->forbidOllama();

        $this->widgetPost($store, 'keten gömleği sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $gomlek->id);
    }

    public function test_product_named_but_not_shown_is_found_in_this_stores_catalog_only(): void
    {
        $store = $this->createStore();
        $urun7 = $this->createProduct($store, $this->category($store, 'Gömlek'), '777', 'Örnek Ürün 7');
        $other = $this->createStore(self::ORIGIN_B);
        $this->createProduct($other, $this->category($other, 'Gömlek'), '777', 'Örnek Ürün 7');
        $this->forbidOllama();

        $this->widgetPost($store, 'ürün 7 yi almak istiyorum')
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $urun7->id)
            ->assertJsonPath('products.0.id', $urun7->id);
    }

    public function test_name_matching_several_catalog_products_asks_which(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $this->createProduct($store, $gomlek, '777', 'Örnek Ürün 7');
        $this->createProduct($store, $gomlek, '787', 'Örnek Ürün 7 Plus');
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'ürün 7 yi almak istiyorum')
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonCount(2, 'products');
        $this->assertStringContainsString('Hangisini', $response->json('reply'));
    }

    public function test_product_name_wins_over_product_page(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $urun7 = $this->createProduct($store, $gomlek, '777', 'Örnek Ürün 7');
        $this->createProduct($store, $gomlek, '780', 'Örnek Ürün 9');
        $conversationId = $this->shown($store, [$urun7]);
        $this->forbidOllama();

        // Müşteri 9'un sayfasında ama adıyla 7'yi istiyor.
        $this->widgetPost($store, 'ürün 7 yi almak istiyorum', $conversationId, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions.0.product_id', $urun7->id);
    }

    // --- Onay kartı (bir şey eksik) ve dürüst cevaplar ---

    public function test_product_with_variants_and_no_option_named_gets_confirm_card(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->addVariant($mont, '801', ['Beden' => 'S']);
        $this->addVariant($mont, '802', ['Beden' => 'M']);
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'add_to_cart', 'product_id' => $mont->id, 'variant_id' => null, 'quantity' => 1,
            ]])
            ->assertJsonPath('products.0.id', $mont->id);
    }

    public function test_option_matching_several_variants_gets_card_with_preselection(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->addVariant($mont, '801', ['Renk' => 'Siyah', 'Beden' => 'M']);
        $this->addVariant($mont, '802', ['Renk' => 'Beyaz', 'Beden' => 'M']);
        $this->addVariant($mont, '803', ['Renk' => 'Siyah', 'Beden' => 'S']);
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $this->widgetPost($store, 'bunu M alayım', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'add_to_cart')
            ->assertJsonPath('products.0.preselected', ['Beden' => 'M']);
    }

    public function test_option_named_but_out_of_stock_is_said(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->addVariant($mont, '801', ['Beden' => 'S']);
        $this->addVariant($mont, '802', ['Beden' => 'M'], inStock: false);
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu almak istiyorum ama M var mı?', $conversationId)
            ->assertOk()
            ->assertJsonMissingPath('products.0.preselected');
        $this->assertNotContains('cart_add', array_column($response->json('actions'), 'type'));
        $this->assertStringContainsString('M şu an stokta yok', $response->json('reply'));
    }

    public function test_product_selected_on_its_page_is_never_added_directly(): void
    {
        $store = $this->createStore();
        $product = $this->createProduct($store, $this->category($store, 'Gömlek'), '780', 'Kişiselleştirme Gömleği', [
            'page_url' => '/ornek-urun-9',
            'requires_product_page' => true,
        ]);
        $conversationId = $this->shown($store, [$product]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('products.0.requires_product_page', true);
        $this->assertNotContains('cart_add', array_column($response->json('actions'), 'type'));
        $this->assertStringContainsString('ürün sayfasında', $response->json('reply'));
    }

    public function test_out_of_stock_target_is_not_offered(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont', ['stock' => 0]);
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', []);
        $this->assertStringContainsString('stokta yok', $response->json('reply'));
    }

    public function test_quantity_above_ten_is_rejected(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, '15 tane sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', []);
        $this->assertStringContainsString('1 ile 10', $response->json('reply'));
    }

    public function test_several_shown_products_asks_which_and_shows_them_again(): void
    {
        $store = $this->createStore();
        $gomlek = $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$gomlek, $mont]);
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu sepete ekle', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonCount(2, 'products');
        $this->assertStringContainsString('Hangisini', $response->json('reply'));
    }

    public function test_nothing_shown_asks_which_product(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'sepete ekle')
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('products', []);
        $this->assertStringContainsString('Hangi ürünü', $response->json('reply'));
    }

    public function test_product_page_product_missing_from_catalog_gets_honest_reply(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->forbidOllama();

        $response = $this->widgetPost($store, 'bunu sepete ekle', null, $this->productPage('999'))
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('products', []);
        $this->assertStringContainsString('bulamadım', $response->json('reply'));
    }

    public function test_search_sentence_with_buying_word_still_searches(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->mockHarmlessOllama();

        // "almak istiyorum" tek başına zayıf niyet: mesajda ürün araması varsa arama sürer (bugünkü gibi).
        $this->widgetPost($store, 'mont almak istiyorum')
            ->assertOk()
            ->assertJsonPath('products.0.id', $mont->id)
            ->assertJsonPath('actions', []);
    }
    
    public function test_advice_question_is_never_added_directly(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Mavera Softshell Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->mockHarmlessOllama();

        // Tavsiye sorusu (Gizem, 2026-10-20): müşteri fikir soruyor; ad tek bir karta uysa da doğrudan ekleme yok.
        foreach (['bunu alayım mı', 'mavera montu alsam mı', 'alır mıyım sence'] as $message) {
            $response = $this->widgetPost($store, $message, $conversationId)->assertOk();
            $this->assertNotContains('cart_add', array_column($response->json('actions'), 'type'), $message);
        }
    }
    
    public function test_quantity_after_product_name_is_not_part_of_the_name(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $paket = $this->createProduct($store, $gomlek, '781', 'Örnek Ürün 10 - Ürün Paketi', ['requires_product_page' => true]);
        $urun1 = $this->createProduct($store, $gomlek, '771', 'Örnek Ürün 1');
        $urun3 = $this->createProduct($store, $gomlek, '773', 'Örnek Ürün 3 - İlişkili Ürün (Mavi)');
        $conversationId = $this->shown($store, [$paket, $urun1, $urun3]);
        $this->forbidOllama();

        // Elle kontrol 3 (2026-10-20): "2 tane" ad parçası sayılıyordu, bot "Hangisini?" diye sordu.
        $this->widgetPost($store, 'ürün 1 den 2 tane almak istiyorum', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $urun1->id, 'variant_id' => null, 'quantity' => 2,
            ]]);
    }

    public function test_named_product_wins_over_product_page_and_closest_name_is_chosen(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $this->createProduct($store, $gomlek, '781', 'Örnek Ürün 10 - Ürün Paketi', ['requires_product_page' => true]);
        $urun1 = $this->createProduct($store, $gomlek, '771', 'Örnek Ürün 1');
        $this->createProduct($store, $gomlek, '784', 'Örnek Ürün 10 - Paket 1');
        $this->forbidOllama();

        // Elle kontrol 3: Ürün 10'un sayfasında "ürün 1 den 3 tane alayım" Ürün 10'u hedef almıştı. "Paket 1" de
        // "ürün" ve "1" içeriyor ama yan yana değil: Örnek Ürün 1 seçilir.
        $this->widgetPost($store, 'ürün 1 den 3 tane alayım', null, $this->productPage('781'))
            ->assertOk()
            ->assertJsonPath('actions', [[
                'type' => 'cart_add', 'product_id' => $urun1->id, 'variant_id' => null, 'quantity' => 3,
            ]]);
    }

    public function test_product_name_matching_no_product_asks_instead_of_using_product_page(): void
    {
        $store = $this->createStore();
        $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $this->createProduct($store, $this->category($store, 'Gömlek'), '771', 'Keten Gömlek');
        $this->forbidOllama();

        // "keten" ve "kaban" katalogda geçiyor ama ikisini birden taşıyan ürün yok: sayfadaki Kaban Mont eklenmez.
        $response = $this->widgetPost($store, 'keten kaban sepete ekle', null, $this->productPage('780'))
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('products', []);
        $this->assertStringContainsString('Hangi ürünü', $response->json('reply'));
    }

    public function test_words_found_in_no_product_name_do_not_block_the_match(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $paket = $this->createProduct($store, $gomlek, '781', 'Örnek Ürün 10 - Ürün Paketi', ['requires_product_page' => true]);
        $urun1 = $this->createProduct($store, $gomlek, '771', 'Örnek Ürün 1');
        $conversationId = $this->shown($store, [$paket, $urun1]);
        $this->forbidOllama();

        // "isityorum" hiçbir ürün adında yok: ad parçası sayılmaz (yazım hatası).
        $this->widgetPost($store, 'ürün 1 i almak isityorum', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions.0.type', 'cart_add')
            ->assertJsonPath('actions.0.product_id', $urun1->id);
    }

    public function test_advice_question_naming_a_shown_card_shows_it_without_model(): void
    {
        $store = $this->createStore();
        $gomlek = $this->category($store, 'Gömlek');
        $urun1 = $this->createProduct($store, $gomlek, '771', 'Örnek Ürün 1');
        $urun6 = $this->createProduct($store, $gomlek, '776', 'Örnek Ürün 6 - İlişkili Ürün (Siyah)');
        $conversationId = $this->shown($store, [$urun1, $urun6]);
        $this->forbidOllama();

        // Elle kontrol 14 (2026-10-20): soru modele gitmiş, model Ürün 6'yı göstermişti.
        $response = $this->widgetPost($store, 'sence ürün 1 i alayım mı', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $urun1->id);
        $this->assertStringNotContainsString('eklen', $response->json('reply'));
    }

    // --- Tur 8 ---

    public function test_remove_sentence_opens_cart_list_without_model(): void
    {
        $store = $this->createStore();
        $mont = $this->createProduct($store, $this->category($store, 'Mont'), '780', 'Kaban Mont');
        $conversationId = $this->shown($store, [$mont]);
        $this->forbidOllama();

        // Sepetten çıkarma müşterinin bastığı × ile (karar E); sohbet sepet listesini açar.
        $response = $this->widgetPost($store, 'bunu sepetten çıkar', $conversationId)
            ->assertOk()
            ->assertJsonPath('actions', [['type' => 'get_cart']]);
        $this->assertStringContainsString('×', $response->json('reply'));
    }

    // --- Yardımcılar ---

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

    private function category(Store $store, string $name): Category
    {
        return Category::create([
            'store_id' => $store->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'is_active' => true,
        ]);
    }

    private function createProduct(Store $store, Category $category, string $externalId, string $name, array $attributes = []): Product
    {
        return Product::create(array_merge([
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
        ], $attributes));
    }

    // $options sıralı: ['Renk' => 'Siyah', 'Beden' => 'M'].
    private function addVariant(Product $product, string $externalId, array $options, bool $inStock = true): void
    {
        $product->variants()->create([
            'external_id' => $externalId,
            'options' => array_map(
                fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                array_keys($options),
                array_values($options)
            ),
            'in_stock' => $inStock,
            'price' => null,
        ]);
    }

    // Bu ziyaretçinin sohbetinde son asistan mesajı bu ürünleri göstermiş olsun (sohbet ID'si döner).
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

    private function productPage(string $externalId): array
    {
        return ['page_type' => 'product', 'product' => ['id' => $externalId, 'name' => 'Sayfadaki ürün', 'price' => 799]];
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