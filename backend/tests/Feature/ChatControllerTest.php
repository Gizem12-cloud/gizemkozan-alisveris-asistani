<?php

namespace Tests\Feature;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use App\Models\Product;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;
use Tests\Concerns\CreatesCatalogTrees;
use App\Models\ChatConversation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use GuzzleHttp\Psr7\Response as Psr7Response;

class ChatControllerTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    public function test_category_with_no_distinguishing_features_shows_products_directly(): void
    {

        $headphones = Category::create([
            'name' => 'Kulaklık',
            'slug' => 'elektronik-goruntu-ses-kulaklik',
            'is_active' => true,
        ]);
        $shoes = Category::create([
            'name' => 'Spor Ayakkabı',
            'slug' => 'ayakkabi-erkek-spor-ayakkabi',
            'is_active' => true,
        ]);

        $headphone = $this->createProduct($headphones, 'Sony Kablosuz Kulaklık');
        $this->createProduct($shoes, 'Nike Spor Ayakkabı');

        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Bu konuda nasıl yardımcı olabilirim?',
                ],
            ]);
        });

        $response = $this->widgetChat(['message' => 'Kulaklık arıyorum']);

        $response
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $headphone->id)
            ->assertJsonPath('products.0.category', 'Kulaklık');
    }

    public function test_it_rejects_a_category_that_is_not_in_the_catalog(): void
    {
        $this->mockToolCall('search_products', ['category_id' => 999999]);

        $this->widgetChat(['message' => 'Bir ürün öner'])
            ->assertOk()
            ->assertJsonPath('reply', 'Geçersiz kategori seçildi.')
            ->assertJsonCount(0, 'products');
    }

    public function test_it_does_not_return_random_products_for_an_unfiltered_search(): void
    {
        $this->mockToolCall('search_products', []);

        $this->widgetChat(['message' => 'Bana bir ürün öner'])
            ->assertOk()
            ->assertJsonPath('reply', 'Hangi kategoride veya ne tür bir ürün aradığını belirtir misin?')
            ->assertJsonCount(0, 'products');
    }

    public function test_it_does_not_return_unverified_product_text_without_a_tool_call(): void
    {

        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Katalogda olmayan Hayali Telefon modelini öneriyorum.',
                ],
            ]);
        });

        $this->widgetChat(['message' => 'Bana telefon öner'])
            ->assertOk()
            ->assertJsonPath(
                'reply',
                'Sana uygun ürünleri bulmam için kategori, ürün türü, marka veya bütçe tercihini belirtir misin?'
            )
            ->assertJsonCount(0, 'products');
    }

    public function test_price_filtered_category_message_returns_only_matching_priced_product(): void
    {

        $headphones = Category::create([
            'name' => 'Kulaklık',
            'slug' => 'elektronik-goruntu-ses-kulaklik',
            'is_active' => true,
        ]);

        $cheapHeadphone = Product::create([
            'category_id' => $headphones->id,
            'name' => 'Sony Kablosuz Kulaklık',
            'slug' => 'sony-kablosuz-kulaklik-'.uniqid(),
            'description' => 'Sony Kablosuz Kulaklık',
            'price' => 500,
            'stock' => 5,
            'brand' => 'Sony',
            'color' => 'Siyah',
            'is_active' => true,
        ]);

        Product::create([
            'category_id' => $headphones->id,
            'name' => 'Bose Kablosuz Kulaklık',
            'slug' => 'bose-kablosuz-kulaklik-'.uniqid(),
            'description' => 'Bose Kablosuz Kulaklık',
            'price' => 1500,
            'stock' => 5,
            'brand' => 'Bose',
            'color' => 'Siyah',
            'is_active' => true,
        ]);

        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => 'Bu konuda nasıl yardımcı olabilirim?',
                ],
            ]);
        });

        $response = $this->widgetChat(['message' => '1000 TL altı kulaklık']);

        $response
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $cheapHeadphone->id)
            ->assertJsonPath('products.0.category', 'Kulaklık');
    }

    
    public function test_ambiguous_category_message_returns_question_payload_via_api(): void
    {

        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);

        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
            ]);
        });

        $response = $this->widgetChat(['message' => 'tişört almak istiyorum']);

        $response
            ->assertOk()
            ->assertJsonPath('question.type', 'gender')
            ->assertJsonCount(2, 'question.options')
            ->assertJsonCount(0, 'products');

        // Frontend dilim 5'e kadar sadece reply'ı gösteriyor (buton UI'ı yok) —
        // soru metni reply'da görünmezse kullanıcı hiçbir şey görmez.
        $reply = $response->json('reply');
        $this->assertStringContainsString('Kadın', $reply);
        $this->assertStringContainsString('Erkek', $reply);
    }

    public function test_gender_reply_after_tisort_question_returns_only_matching_gender_products(): void
    {

        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        $erkekTshirt = Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);

        $kadinProduct = $this->createProduct($kadinTshirt, 'Koton Kadın Tişört');
        $erkekProduct = $this->createProduct($erkekTshirt, 'DeFacto Erkek Tişört');

        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
            ]);
        });

        $first = $this->widgetChat(['message' => 'tişört almak istiyorum']);
        $first->assertOk()->assertJsonPath('question.type', 'gender');

        $conversationId = $first->json('conversation_id');

        $second = $this->widgetChat([
            'message' => 'erkek',
            'conversation_id' => $conversationId,
        ]);

        $second
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $erkekProduct->id);

        $this->assertNotContains($kadinProduct->id, array_column($second->json('products'), 'id'));
    }

    public function test_kadin_tisort_then_price_followup_returns_filtered_products(): void
{

    $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
    $kadin = Category::create(['name' => 'Kadın', 'slug' => 'giyim-kadin', 'parent_id' => $giyim->id, 'is_active' => true]);
    $erkek = Category::create(['name' => 'Erkek', 'slug' => 'giyim-erkek', 'parent_id' => $giyim->id, 'is_active' => true]);
    $kadinUst = Category::create(['name' => 'Üst Giyim', 'slug' => 'giyim-kadin-ust', 'parent_id' => $kadin->id, 'is_active' => true]);
    $erkekUst = Category::create(['name' => 'Üst Giyim', 'slug' => 'giyim-erkek-ust', 'parent_id' => $erkek->id, 'is_active' => true]);
    $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'giyim-kadin-ust-tisort', 'parent_id' => $kadinUst->id, 'is_active' => true]);
    Category::create(['name' => 'Tişört', 'slug' => 'giyim-erkek-ust-tisort', 'parent_id' => $erkekUst->id, 'is_active' => true]);

    $cheapTshirt = Product::create([
        'category_id' => $kadinTshirt->id,
        'name' => 'Koton Kadın Tişört',
        'slug' => 'koton-kadin-tisort-'.uniqid(),
        'description' => 'Koton Kadın Tişört',
        'price' => 250,
        'stock' => 5,
        'brand' => 'Koton',
        'color' => 'Beyaz',
        'is_active' => true,
    ]);

    Product::create([
        'category_id' => $kadinTshirt->id,
        'name' => 'Mango Kadın Tişört',
        'slug' => 'mango-kadin-tisort-'.uniqid(),
        'description' => 'Mango Kadın Tişört',
        'price' => 4500,
        'stock' => 5,
        'brand' => 'Mango',
        'color' => 'Siyah',
        'is_active' => true,
    ]);

    $this->mock(OllamaClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
        ]);
    });

    $first = $this->widgetChat(['message' => 'kadın tişört']);
    $first->assertOk();
    $conversationId = $first->json('conversation_id');

    $second = $this->widgetChat([
        'message' => '3000 tl altı olsun',
        'conversation_id' => $conversationId,
    ]);

    $second
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $cheapTshirt->id);
}

