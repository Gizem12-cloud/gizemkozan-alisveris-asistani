<?php

namespace App\Chat;

use App\AI\ModelGateway;
use App\AI\ModelRequest;
use App\AI\ModelUnavailable;
use App\AI\ToolCallValidator;
use App\AI\Skills\SkillRegistry;
use App\Chat\Pipeline\InputStage;
use App\Guardrails\Guardrails;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatTrace;
use App\Profile\ProfileHints;
use App\Services\ChatTools;
use App\Services\CheckoutIntent;
use App\Services\WidgetTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

// Gece işi 7a-1 (2026-12-01): widget mesajının karar akışı — ChatController::handleMessageLegacy'nin 0-15 dal sırasının
// SAF TAŞIMASI. "Önce sınıflandır, sonra dağıt" değil: adımlar sırayla çalışır, ilk cevap veren kazanır (null = sonraki
// adım). Yan etkilerin sırası korunur: kullanıcı mesajı en başta kaydedilir; ProductTalk::pending context'i temizler;
// mergeState anlamsal aramadan önce context'i yazar; StoreInfo modeli çağırır; ProductTalk "son cevabı" kayıtlı
// mesajlardan bulur. Cevap metinleri ve JSON alanları değişmez. Fark testi: RouterCharacterizationTest.
// CHAT_ROUTER=legacy eski yolda kalır (widget'ın kaçış yolu).
class IntentRouter
{
    // Gün işi G8 (2026-12-01): öncelik kuralları tek yerde, sırayla. Her adım: fn (RouterTurn) => ?JsonResponse; ilk cevap
    // veren kazanır. [cevap verirse chat_messages.route'a yazılan ad, gerekçe]. Sıra = eski handleMessage'in dal sırası +
    // 7a-2 (sepete ekleme isteği mağaza bilgisini atlar, storeInfo içinde) + G2 (fiyat sorusu). Başka kural yok.
    public const RULES = [
        'pendingChoice' => ['bekleyen_secim', 'Önceki tur seçim sorduysa ("Hangisini ekleyeyim?", "Hangi beden?") bu mesaj onun cevabıdır; başka yoruma geçilmez.'],
        'checkoutIntent' => ['siparis', 'Sipariş isteği açık bir komuttur; ürün aramasına ya da modele düşmemeli. Aynı mesaj sepete ekleme isteğiyse önce o (sonra kart).'],
        'cartQuestion' => ['sepet_sorusu', 'Sepet sorusu sepetin kendisiyle cevaplanır (sayfa bağlamı + get_cart); ürün araması değil.'],
        'storeInfo' => ['magaza_bilgisi', 'Kargo / iade / ödeme gibi mağaza konuları ürün dallarından önce (RAG). 7a-2: mesajda sepete ekleme isteği varsa atlanır ("kapıda ödeme ile bunu sepete ekle").'],
        'cartRemove' => ['sepetten_cikar', 'Sepetten çıkarma tarayıcıda, müşterinin sepet listesinden yapılır (×).'],
        'advice' => ['tavsiye', 'Tavsiye sorusu ("bunu alayım mı") sepete ekleme değil; ad tek karta uyuyorsa kart kodla gösterilir.'],
        'addToCart' => ['sepete_ekle', 'Sepete ekleme / odak: hedef ürün kodla seçilir (ad > sıra sözü > son tek ürün > kartta seçilen > ürün sayfası).'],
        'priceQuestion' => ['fiyat_sorusu', 'G2: ürün fiyat sorusu ürün kartı ve fiyatla, model çağrılmadan; sepete ekleme isteği değilse.'],
        'availability' => ['secenek_sorusu', 'Odaktaki ürünün seçenek / stok sorusu ürünün varyantlarından cevaplanır; yeni arama yapılmaz.'],
        'shownFollowUp' => ['takip', 'Gösterilen kartlara gönderme ("bunlardan siyahı", "en ucuzu") o kartlar üzerinde.'],
        'mergeState' => [null, 'Cevap vermez: hafızayı (context) bu turun sinyalleriyle günceller; sonraki adımlar ona bakar.'],
        'genderSemantic' => ['anlamsal', 'Kategori sözü yok, cinsiyet + tarif: cinsiyet süzgeçli anlamsal arama (yakın ürün yoksa soru akışı sürer).'],
        'decideNextStep' => ['kategori', 'Dilim 2: kategori adayları ve bu turun sinyali varsa ürün göster ya da netleştirme sorusu sor.'],
        'categoryWithFilter' => ['kategori', 'Tek kategori + süzgeç: doğrudan ürünler.'],
        'categoryList' => ['kategori', 'Kategori adayı var ama karar çıkmadı: alt kategoriler.'],
        'brandWithFilter' => ['marka', 'Kategorisiz marka + süzgeç: markanın ürünleri.'],
        'generalSemantic' => ['anlamsal', 'Kod aday bulamadı: ürün sözlüğü / tarif dilinde anlamsal arama.'],
        'model' => ['model', 'Kodun karar veremediği açık uçlu istek modele (araç çağrıları doğrulanır).'],
    ];

