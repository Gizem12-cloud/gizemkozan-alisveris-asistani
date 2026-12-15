<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCatalogTrees;
use Tests\TestCase;

class CategoryMatchingTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    // --- Madde 9: kategori yazım toleransı (sadece normal eşleşme boşsa devreye giren yedek) ---

    public function test_misspelled_ayakkabi_resolves_to_gender_level_shoe_candidates(): void
    {
        $tree = $this->createShoeTree();

        $filters = ($this->storeTools())->extractFilters('ayakabı arıyorum');

        // "ayakabı" → "ayakkabı" (7 harf, tek silme) düzeltilip yedek aday akışından geçer.
        $this->assertEqualsCanonicalizing(
            [$tree['kadinAyakkabi']->id, $tree['erkekAyakkabi']->id],
            array_column($filters['category_candidates'], 'id')
        );
        $this->assertTrue($filters['category_is_fuzzy']);
    }

    public function test_misspelled_tisort_resolves_to_tisort_candidates(): void
    {
        $tree = $this->createGiyimTree();

        $filters = ($this->storeTools())->extractFilters('tişrt arıyorum');

        $this->assertEqualsCanonicalizing(
            [$tree['kadinTshirt']->id, $tree['erkekTshirt']->id],
            array_column($filters['category_candidates'], 'id')
        );
        $this->assertTrue($filters['category_is_fuzzy']);
    }

    public function test_short_category_names_are_not_fuzzy_matched(): void
    {
        $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'giyim-kadin', 'parent_id' => $giyim->id, 'is_active' => true]);
        $altGiyim = Category::create(['name' => 'Alt Giyim', 'slug' => 'giyim-kadin-alt-giyim', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Etek', 'slug' => 'giyim-kadin-alt-giyim-etek', 'parent_id' => $altGiyim->id, 'is_active' => true]);
        $aksesuar = Category::create(['name' => 'Aksesuar', 'slug' => 'giyim-kadin-aksesuar', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Şal', 'slug' => 'giyim-kadin-aksesuar-sal', 'parent_id' => $aksesuar->id, 'is_active' => true]);
        $tools = $this->storeTools();

        // "saç" → "Şal": 4 harften kısa kategori kelimeleri bulanık eşleşmeye hiç girmez.
        $this->assertSame([], $tools->extractFilters('saç tokası arıyorum')['category_candidates']);

        // "emek" → "Etek": 4 harfte sadece bitişik harf yer değiştirmesi kabul edilir, ikame değil.
        $this->assertSame([], $tools->extractFilters('emek istiyorum')['category_candidates']);
    }

    public function test_turkish_suffixed_category_word_matches_exactly_without_fuzzy_flag(): void
    {
        $tree = $this->createGiyimTree();

        $filters = ($this->storeTools())->extractFilters('tişörtler var mı');

        // Ekli kelime normal substring eşleşmesiyle bulunmalı, bulanık yola düşmemeli.
        $this->assertEqualsCanonicalizing(
            [$tree['kadinTshirt']->id, $tree['erkekTshirt']->id],
            array_column($filters['category_candidates'], 'id')
        );
        $this->assertFalse($filters['category_is_fuzzy'] ?? false);
    }
        // --- Madde 9 (mentor yöntemi, 2026-09-28): düzeltilmesi gereken yazım hataları ---

        public function test_unaccented_tisort_matches_by_normalization_without_fuzzy_flag(): void
        {
            $tree = $this->createGiyimTree();
    
            $filters = ($this->storeTools())->extractFilters('tisort arıyorum');
    
            // Kural 1: normalizasyondan sonra mesafe 0 — bulanık yola hiç girmez.
            $this->assertEqualsCanonicalizing(
                [$tree['kadinTshirt']->id, $tree['erkekTshirt']->id],
                array_column($filters['category_candidates'], 'id')
            );
            $this->assertFalse($filters['category_is_fuzzy'] ?? false);
        }
    
        public function test_misspelled_tisot_resolves_to_tisort_candidates(): void
        {
            $tree = $this->createGiyimTree();
    
            $filters = ($this->storeTools())->extractFilters('tişot arıyorum');
    
            // 5 harf, tek silme: 5-6 harfte mesafe ≤ 1.
            $this->assertEqualsCanonicalizing(
                [$tree['kadinTshirt']->id, $tree['erkekTshirt']->id],
                array_column($filters['category_candidates'], 'id')
            );
            $this->assertTrue($filters['category_is_fuzzy']);
        }
    
        public function test_transposed_letters_in_long_word_resolve_to_kulaklik(): void
        {
            $elektronik = $this->rootCategory('Elektronik', 'elektronik');
            $kulaklik = $this->childCategory($elektronik, 'Kulaklık', 'kulaklik');
            $this->childCategory($elektronik, 'Hoparlör', 'hoparlor');
    
            $filters = ($this->storeTools())->extractFilters('kulkalık arıyorum');
    
            // Bitişik iki harfin yer değiştirmesi tek hata sayılır (OSA).
            $this->assertSame([$kulaklik->id], array_column($filters['category_candidates'], 'id'));
            $this->assertTrue($filters['category_is_fuzzy']);
        }
    
        public function test_misspelled_pantolan_resolves_to_pantolon_in_shallow_tree(): void
        {
            $tree = $this->createShallowClothingTree();
    
            $filters = ($this->storeTools())->extractFilters('pantolan arıyorum');
    
            $this->assertEqualsCanonicalizing(
                [$tree['kadinPantolon']->id, $tree['erkekPantolon']->id],
                array_column($filters['category_candidates'], 'id')
            );
            $this->assertTrue($filters['category_is_fuzzy']);
        }
    
        public function test_two_typos_in_long_word_resolve_to_pantolon(): void
        {
            $tree = $this->createShallowClothingTree();
    
            $filters = ($this->storeTools())->extractFilters('pantalan arıyorum');
    
            // 8 harf, iki ikame: 7 ve üstü harfte mesafe ≤ 2.
            $this->assertEqualsCanonicalizing(
                [$tree['kadinPantolon']->id, $tree['erkekPantolon']->id],
                array_column($filters['category_candidates'], 'id')
            );
            $this->assertTrue($filters['category_is_fuzzy']);
        }
    
        public function test_four_letter_adjacent_transposition_resolves_to_etek(): void
        {
            $tree = $this->createShallowClothingTree();
    
            $filters = ($this->storeTools())->extractFilters('etke arıyorum');
    
            // 4 harfte sadece bitişik harf yer değiştirmesi kabul edilir.
            $this->assertSame([$tree['kadinEtek']->id], array_column($filters['category_candidates'], 'id'));
            $this->assertTrue($filters['category_is_fuzzy']);
        }
    
        // --- Madde 9: düzeltilmemesi gereken gerçek kelimeler ---
    
        public function test_common_words_without_nearby_category_are_not_corrected(): void
        {
            $tree = $this->createGiyimTree();
            $this->createColoredProduct($tree['kadinTshirt'], 'Mavi Kadın Tişört', 'Mavi');
            $tools = $this->storeTools();
    
            foreach (['kalem arıyorum', 'mavi olsun', 'ucuz bir şey var mı'] as $message) {
                $filters = $tools->extractFilters($message);
    
                $this->assertSame([], $filters['category_candidates'], $message);
                $this->assertFalse($filters['category_is_fuzzy'] ?? false, $message);
            }
        }
    
        public function test_kazik_is_not_corrected_to_kazak(): void
        {
            $this->createShallowClothingTree();
    
            $filters = ($this->storeTools())->extractFilters('kazık yedim');
    
            $this->assertSame([], $filters['category_candidates']);
            $this->assertFalse($filters['category_is_fuzzy'] ?? false);
        }
    
        public function test_durak_is_not_corrected_to_dudak(): void
        {
            $makyaj = $this->rootCategory('Makyaj', 'makyaj');
            $this->childCategory($makyaj, 'Dudak', 'dudak');
    
            $filters = ($this->storeTools())->extractFilters('durak nerede');
    
            $this->assertSame([], $filters['category_candidates']);
            $this->assertFalse($filters['category_is_fuzzy'] ?? false);
        }
    
        public function test_kumar_is_not_corrected_to_kumas(): void
        {
            $this->rootCategory('Kumaş', 'kumas');
    
            $filters = ($this->storeTools())->extractFilters('kumar oynamam');
    
            $this->assertSame([], $filters['category_candidates']);
            $this->assertFalse($filters['category_is_fuzzy'] ?? false);
        }
    
        public function test_four_letter_real_words_are_not_corrected_by_substitution_or_deletion(): void
        {
            $this->createShallowClothingTree();
            $this->rootCategory('Spor', 'spor');
            $tools = $this->storeTools();
    
            // Mentor kuralından tek sapma (karar 2026-09-28): 4 harfte sadece bitişik harf
            // yer değiştirmesi. "kaza" → Kazak (silme) ve "spot" → Spor (ikame) reddedilir.
            foreach (['kaza geçirdim', 'spot ışık var mı'] as $message) {
                $filters = $tools->extractFilters($message);
    
                $this->assertSame([], $filters['category_candidates'], $message);
                $this->assertFalse($filters['category_is_fuzzy'] ?? false, $message);
            }
        }
    
        public function test_yasak_and_kredi_do_not_resolve_to_ampersand_categories(): void
        {
            $this->rootCategory('Ev & Yaşam', 'ev-yasam');
            $kozmetik = $this->rootCategory('Kozmetik & Kişisel Bakım', 'kozmetik-kisisel-bakim');
            $sacBakimi = $this->childCategory($kozmetik, 'Saç Bakımı', 'sac-bakimi');
            $this->childCategory($sacBakimi, 'Şampuan & Saç Kremi', 'sampuan-sac-kremi');
            $tools = $this->storeTools();
    
            // Bugün kelime düzeltilse bile ("yasam", "kremi") kategori adının tamamı mesajda
            // oluşmadığı için aday çıkmaz. Dilim 2 / madde 7 ad parçası eşleşmesini getirdiğinde
            // bu test, bu kelimelerin dur-listesine girmesi gerektiğini yakalar.
            foreach (['yasak mı', 'kredi kartı ile ödeme'] as $message) {
                $filters = $tools->extractFilters($message);
    
                $this->assertSame([], $filters['category_candidates'], $message);
                $this->assertFalse($filters['category_is_fuzzy'] ?? false, $message);
            }
        }
    
        public function test_token_close_to_two_different_category_words_is_not_corrected(): void
        {
            $this->createShallowClothingTree();
    
            // Kural 4: "kabak" hem "kazak" hem "kaban" kelimesine 1 mesafede — tahmin edilmez.
            $filters = ($this->storeTools())->extractFilters('kabak arıyorum');
    
            $this->assertSame([], $filters['category_candidates']);
            $this->assertFalse($filters['category_is_fuzzy'] ?? false);
        }
    
        // T-Soft demo mağazası gibi sığ ağaç: Kadın/Erkek en üstte, ürün türü hemen altında.
        private function createShallowClothingTree(): array
        {
            $kadin = $this->rootCategory('Kadın', 'kadin');
            $erkek = $this->rootCategory('Erkek', 'erkek');
    
            return [
                'kadinPantolon' => $this->childCategory($kadin, 'Pantolon', 'pantolon'),
                'kadinEtek' => $this->childCategory($kadin, 'Etek', 'etek'),
                'kadinKazak' => $this->childCategory($kadin, 'Kazak', 'kazak'),
                'erkekPantolon' => $this->childCategory($erkek, 'Pantolon', 'pantolon'),
                'erkekKazak' => $this->childCategory($erkek, 'Kazak', 'kazak'),
                'erkekKaban' => $this->childCategory($erkek, 'Kaban', 'kaban'),
            ];
        }
    
        private function rootCategory(string $name, string $slug): Category
        {
            return Category::create(['name' => $name, 'slug' => $slug, 'is_active' => true]);
        }
}