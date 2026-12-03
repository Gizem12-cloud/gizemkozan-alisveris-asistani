<?php

namespace Tests\Feature;

use App\Knowledge\HtmlText;
use App\Models\ChatTrace;
use App\Models\Store;
use App\Services\OllamaClient;
use App\Services\SpokenNumbers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G5 (2026-12-01): mağaza bilgisi doğruluğu. Sayfa okumasında blok öğeler arasına boşluk girer, bölüm başlıkları
// parçaya girer; modelin cevabı parçalarda dayanağı yoksa (içerik kelimelerinin %60'ı — sorudaki kapsamayla aynı) ya da
// yazıyla yazılmış sayısı parçalarda yoksa kullanılmaz, alıntıya dönülür.
class RagAnswerCheckTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-rag-denetim.test';

    private const VISITOR = '5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a80';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ai.rag.min_similarity' => 0.1]);
    }

    public function test_block_elements_are_separated_and_section_headings_are_kept(): void
    {
        $page = HtmlText::extract('<html><head><title>İletişim - Mağaza</title></head><body><header>Ana sayfa</header><main>'
            .'<section class="page"><h2>İletişim Bilgileri</h2><div class="content">'
            .'<p><strong>E-Posta</strong><br>destek@ornek.test adresinden bize yazabilirsiniz.</p>'
            .'<table><tr><td><strong>Adres</strong><br>Örnek Mahallesi Test Caddesi No 1 Kadıköy</td></tr></table>'
            .'</div></section></main><footer>Tüm hakları saklıdır</footer></body></html>');

        $lines = explode("\n", $page['text']);
        $this->assertSame('İletişim Bilgileri', $lines[0]);
        $this->assertContains('E-Posta destek@ornek.test adresinden bize yazabilirsiniz.', $lines);
        $this->assertContains('Adres Örnek Mahallesi Test Caddesi No 1 Kadıköy', $lines);
        $this->assertStringNotContainsString('BilgileriE-Posta', $page['text']);
        $this->assertStringNotContainsString('Tüm hakları', $page['text']);
    }

    public function test_spoken_numbers_in_answers(): void
    {
        $this->assertSame(['14'], SpokenNumbers::spokenValues('iade suresi on dort gundur'));
        $this->assertSame(['3', '25'], SpokenNumbers::spokenValues('uc gun ya da iki bucuk hafta'));
        $this->assertSame([], SpokenNumbers::spokenValues('bir hafta icinde 750 tl ve alti'));
    }

    public function test_answer_without_support_in_the_chunks_falls_back_to_a_quote(): void
    {
        // Guard adlarını iz kaydına intent yolu yazar (gece işi 8a); cevabın kendisi iki yolda da aynı.
        config(['services.chat.router' => 'intent']);
        $store = $this->syncedJsonStore();
        $this->model("Yurtdışına gönderim var; Almanya ve Hollanda'ya da kargo yapıyoruz.");

        $reply = $this->chat($store, 'kargo ücreti ne kadar')->assertOk()->json('reply');

        $this->assertStringNotContainsString('Almanya', $reply);
        $this->assertStringStartsWith('Mağazanın Teslimat Koşulları sayfasında şöyle yazıyor: “', $reply);
        $this->assertContains('rag_output_unsupported', ChatTrace::acrossStores()->where('purpose', 'store_info')->sole()->guards ?? []);
    }

    public function test_spoken_number_missing_from_the_chunks_is_rejected_and_present_one_is_kept(): void
    {
        $store = $this->syncedJsonStore();
        $this->model('Kargo ücreti on yedi liradır.');
        $reply = $this->chat($store, 'kargo ücreti ne kadar')->assertOk()->json('reply');
        $this->assertStringNotContainsString('on yedi', $reply);
        $this->assertStringStartsWith('Mağazanın Teslimat Koşulları sayfasında şöyle yazıyor: “', $reply);

        $this->model('İade süresi on dört gündür.');
        $this->assertStringStartsWith('İade süresi on dört gündür.', (string) $this->chat($store, 'iade süresi kaç gün')->assertOk()->json('reply'));
    }

    private function model(string $answer): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => $answer]]));
    }

    private function syncedJsonStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $store->origins()->create(['origin' => self::ORIGIN]);
        $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();

        return $store;
    }

    private function chat(Store $store, string $message): TestResponse
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => $message],
            ['Origin' => self::ORIGIN]);
    }
}