    public function __construct(private readonly ChatResponder $responder)
    {
    }

    public function handle(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        return $this->route(app(InputStage::class)->run($conversation, $message, $model, $tools, $widget));
    }

    public function route(RouterTurn $t): JsonResponse
    {
        // Çıkış (cevabın kaydı) bu yönlendiricinin ChatResponder'ında: tekrar koruması (7c-1) burada kurulur.
        $this->responder->guard($t->tools);

        // G8: bu turdan önceki son mesaj; cevabı veren dalın adı bu turun asistan mesajlarına yazılır.
        $messageFloor = (int) ChatMessage::acrossStores()->where('conversation_id', $t->conversation->id)->max('id');

        foreach (self::RULES as $step => [$route]) {
            $response = $this->{$step}($t);
            if ($response !== null) {
                $this->recordGuards($t);
                if ($route !== null) {
                    ChatMessage::acrossStores()->where('conversation_id', $t->conversation->id)->where('id', '>', $messageFloor)
                        ->where('role', 'assistant')->update(['route' => $route]);
                }

                return $response;
            }
        }

        // model adımı her zaman cevap verir; buraya gelinmez.
        return $this->responder->respond($t->conversation, '');
    }

    // 1. Önceki tur "Hangisini ekleyeyim?" / "Hangi beden?" diye sorduysa cevap bu turda tamamlanır.
    private function pendingChoice(RouterTurn $t): ?JsonResponse
    {
        if (($answer = (new ProductTalk($t->tools))->pending($t->conversation, $t->message, $t->widget)) !== null) {
            return $this->responder->respondTalk($t->conversation, $answer);
        }

        return null;
    }

    // 2. Sohbetten sipariş akışı: "siparişi tamamla", "satın almak istiyorum" → start_checkout.
    private function checkoutIntent(RouterTurn $t): ?JsonResponse
    {
        $intent = app(CheckoutIntent::class);
        if ($intent->matches($t->message, $t->filters, $t->widget, $t->tools)) {
            // "bunu sepete ekle ve ödemeye geç": önce sepete ekleme dalı çalışır; doğrudan ekleme çıkarsa sipariş kartı ardından.
            // H1: sepet doluyken hedefsiz "sipariş ver…" sepetin siparişidir — kart doğrudan.
            if (($t->tools->addToCartIntent($t->message)['explicit'] ?? false) === true
                && ! $intent->ordersFilledCart($t->message, $t->filters, $t->widget, $t->tools)) {
                $t->widget->checkoutAfterCart = true;
            } else {
                $t->widget->actions[] = ['type' => 'start_checkout'];

                return $this->responder->respond($t->conversation, CheckoutIntent::REPLY);
            }
        }

        return null;
    }

    // 3. Sepet sorusu: cevap sayfa bağlamından, ayrıntı get_cart aksiyonuyla.
    private function cartQuestion(RouterTurn $t): ?JsonResponse
    {
        if ($t->tools->matchCartIntent($t->message)) {
            $t->widget->actions[] = ['type' => 'get_cart'];

            return $this->responder->respond($t->conversation, $this->responder->widgetCartReply());
        }

        return null;
    }

