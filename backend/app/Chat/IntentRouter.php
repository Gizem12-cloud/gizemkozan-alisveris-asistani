<?php

namespace App\Chat;

use App\AI\ModelGateway;
use App\AI\ModelRequest;
use App\AI\ModelUnavailable;
use App\AI\Skills\SkillRegistry;
use App\Guardrails\PersonalDataMasker;
use App\Models\ChatConversation;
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
// Site ucu (/api/chat) ve CHAT_ROUTER=legacy eski yolda kalır.
class IntentRouter
{
    // Sıra = eski handleMessage'in dal sırası. Her adım: fn (RouterTurn) => ?JsonResponse.
    public const STEPS = [
        'pendingChoice', 'checkoutIntent', 'cartQuestion', 'storeInfo', 'cartRemove', 'advice', 'addToCart', 'availability',
        'shownFollowUp', 'mergeState', 'genderSemantic', 'decideNextStep', 'categoryWithFilter', 'categoryList', 'brandWithFilter',
        'generalSemantic', 'model',
    ];

    public function __construct(private readonly ChatResponder $responder)
    {
    }

    public function handle(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        $t = $this->begin($conversation, $message, $model, $tools, $widget);

        return $this->route($t);
    }

    // Girdi (0): maskele + kullanıcı mesajını kaydet; karar akışı ham mesajla (extractFilters).
    public function begin(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): RouterTurn
    {
        // Kişisel veri (inceleme, 2026-10-21): kayda ve modele maskeli metin gider (model geçmişi kayıttan okur);
        // koddaki karar akışı mesajın kendisiyle çalışır ama hafızaya (last_message) da maskelisi yazılır.
        $safeMessage = app(PersonalDataMasker::class)->mask($message);
        $this->responder->guard($tools);

        $conversation->messages()->create([
            'role' => 'user',
            'content' => $safeMessage,
        ]);

        return new RouterTurn($conversation, $message, $safeMessage, $model, $tools, $widget, $tools->extractFilters($message));
    }

    public function route(RouterTurn $t): JsonResponse
    {
        foreach (self::STEPS as $step) {
            $response = $this->{$step}($t);
            if ($response !== null) {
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
        if (app(CheckoutIntent::class)->matches($t->message, $t->filters, $t->widget, $t->tools)) {
            // "bunu sepete ekle ve ödemeye geç": önce sepete ekleme dalı çalışır; doğrudan ekleme çıkarsa sipariş kartı ardından.
            if (($t->tools->addToCartIntent($t->message)['explicit'] ?? false) === true) {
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
        if (app(StoreInfo::class)->matches($t->message, $t->filters)
            && ($info = app(StoreInfo::class)->answer($t->widget->store, $t->safeMessage, $t->conversation->id, $t->model)) !== null) {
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
            && ($semantic = app(SemanticSearch::class)->answer($t->tools, $t->widget->store, $t->message, $t->filters)) !== null) {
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

                $result = $t->tools->execute('search_products', $args, null);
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

            $result = $t->tools->execute('search_products', $args, null);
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
            $result = $t->tools->execute('list_categories', ['parent' => $categoryName], null);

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

            $result = $t->tools->execute('search_products', $args, null);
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
        if ($t->state['category_candidates'] === []
            && ($semantic = app(SemanticSearch::class)->answer($t->tools, $t->widget->store, $t->message, $t->filters)) !== null) {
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

        $systemContent = $this->responder->widgetSystemPrompt($skills->instructions(), $widget, $tools->productCardsByIds($allowedProductIds));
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

        return $this->toolLoop($t, $modelReply->toolCalls, $allowedProductIds);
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

            $result = $tools->execute($name, $arguments, null);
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
