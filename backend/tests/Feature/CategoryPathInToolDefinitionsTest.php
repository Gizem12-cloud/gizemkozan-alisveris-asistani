<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Store;
use App\Models\User;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class CategoryPathInToolDefinitionsTest extends TestCase
{
    use RefreshDatabase;
    use CreatesCatalogTrees;

    public function test_api_chat_tool_definitions_show_category_path_instead_of_slug(): void
    {
        Sanctum::actingAs(User::factory()->create());
        ['kadinTshirt' => $kadinTshirt] = $this->createGiyimTree();

        $description = $this->capturedCategoryDescription(
            fn () => $this->postJson('/api/chat', ['message' => 'merhaba'])->assertOk()
        );

        $this->assertStringContainsString("{$kadinTshirt->id}: Giyim > Kadın > Üst Giyim > Tişört", $description);
        $this->assertStringNotContainsString('giyim-kadin-ust-giyim-tisort', $description);
    }

    public function test_widget_tool_definitions_show_category_path_instead_of_slug(): void
    {
        $store = Store::create([
            'name' => 'Mağaza A',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
        ]);
        $store->origins()->create(['origin' => 'https://magaza-a.test']);
        $kadin = $this->storeCategory($store, 'Kadın', 'ornek-kategori-1');
        $ust = $this->storeCategory($store, 'Üst Giyim', 'ornek-kategori-1-1', $kadin);
        $gomlek = $this->storeCategory($store, 'Gömlek', 'ornek-kategori-1-1-2', $ust);

        $description = $this->capturedCategoryDescription(fn () => $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90',
            'message' => 'merhaba',
        ], ['Origin' => 'https://magaza-a.test'])->assertOk());

        $this->assertStringContainsString("{$gomlek->id}: Kadın > Üst Giyim > Gömlek", $description);
        $this->assertStringNotContainsString('ornek-kategori', $description);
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

    private function capturedCategoryDescription(callable $send): string
    {
        $tools = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$tools): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages, array $definitions) use (&$tools) {
                $tools = $definitions;

                return ['message' => ['role' => 'assistant', 'content' => 'Merhaba']];
            });
        });

        $send();

        return collect($tools)->firstWhere('function.name', 'search_products')
            ['function']['parameters']['properties']['category_id']['description'];
    }
}