public function test_color_only_message_across_multiple_categories_lists_categories_not_products(): void
{

    $giyim = $this->createGiyimTree();
    $shoes = $this->createShoeTree();
    $this->createColoredProduct($giyim['kadinTshirt'], 'Sarı Kadın Tişört', 'Sarı');
    $this->createColoredProduct($shoes['kadinSpor'], 'Sarı Kadın Spor Ayakkabı', 'Sarı');
    $this->createColoredProduct($giyim['erkekTshirt'], 'Siyah Erkek Tişört', 'Siyah');
    $this->mockHarmlessOllama();

    $response = $this->widgetChat(['message' => 'sarı renk ürün var mı']);

    $response->assertOk()->assertJsonCount(0, 'products');

    $reply = $response->json('reply');
    $this->assertStringContainsString('Tişört', $reply);
    $this->assertStringContainsString('Spor Ayakkabı', $reply);
    // Erkek Tişört'te sarı ürün yok — aday olmamalı.
    $this->assertStringNotContainsString('Erkek', $reply);
}

public function test_color_only_message_within_single_category_returns_products_directly(): void
{

    $giyim = $this->createGiyimTree();
    $sariTshirt = $this->createColoredProduct($giyim['kadinTshirt'], 'Sarı Kadın Tişört', 'Sarı');
    $this->createColoredProduct($giyim['kadinTshirt'], 'Siyah Kadın Tişört', 'Siyah');
    $this->createColoredProduct($giyim['erkekTshirt'], 'Siyah Erkek Tişört', 'Siyah');
    $this->mockHarmlessOllama();

    $response = $this->widgetChat(['message' => 'sarı renk ürün var mı']);

    // Tek aday (Kadın Tişört) → ürünler; renk filtresi siyah tişörtü dışarıda bırakmalı.
    $response
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $sariTshirt->id);
}


