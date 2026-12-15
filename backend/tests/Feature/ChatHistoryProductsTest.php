<?php

namespace Tests\Feature;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Product;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class ChatHistoryProductsTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;

    public function test_shown_products_are_saved_on_assistant_message(): void
    {
        $product = $this->createProduct($this->headphones(), 'Sony Kablosuz Kulaklık');
        $this->mockOllamaNeverCalled();

        $response = $this->showHeadphones();

        $assistantMessage = ChatMessage::where('conversation_id', $response->json('conversation_id'))
            ->where('role', 'assistant')
            ->sole();
        $this->assertSame([$product->id], $assistantMessage->product_ids);
    }

    public function test_history_returns_products_with_current_price_for_each_message(): void
    {
        $product = $this->createProduct($this->headphones(), 'Sony Kablosuz Kulaklık');
        $this->mockOllamaNeverCalled();

        $conversationId = $this->showHeadphones()->json('conversation_id');
        $product->update(['price' => 1999]);

        $history = $this->widgetHistory($conversationId);

        $history->assertOk()
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.0.products', [])
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonCount(1, 'messages.1.products')
            ->assertJsonPath('messages.1.products.0.id', $product->id);
        // Sohbet anındaki 2500 değil, bugünkü fiyat.
        $this->assertEquals(1999, (float) $history->json('messages.1.products.0.price'));
    }

    public function test_history_omits_inactive_products(): void
    {
        $product = $this->createProduct($this->headphones(), 'Sony Kablosuz Kulaklık');
        $this->mockOllamaNeverCalled();

        $conversationId = $this->showHeadphones()->json('conversation_id');
        $product->update(['is_active' => false]);

        $this->widgetHistory($conversationId)
            ->assertOk()
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonPath('messages.1.products', []);
    }

    public function test_legacy_message_without_product_ids_returns_empty_products(): void
    {
        $this->mockOllamaNeverCalled();

        // Bu değişiklikten önce yazılmış bir sohbet: product_ids hiç doldurulmamış.
        $conversation = ChatConversation::create(['visitor_id' => $this->testVisitorId]);
        $conversation->messages()->create(['role' => 'user', 'content' => 'kulaklık arıyorum']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Kriterlerine uygun stoktaki ürünleri buldum.']);

        $this->widgetHistory($conversation->id)
            ->assertOk()
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonPath('messages.1.content', 'Kriterlerine uygun stoktaki ürünleri buldum.')
            ->assertJsonPath('messages.1.products', []);
    }

    // --- Yardımcılar ---

    // Tek, çocuksuz "Kulaklık" kategorisi: deterministik yoldan doğrudan ürün gösterilir, Ollama'ya gidilmez.
    private function showHeadphones(): TestResponse
    {
        return $this->widgetChat(['message' => 'kulaklık arıyorum'])
            ->assertOk()
            ->assertJsonCount(1, 'products');
    }

    private function headphones(): Category
    {
        return Category::create(['name' => 'Kulaklık', 'slug' => 'kulaklik', 'is_active' => true]);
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

    private function mockOllamaNeverCalled(): void
    {
        $this->mock(OllamaClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('chat');
        });
    }
}