    // 4. Mağaza bilgisi (RAG): maskeli mesajla (H5).
    private function storeInfo(RouterTurn $t): ?JsonResponse
    {
        // Gece işi 7a-2 (tek kural): sepete ekleme dalının niyet denetimi mesajda bir sepete ekleme isteği bulursa ("kapıda
        // ödeme ile bunu sepete ekle") RAG bu mesaj için atlanır; zincir bugünkü sırayla sürer. Denetimin istisnaları
        // (tavsiye sorusu, "favorilere ekle", olumsuz / geçmiş zaman / edilgen) aynen geçerli.
        if ($t->tools->addToCartIntent($t->message) !== null) {
            return null;
        }

        if (app(StoreInfo::class)->matches($t->message, $t->filters)
            && ($info = app(StoreInfo::class)->answer($t->widget->store, $t->safeMessage, $t->conversation->id, $t->model)) !== null) {
            // 8a: RAG cevabı kaydedilmeden hemen önce — parçalardaki enjeksiyon şüphesi ve çıkış denetiminin guard adları.
            array_push($t->guards, ...($info['guards'] ?? []));
            $response = $this->responder->respond($t->conversation, $info['reply']);

            return $response->setData([...$response->getData(true), 'sources' => $info['sources']]);
        }

        return null;
    }

    // 5. Sepetten çıkarma isteği (ProductTalk bu turda kurulur).
    private function cartRemove(RouterTurn $t): ?JsonResponse
    {
        $t->talk = new ProductTalk($t->tools);

        if ($t->tools->matchCartRemoveIntent($t->message)) {
            $t->widget->actions[] = ['type' => 'get_cart'];

            return $this->responder->respond($t->conversation, 'Sepetin aşağıda; çıkarmak istediğin ürünün yanındaki × ile çıkarabilirsin.');
        }

        return null;
    }

    // 6. Tavsiye sorusu: ad gösterilen tek karta uyuyorsa kartı kod gösterir.
    private function advice(RouterTurn $t): ?JsonResponse
    {
        if ($t->tools->isAdviceQuestion($t->message)) {
            $named = $t->talk->namedCards($t->conversation, $t->message, $t->widget, catalog: false);

            if ($named !== null && count($named) === 1) {
                return $this->responder->respond($t->conversation, "{$named[0]['name']} aşağıda; kararı sana bırakıyorum. İstersen karttan sepetine ekleyebilirsin.", $named);
            }
        }

        return null;
    }

    // 7. Sepete ekleme / odak.
    private function addToCart(RouterTurn $t): ?JsonResponse
    {
        $t->intent = $t->tools->addToCartIntent($t->message);

        if ($t->tools->routesToAddToCart($t->intent, $t->filters) || ($t->intent !== null && $t->talk->namesOneShownCard($t->conversation, $t->message, $t->widget))) {
            $handled = $t->talk->addToCart($t->conversation, $t->message, $t->intent, $t->filters, $t->widget);

            if ($handled !== null) {
                return $this->responder->respondTalk($t->conversation, $handled);
            }
        }

        return null;
    }

    // 7b. G2 (2026-12-01): ürün fiyat sorusu ("X kaç para", "bu ne kadar") — kart + fiyat, model çağrılmaz.
    private function priceQuestion(RouterTurn $t): ?JsonResponse
    {
        if ($t->intent === null && ($answer = $t->talk->priceQuestion($t->conversation, $t->message, $t->widget)) !== null) {
            return $this->responder->respondTalk($t->conversation, $answer);
        }

        return null;
    }

    // 8. Odaktaki ürünün seçenek / stok sorusu.
    private function availability(RouterTurn $t): ?JsonResponse
    {
        if ($t->intent === null && ($answer = $t->talk->availability($t->conversation, $t->message, $t->filters, $t->widget)) !== null) {
            return $this->responder->respondTalk($t->conversation, $answer);
        }

        return null;
    }

    // 9. Gösterilen kartlarda takip ("onlardan siyah olanı", "bunların en ucuzu").
    private function shownFollowUp(RouterTurn $t): ?JsonResponse
    {
        if (($followUp = (new ShownResultsFollowUp($t->tools))->answer($t->conversation, $t->message, $t->filters)) !== null) {
            return $this->responder->respond($t->conversation, $followUp['reply'], $followUp['products']);
        }

        return null;
    }

