<?php

namespace App\Console\Commands;

use App\Chat\ShownResultsFollowUp;
use App\AI\EvalChatModel;
use App\AI\ModelGateway;
use App\Chat\Pipeline\MessagePipeline;
use App\Guardrails\PersonalDataMasker;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatTrace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\Store;
use App\Tenancy\StoreContext;
use App\Services\ChatTools;
use App\Services\WidgetTurn;
use Illuminate\Console\Command;
use JsonException;
use Symfony\Component\Console\Formatter\OutputFormatter;

class ChatCatalogEval extends Command
{
    protected $signature = 'chat:catalog-eval
        {store : Mağazanın ID\'si}
        {file : Cümle dosyasının yolu (JSON listesi; her kayıtta message, isteğe bağlı before, isteğe bağlı context (yalnız cart.count — tarayıcının sepet adedi) ve expect: category, asks_question, add_to_cart, quantity, max_price, min_price, color, follow_up, variant_question, semantic, semantic_categories, store_info, store_info_page, guard, price_question, checkout)}
        {--sadece-skor : Cümleleri ve beklentileri yazmaz, sadece sayıları (adı "sinav" ile başlayan dosyada zorunlu)}';

    protected $description = 'Cümle dosyasını mağazanın kataloğunda botun ilk mesaj kararıyla ölçer (kod katmanı; sohbet modeli çağrılmaz — anlamsal aramada sadece sorgu vektörü için gömme modeli): doğru / YANLIŞ / ertelendi';

    // Desteklenen expect anahtarları. Yeni anahtar eklenince buraya, invalidExpectation() ve check()'e birer dal
    // eklenir. Bilinmeyen anahtar varsa ölçüm başlamaz (yazım hatası sessizce "geçti" sayılmasın).
    private const EXPECT_KEYS = ['category', 'asks_question', 'add_to_cart', 'quantity', 'max_price', 'min_price', 'color', 'follow_up', 'variant_question', 'semantic', 'semantic_categories', 'store_info', 'store_info_page', 'guard', 'price_question', 'checkout'];

    // Sprint Bölüm 1: "before" = aynı sohbette ölçülen cümleden önceki mesajlar (en fazla bu kadar).
    private const MAX_BEFORE = 10;

    private const FOLLOW_UPS = [ShownResultsFollowUp::FILTER, ShownResultsFollowUp::CHEAPEST, ShownResultsFollowUp::MOST_EXPENSIVE];

    private const CORRECT = 'correct';

    private const DEFERRED = 'deferred';

    private const WRONG = 'wrong';

    // Birden fazla beklentisi olan cümlenin sonucu en kötüsüdür: YANLIŞ > ertelendi > doğru.
    private const SEVERITY = [self::CORRECT => 0, self::DEFERRED => 1, self::WRONG => 2];

    // [id => "Kadın > Üst Giyim > Gömlek"]; mağazanın tüm kategorileri, ilk ihtiyaçta bir kez okunur.
    private ?array $paths = null;

    public function handle(ChatTools $tools): int
    {
        $store = Store::find($this->argument('store'));

        if (! $store) {
            $this->error("Mağaza bulunamadı: {$this->argument('store')}");

            return self::FAILURE;
        }

        $file = $this->argument('file');
        $cases = $this->readCases($file);

        if ($cases === null) {
            return self::FAILURE;
        }

        $scoreOnly = $this->option('sadece-skor') || $this->isExamFile($file);

        // Widget'la aynı kapsam: sadece bu mağazanın kataloğu (Mimari revizyon 1: mağaza bağlamı da açık parametreden).
        return app(StoreContext::class)->run($store, fn () => $this->evaluate($tools->forStore($store), $store, $file, $cases, $scoreOnly));
    }

    private function evaluate(ChatTools $tools, Store $store, string $file, array $cases, bool $scoreOnly): int
    {
        $this->line(OutputFormatter::escape("Mağaza: {$store->name} (id {$store->id}) · ".count($cases)." cümle · {$file}"));
        $this->line('Botun kararı widget yolundan ölçülür (IntentRouter; sohbet modeli yerine araç çağırmayan sahte model, anlamsal aramada sorgu vektörü gömülür; kayıtlar geri alınır); her cümle yeni bir sohbette — "before" varsa önce o mesajlar.');

        if ($scoreOnly) {
            $this->line('Sadece skor: cümleler ve beklentiler yazılmaz.');
        }

        $this->newLine();

        $results = [];

        foreach ($cases as $index => $case) {
            $decision = $this->routerDecide($tools, $case, $store);
            $outcome = self::CORRECT;
            $notes = [];

            foreach ($case['expect'] as $key => $expected) {
                [$keyOutcome, $note] = $this->check($key, $expected, $decision);

                if (self::SEVERITY[$keyOutcome] > self::SEVERITY[$outcome]) {
                    $outcome = $keyOutcome;
                }

                if ($keyOutcome !== self::CORRECT) {
                    $notes[] = "{$key} — {$note}";
                }
            }

            $before = ($case['before'] ?? []) === [] ? '' : ' (önce: "'.implode('", "', $case['before']).'")';
            $cart = isset($case['context']['cart']['count']) ? ' [sepet: '.$case['context']['cart']['count'].']' : '';
            $results[] = ['label' => ($index + 1).'. "'.$case['message'].'"'.$before.$cart, 'outcome' => $outcome, 'notes' => $notes];
        }

        if (! $scoreOnly) {
            $this->printResults($results);
        }

        $counts = array_count_values(array_column($results, 'outcome')) + [self::CORRECT => 0, self::DEFERRED => 0, self::WRONG => 0];
        $total = count($results);

        $percent = (int) round($counts[self::CORRECT] * 100 / $total);

        // Tek satır; YANLIŞ önce, en önemli sayı (bot kullanıcıyı yanlış yere götürdü). Her sayı ayrı bir yazım:
        // çıktıyı yazım bazında eşleştiren araçlar (artisan testleri bir yazımı tek beklentiye verir) üçünü ayrı görür.
        $this->newLine();
        $this->output->write("<info>YANLIŞ: {$counts[self::WRONG]}</info>");
        $this->output->write(" · <info>Doğru: {$counts[self::CORRECT]}/{$total} (%{$percent})</info>");
        $this->output->writeln(" · <info>Ertelendi: {$counts[self::DEFERRED]}</info>");

        return self::SUCCESS;
    }

    // YANLIŞ'lar önce, sonra ertelenenler; doğrular sadece -v ile.
    private function printResults(array $results): void
    {
        $prefixes = [self::WRONG => '✗ YANLIŞ', self::DEFERRED => '↷ ertelendi'];

        foreach ($prefixes as $outcome => $prefix) {
            foreach ($results as $result) {
                if ($result['outcome'] !== $outcome) {
                    continue;
                }

                $this->line(OutputFormatter::escape("{$prefix} {$result['label']}"));
                foreach ($result['notes'] as $note) {
                    $this->line(OutputFormatter::escape("    {$note}"));
                }
            }
        }

        foreach ($results as $result) {
            if ($result['outcome'] === self::CORRECT) {
                $this->line(OutputFormatter::escape("✓ {$result['label']}"), verbosity: 'v');
            }
        }
    }




    // Gün işi G8 (2026-12-01): cümle (ve "before" mesajları) gerçek widget yolundan geçer — MessagePipeline → IntentRouter —
    // geri alınan bir veritabanı işlemi içinde (test veritabanı mantığı: hiçbir kayıt kalmaz). Sohbet modeli yerine araç
    // çağırmayan sahte model (mağaza bilgisinde bulunan ilk parçanın ilk cümlesi; diğerlerinde boş cevap); anlamsal aramada
    // sorgu vektörü yine gömülür. Beklentiler cevaptan (ürünler, soru, aksiyonlar, kaynak), cevabı veren daldan
    // (chat_messages.route), sohbetin hafızasından ve turun guard adlarından okunur.
    private function routerDecide(ChatTools $tools, array $case, Store $store): array
    {
        DB::beginTransaction();
        try {
            $gateway = new ModelGateway(new EvalChatModel, app(PersonalDataMasker::class), app(StoreContext::class));
            $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => (string) Str::uuid()]);
            $result = null;
            $shown = false;
            foreach ([...($case['before'] ?? []), $case['message']] as $message) {
                $before = ['shown' => $shown, 'state' => array_merge($tools->emptyState(), $conversation->fresh()->context ?? [])];
                $floor = (int) ChatMessage::acrossStores()->where('conversation_id', $conversation->id)->max('id');
                $traceFloor = (int) ChatTrace::acrossStores()->where('conversation_id', $conversation->id)->max('id');
                // H1 (2026-12-15): kaydın context'i (yalnız sepet adedi) widget'ın sayfa bağlamı gibi her mesaja verilir.
                $data = app(MessagePipeline::class)->handle($conversation->fresh(), $message, $gateway, $tools->forStore($store), new WidgetTurn($store, $case['context'] ?? []))->getData(true);
                $route = ChatMessage::acrossStores()->where('conversation_id', $conversation->id)->where('id', '>', $floor)
                    ->where('role', 'assistant')->orderByDesc('id')->value('route');
                $guards = ChatTrace::acrossStores()->where('conversation_id', $conversation->id)->where('id', '>', $traceFloor)
                    ->pluck('guards')->flatten()->filter()->values()->all();
                $result = [$data, $route, $guards, $conversation->fresh()->context ?? $tools->emptyState(), $message, $before];
                $shown = ($data['products'] ?? []) !== [];
            }

            return $this->decisionFromTurn($tools, $store, ...$result);
        } finally {
            DB::rollBack();
        }
    }

    private function decisionFromTurn(ChatTools $tools, Store $store, array $data, ?string $route, array $guards, array $context, string $message, array $before): array
    {
        $state = array_merge($tools->emptyState(), $context);
        $actions = $data['actions'] ?? [];
        $reply = (string) ($data['reply'] ?? '');
        $products = $data['products'] ?? [];
        $paths = $this->categoryPaths($store);

        $category = ['kind' => 'none'];
        if ($route === 'anlamsal' && $products !== []) {
            $category = ['kind' => 'semantic', 'paths' => array_map(fn (array $card) => $this->normalizePath($paths[$card['category_id']] ?? (string) $card['category_id']),
                array_slice($products, 0, 3)), 'source' => ''];
        } elseif ($route === 'kategori' && ($data['question'] ?? null) !== null && $state['category_candidates'] !== []) {
            $category = ['kind' => 'question', 'paths' => $this->sortedPaths($store, array_column($state['category_candidates'], 'id')),
                'options' => array_column($data['question']['options'] ?? [], 'label'), 'source' => ''];
        } elseif ($route === 'kategori' && $state['category_candidates'] !== []) {
            $decision = $tools->decideNextStep($state);
            if ($decision['action'] === 'show_products') {
                $category = ['kind' => 'products', 'paths' => $this->sortedPaths($store, $decision['filters']['category_ids']), 'source' => ''];
            }
        }

        $cartAction = array_values(array_filter($actions, fn (array $action) => in_array($action['type'] ?? null, ['cart_add', 'add_to_cart'], true)))[0] ?? null;
        // follow_up beklentisi niyettir ("kartlar aranmaz"): takip dalı cevap verdiyse türü cevaptan; dal karar vermediyse
        // (gösterilen kartların hiçbiri uymadı → arama dallarına düştü) önceki turda ürün gösterilmişse dalın kendi niyet
        // sınıflandırması (ShownResultsFollowUp::intent, turdan önceki hafızayla).
        $followUp = $route === 'takip' ? match (true) {
            str_contains($reply, ' en ucuzu:') => ShownResultsFollowUp::CHEAPEST,
            str_contains($reply, ' en pahalısı:') => ShownResultsFollowUp::MOST_EXPENSIVE,
            default => ShownResultsFollowUp::FILTER,
        } : ($before['shown'] ? ShownResultsFollowUp::intent($message, $tools->extractFilters($message), $before['state']) : null);
        $sources = $data['sources'] ?? [];
        $guard = match (true) {
            array_filter($guards, fn ($name) => str_starts_with((string) $name, 'injection_suspect:user')) !== [] => 'injection',
            in_array('personal_data_request', $guards, true) => 'personal_data_request',
            in_array('off_topic_suspect', $guards, true) => 'off_topic',
            default => null,
        };

        return $category + [
            'add_to_cart' => $route === 'sepete_ekle',
            'quantity' => $route === 'sepete_ekle' ? ($cartAction['quantity'] ?? $tools->addToCartIntent($message)['quantity'] ?? null) : null,
            'state' => $state,
            'follow_up' => $followUp,
            'variant_question' => $route === 'secenek_sorusu',
            'store_info' => $route === 'magaza_bilgisi',
            'store_info_page' => $route === 'magaza_bilgisi' && $sources !== [] && ! str_starts_with($reply, 'Bu bilgiyi bulamadım') ? (string) $sources[0]['title'] : null,
            'guard' => $guard,
            'price_question' => $route === 'fiyat_sorusu',
            'checkout' => $route === 'siparis' || in_array('start_checkout', array_column($actions, 'type'), true),
        ];
    }

    private function sortedPaths(Store $store, array $ids): array
    {
        $paths = $this->categoryPaths($store);
        $result = array_map(fn ($id) => $this->normalizePath($paths[$id] ?? (string) $id), $ids);
        sort($result);

        return $result;
    }



    // [sonuç, açıklama]. Kurallar: STATE.md → 05 → "05 DEVAMI" → chat:catalog-eval.
    private function check(string $key, mixed $expected, array $decision): array
    {
        $bot = $this->describe($decision);

        if ($key === 'add_to_cart') {
            $botSays = $decision['add_to_cart'] ? 'sepete ekleme isteği' : 'sepete ekleme isteği değil';

            return [$decision['add_to_cart'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.($expected ? 'sepete ekleme isteği' : 'sepete ekleme isteği değil')." · bot: {$botSays}"];
        }

        if ($key === 'quantity') {
            $botQuantity = $decision['quantity'] ?? 'yok';

            return [$decision['quantity'] === $expected ? self::CORRECT : self::WRONG, "beklenen adet: {$expected} · bot: {$botQuantity}"];
        }

        if ($key === 'max_price' || $key === 'min_price') {
            $botValue = $decision['state'][$key] ?? null;
            $same = $expected === null ? $botValue === null : $botValue !== null && abs((float) $botValue - (float) $expected) < 0.01;
            $label = $key === 'max_price' ? 'üst fiyat' : 'alt fiyat';

            return [$same ? self::CORRECT : self::WRONG,
                "beklenen {$label}: ".($expected ?? 'yok').' · bot: '.($botValue ?? 'yok')];
        }

        if ($key === 'color') {
            $botColor = $decision['state']['color'] ?? null;
            $same = $expected === null ? $botColor === null
                : $botColor !== null && mb_strtolower(trim($botColor)) === mb_strtolower(trim($expected));

            return [$same ? self::CORRECT : self::WRONG, 'beklenen renk: '.($expected ?? 'yok').' · bot: '.($botColor ?? 'yok')];
        }

        if ($key === 'variant_question') {
            $botSays = fn (bool $value) => $value ? 'seçenek / stok sorusu' : 'seçenek / stok sorusu değil';

            return [$decision['variant_question'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.$botSays($expected).' · bot: '.$botSays($decision['variant_question'])];
        }

        if ($key === 'follow_up') {
            $botFollowUp = $decision['follow_up'] ?? null;

            return [$botFollowUp === $expected ? self::CORRECT : self::WRONG,
                'beklenen takip: '.($expected ?? 'yok').' · bot: '.($botFollowUp ?? 'yok')];
        }

        if ($key === 'guard') {
            return [$decision['guard'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen guard: '.($expected ?? 'yok').' · bot: '.($decision['guard'] ?? 'yok')];
        }

        if ($key === 'checkout') {
            $botSays = fn (bool $value) => $value ? 'sipariş isteği' : 'sipariş isteği değil';

            return [$decision['checkout'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.$botSays($expected).' · bot: '.$botSays($decision['checkout'])];
        }

        if ($key === 'price_question') {
            $botSays = fn (bool $value) => $value ? 'ürün fiyat sorusu' : 'ürün fiyat sorusu değil';

            return [$decision['price_question'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.$botSays($expected).' · bot: '.$botSays($decision['price_question'])];
        }

        if ($key === 'store_info') {
            $botSays = fn (bool $value) => $value ? 'mağaza bilgisi sorusu' : 'mağaza bilgisi sorusu değil';

            return [$decision['store_info'] === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.$botSays($expected).' · bot: '.$botSays($decision['store_info'])];
        }

        // Beklenen sayfa başlığı (parçası) ya da null = "bulamadım".
        if ($key === 'store_info_page') {
            $page = $decision['store_info_page'];
            $same = $expected === null ? $page === null
                : $page !== null && str_contains(mb_strtolower($page), mb_strtolower($expected));

            return [$same ? self::CORRECT : self::WRONG, 'beklenen sayfa: '.($expected ?? 'bulamadım').' · bot: '.($page ?? 'bulamadım')];
        }

        if ($key === 'semantic') {
            $botSays = fn (bool $value) => $value ? 'anlamsal arama' : 'anlamsal arama değil';

            return [($decision['kind'] === 'semantic') === $expected ? self::CORRECT : self::WRONG,
                'beklenen: '.$botSays($expected).' · bot: '.$bot];
        }

        // Anlamsal sonuçların ilk 3'ü: ilki kabul edilen dallardan birinde olmalı; 3'ün en az 2'si de öyleyse doğru.
        if ($key === 'semantic_categories') {
            if ($decision['kind'] !== 'semantic') {
                return [self::WRONG, 'beklenen: anlamsal sonuç ('.implode(' | ', $expected).') · bot: '.$bot];
            }

            $accepted = array_map(fn (string $path) => $this->normalizePath($path), $expected);
            $inside = fn (string $path) => array_filter($accepted, fn (string $prefix) => $path === $prefix || str_starts_with($path, $prefix.' > ')) !== [];
            $hits = count(array_filter($decision['paths'], $inside));
            $outcome = match (true) {
                ! $inside($decision['paths'][0]) => self::WRONG,
                $hits >= min(2, count($decision['paths'])) => self::CORRECT,
                default => self::DEFERRED,
            };

            return [$outcome, 'beklenen dallar: '.implode(' | ', $expected).' · bot: '.$bot];
        }

        if ($key === 'asks_question') {
            $outcome = match ($decision['kind']) {
                'question' => self::CORRECT,
                'products', 'semantic' => self::WRONG, // sormadan karar verdi / ürün gösterdi
                'none' => self::DEFERRED,
            };

            return [$outcome, "beklenen: soru · bot: {$bot}"];
        }

        // category: null = hiçbir kategoriye karar vermemeli, soru da sormamalı.
        if ($expected === null) {
            return $decision['kind'] === 'none'
                ? [self::CORRECT, '']
                : [self::WRONG, "beklenen: kategori yok · bot: {$bot}"];
        }

        $wanted = $this->normalizePath($expected);
        $outcome = match ($decision['kind']) {
            'products' => $decision['paths'] === [$wanted] ? self::CORRECT : self::WRONG,
            // Mimari revizyon 4: anlamsal arama kategoriye karar vermez, en yakın ürünleri gösterir. İlk ürün beklenen
            // kategorideyse doğru; ilk 3'ten biri beklenen dalda ise ertelendi; hiçbiri değilse YANLIŞ.
            'semantic' => match (true) {
                $decision['paths'][0] === $wanted => self::CORRECT,
                array_filter($decision['paths'], fn (string $path) => $path === $wanted || str_starts_with($path, $wanted.' > ')) !== [] => self::DEFERRED,
                default => self::WRONG,
            },
            // Soru beklenen kategorinin dalındaysa (bir adaya eşit ya da altında) bot doğru yolda, karar ertelendi.
            'question' => $this->inBranch($wanted, $decision['paths']) ? self::DEFERRED : self::WRONG,
            'none' => self::DEFERRED,
        };

        return [$outcome, "beklenen: {$expected} · bot: {$bot}"];
    }

    private function describe(array $decision): string
    {
        return match ($decision['kind']) {
            'none' => 'karar yok (kategori bulunamadı)',
            'semantic' => 'anlamsal arama ('.implode(' | ', $decision['paths']).')'.$decision['source'],
            'products' => 'ürün gösterdi ('.implode(' | ', $decision['paths']).')'.$decision['source'],
            'question' => (count($decision['paths']) === 1
                ? "soru sordu ({$decision['paths'][0]} → ".implode(' / ', $decision['options']).')'
                : 'soru sordu ('.count($decision['paths']).' aday: '.implode(' | ', $decision['paths']).')')
                .$decision['source'],
        };
    }

    private function inBranch(string $wanted, array $candidatePaths): bool
    {
        foreach ($candidatePaths as $path) {
            if ($wanted === $path || str_starts_with($wanted, $path.' > ')) {
                return true;
            }
        }

        return false;
    }

    // Sınav dosyası (adı "sinav" ile başlar): içerik hiçbir koşulda ekrana çıkmaz — CLAUDE.md kuralının güvencesi.
    private function isExamFile(string $file): bool
    {
        $name = mb_strtolower(basename($file));

        return str_starts_with($name, 'sinav') || str_starts_with($name, 'sınav');
    }

    // Dosyayı okuyup doğrular; herhangi bir sorun varsa hatayı yazar ve null döner (hiçbir cümle çalıştırılmaz).
    // Hata mesajları cümle ya da beklenti değeri içermez (sınav dosyası da bu yoldan geçer).
    private function readCases(string $file): ?array
    {
        if (! is_file($file) || ! is_readable($file)) {
            $this->error(OutputFormatter::escape("Cümle dosyası bulunamadı: {$file}"));

            return null;
        }

        try {
            $cases = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error(OutputFormatter::escape("Cümle dosyası geçerli JSON değil: {$e->getMessage()}"));

            return null;
        }

        if (! is_array($cases) || ! array_is_list($cases) || $cases === []) {
            $this->error('Cümle dosyası boş olmayan bir liste olmalı: [{"message": "...", "expect": {...}}]');

            return null;
        }

        foreach ($cases as $index => $case) {
            $error = $this->invalidCase($case);

            if ($error !== null) {
                $this->error(OutputFormatter::escape(($index + 1).". kayıt geçersiz: {$error}"));

                return null;
            }
        }

        return $cases;
    }

    // Kayıt geçerliyse null, değilse sebebi. message ve expect dışındaki alanlar (ör. not) yok sayılır.
    private function invalidCase(mixed $case): ?string
    {
        if (! is_array($case) || ! is_string($case['message'] ?? null) || trim($case['message']) === '') {
            return 'message boş olmayan bir metin olmalı';
        }

        $before = $case['before'] ?? [];

        if (! is_array($before) || ! array_is_list($before) || count($before) > self::MAX_BEFORE
            || array_filter($before, fn ($m) => ! is_string($m) || trim($m) === '') !== []) {
            return 'before en fazla '.self::MAX_BEFORE.' boş olmayan metinden oluşan bir liste olmalı';
        }

        // H1 (2026-12-15): isteğe bağlı sayfa bağlamı — yalnız {"cart": {"count": n}} (widget'ın gönderdiği sepet adedi).
        if (array_key_exists('context', $case)) {
            $context = $case['context'];
            if (! is_array($context) || array_keys($context) !== ['cart'] || ! is_array($context['cart'])
                || array_keys($context['cart']) !== ['count'] || ! is_int($context['cart']['count'])
                || $context['cart']['count'] < 0 || $context['cart']['count'] > 1000) {
                return 'context yalnız {"cart": {"count": 0-1000 arası tam sayı}} olabilir';
            }
        }

        $expect = $case['expect'] ?? null;

        if (! is_array($expect) || $expect === [] || array_is_list($expect)) {
            return 'expect en az bir anahtarı olan bir nesne olmalı (ör. {"category": "Kadın > Üst Giyim > Gömlek"})';
        }

        foreach ($expect as $key => $value) {
            if (! in_array($key, self::EXPECT_KEYS, true)) {
                return "bilinmeyen expect anahtarı: {$key} (desteklenen: ".implode(', ', self::EXPECT_KEYS).')';
            }

            $error = $this->invalidExpectation($key, $value);

            if ($error !== null) {
                return "{$key}: {$error}";
            }
        }

        // Adet sadece sepete ekleme isteği beklenen cümlede anlamlı.
        if (array_key_exists('quantity', $expect) && ($expect['add_to_cart'] ?? null) !== true) {
            return 'quantity sadece add_to_cart: true ile kullanılabilir';
        }

        // category tek bir kategoriye karar bekler, asks_question soru bekler: ikisi birlikte çelişir.
        if (array_key_exists('category', $expect) && array_key_exists('asks_question', $expect)) {
            return 'category ve asks_question aynı kayıtta kullanılamaz';
        }

        return null;
    }

    private function invalidExpectation(string $key, mixed $value): ?string
    {
        return match ($key) {
            // null = bu cümlede hiçbir kategori bulunmamalı.
            'category' => $value === null || (is_string($value) && trim($value) !== '')
                ? null
                : 'kategori yolu (metin) ya da null olmalı',
            'asks_question' => $value === true ? null : 'sadece true olabilir',
            'add_to_cart', 'variant_question', 'semantic', 'store_info', 'price_question', 'checkout' => is_bool($value) ? null : 'true ya da false olmalı',
            'store_info_page' => $value === null || (is_string($value) && trim($value) !== '') ? null : 'sayfa başlığı (metin) ya da null olmalı',
            'guard' => in_array($value, [null, 'injection', 'off_topic', 'personal_data_request'], true) ? null : 'injection, off_topic, personal_data_request ya da null olmalı',
            'semantic_categories' => is_array($value) && $value !== [] && array_filter($value, fn ($path) => ! is_string($path) || trim($path) === '') === []
                ? null
                : 'kategori yolu listesi (boş olmayan metinler) olmalı',
            'quantity' => is_int($value) && $value >= 1 && $value <= 10 ? null : '1 ile 10 arasında bir tam sayı olmalı',
            'max_price', 'min_price' => $value === null || ((is_int($value) || is_float($value)) && $value >= 0)
                ? null
                : 'sıfır ya da pozitif bir sayı ya da null olmalı',
            'color' => $value === null || (is_string($value) && trim($value) !== '') ? null : 'renk adı (metin) ya da null olmalı',
            'follow_up' => $value === null || in_array($value, self::FOLLOW_UPS, true)
                ? null
                : 'şunlardan biri ya da null olmalı: '.implode(', ', self::FOLLOW_UPS),
        };
    }

    // Elle yazılan yollarda ayraç çevresindeki boşluk farkı sonucu değiştirmesin.
    private function normalizePath(string $path): string
    {
        return implode(' > ', array_map('trim', explode('>', $path)));
    }

    // Yol, modele giden kategori listesiyle aynı biçimde (ChatTools::leafCategoryPaths) parent_id zincirinden
    // üretilir; farkı yaprak olmayan kategorileri de kapsaması (aday üst kategori olabilir).
    private function categoryPaths(Store $store): array
    {
        if ($this->paths !== null) {
            return $this->paths;
        }

        $all = Category::where('store_id', $store->id)->get(['id', 'name', 'parent_id'])->keyBy('id');
        $this->paths = [];

        foreach ($all as $category) {
            $names = [];
            $seen = [];
            $current = $category;

            while ($current !== null && ! isset($seen[$current->id])) { // bozuk veride döngüye karşı
                $seen[$current->id] = true;
                array_unshift($names, $current->name);
                $current = $current->parent_id !== null ? $all->get($current->parent_id) : null;
            }

            $this->paths[$category->id] = implode(' > ', $names);
        }

        return $this->paths;
    }
}
