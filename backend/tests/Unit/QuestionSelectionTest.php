<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use App\Services\ChatTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class QuestionSelectionTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    // Tek seçenekli soru sorulmaz: tek yaprak kaldıysa doğrudan ürün.
    public function test_single_remaining_leaf_is_shown_without_one_option_question(): void
    {
        $tree = $this->createClothingTree();
        $tools = $this->storeTools();

        $decision = $tools->decideNextStep($this->say($tools, 'erkek dış giyim'));

        $this->assertSame('show_products', $decision['action']);
        $this->assertSame([$tree['erkekMont']->id], $decision['filters']['category_ids']);
    }

    // Sadece cinsiyet: ağacın ilk ayrıldığı yerden sorulur; etiket ortak en derin ad
    // ("Kadın Ayakkabı" → "Ayakkabı"; sadece "Kadın" olan düğüm atlanır → "Giyim").
    public function test_gender_only_message_asks_group_labeled_by_common_ancestor(): void
    {
        $this->createClothingTree(deep: true);
        $shoes = $this->createShoeTree();
        $tools = $this->storeTools();

        $decision = $tools->decideNextStep($this->say($tools, 'kadın'));

        $this->assertSame('ask_question', $decision['action']);
        $this->assertSame('subtype', $decision['question']['type']);
        $byLabel = collect($decision['question']['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Giyim', 'Ayakkabı'], $byLabel->keys()->all());
        $this->assertContains($shoes['kadinSpor']->id, $byLabel['Ayakkabı']['value']);
        $this->assertNotContains($shoes['erkekSpor']->id, $byLabel['Ayakkabı']['value']);
    }

    // Cinsiyet düğümü olmayan katalog (market): aynı adlı kategoriler 'gender' değil 'subtype' sorusu.
    public function test_same_name_categories_without_gender_nodes_ask_subtype_question(): void
    {
        $sutUrunleri = Category::create(['name' => 'Süt Ürünleri', 'slug' => 'sut-urunleri', 'is_active' => true]);
        $kahvaltilik = Category::create(['name' => 'Kahvaltılık', 'slug' => 'kahvaltilik', 'is_active' => true]);
        Category::create(['name' => 'Peynir', 'slug' => 'sut-urunleri-peynir', 'parent_id' => $sutUrunleri->id, 'is_active' => true]);
        Category::create(['name' => 'Peynir', 'slug' => 'kahvaltilik-peynir', 'parent_id' => $kahvaltilik->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $decision = $tools->decideNextStep($this->say($tools, 'peynir var mı'));

        $this->assertSame('ask_question', $decision['action']);
        $this->assertSame('subtype', $decision['question']['type']);
        $this->assertEqualsCanonicalizing(['Süt Ürünleri', 'Kahvaltılık'], array_column($decision['question']['options'], 'label'));
    }

    // Unisex düğümü istenen cinsiyetle birlikte kalır; aralarında soru sorulmaz.
    public function test_unisex_category_stays_with_requested_gender(): void
    {
        $parfumler = [];
        foreach (['Kadın', 'Erkek', 'Unisex'] as $name) {
            $root = Category::create(['name' => $name, 'slug' => str($name)->slug(), 'is_active' => true]);
            $parfumler[$name] = Category::create(['name' => 'Parfüm', 'slug' => $root->slug.'-parfum', 'parent_id' => $root->id, 'is_active' => true]);
        }
        $tools = $this->storeTools();

        $decision = $tools->decideNextStep($this->say($tools, 'erkek parfüm'));

        $this->assertSame('show_products', $decision['action']);
        $this->assertEqualsCanonicalizing(
            [$parfumler['Erkek']->id, $parfumler['Unisex']->id],
            $decision['filters']['category_ids']
        );
    }

    private function say(ChatTools $tools, string $message): array
    {
        return $tools->mergeState($tools->emptyState(), $tools->extractFilters($message), $message);
    }
}