<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatToolsTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;

    // --- 1b: listCategories() tam eşleşme önceliği ---

    public function test_ambiguous_canta_term_resolves_to_exact_canta_category_not_parent(): void
    {
        $parentCategory = Category::create([
            'name' => 'Ayakkabı & Çanta',
            'slug' => 'ayakkabi-canta',
            'is_active' => true,
        ]);

        $cantaCategory = Category::create([
            'name' => 'Çanta',
            'slug' => 'ayakkabi-canta-canta',
            'parent_id' => $parentCategory->id,
            'is_active' => true,
        ]);

        $result = ($this->storeTools())->execute('list_categories', ['parent' => 'çanta']);

        $this->assertSame($cantaCategory->id, $result['category']['id']);
        $this->assertSame('Çanta', $result['category']['name']);
    }

    // --- 1c: matchCategory() en uzun (en spesifik) eşleşme ---

    public function test_sirt_cantasi_matches_specific_leaf_not_broad_canta(): void
    {
        $canta = Category::create([
            'name' => 'Çanta',
            'slug' => 'canta',
            'is_active' => true,
        ]);

        Category::create([
            'name' => 'Sırt Çantası',
            'slug' => 'canta-sirt-cantasi',
            'parent_id' => $canta->id,
            'is_active' => true,
        ]);

        $match = ($this->storeTools())->matchCategory('sırt çantası bakıyorum');

        $this->assertSame('Sırt Çantası', $match);
    }

    // --- 1d: matchBrandFuzzy() gerçek renkleri marka adaylarından hariç tutuyor ---
    // Kök kanıt: levenshtein('kara','zara') = 1 — hiçbir eşik değeri bunu eleyemez,
    // sadece 'kara'nın gerçek bir DB rengi olarak hariç tutulması çözer.

    public function test_kara_color_word_does_not_fuzzy_match_zara_brand(): void
    {
        $category = Category::create([
            'name' => 'Giyim',
            'slug' => 'giyim',
            'is_active' => true,
        ]);

        $this->createProduct($category, 'Zara Tişört', 'Zara', 'Beyaz');
        $this->createProduct($category, 'DeFacto Tişört', 'DeFacto', 'Kara');

        $match = ($this->storeTools())->matchBrandFuzzy('kara renkli bir ürün öner');

        $this->assertNull($match);
    }

    // --- extractFilters() ---

    public function test_canta_message_extracts_category_candidate_not_zara_brand(): void
    {
        $topCategory = Category::create([
            'name' => 'Ayakkabı & Çanta',
            'slug' => 'ayakkabi-canta',
            'is_active' => true,
        ]);
        $cantaCategory = Category::create([
            'name' => 'Çanta',
            'slug' => 'ayakkabi-canta-canta',
            'parent_id' => $topCategory->id,
            'is_active' => true,
        ]);
        $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $this->createProduct($giyim, 'Zara Tişört', 'Zara', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('çanta neler var');

        $this->assertCount(1, $filters['category_candidates']);
        $this->assertSame($cantaCategory->id, $filters['category_candidates'][0]['id']);
        $this->assertNull($filters['brand']);
    }

    public function test_kahverengi_nike_extracts_brand_and_color(): void
    {
        $shoes = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'spor-ayakkabi', 'is_active' => true]);
        $this->createProduct($shoes, 'Nike Spor Ayakkabı Kahverengi', 'Nike', 'Kahverengi');
        $this->createProduct($shoes, 'Nike Spor Ayakkabı Siyah', 'Nike', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('kahverengi nike ayakkabı');

        $this->assertSame('Nike', $filters['brand']);
        $this->assertSame('Kahverengi', $filters['color']);
    }

    public function test_category_with_price_extracts_both(): void
    {
        $topCategory = Category::create([
            'name' => 'Ayakkabı & Çanta',
            'slug' => 'ayakkabi-canta',
            'is_active' => true,
        ]);
        $cantaCategory = Category::create([
            'name' => 'Çanta',
            'slug' => 'ayakkabi-canta-canta',
            'parent_id' => $topCategory->id,
            'is_active' => true,
        ]);

        $filters = ($this->storeTools())->extractFilters("2000 TL'ye kadar çanta arıyorum");

        $this->assertCount(1, $filters['category_candidates']);
        $this->assertSame($cantaCategory->id, $filters['category_candidates'][0]['id']);
        $this->assertSame(2000.0, $filters['max_price']);
    }

    public function test_tisort_message_returns_two_category_candidates(): void
    {
        $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'giyim-kadin', 'parent_id' => $giyim->id, 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'giyim-erkek', 'parent_id' => $giyim->id, 'is_active' => true]);
        $kadinTshirt = Category::create(['name' => 'Tişört', 'slug' => 'giyim-kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        $erkekTshirt = Category::create(['name' => 'Tişört', 'slug' => 'giyim-erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);

        $filters = ($this->storeTools())->extractFilters('tişört arıyorum');

        $this->assertCount(2, $filters['category_candidates']);
        $this->assertEqualsCanonicalizing(
            [$kadinTshirt->id, $erkekTshirt->id],
            array_column($filters['category_candidates'], 'id')
        );
    }

    // --- matchPrice() ---

    public function test_matchprice_bin_ifadesini_kadar_ile_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('2 bine kadar çanta');
        $this->assertNull($result['min']);
        $this->assertSame(2000.0, $result['max']);
    }

    public function test_matchprice_tl_ile_kadar_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice("2000 TL'ye kadar ürün");
        $this->assertNull($result['min']);
        $this->assertSame(2000.0, $result['max']);
    }

    public function test_matchprice_araligi_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('500-1000 TL arası ayakkabı');
        $this->assertSame(500.0, $result['min']);
        $this->assertSame(1000.0, $result['max']);
    }

    public function test_matchprice_ustu_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('1000 TL üstü ürünler');
        $this->assertSame(1000.0, $result['min']);
        $this->assertNull($result['max']);
    }

    public function test_matchprice_bin_lira_altinda_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('3 bin lira altı');
        $this->assertNull($result['min']);
        $this->assertSame(3000.0, $result['max']);
    }

    public function test_matchprice_lira_uzerinde_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('1500 lira üzeri');
        $this->assertSame(1500.0, $result['min']);
        $this->assertNull($result['max']);
    }

    public function test_matchprice_nokta_binlik_ayiraciyla_dogru_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice("1.500 TL'ye kadar");
        $this->assertNull($result['min']);
        $this->assertSame(1500.0, $result['max']);
    }

    public function test_matchprice_fiyat_gecmeyen_mesajda_null_doner(): void
    {
        $result = ($this->storeTools())->matchPrice('kaliteli bir ürün öner');
        $this->assertNull($result['min']);
        $this->assertNull($result['max']);
    }

    public function test_matchprice_numarayi_fiyat_sanmaz(): void
    {
        $result = ($this->storeTools())->matchPrice('42 numara ayakkabı');
        $this->assertNull($result['min']);
        $this->assertNull($result['max']);
    }

    public function test_matchprice_model_numarasini_fiyat_sanmaz(): void
    {
        $result = ($this->storeTools())->matchPrice('iPhone 15');
        $this->assertNull($result['min']);
        $this->assertNull($result['max']);
    }

    // --- v2 Karar 1: TAM marka kelime olarak aranır (substring değil), kategori adayı olsa da öncelikli ---

    public function test_nike_spor_ayakkabi_extracts_exact_brand_not_fuzzy(): void
    {
        $kadin = Category::create(['name' => 'Kadın Ayakkabı', 'slug' => 'kadin-ayakkabi', 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek Ayakkabı', 'slug' => 'erkek-ayakkabi', 'is_active' => true]);
        Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'kadin-ayakkabi-spor', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'erkek-ayakkabi-spor', 'parent_id' => $erkek->id, 'is_active' => true]);
        $this->createProduct($kadin, 'Nike Spor Ayakkabı', 'Nike', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('nike spor ayakkabı');

        $this->assertSame('Nike', $filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
        $this->assertCount(2, $filters['category_candidates']);
    }

    // --- v2 Karar 3: kategori adayı varken de bulanık marka aranır (OSA kurallarıyla) ---
    // Not: "zaraa" değil "zarra" kullanıldı — "zaraa" kelime-sınırlı tam eşleşmede bile
    // "zara"ya eşit olmadığı için artık bu örnek de bulanık yola düşer, ama "zarra"
    // (levenshtein mesafesi 1, substring değil) daha net bir fuzzy örneği.

    public function test_zarra_tisort_extracts_fuzzy_brand_with_category(): void
    {
        $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $kadin = Category::create(['name' => 'Kadın', 'slug' => 'giyim-kadin', 'parent_id' => $giyim->id, 'is_active' => true]);
        $erkek = Category::create(['name' => 'Erkek', 'slug' => 'giyim-erkek', 'parent_id' => $giyim->id, 'is_active' => true]);
        Category::create(['name' => 'Tişört', 'slug' => 'giyim-kadin-tisort', 'parent_id' => $kadin->id, 'is_active' => true]);
        Category::create(['name' => 'Tişört', 'slug' => 'giyim-erkek-tisort', 'parent_id' => $erkek->id, 'is_active' => true]);
        $this->createProduct($kadin, 'Zara Tişört', 'Zara', 'Beyaz');

        $filters = ($this->storeTools())->extractFilters('zarra tişört');

        $this->assertSame('Zara', $filters['brand']);
        $this->assertTrue($filters['brand_is_fuzzy']);
        $this->assertCount(2, $filters['category_candidates']);
    }

    // --- v2 Karar 3b: 4 harfli kelimelerde sadece transpozisyon kabul edilir,
    // sıradan ikame-tipi kelimeler (niye/ikna/sonu, levenshtein mesafesi 1 ama
    // transpozisyon değil) reddedilmeli — kategori adayı varken ---

    public function test_niye_ayakkabi_does_not_fuzzy_match_nike_with_category(): void
    {
        $category = Category::create(['name' => 'Ayakkabı', 'slug' => 'ayakkabi', 'is_active' => true]);
        $this->createProduct($category, 'Nike Ayakkabı', 'Nike', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('niye bu ayakkabı bu kadar pahalı');

        $this->assertNull($filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    public function test_ikna_ayakkabi_does_not_fuzzy_match_ikea_with_category(): void
    {
        $category = Category::create(['name' => 'Ayakkabı', 'slug' => 'ayakkabi', 'is_active' => true]);
        $this->createProduct($category, 'IKEA Ayakkabı', 'IKEA', 'Beyaz');

        $filters = ($this->storeTools())->extractFilters('ikna edici bir ayakkabı önerir misiniz');

        $this->assertNull($filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    public function test_sonu_ayakkabi_does_not_fuzzy_match_sony_with_category(): void
    {
        $category = Category::create(['name' => 'Ayakkabı', 'slug' => 'ayakkabi', 'is_active' => true]);
        $this->createProduct($category, 'Sony Ayakkabı', 'Sony', 'Gri');

        $filters = ($this->storeTools())->extractFilters('sonu itibariyle bu ayakkabı stoktan kalkacak');

        $this->assertNull($filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    // --- v2 Karar 3a/3b: OSA (Damerau-Levenshtein, sadece bitişik transpozisyon)
    // 4 harfli kelimede gerçek bir transpozisyon hatasını kabul etmeli ---

    public function test_nkie_ayakkabi_extracts_fuzzy_nike_via_transposition(): void
    {
        $category = Category::create(['name' => 'Ayakkabı', 'slug' => 'ayakkabi', 'is_active' => true]);
        $this->createProduct($category, 'Nike Ayakkabı', 'Nike', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('nkie ayakkabı');

        $this->assertSame('Nike', $filters['brand']);
        $this->assertTrue($filters['brand_is_fuzzy']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    // --- v2 Karar 3a/3c: 6 harfli "addias", OSA mesafesi 1 ile Adidas'a eşleşmeli
    // (hem transpozisyon hem 5+ harf "her türlü tek hata" kuralının aynı sonucu
    // verdiği bir örnek) ---

    public function test_addias_spor_ayakkabi_extracts_fuzzy_adidas(): void
    {
        $category = Category::create(['name' => 'Spor Ayakkabı', 'slug' => 'spor-ayakkabi', 'is_active' => true]);
        $this->createProduct($category, 'Adidas Spor Ayakkabı', 'Adidas', 'Beyaz');

        $filters = ($this->storeTools())->extractFilters('addias spor ayakkabı');

        $this->assertSame('Adidas', $filters['brand']);
        $this->assertTrue($filters['brand_is_fuzzy']);
        $this->assertCount(1, $filters['category_candidates']);
    }

    // --- v2 Karar 3c bilinen çelişki: "zarar" gerçek bir Türkçe kelime, "zara"ya
    // tek harf silmeyle 1 mesafede — saf OSA kuralı bunu eşleştirirdi, bu yüzden
    // extractFilters()'ın bulanık eşleştiricisinde ayrı bir "bilinen çakışma"
    // hariç tutma listesi (['zarar']) gerekiyor; bu test o listeyi doğruluyor.

    public function test_zarar_word_does_not_fuzzy_match_zara_brand(): void
    {
        $category = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $this->createProduct($category, 'Zara Tişört', 'Zara', 'Beyaz');

        $filters = ($this->storeTools())->extractFilters('ürün zarar görmüş mü');

        $this->assertNull($filters['brand']);
    }

    // --- v2 Karar 2: "Mavi" hem DB rengi hem Giyim markası — açık kalıp
    // ("mavi jeans" / "mavi marka") yoksa renk sayılır, marka sayılmaz ---

    public function test_mavi_tisort_treats_mavi_as_color_not_brand(): void
    {
        $category = Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $this->createProduct($category, 'Mavi Tişört', 'Mavi', 'Mavi');

        $filters = ($this->storeTools())->extractFilters('mavi tişört');

        $this->assertSame('Mavi', $filters['color']);
        $this->assertNull($filters['brand']);
    }

    public function test_mavi_jeans_tisort_treats_mavi_as_brand(): void
    {
        $category = Category::create(['name' => 'Tişört', 'slug' => 'tisort', 'is_active' => true]);
        $this->createProduct($category, 'Mavi Tişört', 'Mavi', 'Mavi');

        $filters = ($this->storeTools())->extractFilters('mavi jeans tişört');

        $this->assertSame('Mavi', $filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
    }

    // --- v2 Karar 3: bulanık marka kuralları kategori adayı OLMASA da aynı şekilde uygulanır ---

    public function test_niye_without_category_does_not_fuzzy_match_nike(): void
    {
        $category = Category::create(['name' => 'Elektronik', 'slug' => 'elektronik', 'is_active' => true]);
        $this->createProduct($category, 'Nike Ürün', 'Nike', 'Siyah');

        $filters = ($this->storeTools())->extractFilters('niye bu kadar pahalı');

        $this->assertNull($filters['brand']);
        $this->assertFalse($filters['brand_is_fuzzy']);
        $this->assertCount(0, $filters['category_candidates']);
    }

    private function createProduct(Category $category, string $name, string $brand, string $color): Product
    {
        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'description' => $name,
            'price' => 500,
            'stock' => 5,
            'brand' => $brand,
            'color' => $color,
            'is_active' => true,
        ]);
    }
}