    // 10. mergeState + context yazımı (yan etki; cevap vermez).
    private function mergeState(RouterTurn $t): ?JsonResponse
    {
        $filters = $t->filters;
        $t->categoryCandidates = $filters['category_candidates'];
        $t->brand = $filters['brand'];
        $t->brandIsFuzzy = $filters['brand_is_fuzzy'];
        $t->hasOtherFilter = $t->brand !== null || $filters['color'] !== null || $filters['min_price'] !== null || $filters['max_price'] !== null;

        $previousState = $t->conversation->context ?? $t->tools->emptyState();
        // Dilim 2: bekleyen sorunun cevabı ("erkek", "alt giyim") da bu turun sinyalidir.
        $answeredQuestion = ($previousState['pending_question'] ?? null) !== null
            && $t->tools->matchPendingOption($previousState['pending_question'], $t->message) !== null;

        $t->state = $t->tools->mergeState($previousState, $filters, $t->safeMessage);
        $t->conversation->update(['context' => $t->state]);

        $t->hasSignalThisTurn = $t->categoryCandidates !== [] || $t->hasOtherFilter || $filters['gender'] !== null || $answeredQuestion;

        return null;
    }

    // 11. Kategori yok, cinsiyet + tarif: cinsiyet süzgeçli anlamsal arama.
    private function genderSemantic(RouterTurn $t): ?JsonResponse
    {
        if ($t->categoryCandidates === [] && $t->filters['gender'] !== null && $t->brand === null
            && ($semantic = app(SemanticSearch::class)->answer($t->tools, $t->widget->store, app(Guardrails::class)->embeddingText($t->safeMessage), $t->filters)) !== null) {
            return $this->responder->respond($t->conversation, $semantic['reply'], $semantic['products']);
        }

        return null;
    }

    // 12. Dilim 2: decideNextStep (ürün göster ya da soru sor).
    private function decideNextStep(RouterTurn $t): ?JsonResponse
    {
        $state = $t->state;
        if ($state['category_candidates'] !== [] && $t->hasSignalThisTurn) {
            $decision = $t->tools->decideNextStep($state);

            if ($decision['action'] === 'show_products') {
                $decisionFilters = $decision['filters'];
                $args = ['category_id' => $decisionFilters['category_ids'][0] ?? null];
                foreach (['brand', 'color', 'min_price', 'max_price'] as $key) {
                    if ($decisionFilters[$key] !== null) {
                        $args[$key] = $decisionFilters[$key];
                    }
                }

                $result = $t->tools->execute('search_products', $args);
                $reply = $this->responder->toolReply('search_products', $result);
                if ($state['brand_is_fuzzy']) {
                    $reply = "\"{$state['brand']}\" markasını mı demek istedin? " . $reply;
                }
                if ($t->filters['category_is_fuzzy']) {
                    $fuzzyNames = implode(' / ', array_unique(array_column($t->categoryCandidates, 'name')));
                    $reply = "\"{$fuzzyNames}\" kategorisini mi demek istedin? " . $reply;
                }
                $reply .= $t->tools->describeActiveFilters($state);
                // Sprint Bölüm 4: bütçe söylenmediyse profildeki fiyat aralığı öneri olarak (widget; profil yoksa boş).
                $reply .= ProfileHints::budget($t->widget, $state, $result['products'] ?? []);

                return $this->responder->respond($t->conversation, $reply, $result['products'] ?? []);
            }

            if ($decision['action'] === 'ask_question' && $decision['question'] !== null) {
                $state['pending_question'] = $decision['question'];
                $t->state = $state;
                $t->conversation->update(['context' => $state]);

                return $this->responder->respond($t->conversation, $decision['question']['text'], [], $decision['question']);
            }
        }

        return null;
    }

