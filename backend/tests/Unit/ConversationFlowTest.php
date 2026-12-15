<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Concerns\CreatesCatalogTrees;

class ConversationFlowTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;
    use CreatesCatalogTrees;

    // --- mergeState: temel birleştirme (dilim 1) ---

    public function test_merge_state_starts_empty_state_from_first_message_filters(): void
    {
        $category = Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $tools = $this->storeTools();

        $filters = $tools->extractFilters('tişört arıyorum');
        $state = $tools->mergeState($this->emptyState(), $filters, 'tişört arıyorum');

        $this->assertCount(1, $state['category_candidates']);
        $this->assertSame($category->id, $state['category_candidates'][0]['id']);
        $this->assertNull($state['brand']);
        $this->assertNull($state['max_price']);
        $this->assertSame([], $state['asked_types']);
        $this->assertNull($state['pending_question']);
    }

    public function test_merge_state_keeps_category_when_second_message_only_adds_price(): void
    {
        $category = Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('tişört arıyorum'), 'tişört arıyorum');
        $state = $tools->mergeState($state, $tools->extractFilters('1000 TL altı'), '1000 TL altı');

        $this->assertCount(1, $state['category_candidates']);
        $this->assertSame($category->id, $state['category_candidates'][0]['id']);
        $this->assertSame(1000.0, $state['max_price']);
    }

    public function test_merge_state_resets_everything_when_user_requests_different_category(): void
    {
        Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $sporAyakkabi = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'spor-ayakkabi', 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('tişört arıyorum'), 'tişört arıyorum');
        $state = $tools->mergeState($state, $tools->extractFilters('1000 TL altı'), '1000 TL altı');
        $state = $tools->mergeState($state, $tools->extractFilters('spor ayakkabı istiyorum'), 'spor ayakkabı istiyorum');

        $this->assertCount(1, $state['category_candidates']);
        $this->assertSame($sporAyakkabi->id, $state['category_candidates'][0]['id']);
        $this->assertNull($state['max_price']);
    }

    public function test_merge_state_resets_on_bastan_basla_phrase(): void
    {
        Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState(
            $this->emptyState(),
            $tools->extractFilters('kadın tişört, 500 TL altı'),
            'kadın tişört, 500 TL altı'
        );
        $state = $tools->mergeState($state, $tools->extractFilters('baştan başla'), 'baştan başla');

        $this->assertSame([], $state['category_candidates']);
        $this->assertNull($state['max_price']);
        $this->assertNull($state['brand']);
        $this->assertNull($state['color']);
        $this->assertNull($state['pending_question']);
        $this->assertSame([], $state['asked_types']);
    }

    // --- decideNextStep: tek aday, varyasyon yok (dilim 1 / 4a'nın karar-fonksiyonu karşılığı) ---

    public function test_decide_next_step_shows_products_directly_when_single_category_has_no_variation(): void
    {
        $headphones = Category::create(['name' => 'Kulaklık', 'slug' => 'kulaklik', 'is_active' => true]);
        $this->createProduct($headphones, 'Sony Kablosuz Kulaklık');
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('kulaklık arıyorum'), 'kulaklık arıyorum');
        $result = $tools->decideNextStep($state);

        $this->assertSame('show_products', $result['action']);
        $this->assertSame([$headphones->id], $result['filters']['category_ids']);
    }

    // --- decideNextStep: ağaçtan sorular (dilim 2) ---

    public function test_decide_next_step_asks_gender_question_for_two_branch_same_name_category(): void
    {
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        $erkekTshirt = Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('tişört arıyorum'), 'tişört arıyorum');
        $result = $tools->decideNextStep($state);

        $this->assertSame('ask_question', $result['action']);
        $this->assertSame('gender', $result['question']['type']);

        $byLabel = collect($result['question']['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
        $this->assertSame([$kadinTshirt->id], $byLabel['Kadın']['value']);
        $this->assertSame([$erkekTshirt->id], $byLabel['Erkek']['value']);
    }

    public function test_decide_next_step_extracts_gender_label_from_compound_category_name(): void
    {
        $kadinAyakkabi = Category::create(['name' => 'Kadın Ayakkabı', 'slug' => 'kadin-ayakkabi', 'is_active' => true]);
        $erkekAyakkabi = Category::create(['name' => 'Erkek Ayakkabı', 'slug' => 'erkek-ayakkabi', 'is_active' => true]);
        $kadinSpor = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'kadin-spor-ayakkabi', 'parent_id' => $kadinAyakkabi->id, 'is_active' => true]);
        $erkekSpor = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'erkek-spor-ayakkabi', 'parent_id' => $erkekAyakkabi->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('spor ayakkabı arıyorum'), 'spor ayakkabı arıyorum');
        $result = $tools->decideNextStep($state);

        $this->assertSame('ask_question', $result['action']);
        $byLabel = collect($result['question']['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
        $this->assertSame([$kadinSpor->id], $byLabel['Kadın']['value']);
        $this->assertSame([$erkekSpor->id], $byLabel['Erkek']['value']);
    }

    public function test_decide_next_step_moves_to_products_after_gender_resolves_single_category(): void
    {
        $erkekTshirt = Category::create(['name' => 'Erkek Tişört', 'slug' => 'erkek-tisort-leaf', 'is_active' => true]);
        $this->createProduct($erkekTshirt, 'DeFacto Erkek Tişört');
        $tools = $this->storeTools();

        $state = array_merge($this->emptyState(), [
            'category_candidates' => [['id' => $erkekTshirt->id, 'name' => 'Erkek Tişört']],
            'asked_types' => ['gender'],
        ]);

        $result = $tools->decideNextStep($state);

        $this->assertSame('show_products', $result['action']);
        $this->assertSame([$erkekTshirt->id], $result['filters']['category_ids']);
    }

    public function test_decide_next_step_respects_three_question_cap_even_with_remaining_candidates(): void
    {
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        $erkekTshirt = Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $state = array_merge($this->emptyState(), [
            'category_candidates' => [
                ['id' => $kadinTshirt->id, 'name' => 'Tişört'],
                ['id' => $erkekTshirt->id, 'name' => 'Tişört'],
            ],
            'asked_types' => ['gender', 'subtype', 'size'],
        ]);

        $result = $tools->decideNextStep($state);

        $this->assertSame('show_products', $result['action']);
        $this->assertEqualsCanonicalizing([$kadinTshirt->id, $erkekTshirt->id], $result['filters']['category_ids']);
    }

    // --- (a) ilk mesajda zaten söylenen özellik tekrar sorulmaz ---

    public function test_kadin_tisort_message_skips_gender_question_when_already_specified(): void
    {
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('kadın tişört'), 'kadın tişört');

        $this->assertCount(1, $state['category_candidates']);
        $this->assertSame($kadinTshirt->id, $state['category_candidates'][0]['id']);

        // Sadece state'in daraldığını değil, botun bu daralmayla soru SORMADIĞINI da doğrula.
        $result = $tools->decideNextStep($state);
        $this->assertSame('show_products', $result['action']);
        $this->assertSame([$kadinTshirt->id], $result['filters']['category_ids']);
    }

    public function test_kadin_spor_ayakkabi_message_skips_gender_question_when_already_specified(): void
{
    $ayakkabiCanta = Category::create(['name' => 'Ayakkabı & Çanta', 'slug' => 'ayakkabi-canta-2', 'is_active' => true]);
    $kadinAyakkabi = Category::create(['name' => 'Kadın Ayakkabı', 'slug' => 'ayakkabi-canta-2-kadin', 'parent_id' => $ayakkabiCanta->id, 'is_active' => true]);
    $erkekAyakkabi = Category::create(['name' => 'Erkek Ayakkabı', 'slug' => 'ayakkabi-canta-2-erkek', 'parent_id' => $ayakkabiCanta->id, 'is_active' => true]);
    $kadinSpor = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'ayakkabi-canta-2-kadin-spor', 'parent_id' => $kadinAyakkabi->id, 'is_active' => true]);
    Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'ayakkabi-canta-2-erkek-spor', 'parent_id' => $erkekAyakkabi->id, 'is_active' => true]);
    $tools = $this->storeTools();

    // "spor" kelimesi "kadın" ile "ayakkabı" arasına giriyor — düz tam-isim
    // substring kontrolü ("kadın ayakkabı" bitişik) burada kırılır, kelime
    // bazlı + ortak-kelime-eleme mantığı gerekiyor (bkz. STATE.md → Ara tur, madde 1).
    $state = $tools->mergeState(
        $this->emptyState(),
        $tools->extractFilters('kadın spor ayakkabı arıyorum'),
        'kadın spor ayakkabı arıyorum'
    );

    $this->assertCount(1, $state['category_candidates']);
    $this->assertSame($kadinSpor->id, $state['category_candidates'][0]['id']);

    $result = $tools->decideNextStep($state);
    $this->assertSame('show_products', $result['action']);
    $this->assertSame([$kadinSpor->id], $result['filters']['category_ids']);
}
    // --- (b) "ayakkabı" gibi tam ad eşleşmesi olmayan kelimeler: yedek aday bulma ---

    public function test_ayakkabi_fallback_candidates_ask_gender_question(): void
    {
        $parent = Category::create(['name' => 'Ayakkabı & Çanta', 'slug' => 'ayakkabi-canta', 'is_active' => true]);
        $kadinAyakkabi = Category::create(['name' => 'Kadın Ayakkabı', 'slug' => 'kadin-ayakkabi', 'parent_id' => $parent->id, 'is_active' => true]);
        $erkekAyakkabi = Category::create(['name' => 'Erkek Ayakkabı', 'slug' => 'erkek-ayakkabi', 'parent_id' => $parent->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $filters = $tools->extractFilters('ayakkabı getir');

        // Ata düğüm ("Ayakkabı & Çanta") da "ayakkabı" kelimesini içeriyor ama
        // başka bir adayın atası olduğu için elenmeli — sadece 2 yaprak kalmalı.
        $this->assertEqualsCanonicalizing(
            [$kadinAyakkabi->id, $erkekAyakkabi->id],
            array_column($filters['category_candidates'], 'id')
        );

        $state = $tools->mergeState($this->emptyState(), $filters, 'ayakkabı getir');
        $result = $tools->decideNextStep($state);

        $this->assertSame('ask_question', $result['action']);
        $byLabel = collect($result['question']['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
    }

    // --- (c) tek aday ama çocukları var: alt kategori sorusu ---

    public function test_canta_single_candidate_with_children_asks_subtype_question(): void
    {
        $canta = Category::create(['name' => 'Çanta', 'slug' => 'canta', 'is_active' => true]);
        $sirtCantasi = Category::create(['name' => 'Sırt Çantası', 'slug' => 'canta-sirt', 'parent_id' => $canta->id, 'is_active' => true]);
        $elCantasi = Category::create(['name' => 'El Çantası', 'slug' => 'canta-el', 'parent_id' => $canta->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('çanta arıyorum'), 'çanta arıyorum');
        $result = $tools->decideNextStep($state);

        $this->assertSame('ask_question', $result['action']);
        $this->assertSame('subtype', $result['question']['type']);
        $byLabel = collect($result['question']['options'])->keyBy('label');
        $this->assertEqualsCanonicalizing(['Sırt Çantası', 'El Çantası'], $byLabel->keys()->all());
        $this->assertSame([$sirtCantasi->id], $byLabel['Sırt Çantası']['value']);
        $this->assertSame([$elCantasi->id], $byLabel['El Çantası']['value']);
    }

    // --- (d) bekleyen soru cevabı state'i sıfırlamaz (mergeState önceliği) ---

    public function test_merge_state_pending_gender_question_answer_does_not_reset_state(): void
    {
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'kadin', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'erkek', 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        $erkekTshirt = Category::create(['name' => 'Tişört', 'slug' => 'erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);
        $tools = $this->storeTools();

        $pendingQuestion = [
            'type' => 'gender',
            'text' => 'Hangisine bakıyorsun: Kadın / Erkek?',
            'options' => [
                ['label' => 'Kadın', 'value' => [$kadinTshirt->id]],
                ['label' => 'Erkek', 'value' => [$erkekTshirt->id]],
            ],
            'allow_skip' => true,
        ];

        $state = array_merge($this->emptyState(), [
            'category_candidates' => [
                ['id' => $kadinTshirt->id, 'name' => 'Tişört'],
                ['id' => $erkekTshirt->id, 'name' => 'Tişört'],
            ],
            'max_price' => 500.0,
            'pending_question' => $pendingQuestion,
        ]);

        $newState = $tools->mergeState($state, $tools->extractFilters('erkek'), 'erkek');

        // Kritik: "erkek" kelimesi DB'de ayrı bir "Erkek" kategorisiyle de eşleşiyor
        // (bu ağacın üst düğümü, id'si $erkek->id). Bekleyen soru kontrolü önce
        // çalışmazsa mergeState bunu yanlışlıkla "yeni kategori" sanıp state'i
        // sıfırlar ve üst düğüm kategori adayı olarak kalır.
        $this->assertCount(1, $newState['category_candidates']);
        $this->assertSame($erkekTshirt->id, $newState['category_candidates'][0]['id']);
        $this->assertNotSame($erkek->id, $newState['category_candidates'][0]['id']);
        $this->assertSame(500.0, $newState['max_price']);
        $this->assertNull($newState['pending_question']);
        $this->assertSame(['gender'], $newState['asked_types']);
    }

        // --- Gerçek derinlik ikizleri (sığ testler T-Soft yapısını temsil ediyor, olduğu gibi kalır) ---

        public function test_kadin_tisort_message_narrows_in_four_level_tree(): void
        {
            $tree = $this->createGiyimTree();
            $tools = $this->storeTools();
    
            // Tişört'ün direkt ebeveyni iki dalda da "Üst Giyim"; "Kadın" iki seviye yukarıda.
            $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('kadın tişört'), 'kadın tişört');
    
            $this->assertCount(1, $state['category_candidates']);
            $this->assertSame($tree['kadinTshirt']->id, $state['category_candidates'][0]['id']);
    
            $result = $tools->decideNextStep($state);
            $this->assertSame('show_products', $result['action']);
            $this->assertSame([$tree['kadinTshirt']->id], $result['filters']['category_ids']);
        }
    
        public function test_decide_next_step_asks_gender_question_in_four_level_tree(): void
        {
            $tree = $this->createGiyimTree();
            $tools = $this->storeTools();
    
            $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('tişört arıyorum'), 'tişört arıyorum');
            $result = $tools->decideNextStep($state);
    
            $this->assertSame('ask_question', $result['action']);
            $this->assertSame('gender', $result['question']['type']);
    
            // Ortak "Üst Giyim" atlanmalı, etiketler ilk AYRIŞAN düğümden gelmeli.
            $byLabel = collect($result['question']['options'])->keyBy('label');
            $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
            $this->assertSame([$tree['kadinTshirt']->id], $byLabel['Kadın']['value']);
            $this->assertSame([$tree['erkekTshirt']->id], $byLabel['Erkek']['value']);
        }
    
        public function test_decide_next_step_extracts_gender_label_in_three_level_compound_tree(): void
        {
            $tree = $this->createShoeTree();
            $tools = $this->storeTools();
    
            $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('spor ayakkabı arıyorum'), 'spor ayakkabı arıyorum');
            $result = $tools->decideNextStep($state);
    
            $this->assertSame('ask_question', $result['action']);
            $byLabel = collect($result['question']['options'])->keyBy('label');
            $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
            $this->assertSame([$tree['kadinSpor']->id], $byLabel['Kadın']['value']);
            $this->assertSame([$tree['erkekSpor']->id], $byLabel['Erkek']['value']);
        }
    
        public function test_ayakkabi_fallback_in_real_depth_tree_keeps_gender_level_candidates(): void
        {
            $tree = $this->createShoeTree();
            $tools = $this->storeTools();
    
            $filters = $tools->extractFilters('ayakkabı getir');
    
            // "ayakkabı" kelimesi kökte, ara düğümlerde ve yapraklarda (Spor/Topuklu/Klasik) geçiyor.
            // Beklenen: cinsiyet seviyesindeki iki düğüm — yapraklar değil (bkz. STATE.md → Ara tur).
            $this->assertEqualsCanonicalizing(
                [$tree['kadinAyakkabi']->id, $tree['erkekAyakkabi']->id],
                array_column($filters['category_candidates'], 'id')
            );
    
            $state = $tools->mergeState($this->emptyState(), $filters, 'ayakkabı getir');
            $result = $tools->decideNextStep($state);
    
            $this->assertSame('ask_question', $result['action']);
            $byLabel = collect($result['question']['options'])->keyBy('label');
            $this->assertEqualsCanonicalizing(['Kadın', 'Erkek'], $byLabel->keys()->all());
        }
    
        // --- Renk kararı v2: hafızada kategori varsa renk sadece filtre ---
    
        public function test_color_followup_keeps_existing_candidate_and_adds_color_filter(): void
        {
            $giyim = $this->createGiyimTree();
            $shoes = $this->createShoeTree();
            $this->createColoredProduct($shoes['kadinSpor'], 'Sarı Kadın Spor Ayakkabı', 'Sarı');
            $this->createColoredProduct($giyim['kadinTshirt'], 'Sarı Kadın Tişört', 'Sarı');
            $tools = $this->storeTools();
    
            $state = $tools->mergeState(
                $this->emptyState(),
                $tools->extractFilters('kadın spor ayakkabı arıyorum'),
                'kadın spor ayakkabı arıyorum'
            );
            $state = $tools->mergeState($state, $tools->extractFilters('sarı olsun'), 'sarı olsun');
    
            // Sarı ürün Tişört'te de var; ama hafızada kategori olduğu için adaylar renkten
            // yeniden türetilmemeli, renk sadece filtre olarak eklenmeli.
            $this->assertCount(1, $state['category_candidates']);
            $this->assertSame($shoes['kadinSpor']->id, $state['category_candidates'][0]['id']);
            $this->assertSame('Sarı', $state['color']);
        }

    private function emptyState(): array
    {
        return [
            'category_candidates' => [],
            'brand' => null,
            'brand_is_fuzzy' => false,
            'color' => null,
            'min_price' => null,
            'max_price' => null,
            'pending_question' => null,
            'asked_types' => [],
        ];
    }

    private function createProduct(Category $category, string $name): Product
    {
        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'description' => $name,
            'price' => 500,
            'stock' => 5,
            'brand' => 'Test',
            'color' => 'Siyah',
            'is_active' => true,
        ]);
    }

    public function test_color_after_brand_and_price_derives_only_categories_with_matching_products(): void
    {
        $giyim = $this->createGiyimTree();
        $shoes = $this->createShoeTree();
        $this->createColoredProduct($shoes['kadinSpor'], 'Nike Kadın Spor Ayakkabı', 'Siyah', 500, 'Nike');
        $this->createColoredProduct($giyim['kadinTshirt'], 'Koton Kadın Tişört', 'Siyah', 500, 'Koton');
        $this->createColoredProduct($shoes['erkekSpor'], 'Nike Erkek Spor Ayakkabı', 'Beyaz', 500, 'Nike');
        $this->createColoredProduct($giyim['erkekTshirt'], 'Nike Erkek Tişört', 'Siyah', 5000, 'Nike');
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('nike 1000 tl altı'), 'nike 1000 tl altı');
        $state = $tools->mergeState($state, $tools->extractFilters('siyah olsun'), 'siyah olsun');

        // Koton tişört (marka), beyaz Nike (renk), 5000 TL'lik Nike tişört (fiyat) elenir.
        $this->assertSame([$shoes['kadinSpor']->id], array_column($state['category_candidates'], 'id'));
        $this->assertSame('Siyah', $state['color']);
    }
    public function test_color_word_inside_another_word_does_not_derive_candidates(): void
    {
        $banyo = Category::create(['name' => 'Banyo Tekstili', 'slug' => 'banyo-tekstili', 'is_active' => true]);
        $this->createColoredProduct($banyo, 'Krem Havlu', 'Krem');
        $tools = $this->storeTools();

        $state = $tools->mergeState($this->emptyState(), $tools->extractFilters('el kremi arıyorum'), 'el kremi arıyorum');

        $this->assertSame([], $state['category_candidates']);
    }

    public function test_multiple_candidates_sharing_same_first_diverging_node_merge_into_one_option(): void
{
    $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim-merge-test', 'is_active' => true]);
    $etek = Category::create(['name' => 'Etek', 'slug' => 'giyim-merge-test-etek', 'parent_id' => $giyim->id, 'is_active' => true]);
    $mont = Category::create(['name' => 'Mont', 'slug' => 'giyim-merge-test-mont', 'parent_id' => $giyim->id, 'is_active' => true]);

    $ayakkabiCanta = Category::create(['name' => 'Ayakkabı & Çanta', 'slug' => 'ayakkabi-canta-merge-test', 'is_active' => true]);
    $sirtCantasi = Category::create(['name' => 'Sırt Çantası', 'slug' => 'ayakkabi-canta-merge-test-sirt', 'parent_id' => $ayakkabiCanta->id, 'is_active' => true]);

    $this->createColoredProduct($etek, 'Siyah Etek', 'Siyah');
    $this->createColoredProduct($mont, 'Siyah Mont', 'Siyah');
    $this->createColoredProduct($sirtCantasi, 'Siyah Sırt Çantası', 'Siyah');

    $tools = $this->storeTools();

    $state = $tools->mergeState(
        $this->emptyState(),
        $tools->extractFilters('siyah ürün var mı'),
        'siyah ürün var mı'
    );
    $result = $tools->decideNextStep($state);

    $this->assertSame('ask_question', $result['action']);

    // Etek + Mont, Giyim'in altında farklı isimli 2 aday — TEK seçeneğe ("Giyim") birleşmeli.
    // Sırt Çantası, Ayakkabı & Çanta altında TEK aday — kendi adıyla ayrı seçenek kalmalı.
    $byLabel = collect($result['question']['options'])->keyBy('label');
    $this->assertEqualsCanonicalizing(['Giyim', 'Sırt Çantası'], $byLabel->keys()->all());
    $this->assertEqualsCanonicalizing([$etek->id, $mont->id], $byLabel['Giyim']['value']);
    $this->assertSame([$sirtCantasi->id], $byLabel['Sırt Çantası']['value']);
}
}