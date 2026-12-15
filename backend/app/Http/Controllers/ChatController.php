<?php

namespace App\Http\Controllers;

use App\AI\ModelGateway;
use App\AI\ModelRequest;
use App\AI\ModelUnavailable;
use App\AI\Skills\SkillRegistry;
use App\Guardrails\PersonalDataMasker;
use App\Chat\ChatResponder;
use App\Chat\ConversationAccess;
use App\Chat\IntentRouter;
use App\Chat\Pipeline\MessagePipeline;
use App\Chat\ModelContext;
use App\Chat\ProductTalk;
use App\Chat\SemanticSearch;
use App\Chat\StoreInfo;
use App\Chat\ShownResultsFollowUp;
use App\Profile\ProfileHints;
use App\Http\Requests\WidgetChatRequest;
use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\CheckoutIntent;
use App\Services\WidgetTurn;
use App\Widget\VisitorMemberLink;
use App\Widget\WidgetFeatures;
use App\Widget\WidgetIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class ChatController extends Controller
{
    // Mimari revizyon 3 (2026-11-24): sistem metninin talimat kısmı resources/ai/skills/*.md'de (eski SYSTEM_PROMPT ve
    // widget'ın sepet kuralı oraya taşındı). SkillRegistry mesaja göre yalnız gerekenleri seçer; modele açılan araçlar da
    // seçilen skill'lerin araçları. Veri kısımları (sayfa bağlamı, gösterilen ürünler, profil, geçmiş özeti) burada kodla
    // eklenir. Repo ayırma aşama 2 (2026-12-15): sitenin girişli /api/chat ucu (sunucu sepeti, sohbet listesi) kalktı;
    // tek giriş widget ucu.

    private const MAX_HISTORY_MESSAGES = 20;

    // Gece işi 7c-1: art arda "sonuç yok" metni (ChatResponder'da).
    public const REPEAT_NO_RESULT = ChatResponder::REPEAT_NO_RESULT;

    public function __construct(private readonly ChatResponder $responder)
    {
    }

    // Girişsiz POST /api/widget/chat. Mağaza ResolveWidgetStore'dan gelir; sohbet mağaza + ziyaretçiye bağlıdır.
    public function widget(WidgetChatRequest $request, ModelGateway $model, ChatTools $tools)
    {
        $validated = $request->validated();
        $store = $request->attributes->get('widget_store');

        // Sprint Bölüm 2: ziyaretçi + (varsa) üye kimliği; giriş yapan ziyaretçinin sohbetleri üyeye bağlanır.
        $identity = WidgetIdentity::from($store, $validated);
        app(VisitorMemberLink::class)->link($identity);

        if (! empty($validated['conversation_id'])) {
            // Başka mağazanın ya da başka ziyaretçinin/üyenin sohbeti: hepsi aynı 404 (ConversationAccess).
            $conversation = ConversationAccess::find($identity, (int) $validated['conversation_id']);

            if (! $conversation) {
                return response()->json(['message' => 'Konuşma bulunamadı.'], 404);
            }
        } else {
            $conversation = ConversationAccess::start($identity);
        }

        $widget = new WidgetTurn($store, $validated['context'] ?? [], $identity);

        // Gece işi 8b: intent yolunda mesaj hattı (Girdi → IntentRouter → Çıkış → Widget sonrası); eski yol aşağıda aynen.
        if (config('services.chat.router', 'intent') === 'intent') {
            return app(MessagePipeline::class)->handle($conversation, $validated['message'], $model, $tools->forStore($store), $widget);
        }

        // Widget sadece kendi mağazasının kataloğunu görür.
        $response = $this->handleMessage($conversation, $validated['message'], $model, $tools->forStore($store), $widget);

        $data = $response->getData(true);
        // 06 karar 2: renk sohbetin state'inden kartta hazır seçili gelir.
        $data['products'] = $tools->preselectColor($data['products'] ?? [], $conversation->context['color'] ?? null);

        // "sepete ekle ve ödemeye geç": sepete doğrudan ekleme çıktıysa sipariş kartı ardından (widget eklemenin
        // bitmesini bekler). Onay kartı ya da "Hangi ürünü…?" çıktıysa sipariş başlamaz.
        if ($widget->checkoutAfterCart && in_array('cart_add', array_column($widget->actions, 'type'), true)) {
            $widget->actions[] = ['type' => 'start_checkout'];
        }

        // Widget cevabında actions her zaman var (Ollama hatasındaki yedek cevap dahil); platform widget'ın sepet
        // adaptörünü seçer (06).
        return $response->setData([...$data, 'actions' => $widget->actions, 'platform' => $store->platform, 'features' => WidgetFeatures::all()]);
    }

    // Gece işi 7a-1 (2026-12-01): yol seçimi. CHAT_ROUTER=legacy → eski yol (handleMessageLegacy, bugünkü gövdenin birebir
    // kopyası); 'intent' (varsayılan) → IntentRouter. Bilinmeyen değer → eski yol + uyarı.
    // Demo için kaçış: .env'de CHAT_ROUTER=legacy + config:clear.
    private function handleMessage(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        $router = (string) config('services.chat.router', 'intent');
        if ($router !== 'intent' && $router !== 'legacy') {
            Log::warning('Bilinmeyen CHAT_ROUTER değeri; eski yol kullanılıyor.', ['value' => $router]);
        }
        if ($router !== 'intent') {
            return $this->handleMessageLegacy($conversation, $message, $model, $tools, $widget);
        }

        return app(IntentRouter::class)->handle($conversation, $message, $model, $tools, $widget);
    }

    // Sohbet akışı (eski yol, CHAT_ROUTER=legacy — widget'ın kaçış yolu). Sepet sorusu ve sepet araçları actions'a döner
    // (sepet müşterinin tarayıcısında).
    private function handleMessageLegacy(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        // Kişisel veri (inceleme, 2026-10-21): kayda ve modele maskeli metin gider (model geçmişi kayıttan okur);
        // koddaki karar akışı mesajın kendisiyle çalışır ama hafızaya (last_message) da maskelisi yazılır.
        $safeMessage = app(PersonalDataMasker::class)->mask($message);
        $this->responder->guard($tools);

        $conversation->messages()->create([
            'role' => 'user',
            'content' => $safeMessage,
        ]);

        $filters = $tools->extractFilters($message);

// 2026-11-23 gece (sadece widget): önceki tur "Hangisini ekleyeyim?" ya da "Hangi beden: M, L, XL?" diye sorduysa cevap
// bu turda tamamlanır (butona basmak, yazmak, söylemek aynı); tamamlamıyorsa bekleyen soru bırakılır, akış sürer.
if (($answer = (new ProductTalk($tools))->pending($conversation, $message, $widget)) !== null) {
    return $this->respondTalk($conversation, $answer);
}

// Sohbetten sipariş akışı, Tur B (sadece widget): "siparişi tamamla", "satın almak istiyorum" → widget sipariş
// hazırlığını başlatır (CheckoutIntent). "sepeti onayla" sepet sorusundan önce yakalanır.
if (app(CheckoutIntent::class)->matches($message, $filters, $widget, $tools)) {
    // "bunu sepete ekle ve ödemeye geç": önce sepete ekleme dalı çalışır; doğrudan ekleme çıkarsa sipariş kartı ardından.
    // H1 (2026-12-15): sepet doluyken hedefsiz "sipariş ver…" sepetin siparişidir — kart doğrudan (IntentRouter ile aynı).
    if (($tools->addToCartIntent($message)['explicit'] ?? false) === true
        && ! app(CheckoutIntent::class)->ordersFilledCart($message, $filters, $widget, $tools)) {
        $widget->checkoutAfterCart = true;
    } else {
        $widget->actions[] = ['type' => 'start_checkout'];

        return $this->respond($conversation, CheckoutIntent::REPLY);
    }
}

if ($tools->matchCartIntent($message)) {
    // Sepet sunucuda değil, müşterinin tarayıcısında — cevap sayfa bağlamından, ayrıntı get_cart aksiyonuyla.
    $widget->actions[] = ['type' => 'get_cart'];

    return $this->respond($conversation, $this->widgetCartReply());
}

// Mimari revizyon 5 (sadece widget): mağaza bilgisi sorusu ("iade süresi kaç gün", "kargo ne kadar") — mağazanın sayfa
// parçalarıyla (RAG) cevap + kaynak; bulunamazsa uydurmaz, ilgili sayfayı söyler. Mağazanın bilgi sayfası yoksa akış sürer.
if (app(StoreInfo::class)->matches($message, $filters)
    && ($info = app(StoreInfo::class)->answer($widget->store, $safeMessage, $conversation->id, $model)) !== null) {
    $response = $this->respond($conversation, $info['reply']);

    return $response->setData([...$response->getData(true), 'sources' => $info['sources']]);
}

// 06 Tur 7-8 (sadece widget): sepetten çıkarma ve sepete ekleme isteğini kod tanır, model çağrılmaz. Hafıza
// (mergeState) bu turda değişmez: istek ürün aramasının sinyali değil.
$talk = new ProductTalk($tools);

if ($tools->matchCartRemoveIntent($message)) {
    $widget->actions[] = ['type' => 'get_cart'];

    return $this->respond($conversation, 'Sepetin aşağıda; çıkarmak istediğin ürünün yanındaki × ile çıkarabilirsin.');
}

// Tavsiye sorusu ("sence ürün 1 i alayım mı"): ekleme yok. Ad gösterilen tek bir karta uyuyorsa kartı kod
// gösterir — model ürün kimliği seçmez (Gizem, 2026-10-20: model yanlış ürünü göstermişti).
if ($tools->isAdviceQuestion($message)) {
    $named = $talk->namedCards($conversation, $message, $widget, catalog: false);

    if ($named !== null && count($named) === 1) {
        return $this->respond($conversation, "{$named[0]['name']} aşağıda; kararı sana bırakıyorum. İstersen karttan sepetine ekleyebilirsin.", $named);
    }
}

$intent = $tools->addToCartIntent($message);

// Zayıf niyet + ürün araması ("mavera softshell montu M alayım") normalde aramaya gider; ama ad son gösterilen
// kartlardan tam birine uyuyorsa müşteri o ürünü istiyor demektir.
if ($tools->routesToAddToCart($intent, $filters) || ($intent !== null && $talk->namesOneShownCard($conversation, $message, $widget))) {
    $handled = $talk->addToCart($conversation, $message, $intent, $filters, $widget);

    if ($handled !== null) {
        return $this->respondTalk($conversation, $handled);
    }
}

// 2026-11-23 gece: odaktaki ürünün seçenek / stok sorusu ("pembe rengi yok mu", "M bedeni var mı").
if ($intent === null && ($answer = $talk->availability($conversation, $message, $filters, $widget)) !== null) {
    return $this->respondTalk($conversation, $answer);
}

// Sprint Bölüm 1: gösterilen kartlar üzerinde takip ("onlardan siyah olanı", "bunların en ucuzu").
if (($followUp = (new ShownResultsFollowUp($tools))->answer($conversation, $message, $filters)) !== null) {
    return $this->respond($conversation, $followUp['reply'], $followUp['products']);
}

$categoryCandidates = $filters['category_candidates'];
$brand = $filters['brand'];
$brandIsFuzzy = $filters['brand_is_fuzzy'];
$hasOtherFilter = $brand !== null || $filters['color'] !== null || $filters['min_price'] !== null || $filters['max_price'] !== null;

$previousState = $conversation->context ?? $tools->emptyState();
// Dilim 2: bekleyen sorunun cevabı ("erkek", "alt giyim") da bu turun sinyalidir.
$answeredQuestion = ($previousState['pending_question'] ?? null) !== null
    && $tools->matchPendingOption($previousState['pending_question'], $message) !== null;

$state = $tools->mergeState($previousState, $filters, $safeMessage);
$conversation->update(['context' => $state]);

// Aşama 2 / dilim 1: bu mesaj en az bir sinyal taşıyorsa (kategori/cinsiyet/marka/renk/fiyat
// ya da bekleyen sorunun cevabı) VE state'te aday varsa yeni karar akışına gidilir. Sinyal yoksa
// (ör. state'ten bağımsız bir takip mesajı) eski context sessizce yeniden uygulanmaz.
$hasSignalThisTurn = $categoryCandidates !== [] || $hasOtherFilter || $filters['gender'] !== null || $answeredQuestion;

// Mimari revizyon 4: kategori kelimesi yok, sadece cinsiyet + tarif ("erkek için kışın sıcak tutan"): cinsiyet sorusu
// yerine önce cinsiyet süzgeçli anlamsal arama; yakın ürün yoksa aşağıdaki karar akışı (cinsiyetten soru) sürer.
if ($categoryCandidates === [] && $filters['gender'] !== null && $brand === null
    && ($semantic = app(SemanticSearch::class)->answer($tools, $widget->store, $message, $filters)) !== null) {
    return $this->respond($conversation, $semantic['reply'], $semantic['products']);
}

if ($state['category_candidates'] !== [] && $hasSignalThisTurn) {
    $decision = $tools->decideNextStep($state);

    if ($decision['action'] === 'show_products') {
        $decisionFilters = $decision['filters'];
        // Dilim 1: yalnızca tek category_id senaryosu bağlanıyor — dal 2'nin
        // (asked_types 3'e ulaştığında kalan TÜM adaylar) çoklu id'lerini
        // search_products'a bağlamak dilim 4'ün işi (STATE.md'de not edildi).
        $args = ['category_id' => $decisionFilters['category_ids'][0] ?? null];
        foreach (['brand', 'color', 'min_price', 'max_price'] as $key) {
            if ($decisionFilters[$key] !== null) {
                $args[$key] = $decisionFilters[$key];
            }
        }

        $result = $tools->execute('search_products', $args);
        $reply = $this->toolReply('search_products', $result);
        if ($state['brand_is_fuzzy']) {
            $reply = "\"{$state['brand']}\" markasını mı demek istedin? " . $reply;
        }
        if ($filters['category_is_fuzzy']) {
            $fuzzyNames = implode(' / ', array_unique(array_column($categoryCandidates, 'name')));
            $reply = "\"{$fuzzyNames}\" kategorisini mi demek istedin? " . $reply;
        }
        $reply .= $tools->describeActiveFilters($state);
        // Sprint Bölüm 4: bütçe söylenmediyse profildeki fiyat aralığı öneri olarak (widget; profil yoksa boş).
        $reply .= ProfileHints::budget($widget, $state, $result['products'] ?? []);

        return $this->respond($conversation, $reply, $result['products'] ?? []);
    }

    if ($decision['action'] === 'ask_question' && $decision['question'] !== null) {
        $state['pending_question'] = $decision['question'];
        $conversation->update(['context' => $state]);

        return $this->respond($conversation, $decision['question']['text'], [], $decision['question']);
    }

    // $decision['question'] === null: dilim 2'nin henüz kapsamadığı "hiç aday yok"
    // durumu — aşağıdaki Aşama 1 davranışına (değişmeden) devam edilir.
}

if (count($categoryCandidates) === 1 && $hasOtherFilter) {
    $args = ['category_id' => $categoryCandidates[0]['id']];
    if ($brand !== null) {
        $args['brand'] = $brand;
    }
    if ($filters['color'] !== null) {
        $args['color'] = $filters['color'];
    }
    if ($filters['min_price'] !== null) {
        $args['min_price'] = $filters['min_price'];
    }
    if ($filters['max_price'] !== null) {
        $args['max_price'] = $filters['max_price'];
    }

    $result = $tools->execute('search_products', $args);
    $reply = $this->toolReply('search_products', $result);
    if ($brandIsFuzzy) {
        $reply = "\"{$brand}\" markasını mı demek istedin? " . $reply;
    }

    return $this->respond($conversation, $reply, $result['products'] ?? []);
}

if (count($categoryCandidates) >= 1) {
    $categoryName = $tools->matchCategory($message);
    $result = $tools->execute('list_categories', ['parent' => $categoryName]);
    return $this->respond($conversation, $this->toolReply('list_categories', $result));
}

if ($state['category_candidates'] === [] && $state['brand'] !== null && $hasOtherFilter) {
    $args = ['brand' => $state['brand']];
    if ($state['color'] !== null) {
        $args['color'] = $state['color'];
    }
    if ($state['min_price'] !== null) {
        $args['min_price'] = $state['min_price'];
    }
    if ($state['max_price'] !== null) {
        $args['max_price'] = $state['max_price'];
    }

    $result = $tools->execute('search_products', $args);
    $reply = $this->toolReply('search_products', $result);
    if ($brandIsFuzzy) {
        $reply = "\"{$brand}\" markasını mı demek istedin? " . $reply;
    }
    $reply .= $tools->describeActiveFilters($state);

    return $this->respond($conversation, $reply, $result['products'] ?? []);
}

        // Mimari revizyon 4: kod aday bulamadı — ürün tarif edildiyse ya da kelime mağazanın ürün adlarında geçiyorsa hibrit
        // anlamsal arama (App\Chat\SemanticSearch); uygun değilse ya da yeterince yakın ürün yoksa model.
        if ($state['category_candidates'] === []
            && ($semantic = app(SemanticSearch::class)->answer($tools, $widget->store, $message, $filters)) !== null) {
            return $this->respond($conversation, $semantic['reply'], $semantic['products']);
        }

        $recentMessages = $conversation->messages()
            ->latest()
            ->take(self::MAX_HISTORY_MESSAGES)
            ->get()
            ->reverse()
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->values()
            ->toArray();

        // Modelin sepete ekleyebileceği ürünler (ID doğrulamasının kaynağı da bu liste).
        $allowedProductIds = $this->shownProductIds($conversation);

        $skills = app(SkillRegistry::class)->select($safeMessage, 'widget',
            $allowedProductIds !== [] ? ['gosterilen_urunler'] : []);

        $systemContent = $this->widgetSystemPrompt($skills->instructions(), $widget, $tools->productCardsByIds($allowedProductIds));
        // Sprint Bölüm 2/4: bütçeli geçmiş + sığmayan eski kısmın özeti + ziyaretçi bağlamı (ModelContext).
        [$systemContent, $recentMessages] = app(ModelContext::class)->apply($conversation, $systemContent, $widget->identity,
            $tools->describeActiveFilters(array_merge($tools->emptyState(), $conversation->context ?? [])));

        $messages = array_merge(
            [['role' => 'system', 'content' => $systemContent]],
            $recentMessages
        );

        $definitions = $skills->filterTools($tools->definitions());

        // Mimari revizyon 2: model çağrısı ModelGateway'den (zaman aşımı, tekrar deneme, token bütçesi, chat_traces).
        try {
            $modelReply = $model->chat(new ModelRequest($messages, $definitions, $conversation->id, skills: $skills->names()));
        } catch (ModelUnavailable $e) {
            Log::warning('Model isteği başarısız oldu ('.$e->outcome.'): '.$e->getMessage(), [
                'conversation_id' => $conversation->id,
            ]);

            return response()->json([
                'conversation_id' => $conversation->id,
                'reply' => 'Şu an cevap veremiyorum, birazdan tekrar dener misin?',
                'products' => [],
            ]);
        }

        $toolCalls = $modelReply->toolCalls;

        if (empty($toolCalls)) {
            return $this->respond(
                $conversation,
                'Sana uygun ürünleri bulmam için kategori, ürün türü, marka veya bütçe tercihini belirtir misin?'
            );
        }

        $replies = [];
        $foundProducts = [];
        $searchedProductIds = [];

        foreach ($toolCalls as $toolCall) {
            $name = $toolCall['name'];
            $arguments = $toolCall['arguments'];

            if (in_array($name, ChatTools::BROWSER_TOOLS, true)) {
                // İzinli ID'ler: sohbette gösterilenler + bu turda search_products'ın buldukları.
                // get_product sonuçları sayılmaz: model uydurduğu bir ID'yi önce get_product'la "göstermiş" olamaz.
                $browser = $tools->browserAction($name, $arguments, [...$allowedProductIds, ...$searchedProductIds]);
                if ($browser['action'] !== null) {
                    $widget->actions[] = $browser['action'];
                }
                // Sepete ekleme isteğinde ürünün kartı bu cevapta onay kartı olarak gösterilir.
                if (isset($browser['card'])) {
                    $foundProducts[$browser['card']['id']] = $browser['card'];
                }
                $replies[] = $browser['reply'];

                continue;
            }

            $result = $tools->execute($name, $arguments);
            $replies[] = $this->toolReply($name, $result);

            if ($name === 'search_products' && ! empty($result['products'])) {
                foreach ($result['products'] as $product) {
                    $foundProducts[$product['id']] = $product;
                    $searchedProductIds[] = $product['id'];
                }
            } elseif ($name === 'get_product' && ! empty($result['product'])) {
                $foundProducts[$result['product']['id']] = $result['product'];
            }
        }

        return $this->respond(
            $conversation,
            implode("\n", array_filter($replies)),
            array_values($foundProducts)
        );
    }

    // Gece işi 7a-1: yardımcılar App\Chat\ChatResponder'da (eski yol ve IntentRouter ortak).
    private function respondTalk(ChatConversation $conversation, array $answer): JsonResponse
    {
        return $this->responder->respondTalk($conversation, $answer);
    }

    private function shownProductIds(ChatConversation $conversation): array
    {
        return $this->responder->shownProductIds($conversation);
    }

    private function widgetSystemPrompt(string $instructions, WidgetTurn $widget, array $shownProducts): string
    {
        return $this->responder->widgetSystemPrompt($instructions, $widget, $shownProducts);
    }

    private function widgetCartReply(): string
    {
        return $this->responder->widgetCartReply();
    }

    private function respond(ChatConversation $conversation, string $reply, array $products = [], ?array $question = null)
    {
        return $this->responder->respond($conversation, $reply, $products, $question);
    }

    private function toolReply(?string $name, array $result): string
    {
        return $this->responder->toolReply($name, $result);
    }
}
