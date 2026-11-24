<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class ChatFieldsFlowTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCatalogTrees;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    // "1000 TL altı tişört" → Kadın / Erkek? → "kadın": fiyat ve tür korunur (site kataloğu, 4 seviye).
    public function test_api_chat_gender_answer_keeps_price_filter(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $tree = $this->createClothingTree(deep: true);
        $cheap = $this->createColoredProduct($tree['kadinTisort'], 'Kadın Basic Tişört', 'Beyaz', 500);
        $this->createColoredProduct($tree['kadinTisort'], 'Kadın Premium Tişört', 'Beyaz', 1500);
        $this->createColoredProduct($tree['erkekTisort'], 'Erkek Basic Tişört', 'Beyaz', 500);
        $this->mockHarmlessOllama();

        $first = $this->postJson('/api/chat', ['message' => '1000 TL altı tişört']);
        $first->assertOk()->assertJsonPath('question.type', 'gender');

        $second = $this->postJson('/api/chat', [
            'message' => 'kadın',
            'conversation_id' => $first->json('conversation_id'),
        ]);

        $second->assertOk();
        $this->assertSame([$cheap->id], array_column($second->json('products'), 'id'));
    }

    // Widget, mağazanın kendi ağacında (cinsiyet en üstte): üst giyim → kadın → tişört; döngü yok.
    public function test_widget_question_loop_resolves_to_products(): void
    {
        $store = Store::create(['name' => 'Mağaza A', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true]);
        $store->origins()->create(['origin' => self::ORIGIN]);
        $kadinUst = $this->storeCategory($store, 'Üst Giyim', 'kadin-ust-giyim', $this->storeCategory($store, 'Kadın', 'kadin'));
        $erkekUst = $this->storeCategory($store, 'Üst Giyim', 'erkek-ust-giyim', $this->storeCategory($store, 'Erkek', 'erkek'));
        $kadinTisort = $this->storeCategory($store, 'Tişört', 'kadin-tisort', $kadinUst);
        $this->storeCategory($store, 'Gömlek', 'kadin-gomlek', $kadinUst);
        $erkekTisort = $this->storeCategory($store, 'Tişört', 'erkek-tisort', $erkekUst);
        $this->storeCategory($store, 'Gömlek', 'erkek-gomlek', $erkekUst);
        $kadinProduct = $this->storeProduct($kadinTisort, 'Beyaz Tişört', 'beyaz-tisort');
        $this->storeProduct($erkekTisort, 'Siyah Tişört', 'siyah-tisort');
        $this->mockHarmlessOllama();

        $first = $this->widgetPost($store, 'üst giyim');
        $first->assertOk()->assertJsonPath('question.type', 'gender');
        $conversationId = $first->json('conversation_id');

        $second = $this->widgetPost($store, 'kadın', $conversationId);
        $second->assertOk()->assertJsonPath('question.type', 'subtype');
        $this->assertEqualsCanonicalizing(['Tişört', 'Gömlek'], array_column($second->json('question.options'), 'label'));

        $third = $this->widgetPost($store, 'tişört', $conversationId);
        $third->assertOk();
        $this->assertSame([$kadinProduct->id], array_column($third->json('products'), 'id'));
    }

    private function storeCategory(Store $store, string $name, string $slug, ?Category $parent = null): Category
    {
        return Category::create([
            'store_id' => $store->id,
            'name' => $name,
            'slug' => $slug,
            'parent_id' => $parent?->id,
            'is_active' => true,
        ]);
    }

    private function storeProduct(Category $category, string $name, string $slug): Product
    {
        return Product::create([
            'store_id' => $category->store_id,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => $slug,
            'description' => $name,
            'price' => 500,
            'stock' => 5,
            'brand' => 'Test',
            'color' => 'Beyaz',
            'is_active' => true,
        ]);
    }

    private function widgetPost(Store $store, string $message, ?int $conversationId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => $message,
            'conversation_id' => $conversationId,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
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