public function test_color_only_message_labels_same_name_categories_by_diverging_node(): void
{

    $giyim = $this->createGiyimTree();
    $this->createColoredProduct($giyim['kadinTshirt'], 'Sarı Kadın Tişört', 'Sarı');
    $this->createColoredProduct($giyim['erkekTshirt'], 'Sarı Erkek Tişört', 'Sarı');
    $this->mockHarmlessOllama();

    $response = $this->widgetChat(['message' => 'sarı renk ürün var mı']);

    $response->assertOk()->assertJsonCount(0, 'products');

    // Çıplak "Tişört / Tişört" değil, yolların ilk ayrıldığı düğümle etiketlenmiş hali.
    $reply = $response->json('reply');
    $this->assertStringContainsString('Kadın Tişört', $reply);
    $this->assertStringContainsString('Erkek Tişört', $reply);
}

public function test_brand_only_message_then_price_followup_keeps_brand_in_state(): void
{

    $shoes = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'spor-ayakkabi', 'is_active' => true]);

    $cheapNike = Product::create([
        'category_id' => $shoes->id,
        'name' => 'Nike Air Spor Ayakkabı',
        'slug' => 'nike-air-spor-ayakkabi-'.uniqid(),
        'description' => 'Nike Air Spor Ayakkabı',
        'price' => 800,
        'stock' => 5,
        'brand' => 'Nike',
        'color' => 'Beyaz',
        'is_active' => true,
    ]);

    Product::create([
        'category_id' => $shoes->id,
        'name' => 'Nike Zoom Spor Ayakkabı',
        'slug' => 'nike-zoom-spor-ayakkabi-'.uniqid(),
        'description' => 'Nike Zoom Spor Ayakkabı',
        'price' => 1500,
        'stock' => 5,
        'brand' => 'Nike',
        'color' => 'Siyah',
        'is_active' => true,
    ]);

    $this->mock(OllamaClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
        ]);
    });

    $first = $this->widgetChat(['message' => 'nike']);
    $first->assertOk();
    $conversationId = $first->json('conversation_id');

    $second = $this->widgetChat([
        'message' => '1000 TL altı olsun',
        'conversation_id' => $conversationId,
    ]);

    $second
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $cheapNike->id);
}

