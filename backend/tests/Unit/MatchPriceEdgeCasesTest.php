<?php

namespace Tests\Unit;

use Tests\Concerns\UsesTestStore;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchPriceEdgeCasesTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestStore;

    // --- Ara tur (2026-09-24): ondalık virgüllü "bin" ifadeleri ---

    public function test_matchprice_ondalik_virgullu_bin_max_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('2,5 bine kadar ürün');
        $this->assertNull($result['min']);
        $this->assertSame(2500.0, $result['max']);
    }

    public function test_matchprice_ondalik_virgullu_bin_min_ifadesini_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('1,5 bin lira üstü ürün');
        $this->assertSame(1500.0, $result['min']);
        $this->assertNull($result['max']);
    }

    // --- Ara tur: "X ile Y TL arasında" — matchPriceRange()'in "ile" dalındaki
    // capture-group kayması yüzünden bu şu an min=0.0/max=500.0 döner ---

    public function test_matchprice_ile_arasinda_ifadesini_dogru_cozer(): void
    {
        $result = ($this->storeTools())->matchPrice('500 ile 1000 TL arasında ürünler');
        $this->assertSame(500.0, $result['min']);
        $this->assertSame(1000.0, $result['max']);
    }
    // --- Ara tur: virgülden sonra TAM 3 hane → binlik ayraç (madde 4, karar 2026-09-25) ---

public function test_matchprice_virgullu_binlik_ayiraciyla_max_ifadesini_cozer(): void
{
    $result = ($this->storeTools())->matchPrice('1,500 TL altı ürünler');
    $this->assertNull($result['min']);
    $this->assertSame(1500.0, $result['max']);
}

public function test_matchprice_virgullu_binlik_ayiraciyla_min_ifadesini_cozer(): void
{
    $result = ($this->storeTools())->matchPrice('2,500 lira üstü ürünler');
    $this->assertSame(2500.0, $result['min']);
    $this->assertNull($result['max']);
}

public function test_matchprice_virgullu_iki_haneli_ondalik_max_ifadesini_cozer(): void
{
    $result = ($this->storeTools())->matchPrice('150,50 TL altı ürünler');
    $this->assertNull($result['min']);
    $this->assertSame(150.5, $result['max']);
}

    // --- Ara tur: "civarı" / "bandında" → ±%20 aralık ---

    public function test_matchprice_civarinda_ifadesini_araliga_cevirir(): void
    {
        $result = ($this->storeTools())->matchPrice('500 TL civarında ürün');
        $this->assertSame(400.0, $result['min']);
        $this->assertSame(600.0, $result['max']);
    }

    public function test_matchprice_bandinda_ifadesini_araliga_cevirir(): void
    {
        $result = ($this->storeTools())->matchPrice('1000 lira bandında ürün');
        $this->assertSame(800.0, $result['min']);
        $this->assertSame(1200.0, $result['max']);
    }

    public function test_matchprice_urun_adindaki_bandi_kelimesini_yaklasik_ifade_saymaz(): void
{
    $result = ($this->storeTools())->matchPrice('koşu bandı 10 bin TL altı');
    $this->assertNull($result['min']);
    $this->assertSame(10000.0, $result['max']);
}
    // --- Ara tur: kategori adında "&" — matchCategory() ---

    public function test_matchcategory_matches_ampersand_category_without_ampersand_in_message(): void
    {
        Category::create(['name' => 'Ev & Yaşam', 'slug' => 'ev-yasam', 'is_active' => true]);
        Category::create(['name' => 'Elektronik', 'slug' => 'elektronik', 'is_active' => true]);

        $result = ($this->storeTools())->matchCategory('ev yaşam ürünleri arıyorum');

        $this->assertSame('Ev & Yaşam', $result);
    }
    public function test_matchprice_max_kelimesini_ust_sinir_sayar(): void
{
    $result = ($this->storeTools())->matchPrice('max 2000 olsun');
    $this->assertNull($result['min']);
    $this->assertSame(2000.0, $result['max']);
}

public function test_matchprice_minimum_kelimesini_alt_sinir_sayar(): void
{
    $result = ($this->storeTools())->matchPrice('minimum 500 TL');
    $this->assertSame(500.0, $result['min']);
    $this->assertNull($result['max']);
}

public function test_matchprice_mini_kelimesini_alt_sinir_saymaz(): void
{
    $result = ($this->storeTools())->matchPrice('mini etek 500 TL altı');
    $this->assertNull($result['min']);
    $this->assertSame(500.0, $result['max']);
}
}