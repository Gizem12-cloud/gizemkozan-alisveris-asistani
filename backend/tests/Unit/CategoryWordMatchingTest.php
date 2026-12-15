<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class CategoryWordMatchingTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    // --- Tam kelime: kategori adı başka bir kelimenin içinde eşleşmez ---

    public function test_category_name_inside_another_word_is_not_matched(): void
    {
        $this->category('Mont');
        $this->category('Bot');
        $tools = $this->storeTools();

        foreach (['montaj hizmeti var mı', 'robot süpürge arıyorum'] as $message) {
            $this->assertSame([], $tools->extractFilters($message)['category_candidates'], $message);
        }
    }

    public function test_tisort_is_not_matched_as_sort(): void
    {
        $kadin = $this->category('Kadın');
        $erkek = $this->category('Erkek');
        $kadinTisort = $this->category('Tişört', $kadin);
        $erkekTisort = $this->category('Tişört', $erkek);
        $this->category('Şort', $erkek);

        $filters = ($this->storeTools())->extractFilters('tişört arıyorum');

        $this->assertEqualsCanonicalizing([$kadinTisort->id, $erkekTisort->id], $this->ids($filters));
    }

    // --- Türkçe ekler ve ünsüz yumuşaması ---

    public function test_suffixed_and_softened_words_match_category_without_fuzzy_flag(): void
    {
        $kadin = $this->category('Kadın');
        $aksesuar = $this->category('Aksesuar');
        $expected = [
            'gömleği var mı' => $this->category('Gömlek', $kadin),
            'kazağı var mı' => $this->category('Kazak', $kadin),
            'eteği var mı' => $this->category('Etek', $kadin),
            'çantaları göster' => $this->category('Çanta', $aksesuar),
        ];
        $tools = $this->storeTools();

        foreach ($expected as $message => $category) {
            $filters = $tools->extractFilters($message);

            $this->assertSame([$category->id], $this->ids($filters), $message);
            $this->assertFalse($filters['category_is_fuzzy'], $message);
        }
    }

    // --- Çok kelimeli adlar ifade olarak; en özel eşleşme aday olur ---

    public function test_multi_word_names_match_only_as_phrases(): void
    {
        $giyim = $this->category('Giyim');
        $ustGiyim = $this->category('Üst Giyim', $giyim);
        $this->category('Tişört', $ustGiyim);
        $ayakkabi = $this->category('Ayakkabı');
        $sporAyakkabi = $this->category('Spor Ayakkabı', $ayakkabi);
        $this->category('Bot', $ayakkabi);
        $tools = $this->storeTools();

        $this->assertSame([$ustGiyim->id], $this->ids($tools->extractFilters('üst giyim')));
        $this->assertSame([$ayakkabi->id], $this->ids($tools->extractFilters('ayakkabı arıyorum')));
        $this->assertSame([$sporAyakkabi->id], $this->ids($tools->extractFilters('spor ayakkabı arıyorum')));
    }

    public function test_matched_ancestor_narrows_most_specific_candidates(): void
    {
        $kadin = $this->category('Kadın');
        $this->category('Tişört', $this->category('Üst Giyim', $kadin));
        $sporTisort = $this->category('Tişört', $this->category('Spor Giyim', $kadin));

        // "Spor Giyim" de eşleşiyor ama aday en özel düğüm (Tişört); Spor Giyim hangi Tişört olduğunu seçer.
        $filters = ($this->storeTools())->extractFilters('spor giyim tişört bakıyorum');

        $this->assertSame([$sporTisort->id], $this->ids($filters));
    }

    // --- "&" adları: her taraf ayrı ad (madde 7) ---

    public function test_ampersand_name_matches_each_side_as_its_own_name(): void
    {
        $kazakTriko = $this->category('Kazak & Triko', $this->category('Üst Giyim', $this->category('Giyim')));
        $evYasam = $this->category('Ev & Yaşam');
        $tools = $this->storeTools();

        foreach (['kazak arıyorum' => $kazakTriko, 'triko var mı' => $kazakTriko, 'ev yaşam ürünleri' => $evYasam] as $message => $category) {
            $this->assertSame([$category->id], $this->ids($tools->extractFilters($message)), $message);
        }
    }

    // --- Cinsiyet: kategori adayı değil ayrı alan ---

    public function test_gender_word_becomes_a_field_not_a_category_candidate(): void
    {
        $tree = $this->createGiyimTree();
        $tools = $this->storeTools();

        $filters = $tools->extractFilters('erkekler için tişört');

        $this->assertSame('erkek', $filters['gender']);
        // Cinsiyet daraltması hafızada (mergeState) yapılır; burada tür adaylarının ikisi de var.
        $this->assertEqualsCanonicalizing([$tree['kadinTshirt']->id, $tree['erkekTshirt']->id], $this->ids($filters));

        $filters = $tools->extractFilters('kadın');

        $this->assertSame('kadin', $filters['gender']);
        $this->assertSame([], $filters['category_candidates']);
    }

    public function test_gender_field_needs_gender_nodes_in_catalog(): void
    {
        $this->category('Tişört');

        $filters = ($this->storeTools())->extractFilters('kadın tişört');

        $this->assertNull($filters['gender']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    public function test_gender_words_cover_bayan_and_bay(): void
    {
        $this->category('Mont', $this->category('Bayan'));
        $this->category('Mont', $this->category('Bay'));
        $tools = $this->storeTools();

        $this->assertSame('kadin', $tools->extractFilters('kadın mont')['gender']);
        $this->assertSame('kadin', $tools->extractFilters('bayanlar için mont')['gender']);
        $this->assertSame('erkek', $tools->extractFilters('erkek mont')['gender']);
    }

    // --- Yazım düzeltmesi başka bir kelime eşleşse de çalışır ---

    public function test_typo_is_corrected_even_when_another_word_matches(): void
    {
        $tree = $this->createGiyimTree();

        $filters = ($this->storeTools())->extractFilters('kadın tişot');

        $this->assertEqualsCanonicalizing([$tree['kadinTshirt']->id, $tree['erkekTshirt']->id], $this->ids($filters));
        $this->assertSame('kadin', $filters['gender']);
        $this->assertTrue($filters['category_is_fuzzy']);
    }

    public function test_doubled_letter_typo_in_four_letter_name_is_corrected(): void
    {
        $kadinMont = $this->category('Mont', $this->category('Kadın'));
        $erkekMont = $this->category('Mont', $this->category('Erkek'));

        $filters = ($this->storeTools())->extractFilters('montt arıyorum');

        $this->assertEqualsCanonicalizing([$kadinMont->id, $erkekMont->id], $this->ids($filters));
        $this->assertTrue($filters['category_is_fuzzy']);
    }

    private function ids(array $filters): array
    {
        return array_column($filters['category_candidates'], 'id');
    }

    private function category(string $name, ?Category $parent = null): Category
    {
        return Category::create([
            'name' => $name,
            'slug' => ($parent ? $parent->slug.'-' : '').str($name)->slug(),
            'parent_id' => $parent?->id,
            'is_active' => true,
        ]);
    }
}