public function test_misspelled_category_shows_did_you_mean_note_and_products(): void
{

    $elektronik = Category::create(['name' => 'Elektronik', 'slug' => 'elektronik', 'is_active' => true]);
    $goruntuSes = Category::create(['name' => 'Görüntü & Ses', 'slug' => 'elektronik-goruntu-ses', 'parent_id' => $elektronik->id, 'is_active' => true]);
    $kulaklik = Category::create(['name' => 'Kulaklık', 'slug' => 'elektronik-goruntu-ses-kulaklik', 'parent_id' => $goruntuSes->id, 'is_active' => true]);
    Category::create(['name' => 'Hoparlör', 'slug' => 'elektronik-goruntu-ses-hoparlor', 'parent_id' => $goruntuSes->id, 'is_active' => true]);
    $headphone = $this->createColoredProduct($kulaklik, 'Sony Kablosuz Kulaklık', 'Siyah', 500, 'Sony');
    $this->mockHarmlessOllama();

    $response = $this->widgetChat(['message' => 'kulaklk arıyorum']);

    $response
        ->assertOk()
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.id', $headphone->id);

    $reply = $response->json('reply');
    $this->assertStringContainsString('demek istedin', $reply);
    $this->assertStringContainsString('Kulaklık', $reply);
}

    private function mockToolCall(string $name, array $arguments): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock) use ($name, $arguments): void {
            $mock->shouldReceive('chat')->once()->andReturn([
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [[
                        'function' => [
                            'name' => $name,
                            'arguments' => $arguments,
                        ],
                    ]],
                ],
            ]);
        });
    }

    public function test_ollama_connection_timeout_returns_friendly_reply_instead_of_500(): void
{

    $this->mock(OllamaClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('chat')->once()->andThrow(
            new ConnectionException('cURL error 28: Operation timed out')
        );
    });

    $response = $this->widgetChat(['message' => 'bugün deprem oldu']);

    $response->assertOk();
    $this->assertSame(
        'Şu an cevap veremiyorum, birazdan tekrar dener misin?',
        $response->json('reply')
    );
    $this->assertSame([], $response->json('products'));
}

public function test_ollama_request_exception_returns_friendly_reply_instead_of_500(): void
{

    $this->mock(OllamaClient::class, function (MockInterface $mock): void {
        $psrResponse = new Psr7Response(500, [], 'internal error');
        $mock->shouldReceive('chat')->once()->andThrow(
            new RequestException(new Response($psrResponse))
        );
    });

    $response = $this->widgetChat(['message' => 'bana bir şeyler öner']);

    $response->assertOk();
    $this->assertSame(
        'Şu an cevap veremiyorum, birazdan tekrar dener misin?',
        $response->json('reply')
    );
}

public function test_ollama_timeout_fallback_reply_is_not_saved_to_conversation_history(): void
{

    $this->mock(OllamaClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('chat')->once()->andThrow(
            new ConnectionException('cURL error 28: Operation timed out')
        );
    });

    $response = $this->widgetChat(['message' => 'bugün deprem oldu']);
    $conversation = ChatConversation::find($response->json('conversation_id'));

    $this->assertSame(1, $conversation->messages()->count());
    $this->assertSame('user', $conversation->messages()->first()->role);
}

    private function mockHarmlessOllama(): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('chat')->andReturn([
                'message' => ['role' => 'assistant', 'content' => 'Bu konuda nasıl yardımcı olabilirim?'],
            ]);
        });
    }

    private function createProduct(Category $category, string $name): Product
    {
        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => str($name)->slug(),
            'description' => $name,
            'price' => 2500,
            'stock' => 5,
            'brand' => 'Test',
            'color' => 'Siyah',
            'is_active' => true,
        ]);
    }
}