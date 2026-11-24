<?php

namespace Tests\Feature;

use App\Knowledge\Chunker;
use App\Knowledge\HtmlText;
use App\Models\ChatTrace;
use App\Models\Store;
use App\Models\StoreDocument;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Mimari revizyon 5 (2026-11-24): mağaza bilgisi (RAG). store:docs-sync sayfaları okur (T-Soft: sadece GET, mağazanın kendi
// adresi; json: yanındaki -sayfalar.json), parçalar, gömer. Widget'ta konu sorusu → en ilgili parçalar modele; cevapta kaynak
// sayfa ve bağlantı (kodla); bulunamazsa uydurmaz. Gerçek T-Soft'a ve gerçek Ollama'ya gidilmez.
class StoreKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Sahte gömme modeli kelime örtüşmesiyle benzerlik verir; gerçek modelin eşiği (0,55) burada anlamsız.
        config(['services.ai.rag.min_similarity' => 0.1]);
    }

    public function test_html_text_takes_main_content_and_drops_menus_cookie_dialog_and_footer(): void
    {
        $html = '<html><head><title>İade - Mağaza</title></head><body><header><a href="/">Ana Sayfa</a></header>'
            .'<div class="menu"><a href="/teslimat">Teslimat Koşulları</a><a href="/iade">Garanti ve İade Koşulları</a></div>'
            .'<div id="cookieModal"><p>Çerez tercihlerinizi aşağıdan yönetebilirsiniz, her kategori için açıklama var.</p></div>'
            .'<div class="content"><h1>Garanti ve İade Koşulları</h1><table><tr><td><strong>Cayma Hakkı</strong></td></tr>'
            .'<tr><td>Tüketici, teslim tarihinden itibaren 14 gün içinde cayma hakkını kullanabilir.</td></tr>'
            .'<tr><td>İade edilecek ürün kullanılmamış ve faturası ile gönderilmelidir.</td></tr></table></div>'
            .'<footer><p>Tüm hakları saklıdır, mağazamızın bütün içerikleri korunmaktadır.</p></footer></body></html>';

        $page = HtmlText::extract($html);

        $this->assertSame('Garanti ve İade Koşulları', $page['title']);
        $this->assertStringContainsString('14 gün içinde cayma hakkını', $page['text']);
        $this->assertStringContainsString('faturası ile gönderilmelidir', $page['text']);
        $this->assertStringNotContainsString('Çerez tercihlerinizi', $page['text']);
        $this->assertStringNotContainsString('Tüm hakları', $page['text']);
        $this->assertStringNotContainsString('Teslimat Koşulları', $page['text']);
    }

    public function test_chunker_keeps_headings_with_their_paragraph_and_respects_size(): void
    {
        $text = "İade süresi\nÜrünü 14 gün içinde iade edebilirsin.\n\nKargo\n".str_repeat('Uzun bir kargo cümlesi burada. ', 40);

        $chunks = Chunker::split($text, 300);

        $this->assertStringStartsWith("İade süresi\nÜrünü 14 gün", $chunks[0]);
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(300, mb_strlen($chunk));
        }
        $this->assertGreaterThan(2, count($chunks));
    }

    public function test_tsoft_docs_sync_reads_only_topic_pages_of_the_store_with_get(): void
    {
        $store = $this->createStore('tsoft', self::BASE);
        $this->fakeStoreSite();

        $this->artisan('store:docs-sync', ['store' => $store->id])->expectsOutputToContain('3 sayfa')->assertSuccessful();

        $urls = StoreDocument::acrossStores()->distinct()->orderBy('url')->pluck('url')->all();
        $this->assertSame([self::BASE.'/garanti-ve-iade-kosullari', self::BASE.'/iletisim', self::BASE.'/teslimat-kosullari'], $urls);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sozlesme') || ! str_starts_with($request->url(), self::BASE));
        $this->assertSame(['Garanti ve İade Koşulları'], StoreDocument::acrossStores()->where('url', self::BASE.'/garanti-ve-iade-kosullari')->distinct()->pluck('title')->all());
    }

    public function test_unchanged_pages_are_not_embedded_again_and_missing_pages_are_removed(): void
    {
        $store = $this->createStore('tsoft', self::BASE);
        $this->fakeStoreSite();
        $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();
        $calls = app(\App\AI\Embeddings\EmbeddingModel::class)->calls;

        $this->artisan('store:docs-sync', ['store' => $store->id])->expectsOutputToContain('0 sayfa gömüldü, 3 değişmedi')->assertSuccessful();
        $this->assertSame($calls, app(\App\AI\Embeddings\EmbeddingModel::class)->calls);

        $this->withContact = false;
        $this->artisan('store:docs-sync', ['store' => $store->id])->expectsOutputToContain('1 sayfa silindi')->assertSuccessful();
        $this->assertSame(0, StoreDocument::acrossStores()->where('url', self::BASE.'/iletisim')->count());
    }

    public function test_json_store_reads_pages_file_next_to_its_catalog(): void
    {
        $store = $this->createStore('json', 'database/catalogs/demo-giyim.json');

        $this->artisan('store:docs-sync', ['store' => $store->id])->expectsOutputToContain('5 sayfa')->assertSuccessful();

        $this->assertContains('Sıkça Sorulan Sorular', StoreDocument::acrossStores()->distinct()->pluck('title')->all());
    }

    public function test_store_question_answers_from_page_chunks_with_source_link(): void
    {
        $store = $this->syncedJsonStore();
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages, array $tools) use (&$sent) {
                $sent = ['messages' => $messages, 'tools' => $tools];

                return ['message' => ['role' => 'assistant', 'content' => 'Ürünü teslim aldığın tarihten itibaren 14 gün içinde iade edebilirsin.']];
            });
        });

        $response = $this->chat($store, 'iade süresi kaç gün');

        $response->assertOk()->assertJsonPath('products', []);
        $this->assertSame(
            "Ürünü teslim aldığın tarihten itibaren 14 gün içinde iade edebilirsin.\n\nKaynak: Garanti ve İade Koşulları — https://yerel-test-magazasi.test/garanti-ve-iade-kosullari",
            $response->json('reply'),
        );
        $this->assertSame([['title' => 'Garanti ve İade Koşulları', 'url' => 'https://yerel-test-magazasi.test/garanti-ve-iade-kosullari']], $response->json('sources'));
        $this->assertSame([], $sent['tools']);
        $this->assertStringContainsString('YALNIZCA bu parçalara dayanarak', $sent['messages'][0]['content']);
        $this->assertStringContainsString('14 gün içinde gerekçe göstermeden iade', $sent['messages'][0]['content']);
        $this->assertSame('store_info', ChatTrace::acrossStores()->sole()->purpose);
    }

    public function test_question_whose_topic_is_not_in_the_pages_is_not_answered_and_model_is_not_called(): void
    {
        $store = $this->syncedJsonStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, 'yurtdışına gönderim var mı');

        $this->assertStringStartsWith('Bu bilgiyi bulamadım; ', $response->json('reply'));
        $this->assertStringContainsString('https://yerel-test-magazasi.test/', $response->json('reply'));
    }

    public function test_model_saying_not_found_or_using_a_placeholder_gives_not_found_with_page(): void
    {
        $store = $this->syncedJsonStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'BULAMADIM']]));

        $response = $this->chat($store, 'kargo ücreti ne kadar');

        $this->assertSame('Bu bilgiyi bulamadım; Teslimat Koşulları sayfasına bakabilirsin: https://yerel-test-magazasi.test/teslimat-kosullari',
            $response->json('reply'));
    }

    public function test_invented_number_is_replaced_by_a_quote_from_the_page(): void
    {
        $store = $this->syncedJsonStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'İade süresi 30 gündür.']]));

        $reply = $this->chat($store, 'iade süresi kaç gün')->json('reply');

        $this->assertStringNotContainsString('30', $reply);
        $this->assertStringStartsWith('Mağazanın Garanti ve İade Koşulları sayfasında şöyle yazıyor: “', $reply);
        $this->assertStringContainsString('14 gün', $reply);
        $this->assertStringContainsString('Kaynak: Garanti ve İade Koşulları', $reply);
    }

    public function test_model_unavailable_falls_back_to_a_quote_with_source(): void
    {
        $store = $this->syncedJsonStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andThrow(new ConnectionException('cURL error 28: Operation timed out')));

        $reply = $this->chat($store, 'kapıda ödeme var mı')->json('reply');

        $this->assertStringContainsString('Kapıda ödemede 19,90 TL hizmet bedeli alınır.', $reply);
        $this->assertStringContainsString('Kaynak: Sıkça Sorulan Sorular', $reply);
    }

    public function test_wrapped_answer_is_unwrapped(): void
    {
        $store = $this->syncedJsonStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => '[iadeleri 14 gün içinde]']]));

        $this->assertStringStartsWith("iadeleri 14 gün içinde\n\nKaynak:", $this->chat($store, 'iade süresi kaç gün')->json('reply'));
    }

    public function test_product_search_with_topic_word_is_not_a_store_question(): void
    {
        $store = $this->syncedJsonStore();
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->chat($store, 'kargo pantolon');

        $this->assertArrayNotHasKey('sources', $response->json());
        $this->assertStringNotContainsString('Kaynak:', $response->json('reply'));
    }

    public function test_store_never_answers_from_another_stores_pages(): void
    {
        $b = $this->syncedJsonStore();
        $a = $this->createStore('tsoft', self::BASE, 'https://magaza-b.test');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['role' => 'assistant', 'content' => 'Nasıl yardımcı olabilirim?']]));

        // A'nın bilgi sayfası yok → mağaza bilgisi dalı devreye girmez (B'nin sayfaları kullanılmaz), akış modele gider.
        $response = $this->chat($a, 'iade süresi kaç gün');

        $this->assertStringNotContainsString('yerel-test-magazasi.test', $response->json('reply'));
        $this->assertSame([$b->id], StoreDocument::acrossStores()->distinct()->pluck('store_id')->all());
    }

    private function syncedJsonStore(): Store
    {
        $store = $this->createStore('json', 'database/catalogs/demo-giyim.json');
        $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();

        return $store;
    }

    // Ana sayfadaki iletişim bağlantısı $withContact'a göre (aynı sahte site, ikinci senkronda sayfa kaldırılmış gibi).
    private bool $withContact = true;

    private function fakeStoreSite(): void
    {
        $page = fn (string $title, string $body) => "<html><body><nav><a href=\"/\">Ana sayfa</a></nav><main><h1>{$title}</h1>{$body}</main></body></html>";
        $footer = fn () => '<footer><a href="/teslimat-kosullari">Teslimat Koşulları</a><a href="garanti-ve-iade-kosullari">Garanti ve İade Koşulları</a>'
            .'<a href="/uyelik-sozlesmesi">Üyelik Sözleşmesi</a>'.($this->withContact ? '<a href="'.self::BASE.'/iletisim">İletişim</a>' : '')
            .'<a href="https://baska-site.test/iade">İade (başka site)</a><a href="/urun-1">Örnek ürün</a></footer>';

        Http::fake([
            self::BASE.'/' => fn () => Http::response('<html><body><h1>Mağaza</h1>'.$footer().'</body></html>'),
            self::BASE.'/teslimat-kosullari' => Http::response($page('Teslimat Koşulları', '<p>Siparişler 2 iş günü içinde kargoya teslim edilir.</p>')),
            self::BASE.'/garanti-ve-iade-kosullari' => Http::response($page('Garanti ve İade Koşulları', '<p>Ürünü 14 gün içinde iade edebilirsin, kullanılmamış olmalı.</p>')),
            self::BASE.'/iletisim' => Http::response($page('İletişim', '<p>Müşteri hizmetleri hafta içi 09:00-18:00 arasında çalışır.</p>')),
        ]);
    }

    private function chat(Store $store, string $message): TestResponse
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => $message],
            ['Origin' => $store->origins()->value('origin')]);
    }

    private function createStore(string $platform, string $catalogUrl, string $origin = self::BASE): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => $platform, 'catalog_url' => $catalogUrl]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }
}
