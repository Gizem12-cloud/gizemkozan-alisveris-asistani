<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class CatalogEvalCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_eval_reports_score_and_lists_failed_sentences(): void
    {
        $store = $this->createStore();
        $kadin = $this->storeCategory($store, 'Kadın', 'ornek-kategori-1');
        $ust = $this->storeCategory($store, 'Üst Giyim', 'ornek-kategori-1-1', $kadin);
        $gomlek = $this->storeCategory($store, 'Gömlek', 'ornek-kategori-1-1-2', $ust);
        Product::create([
            'store_id' => $store->id,
            'category_id' => $gomlek->id,
            'name' => 'Beyaz Gömlek',
            'slug' => 'beyaz-gomlek',
            'description' => 'Beyaz Gömlek',
            'price' => 799,
            'stock' => 1,
            'brand' => 'T-Soft',
            'is_active' => true,
        ]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $file = $this->evalFile([
            ['message' => 'gömlek arıyorum', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],
            ['message' => 'kot pantolon arıyorum', 'expect' => ['category' => 'Kadın > Alt Giyim > Pantolon']],
        ]);

        $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
            ->expectsOutputToContain('1/2')
            ->expectsOutputToContain('kot pantolon arıyorum')
            ->assertSuccessful();
    }

    public function test_eval_fails_when_sentence_file_is_missing(): void
    {
        $store = $this->createStore();

        $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => '/olmayan/dosya.json'])
            ->assertFailed();
    }

        // --- Botun kararı (mergeState → decideNextStep), üç sonuç, asks_question, --sadece-skor (05 devamı) ---

        public function test_eval_counts_correct_wrong_and_deferred_separately(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->evalFile([
                ['message' => 'tişört arıyorum', 'expect' => ['category' => 'Kadın > Üst Giyim > Tişört']],         // ✓ ürün gösterdi, doğru kategori
                ['message' => 'tişört lazım', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],            // ✗ başka kategoride ürün gösterdi
                ['message' => 'gömlek arıyorum', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],         // ↷ Kadın/Erkek sorusu, beklenen seçeneklerde
                ['message' => 'kot pantolon arıyorum', 'expect' => ['category' => 'Kadın > Alt Giyim > Pantolon']], // ↷ karar yok
            ]);
    
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->expectsOutputToContain('✗ YANLIŞ 2. "tişört lazım"')
                ->expectsOutputToContain('↷ ertelendi 3. "gömlek arıyorum"')
                ->expectsOutputToContain('↷ ertelendi 4. "kot pantolon arıyorum"')
                ->expectsOutputToContain('YANLIŞ: 1')
                ->expectsOutputToContain('Doğru: 1/4')
                ->expectsOutputToContain('Ertelendi: 2')
                ->assertSuccessful();
        }
    
        public function test_category_found_where_none_expected_is_wrong(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->evalFile([
                ['message' => 'merhaba', 'expect' => ['category' => null]],       // ✓ karar yok
                ['message' => 'tişört var mı', 'expect' => ['category' => null]], // ✗ ürün gösterdi
                ['message' => 'gömlek var mı', 'expect' => ['category' => null]], // ✗ soru sordu
            ]);
    
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->expectsOutputToContain('YANLIŞ: 2')
                ->expectsOutputToContain('Doğru: 1/3')
                ->expectsOutputToContain('Ertelendi: 0')
                ->assertSuccessful();
        }
    
        public function test_asks_question_passes_when_bot_asks(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->evalFile([
                ['message' => 'gömlek arıyorum', 'expect' => ['asks_question' => true]],       // ✓ birden fazla aday (Kadın / Erkek)
                ['message' => 'tişört arıyorum', 'expect' => ['asks_question' => true]],       // ✗ sormadan ürün gösterdi
                ['message' => 'kot pantolon arıyorum', 'expect' => ['asks_question' => true]], // ↷ karar yok
                ['message' => 'kadın ayakkabı', 'expect' => ['asks_question' => true]],        // ✓ tek aday ama alt kategorisi var (Spor / Bot)
            ]);
    
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->expectsOutputToContain('✗ YANLIŞ 2. "tişört arıyorum"')
                ->expectsOutputToContain('↷ ertelendi 3. "kot pantolon arıyorum"')
                ->expectsOutputToContain('YANLIŞ: 1')
                ->expectsOutputToContain('Doğru: 2/4')
                ->expectsOutputToContain('Ertelendi: 1')
                ->assertSuccessful();
        }
    
        public function test_question_is_deferred_only_when_expected_category_is_in_its_branch(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->evalFile([
                ['message' => 'gömlek arıyorum', 'expect' => ['category' => 'Kadın > Üst Giyim > Tişört']],  // ✗ Kadın/Erkek Gömlek sorusu, Tişört dalı yok
                ['message' => 'kadın ayakkabı', 'expect' => ['category' => 'Kadın > Ayakkabı > Bot']],       // ↷ Spor/Bot sorusu, Bot o dalda
                ['message' => 'kadın ayakkabı', 'expect' => ['category' => 'Kadın > Ayakkabı']],             // ↷ kategori bulundu ama ürün değil soru
                ['message' => 'kadın ayakkabı', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],   // ✗ yanlış dalda soru
            ]);
    
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->expectsOutputToContain('✗ YANLIŞ 1. "gömlek arıyorum"')
                ->expectsOutputToContain('↷ ertelendi 2. "kadın ayakkabı"')
                ->expectsOutputToContain('✗ YANLIŞ 4. "kadın ayakkabı"')
                ->expectsOutputToContain('YANLIŞ: 2')
                ->expectsOutputToContain('Doğru: 0/4')
                ->expectsOutputToContain('Ertelendi: 2')
                ->assertSuccessful();
        }
    
        public function test_invalid_asks_question_expectations_stop_before_running(): void
        {
            $store = $this->shirtStore();
    
            foreach ([
                ['asks_question' => false],
                ['asks_question' => 'evet'],
                ['asks_question' => true, 'category' => 'Kadın > Üst Giyim > Gömlek'], // ikisi birlikte çelişir
            ] as $expect) {
                $file = $this->evalFile([['message' => 'gömlek arıyorum', 'expect' => $expect]]);
    
                $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                    ->doesntExpectOutputToContain('Doğru:')
                    ->assertFailed();
            }
        }
    
        public function test_sadece_skor_prints_counts_but_no_sentence_or_expectation(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->evalFile([
                ['message' => 'tişört lazım', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],            // ✗
                ['message' => 'kot pantolon arıyorum', 'expect' => ['category' => 'Kadın > Alt Giyim > Pantolon']], // ↷
            ]);
    
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file, '--sadece-skor' => true])
                ->expectsOutputToContain('YANLIŞ: 1')
                ->expectsOutputToContain('Doğru: 0/2')
                ->expectsOutputToContain('Ertelendi: 1')
                ->doesntExpectOutputToContain('tişört')
                ->doesntExpectOutputToContain('pantolon')
                ->doesntExpectOutputToContain('Üst Giyim')
                ->doesntExpectOutputToContain('Alt Giyim')
                ->assertSuccessful();
        }
    
        public function test_sinav_file_is_always_score_only(): void
        {
            $store = $this->shirtStore();
            $this->forbidOllama();
            $file = $this->sinavFile([
                ['message' => 'tişört lazım', 'expect' => ['category' => 'Kadın > Üst Giyim > Gömlek']],
            ]);
    
            // --sadece-skor verilmese de sınav dosyasının içeriği ekrana çıkmaz (CLAUDE.md kuralının güvencesi).
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->expectsOutputToContain('YANLIŞ: 1')
                ->doesntExpectOutputToContain('tişört')
                ->doesntExpectOutputToContain('Gömlek')
                ->assertSuccessful();
        }
    
    // 06 Tur 7: eval'de sepete ekleme niyeti. add_to_cart: true/false — bot ilk mesajda bu cümleyi sepete ekleme
    // isteği sayıyor mu (sayfa bağlamı ve gösterilmiş ürün yok). quantity: tanınan adet (sadece add_to_cart true ile).
    public function test_add_to_cart_expectation_checks_the_intent(): void
    {
        $store = $this->shirtStore();
        $this->forbidOllama();
        $file = $this->evalFile([
            ['message' => 'bunu sepete ekle', 'expect' => ['add_to_cart' => true]],                                                 // ✓
            ['message' => 'kadın gömlek almak istiyorum', 'expect' => ['add_to_cart' => false, 'category' => 'Kadın > Üst Giyim > Gömlek']], // ✓ arama sürer
            ['message' => 'gömlek arıyorum', 'expect' => ['add_to_cart' => true]],                                                  // ✗ niyet yok
            ['message' => 'iki tane alayım', 'expect' => ['add_to_cart' => true, 'quantity' => 2]],                                 // ✓
        ]);

        $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
            ->expectsOutputToContain('✗ YANLIŞ 3. "gömlek arıyorum"')
            ->expectsOutputToContain('YANLIŞ: 1')
            ->expectsOutputToContain('Doğru: 3/4')
            ->assertSuccessful();
    }

    public function test_invalid_add_to_cart_expectations_stop_before_running(): void
    {
        $store = $this->shirtStore();

        foreach ([
            ['add_to_cart' => 'evet'],
            ['quantity' => 2],                         // add_to_cart true olmadan adet anlamsız
            ['add_to_cart' => false, 'quantity' => 2],
            ['add_to_cart' => true, 'quantity' => 0],
            ['add_to_cart' => true, 'quantity' => 11],
        ] as $expect) {
            $file = $this->evalFile([['message' => 'sepete ekle', 'expect' => $expect]]);

            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
                ->doesntExpectOutputToContain('Doğru:')
                ->assertFailed();
        }
    }
    private function createStore(): Store
    {
        return Store::create([
            'name' => 'Mağaza A',
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
        ]);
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

    // Gerçek cümle dosyası Gizem'de, git dışında; testte geçici dosya kullanılır.
    private function evalFile(array $cases): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eval').'.json';
        file_put_contents($path, json_encode($cases, JSON_UNESCAPED_UNICODE));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

        // Kadın > Üst Giyim > Gömlek + Tişört, Erkek > Üst Giyim > Gömlek, Kadın > Ayakkabı > Spor Ayakkabı + Bot:
    // "gömlek" iki aday (soru), "tişört" tek yaprak (ürün), "kadın ayakkabı" tek aday + alt kategori (soru).
    private function shirtStore(): Store
    {
        $store = $this->createStore();
        $kadin = $this->storeCategory($store, 'Kadın', 'kadin');
        $kadinUst = $this->storeCategory($store, 'Üst Giyim', 'kadin-ust-giyim', $kadin);
        $this->storeCategory($store, 'Gömlek', 'kadin-gomlek', $kadinUst);
        $this->storeCategory($store, 'Tişört', 'kadin-tisort', $kadinUst);
        $erkek = $this->storeCategory($store, 'Erkek', 'erkek');
        $erkekUst = $this->storeCategory($store, 'Üst Giyim', 'erkek-ust-giyim', $erkek);
        $this->storeCategory($store, 'Gömlek', 'erkek-gomlek', $erkekUst);
        $ayakkabi = $this->storeCategory($store, 'Ayakkabı', 'kadin-ayakkabi', $kadin);
        $this->storeCategory($store, 'Spor Ayakkabı', 'kadin-spor-ayakkabi', $ayakkabi);
        $this->storeCategory($store, 'Bot', 'kadin-bot', $ayakkabi);

        return $store;
    }

    private function forbidOllama(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }

    // Adı "sinav" ile başlayan geçici dosya (komut bu dosyalarda her zaman sadece skor yazar).
    private function sinavFile(array $cases): string
    {
        $path = sys_get_temp_dir().'/sinav-'.Str::lower(Str::random(8)).'.json';
        file_put_contents($path, json_encode($cases, JSON_UNESCAPED_UNICODE));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }
}