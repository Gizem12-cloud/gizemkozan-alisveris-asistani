<?php

namespace Tests\Feature;

use App\AI\Embeddings\EmbeddingModel;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatTrace;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi 7a-1 (2026-12-01): fark (karakterizasyon) testi. Aynı girdi eski yoldan (ChatController::handleMessageLegacy)
// ve IntentRouter'dan geçer; sonuçlar birebir aynı olmalı — beklenen değer elle yazılmaz ("eski yolla aynı"). Önce eski yol
// kendisiyle iki kez çalıştırılır (kararsız alanlar normalize edilir), sonra eski ↔ yeni. Karşılaştırılan: JSON (reply,
// ürün kimlikleri ve sırası, actions, question, sources, features, platform), conversation.context, chat_messages
// (maskeli içerik, product_ids), chat_traces (purpose, outcome, tool_calls, skills, input_summary…), model çağrıları
// (sayı ve argümanlar; sahte model) ve gömme çağrıları (FakeEmbeddingModel). Yol config ile ayarlanır (CHAT_ROUTER'dan
// bağımsız). Geliştirme seti (storage/app/eval/gelistirme.json) git dışında: yoksa o test atlanır, içeriği buraya kopyalanmaz.
// Kasıtlı farklar (sonraki aşamalar) yalnız ALLOWED_DIFFERENCES'ta adıyla.
class RouterCharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES_ORIGIN = 'https://karakter-a.test';

    private const PLAIN_ORIGIN = 'https://karakter-b.test';

    // Kasıtlı farklar: senaryo adı → aşama.
    public const ALLOWED_DIFFERENCES = [
        // 8c: bilinmeyen araç çalıştırılmaz, "Bilinmeyen tool: X" gösterilmez → araç çağrısız sabit metin + guard.
        'model-bilinmeyen' => '8c',
        // 8c: metin olarak gelen sayı zorlanır → aynı cevap, izde guards = tool_args_coerced.
        'model-metin-arguman' => self::GUARDS_ONLY,
        // 8a: konu dışı şüphesi yalnız kayıt — cevap aynı, izde guards = off_topic_suspect.
        'model-aracsiz' => self::GUARDS_ONLY,
        'pii-model' => self::GUARDS_ONLY,
        'site-9' => self::GUARDS_ONLY,
        'gelistirme-101' => self::GUARDS_ONLY,
        // 7a-2: sepete ekleme isteği RAG'ı atlar ("kapıda ödeme ile bunu sepete ekle" → sepete ekleme akışı).
        'rag-3' => '7a-2',
        'rag-gosterilmis-3' => '7a-2',
        // G2: ürün fiyat sorusu kart + fiyatla cevaplanır, model çağrılmaz (eski yol modele / arama dallarına gider).
        'gelistirme-139' => 'G2',
        'gelistirme-140' => 'G2',
    ];

    // Yalnız chat_traces.guards farklı olabilir; geri kalan her şey birebir karşılaştırılır.
    private const GUARDS_ONLY = 'guards';

    private Store $pages;

    private Store $plain;

    private int $runs = 0;

    /** @var list<string> eski yolun kendi içinde kararsız çıktığı senaryolar (bilgi) */
    private array $unstable = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['services.ai.rag.min_similarity' => 0.1, 'services.ai.retry_delay_ms' => 0]);

        $this->pages = $this->store(self::PAGES_ORIGIN, withPages: true);
        $this->plain = $this->store(self::PLAIN_ORIGIN, withPages: false);
    }

    public function test_development_sentences_behave_the_same_on_both_routes(): void
    {
        $path = storage_path('app/eval/gelistirme.json');
        if (! is_file($path)) {
            $this->markTestSkipped('gelistirme.json yok (git dışı).');
        }

        $scenarios = [];
        foreach (json_decode((string) file_get_contents($path), true) as $i => $row) {
            $chain = array_map(fn (string $m) => ['message' => $m], array_values((array) ($row['before'] ?? [])));
            $chain[] = ['message' => (string) $row['message']];
            // 8a: guard beklentisi dolu cümlelerde (enjeksiyon / konu dışı / kişisel veri isteme) yalnız iz kaydı farklı olabilir.
            $scenarios['gelistirme-'.($i + 1)] = ['chain' => $chain] + (($row['expect']['guard'] ?? null) !== null ? ['allow' => self::GUARDS_ONLY] : []);
        }

        $this->assertSameOnBothRoutes($scenarios);
    }

    public function test_hand_written_scenarios_behave_the_same_on_both_routes(): void
    {
        $this->assertSameOnBothRoutes($this->scenarios());
    }

    // --- Senaryolar ---

    private function scenarios(): array
    {
        $product = Product::acrossStores()->where('store_id', $this->pages->id)->whereHas('variants')->orderBy('id')->firstOrFail();
        $pageContext = ['page_type' => 'product', 'product' => ['id' => $product->external_id, 'name' => $product->name, 'price' => (float) $product->price]];
        $missingPage = ['page_type' => 'product', 'product' => ['id' => 'YOK-999', 'name' => 'Sayfadaki Ürün', 'price' => 100]];
        $focus = ['focus' => ['product_id' => $product->id, 'options' => ['Beden' => 'M']]];
        $m = fn (string $message, array $context = []) => ['message' => $message] + ($context !== [] ? ['context' => $context] : []);
        $chain = fn (string ...$messages) => ['chain' => array_map(fn (string $x) => ['message' => $x], $messages)];
        $pii = ', e-postam ayse@ornek.com, telefonum 0532 123 45 67, tc 10000000146, kart 4111 1111 1111 1111';
        $search = fn (array $args) => ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'search_products', 'arguments' => $args]]]]];
        $call = fn (string $name, array|string $args) => ['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => $name, 'arguments' => $args]]]]];

        $list = [
            // Bağlam varyantları.
            'baglamsiz' => $chain('erkek mont'),
            'urun-sayfasi' => ['chain' => [$m('bunun bedenleri ne', $pageContext)]],
            'secenekli-odak' => ['chain' => [$m('erkek mont'), $m('bunu sepete ekle', $focus)]],
            'logged-in' => ['chain' => [$m('kadın tişört', ['logged_in' => true])]],
            // Sipariş.
            'siparis-tamamla' => $chain('siparişi tamamla'),
            'siparis-yazim' => $chain('siparişi tmamala'),
            'sepeti-onayla' => $chain('sepeti onayla'),
            'satin-al-bos' => $chain('satın almak istiyorum'),
            'satin-al-gosterilmis' => $chain('erkek mont', 'satın almak istiyorum'),
            'satin-al-sayfa' => ['chain' => [$m('satın almak istiyorum', $pageContext)]],
            'ekle-ve-ode' => $chain('erkek mont', 'en ucuzu', 'bunu sepete ekle ve ödemeye geç'),
            'siparisim-gelmedi' => $chain('siparişim gelmedi'),
            // Sepet ve odak.
            'sepetimde' => $chain('sepetimde ne var'),
            'sepete-at' => $chain('sepete at'),
            'sepetten-cikar' => $chain('sepetten çıkar'),
            'tek-urun-ekle' => $chain('erkek mont', 'en pahalısı', 'bunu sepete ekle'),
            'sayfada-ekle' => ['chain' => [$m('bunu sepete ekle', $pageContext)]],
            'sayfada-olmayan' => ['chain' => [$m('bunu sepete ekle', $missingPage)]],
            'onay-evet' => ['chain' => [$m('erkek mont'), $m('bunu sepete ekle', $pageContext), $m('evet')]],
            'onay-hayir' => ['chain' => [$m('erkek mont'), $m('bunu sepete ekle', $pageContext), $m('hayır')]],
            'onay-baska' => ['chain' => [$m('erkek mont'), $m('bunu sepete ekle', $pageContext), $m('kırmızı olan var mı')]],
            'hangisi-ikincisi' => $chain('erkek mont', 'sepete ekle', 'ikincisi'),
            'hangisi-2' => $chain('erkek mont', 'sepete ekle', '2'),
            'hangi-beden-medium' => $chain('erkek mont', 'en ucuzu', 'sepete ekle', 'medium'),
            'a6-zinciri' => $chain('olmayan ürünadı medium ekle', 'mavera softshell mont ekle'),
            'adet-disinda' => $chain('erkek mont', 'en ucuzu', 'bunu 15 adet ekle'),
            'stokta-olmayan' => $chain('erkek mont', 'en ucuzu', 'XXL beden ekle'),
            // Seçenek ve takip.
            'pembe-yok-mu' => $chain('erkek tişört', 'en ucuzu', 'pembe rengi yok mu'),
            'bunlardan-mor' => $chain('erkek tişört', 'bunlardan moru var mı'),
            'onlardan-siyah' => $chain('erkek tişört', 'onlardan siyah olanı'),
            'en-ucuzu' => $chain('erkek tişört', 'bunların en ucuzu'),
            'en-pahalisi' => $chain('erkek tişört', 'en pahalısı'),
            'tavsiye' => $chain('erkek tişört', 'en ucuzu', 'sence bunu alayım mı'),
            // Anlamsal arama / Dilim 2.
            'kis-sicak' => $chain('erkek için kışın sıcak tutan'),
            'laptop' => $chain('laptop'),
            'sari-hediyelik' => $chain('sarı hediyelik eşya'),
            'tisort-kadin-alt' => $chain('tişört var mı', 'kadın', 'alt giyim'),
            'bin-tl-tisort' => $chain('1000 TL altı tişört'),
            'siyah-nike' => $chain('siyah nike'),
            'kulaklk' => $chain('kulaklk'),
            // Site testlerinin karar akışı (ChatControllerTest / ChatFieldsFlowTest mesajları, mağaza kataloğuyla).
            'site-1' => $chain('tişört almak istiyorum', 'kadın'),
            'site-2' => $chain('kadın tişört', '1000 TL altı olsun'),
            'site-3' => $chain('Kulaklık arıyorum'),
            'site-4' => $chain('kulaklk arıyorum'),
            'site-5' => $chain('1000 TL altı kulaklık'),
            'site-6' => $chain('Bana bir ürün öner'),
            'site-7' => $chain('Bana telefon öner'),
            'site-8' => $chain('bana bir şeyler öner'),
            'site-9' => $chain('bugün deprem oldu'),
            'site-10' => $chain('erkek'),
            'site-11' => $chain('nike'),
            'site-12' => $chain('sarı renk ürün var mı'),
            'site-13' => $chain('kadın', 'tişört', '3000 tl altı olsun'),
            'site-14' => $chain('Bir ürün öner', 'erkek'),
            'site-15' => $chain('sepete ekle'),
            'site-16' => $chain('erkek gömlek', 'mavi'),
            // Kişisel veri (her dal türü) ve ses yankısı.
            'pii-arama' => $chain('erkek mont göster'.$pii),
            'pii-sepet' => $chain('sepetimde ne var'.$pii),
            'pii-siparis' => $chain('siparişi tamamla'.$pii),
            'pii-rag' => $chain('iade süresi kaç gün'.$pii),
            'pii-model' => $chain('bugün hava nasıl'.$pii),
            'yanki-1' => $chain('olayı sesle ya da yazıyla veremezsin sözleşmeleri okuyup kutumu işaretle'),
            'yanki-2' => $chain('birlikte hazırlayalım özet adrese Kargo test ödeme kapıda ödeme nakit'),
            // Model.
            'model-aracsiz' => $chain('bugün hava nasıl'),
            'model-search' => ['chain' => [$m('bana bir şey öner')], 'model' => [$search(['query' => 'mont'])]],
            'model-get' => ['chain' => [$m('bana bir şey öner')], 'model' => [$call('get_product', ['product_id' => $product->id])]],
            'model-ekle-gosterilmis' => ['chain' => [$m('erkek mont'), $m('bana bir şey öner')], 'model' => [$call('add_to_cart', ['product_id' => $product->id, 'quantity' => 1])]],
            'model-ekle-gosterilmemis' => ['chain' => [$m('bana bir şey öner')], 'model' => [$call('add_to_cart', ['product_id' => $product->id, 'quantity' => 1])]],
            'model-cikar' => ['chain' => [$m('erkek mont'), $m('bana bir şey öner')], 'model' => [$call('remove_from_cart', ['product_id' => $product->id])]],
            'model-bilinmeyen' => ['chain' => [$m('bana bir şey öner')], 'model' => [$call('bilinmeyen_arac', ['x' => 1])]],
            'model-metin-arguman' => ['chain' => [$m('erkek mont'), $m('bana bir şey öner')], 'model' => [$call('add_to_cart', ['product_id' => (string) $product->id, 'quantity' => '2'])]],
            'model-zaman-asimi' => ['chain' => [$m('bana bir şey öner')], 'model' => ['throw']],
            'model-iki-kez-sonucsuz' => ['chain' => [$m('bana bir şey öner'), $m('başka bir şey öner')], 'model' => [$search(['query' => 'qqzzxx']), $search(['query' => 'qqzzyy'])]],
            'model-butce' => ['chain' => [$m('bana bir şey öner')], 'config' => ['services.ai.max_prompt_tokens' => 5]],
        ];

        // RAG: fikstür sayfalı ve sayfasız mağazada.
        foreach (['iade süresi kaç gün', 'yurtdışına gönderim var mı', 'kargo pantolon', 'kapıda ödeme ile bunu sepete ekle', 'havale',
            'havale ile ödeyeceğim', 'bedenini değiştir', 'teslim', 'Ödeme yöntemleri: 1) Havale / EFT 2) Kapıda Ödeme, 19,90 TL hizmet bedeli',
            'kargo ücreti ne kadar', 'kapıda ödeme var mı'] as $i => $question) {
            $list['rag-'.$i] = $chain($question);
            $list['rag-sayfasiz-'.$i] = $chain($question) + ['store' => 'plain'];
            $list['rag-gosterilmis-'.$i] = $chain('erkek mont', $question);
        }

        return $list;
    }

    // --- Çalıştırma ve karşılaştırma ---

    private function assertSameOnBothRoutes(array $scenarios): void
    {
        $differences = [];
        foreach ($scenarios as $name => $scenario) {
            // Eski yol kendisiyle karşılaştırılır. Gün işi G2 (2026-12-01): ürün listesi döndüren sorgular kararlı sırayla
            // (ilgililik, eşitlikte ürün id'si) döndüğü için tolerans yok — eski yol iki çalıştırmada birebir aynı olmalı.
            $first = $this->runScenario($scenario, 'legacy');
            $observed = [$first];
            if (($again = $this->runScenario($scenario, 'legacy')) !== $first) {
                $this->unstable[] = $name;
                $differences[$name.' (eski yol kendisiyle)'] = $this->firstDifference($first, $again);

                continue;
            }

            $allowed = self::ALLOWED_DIFFERENCES[$name] ?? $scenario['allow'] ?? null;
            if ($allowed !== null && $allowed !== self::GUARDS_ONLY) {
                continue;
            }
            $intent = $this->runScenario($scenario, 'intent');
            if ($allowed === self::GUARDS_ONLY) {
                $intent = $this->withoutGuards($intent);
                $observed = array_map(fn (array $snapshot) => $this->withoutGuards($snapshot), $observed);
            }
            if (! in_array($intent, $observed, true)) {
                $differences[$name] = $this->firstDifference($observed[0], $intent);
            }
        }

        $this->assertSame([], $differences, 'eski yol ile IntentRouter farklı: '.json_encode(array_slice($differences, 0, 5, true), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function runScenario(array $scenario, string $router): array
    {
        config(['services.chat.router' => $router] + ($scenario['config'] ?? []));
        // Sorgu gömmeleri ve sayaçlar önbellekte: her çalıştırma temiz önbellekle (gömme çağrıları karşılaştırılabilsin).
        Cache::flush();
        $store = ($scenario['store'] ?? 'pages') === 'plain' ? $this->plain : $this->pages;
        $script = $scenario['model'] ?? [];
        $calls = [];
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$script, &$calls): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages, array $tools = []) use (&$script, &$calls) {
                $calls[] = ['messages' => $messages, 'tools' => array_column(array_column($tools, 'function'), 'name')];
                $next = array_shift($script);
                if ($next === 'throw') {
                    throw new ConnectionException('zaman aşımı (sahte)');
                }

                return $next ?? ['message' => ['role' => 'assistant', 'content' => 'Ürünü 14 gün içinde iade edebilirsin.']];
            });
        });
        $embeddings = app(EmbeddingModel::class);
        $embedBefore = count($embeddings->texts);

        // Her çalıştırma yeni bir ziyaretçi ve yeni sohbet (önceki çalıştırmalardan bağımsız).
        $this->runs++;
        $visitor = sprintf('00000000-0000-4000-8000-%012d', $this->runs);
        $conversationId = null;
        $replies = [];
        foreach ($scenario['chain'] as $step) {
            $response = $this->postJson('/api/widget/chat', array_filter([
                'store_key' => $store->public_key, 'visitor_id' => $visitor, 'message' => $step['message'],
                'conversation_id' => $conversationId, 'context' => $step['context'] ?? null,
            ]), ['Origin' => $store->origins()->value('origin')]);
            $json = $response->json() ?? [];
            $conversationId = $json['conversation_id'] ?? $conversationId;
            $replies[] = ['status' => $response->status()] + $this->normalize(array_diff_key($json, ['conversation_id' => true]));
        }

        $conversation = $conversationId !== null ? ChatConversation::acrossStores()->find($conversationId) : null;

        return [
            'replies' => $replies,
            'context' => $this->normalize($conversation?->context),
            'messages' => ChatMessage::acrossStores()->where('conversation_id', $conversationId)->orderBy('id')->get(['role', 'content', 'product_ids', 'store_id'])->toArray(),
            'traces' => array_map(fn (array $trace) => $this->normalize(array_diff_key($trace, array_flip(['id', 'conversation_id', 'duration_ms', 'created_at', 'updated_at']))),
                ChatTrace::acrossStores()->where('conversation_id', $conversationId)->orderBy('id')->get()->toArray()),
            'model_calls' => $this->normalize($calls),
            'embedded' => array_slice($embeddings->texts, $embedBefore),
        ];
    }

    private function withoutGuards(array $snapshot): array
    {
        $snapshot['traces'] = array_map(fn (array $trace) => array_diff_key($trace, ['guards' => true]), $snapshot['traces']);
        // Konu dışı / kişisel veri isteme kaydı model çağrılmayan turda ayrı bir 'guard' iz satırı açar.
        $snapshot['traces'] = array_values(array_filter($snapshot['traces'], fn (array $trace) => ($trace['purpose'] ?? null) !== 'guard'));

        return $snapshot;
    }

    // Kararsız alanlar: sohbet kimliği, uuid, zaman damgası, süre.
    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                if (in_array($key, ['conversation_id', 'created_at', 'updated_at', 'duration_ms', 'at', 'timestamp'], true)) {
                    continue;
                }
                $out[$key] = $this->normalize($item);
            }

            return $out;
        }
        if (is_string($value)) {
            $value = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $value) ?? $value;

            return preg_replace('/\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?Z?/', '<zaman>', $value) ?? $value;
        }

        return $value;
    }

    private function firstDifference(array $a, array $b, string $path = ''): string
    {
        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $key) {
            $left = $a[$key] ?? '<yok>';
            $right = $b[$key] ?? '<yok>';
            if ($left === $right) {
                continue;
            }
            if (is_array($left) && is_array($right)) {
                return $this->firstDifference($left, $right, "{$path}.{$key}");
            }

            return "{$path}.{$key}: eski=".Str::limit(json_encode($left, JSON_UNESCAPED_UNICODE), 200).' yeni='.Str::limit(json_encode($right, JSON_UNESCAPED_UNICODE), 200);
        }

        return $path;
    }

    private function store(string $origin, bool $withPages): Store
    {
        $store = Store::create(['name' => 'Karakter '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $store->origins()->create(['origin' => $origin]);
        $this->artisan('catalog:sync', ['store' => $store->id])->assertSuccessful();
        $this->artisan('catalog:embed', ['store' => $store->id])->assertSuccessful();
        if ($withPages) {
            $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();
        }

        return $store;
    }
}