    // 13a. Tek kategori + süzgeç.
    private function categoryWithFilter(RouterTurn $t): ?JsonResponse
    {
        $filters = $t->filters;
        if (count($t->categoryCandidates) === 1 && $t->hasOtherFilter) {
            $args = ['category_id' => $t->categoryCandidates[0]['id']];
            if ($t->brand !== null) {
                $args['brand'] = $t->brand;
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

            $result = $t->tools->execute('search_products', $args);
            $reply = $this->responder->toolReply('search_products', $result);
            if ($t->brandIsFuzzy) {
                $reply = "\"{$t->brand}\" markasını mı demek istedin? " . $reply;
            }

            return $this->responder->respond($t->conversation, $reply, $result['products'] ?? []);
        }

        return null;
    }

    // 13b. Kategori listesi.
    private function categoryList(RouterTurn $t): ?JsonResponse
    {
        if (count($t->categoryCandidates) >= 1) {
            $categoryName = $t->tools->matchCategory($t->message);
            $result = $t->tools->execute('list_categories', ['parent' => $categoryName]);

            return $this->responder->respond($t->conversation, $this->responder->toolReply('list_categories', $result));
        }

        return null;
    }

    // 13c. Marka + süzgeç.
    private function brandWithFilter(RouterTurn $t): ?JsonResponse
    {
        $state = $t->state;
        if ($state['category_candidates'] === [] && $state['brand'] !== null && $t->hasOtherFilter) {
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

            $result = $t->tools->execute('search_products', $args);
            $reply = $this->responder->toolReply('search_products', $result);
            if ($t->brandIsFuzzy) {
                $reply = "\"{$t->brand}\" markasını mı demek istedin? " . $reply;
            }
            $reply .= $t->tools->describeActiveFilters($state);

            return $this->responder->respond($t->conversation, $reply, $result['products'] ?? []);
        }

        return null;
    }

    // 14. Kod aday bulamadı: hibrit anlamsal arama.
    private function generalSemantic(RouterTurn $t): ?JsonResponse
    {
        // 8a: gömme sorgusu ve kelime kapısı maskeli metinle (yer tutucular atılmış; kişisel veri yoksa ham mesajla aynı).
        if ($t->state['category_candidates'] === []
            && ($semantic = app(SemanticSearch::class)->answer($t->tools, $t->widget->store, app(Guardrails::class)->embeddingText($t->safeMessage), $t->filters)) !== null) {
            return $this->responder->respond($t->conversation, $semantic['reply'], $semantic['products']);
        }

        return null;
    }

    // 15. Model (son çare): skill seçimi → ModelGateway → araç döngüsü.
    private function model(RouterTurn $t): ?JsonResponse
    {
        $conversation = $t->conversation;
        $tools = $t->tools;
        $widget = $t->widget;

        $recentMessages = $conversation->messages()
            ->latest()
            ->take(ChatResponder::MAX_HISTORY_MESSAGES)
            ->get()
            ->reverse()
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->values()
            ->toArray();

        // Widget: modelin sepete ekleyebileceği ürünler (ID doğrulamasının kaynağı da bu liste).
        $allowedProductIds = $this->responder->shownProductIds($conversation);

        $skills = app(SkillRegistry::class)->select($t->safeMessage, 'widget',
            $allowedProductIds !== [] ? ['gosterilen_urunler'] : []);

        $shownProducts = $tools->productCardsByIds($allowedProductIds);
        // 8a: modele giden ürün metinlerinde enjeksiyon şüphesi (yalnız kayıt).
        array_push($t->guards, ...app(Guardrails::class)->scan(array_map(fn (array $p) => $p['name'].' '.($p['brand'] ?? ''), $shownProducts), 'product'));
        $systemContent = $this->responder->widgetSystemPrompt($skills->instructions(), $widget, $shownProducts);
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
            $modelReply = $t->model->chat(new ModelRequest($messages, $definitions, $conversation->id, skills: $skills->names()));
            // Gece işi 8c: araç çağrıları o turda açılan araçların şemasına göre denetlenir; şema hatasında model bir kez
            // yeniden çağrılır (aynı mesajlar + kısa hata notu).
            // Denetim tüm araç tanımlarına göre: "o turda açılmamış araç" kuralı uygulanmadı (WidgetChatTest'in bir
            // beklentisini değiştirirdi — rapor); bilinmeyen ad reddedilir.
            $toolCalls = $this->checkedToolCalls($t, $modelReply->toolCalls, $tools->definitions());
            if ($toolCalls === null) {
                $t->guards[] = 'tool_retry';
                $retry = $t->model->chat(new ModelRequest([...$messages, ['role' => 'system', 'content' => self::SCHEMA_NOTE]], $definitions,
                    $conversation->id, skills: $skills->names()));
                $toolCalls = $this->checkedToolCalls($t, $retry->toolCalls, $tools->definitions());
                if ($toolCalls === null) {
                    $t->guards[] = 'tool_args_invalid';
                    $toolCalls = [];
                }
            }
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

        return $this->toolLoop($t, $toolCalls, $allowedProductIds);
    }

    // 8c: şema hatası notu (modele; müşteriye gösterilmez).
    private const SCHEMA_NOTE = 'Önceki araç çağrının argümanları aracın şemasına uymuyor. Zorunlu alanları doğru tipte vererek aracı yeniden çağır.';

    // Bilinmeyen araç atılır (tool_not_allowed:<ad>; müşteriye "Bilinmeyen tool" yazılmaz), argümanlar zorlanır
    // (tool_args_coerced). null = şema hatası.
    /** @return list<array{name: string, arguments: array}>|null */
    private function checkedToolCalls(RouterTurn $t, array $toolCalls, array $definitions): ?array
    {
        $validator = app(ToolCallValidator::class);
        $checked = [];
        foreach ($toolCalls as $call) {
            $result = $validator->validate($call, $definitions);
            if ($result['status'] === 'not_allowed') {
                $t->guards[] = 'tool_not_allowed:'.(string) ($call['name'] ?? '');

                continue;
            }
            if ($result['status'] === 'invalid') {
                return null;
            }
            if ($result['coerced']) {
                $t->guards[] = 'tool_args_coerced';
            }
            $checked[] = ['name' => $call['name'], 'arguments' => $result['arguments']];
        }

        return $checked;
    }

    // 8c / 8a: guard adları bu turun son izine (chat_traces.guards) yazılır; bu turda model çağrılmadıysa yalnız guard
    // adlarını taşıyan bir iz satırı açılır (purpose 'guard', metin yok).
    private function recordGuards(RouterTurn $t): void
    {
        $guards = array_values(array_unique($t->guards));
        if ($guards === []) {
            return;
        }
        $trace = ChatTrace::acrossStores()->where('conversation_id', $t->conversation->id)->where('id', '>', $t->traceFloor)->orderByDesc('id')->first();
        if ($trace !== null) {
            $trace->update(['guards' => array_values(array_unique([...($trace->guards ?? []), ...$guards]))]);

            return;
        }
        ChatTrace::create(['store_id' => $t->widget->store->id, 'conversation_id' => $t->conversation->id, 'model' => '-', 'purpose' => 'guard',
            'outcome' => 'flagged', 'guards' => $guards]);
    }

    // Araç döngüsü (8c bu adıma takılır).
    private function toolLoop(RouterTurn $t, array $toolCalls, array $allowedProductIds): JsonResponse
    {
        $conversation = $t->conversation;
        $tools = $t->tools;
        $widget = $t->widget;

        if (empty($toolCalls)) {
            return $this->responder->respond(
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
                $browser = $tools->browserAction($name, $arguments, [...$allowedProductIds, ...$searchedProductIds]);
                if ($browser['action'] !== null) {
                    $widget->actions[] = $browser['action'];
                }
                if (isset($browser['card'])) {
                    $foundProducts[$browser['card']['id']] = $browser['card'];
                }
                $replies[] = $browser['reply'];

                continue;
            }

            $result = $tools->execute($name, $arguments);
            $replies[] = $this->responder->toolReply($name, $result);

            if ($name === 'search_products' && ! empty($result['products'])) {
                foreach ($result['products'] as $product) {
                    $foundProducts[$product['id']] = $product;
                    $searchedProductIds[] = $product['id'];
                }
            } elseif ($name === 'get_product' && ! empty($result['product'])) {
                $foundProducts[$result['product']['id']] = $result['product'];
            }
        }

        return $this->responder->respond(
            $conversation,
            implode("\n", array_filter($replies)),
            array_values($foundProducts)
        );
    }
}
