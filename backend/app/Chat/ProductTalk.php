<?php

namespace App\Chat;

use App\Models\ChatConversation;
use App\Search\ProductNameQuery;
use App\Search\ProductNameSearch;
use App\Services\ChatTools;
use App\Services\TurkishText;
use App\Services\WidgetTurn;

// Yazılı / sesli komutla ürün işlemleri (2026-11-23 gece; sadece widget yolu, model çağrılmaz):
//   - odak ürün: mesajdaki ürün adı > sıra sözü ("ilki", "ikincisini", "en ucuzu") > müşterinin kartta seçim yaptığı
//     kart (widget bağlamı focus) > ürün sayfası > son tek ürünlü cevap > son gösterilen kartlar;
//   - seçenek / stok sorusu ("pembe rengi yok mu", "M bedeni var mı", "XL kaldı mı") odaktaki ürünün varyantlarından;
//   - sepete ekleme: seçenekler metinden çözülür (ProductOptions: small → S, medium / orta → M, renkler, "2 tane");
//     hepsi belli ve stoktaysa doğrudan ekleme (cart_add — açık bir ekleme isteğinde buton şartı yok, sepet geri
//     alınabilir), eksik seçenek varsa bilinenler kartta seçili gelir ve sadece eksik olan sorulur ("Hangi beden: M, L,
//     XL?"), seçilen kombinasyon stokta yoksa söylenir ve stoktakiler önerilir;
//   - birden çok aday kartta kısa soru ("Hangisini ekleyeyim? 1) … 2) …"); cevap (sıra sözü, ad ya da butondaki ad)
//     bir sonraki turda bekleyen seçimle (context.pending_choice) tamamlanır.
// Cevaplar: ['reply' => string, 'products' => [kart], 'question' => ?['type','text','options' => [['label']]]].
//
// Mimari revizyon 7 (2026-11-24, demo kontrolü A1-A3, A5, A6): odak sırası değişti — sıra sözü > botun SON ürün gösteren
// cevabı tek ürünse o > kartta seçilen > ürün sayfası > son liste (A1: "en pahalısı" → Rota Pantolon gösterildikten sonra
// "siyah medium ekle" sayfadaki ürünü ekliyordu). Odak kesin değilse (ürün sayfası, sohbette başka ürünler gösterilmişken;
// listeden süzülerek tek kalan) doğrudan eklenmez, kısa onay sorulur ("Rota Klasik, Siyah / M ekleyeyim mi?") — A3. Adda
// renk / beden geçen ürün yüzünden ad araması tıkanmaz (A2). Başarısız eklemede söylenen seçenek bir sonraki denemeye taşınır (A6).
final class ProductTalk
{
    private const MAX_QUANTITY = 10;

    private const AVAILABILITY_CUES = '/(?<![\p{L}\p{N}])(?:var\s?mi(?:dir)?|var\s?midir|yok\s?mu|kaldi\s?mi|kalmadi\s?mi|mevcut\s?mu|stokta\s?mi|bulunuyor\s?mu|bulunur\s?mu|neler|hangi(?:leri)?)(?![\p{L}\p{N}])/u';

    private const ORDINALS = [
        'ilk' => 0, 'birinci' => 0, 'ikinci' => 1, 'ucuncu' => 2, 'dorduncu' => 3, 'besinci' => 4, 'altinci' => 5,
        'sonuncu' => -1,
    ];

    public function __construct(private readonly ChatTools $tools)
    {
    }

    // --- Bekleyen seçim (önceki turun sorusu) ---

    // Önceki tur "Hangisini…?" ya da "Hangi beden…?" diye sorduysa bu mesaj onu tamamlıyor mu. Tamamlamıyorsa bekleyen
    // seçim silinir ve akış her zamanki gibi sürer (null).
    public function pending(ChatConversation $conversation, string $message, WidgetTurn $widget): ?array
    {
        $pending = $conversation->context['pending_choice'] ?? null;
        if (! is_array($pending)) {
            return null;
        }
        $this->clearPending($conversation);

        if (($pending['type'] ?? null) === 'product') {
            $cards = $this->tools->productCardsInOrder(array_map('intval', $pending['ids'] ?? []));
            $card = $this->pick($cards, $message, $conversation, $widget, exact: true);
            if ($card === null) {
                return null;
            }
            $original = (string) ($pending['message'] ?? '');

            return ($pending['intent'] ?? null) === 'add'
                ? $this->propose($conversation, $card, (int) ($pending['quantity'] ?? 1), "{$original} {$message}", $widget)
                : $this->answerAbout($conversation, $card, "{$original} {$message}");
        }

        // Mimari revizyon 7 (A3): "… ekleyeyim mi?" onayı. Evet → ekleme; hayır → vazgeçildi; başka söz → akış sürer.
        if (($pending['type'] ?? null) === 'confirm') {
            $card = $this->tools->productCardsByIds([(int) ($pending['product_id'] ?? 0)])[(int) ($pending['product_id'] ?? 0)] ?? null;
            $answer = self::yesNo($message);
            if ($card === null || $answer === null) {
                return null;
            }
            if ($answer === false) {
                return $this->reply('Tamam, eklemiyorum. Hangi ürünü istersin?');
            }
            $widget->actions[] = ['type' => 'cart_add', 'product_id' => $card['id'], 'variant_id' => $pending['variant_id'] ?? null,
                'quantity' => (int) ($pending['quantity'] ?? 1)];

            return $this->reply("{$card['name']}".($pending['label'] !== '' ? " ({$pending['label']})" : '')." ×{$pending['quantity']} sepetine ekleniyor.", [$card]);
        }

        if (($pending['type'] ?? null) === 'option') {
            $card = $this->tools->productCardsByIds([(int) ($pending['product_id'] ?? 0)])[(int) ($pending['product_id'] ?? 0)] ?? null;
            if ($card === null) {
                return null;
            }
            $mentions = ProductOptions::mentions($card, $message);
            if ($mentions['named'] === [] && $mentions['absent'] === []) {
                return null;
            }
            // Mesaj başka bir ürünü işaret ediyor ("en ucuzunu L ekle", "jogger pantolonu M ekle"): bekleyen soru bırakılır.
            $list = $this->tools->productCardsInOrder(self::lastListProductIds($conversation));
            $named = $this->namedCards($conversation, $message, $widget, catalog: false);
            if ((count($list) > 1 && self::ordinal($list, $message) !== null)
                || ($named !== null && $named !== [] && ! in_array($card['id'], array_column($named, 'id'), true))) {
                return null;
            }
            $named = array_intersect_key((array) ($pending['named'] ?? []), array_flip(ProductOptions::names($card)));

            return $this->propose($conversation, $card, (int) ($pending['quantity'] ?? 1), $message, $widget, $named);
        }

        return null;
    }

    // --- Sepete ekleme ---

    // null: bu dal karar vermedi (mesajda ürün araması var ve hedef bulunamadı — akış sürer).
    public function addToCart(ChatConversation $conversation, string $message, array $intent, array $filters, WidgetTurn $widget): ?array
    {
        $quantity = $intent['quantity'] ?? 1;
        $named = $this->namedCards($conversation, $message, $widget, catalog: true);

        // Mimari revizyon 7 (A6): önceki başarısız denemede söylenen seçenekler ("… medium bedenine ekle" → bulamadım) bu
        // denemeye eklenir (mesajda söylenen üstüne yazar); bir tur geçerli.
        $remembered = (string) ($conversation->context['remembered_options'] ?? '');
        if ($remembered !== '') {
            $this->setContext($conversation, 'remembered_options', null);
            $message = trim($remembered.' '.$message);
        }

        // Mesajda katalogdaki bir ürün adı geçiyor: hedef sadece o ada uyan ürün(ler) (Gizem, 2026-10-20).
        if ($named !== null) {
            if ($named === []) {
                $this->rememberOptions($conversation, $message);

                return $this->reply('Bu adla bir ürün bulamadım. Hangi ürünü eklemek istersin? Ürünün adını yazarsan bulup gösteririm.');
            }

            return $this->proposeFromCards($conversation, $named, $quantity, $message, $widget);
        }

        $focus = $this->focus($conversation, $message, $widget);

        if ($focus['source'] === 'missing_page_product') {
            return $this->reply('Bu ürünü kataloğumda bulamadım; sayfadaki "Sepete ekle" butonunu kullanabilirsin.');
        }

        if (count($focus['cards']) === 1) {
            return $this->propose($conversation, $focus['cards'][0], $quantity, $message, $widget, $focus['options'], certain: $focus['certain']);
        }

        // Birden çok kart: mesajdaki tür / renk / marka ve seçeneklerle süzülür (süzülüp tek kalan kesin değil → onay).
        $candidates = $this->tools->filterCardsBySignals($focus['cards'], $filters);
        $candidates = $this->withMentionedOptions($candidates, $message);

        if (count($candidates) === 1) {
            return $this->propose($conversation, $candidates[0], $quantity, $message, $widget, certain: false);
        }

        if ($candidates !== []) {
            return $this->proposeFromCards($conversation, $candidates, $quantity, $message, $widget);
        }

        // Mesajda ürün araması var ("siyah mont sepete ekle"): bugünkü akış ürünleri bulur, müşteri karttan ekler.
        if ($this->tools->hasCatalogSignal($filters)) {
            return null;
        }

        $this->rememberOptions($conversation, $message);

        return $this->reply('Hangi ürünü eklemek istersin? Ürünün adını yazarsan bulup gösteririm.');
    }

    // Ad gösterilen kartlardan tam birine uyuyor mu (zayıf niyet + arama cümlesi yine de sepete ekleme sayılır).
    public function namesOneShownCard(ChatConversation $conversation, string $message, WidgetTurn $widget): bool
    {
        $named = $this->namedCards($conversation, $message, $widget, catalog: false);

        return $named !== null && count($named) === 1;
    }

    // Mesajdaki ürün adı: null = mesajda katalogdaki bir ürün adının parçası yok. Varsa adına uyan kartlar: önce son
    // gösterilen kartlar, $catalog ise yoksa mağaza kataloğu; parçaları adda yan yana geçenler öne alınır. Boş liste:
    // ad var ama hiçbir ürüne uymuyor.
    public function namedCards(ChatConversation $conversation, string $message, WidgetTurn $widget, bool $catalog): ?array
    {
        $search = app(ProductNameSearch::class);
        // G1 (b): mağaza bilgisi konu sözleri ("kapıda ödeme", "kargo") ad parçası değil.
        $name = $search->knownTokens($widget->store, ProductNameQuery::fromMessage($message)->without(StoreInfo::topicWords($message)));

        if ($name->isEmpty()) {
            return null;
        }

        $lastShown = $this->tools->productCardsInOrder(self::lastShownProductIds($conversation));
        $cards = array_values(array_filter($lastShown, fn (array $card) => $name->matches($card['name'])));

        if ($cards === [] && $catalog) {
            $cards = $this->tools->productCardsInOrder($search->find($widget->store, $name));
        }

        // Mimari revizyon 7 (A2): renk / beden sözleri bazı ürünlerin adında da geçiyor ("Örnek Ürün 6 (Siyah)") ve adı
        // tıkıyordu ("erkek kumaş klasik pantolonun siyah rengini medium bedenine ekle" → bulamadım). Sonuç yoksa seçenek
        // sözleri atılıp tekrar aranır.
        if ($cards === []) {
            $withoutOptions = $name->only(array_values(array_filter($name->tokens(), fn (string $token) => ! isset(ProductOptions::COLOR_WORDS[$token])
                && ! in_array($token, ProductOptions::SIZE_TOKENS, true) && ! isset(ProductOptions::SIZE_ALIASES[$token]))));
            if (! $withoutOptions->isEmpty() && $withoutOptions->tokens() !== $name->tokens()) {
                $name = $withoutOptions;
                $cards = array_values(array_filter($lastShown, fn (array $card) => $name->matches($card['name'])));
                if ($cards === [] && $catalog) {
                    $cards = $this->tools->productCardsInOrder($search->find($widget->store, $name));
                }
            }
        }

        if (count($cards) > 1) {
            $inOrder = array_values(array_filter($cards, fn (array $card) => $name->matchesInOrder($card['name'])));
            $cards = $inOrder !== [] ? $inOrder : $cards;
        }

        return $cards;
    }

    // --- Fiyat sorusu (G2, 2026-12-01) ---

    // "Örnek Ürün 7 kaç para", "X'in fiyatı ne", "X ne kadar", "X kaça": ürün kartı + fiyat, model çağrılmaz. Ürün: adı ad
    // aramasıyla tek bir ürüne uyuyorsa o; mesajda ad yoksa ("bu ne kadar") odaktaki ürün tekse o. Mesajda mağaza bilgisi
    // konusu varsa ("kargo ne kadar") fiyat sorusu değil (bugünkü gibi mağaza bilgisine gider). null = bu dal değil.
    public function priceQuestion(ChatConversation $conversation, string $message, WidgetTurn $widget): ?array
    {
        $name = self::priceQuestionName($message);
        if ($name === null) {
            return null;
        }

        $named = $this->namedCards($conversation, $name, $widget, catalog: true);
        if ($named !== null) {
            return count($named) === 1 ? $this->reply(self::priceReply($named[0]), [$named[0]]) : null;
        }

        // Ad yok: mesajın geri kalanı yalnız dolgu / gösterici ("bu", "bunun") olmalı; bilinmeyen bir ad ("çorap") odağa düşmez.
        if (! ProductNameQuery::fromMessage($name)->isEmpty()) {
            return null;
        }

        $cards = $this->focus($conversation, $name, $widget)['cards'];

        return count($cards) === 1 ? $this->reply(self::priceReply($cards[0]), [$cards[0]]) : null;
    }

    // Fiyat sorusuysa mesajın fiyat sözü atılmış hâli (normalize; ad araması bunun üstünde), değilse null. Fiyat sözü mesajın
    // sonunda olmalı: "kaç para", "kaça", "ne kadar", "fiyatı (ne / nedir / ne kadar / kaç / kaç para)" (+ "acaba").
    public static function priceQuestionName(string $message): ?string
    {
        if (StoreInfo::topicWords($message) !== []) {
            return null;
        }

        $normalized = rtrim(TurkishText::normalize($message), " \t\n?!.");
        $pattern = '/(?:^|\s)(?:fiyat\p{L}*(?:\s+(?:nedir|ne\s+kadar|ne|kac\s+para|kac))?|kac\s+para|kaca|ne\s+kadar)(?:\s+acaba)?$/u';
        if (preg_match($pattern, $normalized, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return trim(substr($normalized, 0, $match[0][1]));
    }

    // Cevap metni: bayi ürününde fiyat söylenmez; satışa kapalı üründe söylenmez (G3); indirimli üründe indirimli + liste
    // fiyatı (G3); normal üründe "{ad}: {fiyat}.".
    public static function priceReply(array $card): string
    {
        if (($card['price_requires_login'] ?? false) === true) {
            return 'Fiyatı görmek için bayi girişi gerekiyor.';
        }
        if (($card['not_for_sale'] ?? false) === true) {
            return 'Bu ürün şu an satışta değil.';
        }
        if (($card['discount_price'] ?? null) !== null) {
            return $card['name'].': '.ShownResultsFollowUp::priceText($card['discount_price']).' (liste fiyatı '.ShownResultsFollowUp::priceText($card['price']).').';
        }

        return $card['name'].': '.ShownResultsFollowUp::priceText($card['price']).'.';
    }

    // --- Seçenek / stok sorusu ---

    // "pembe rengi yok mu", "M bedeni var mı", "XL kaldı mı", "başka rengi var mı": odaktaki ürünün varyantlarından.
    // Odak yoksa ya da mesaj bir seçenekten söz etmiyorsa null. Birden çok kartta mesaj gösterilenlere gönderme
    // yapıyorsa ("bunlardan moru var mı") gösterilen sonuçlar üzerinde takip (ShownResultsFollowUp) cevaplar.
    public function availability(ChatConversation $conversation, string $message, array $filters, WidgetTurn $widget): ?array
    {
        if (! self::isAvailabilityQuestion($message) || ($filters['category_candidates'] ?? []) !== []) {
            return null;
        }

        $named = $this->namedCards($conversation, $message, $widget, catalog: true);
        $focus = $named !== null && $named !== [] ? ['cards' => $named, 'source' => 'named', 'options' => []] : $this->focus($conversation, $message, $widget);
        $cards = $focus['cards'];

        if ($cards === []) {
            return null;
        }

        if (count($cards) === 1) {
            $mentions = ProductOptions::mentions($cards[0], $message);

            return $this->mentionsSomething($mentions) ? $this->answerAbout($conversation, $cards[0], $message) : null;
        }

        if (self::refersToShown($message)) {
            return null;
        }

        $mentioned = array_values(array_filter($cards, fn (array $card) => $this->mentionsSomething(ProductOptions::mentions($card, $message))));
        if ($mentioned === []) {
            return null;
        }

        // Söylenen seçenek stokta olan kartlar.
        $having = array_values(array_filter($mentioned, function (array $card) use ($message) {
            $mentions = ProductOptions::mentions($card, $message);

            return $mentions['absent'] === [] && $mentions['named'] !== [] && ProductOptions::inStockMatching($card, $mentions['named']) !== [];
        }));

        if (count($having) === 1) {
            return $this->answerAbout($conversation, $having[0], $message);
        }

        $spoken = $this->spokenValues($mentioned[0], $message);
        if ($having === []) {
            return $this->reply("Gösterdiğim ürünlerde {$spoken} stokta yok.");
        }

        return $this->reply("Gösterdiğim ürünlerden {$spoken} stokta olanlar aşağıda.", array_map(
            fn (array $card) => [...$card, 'preselected' => ProductOptions::mentions($card, $message)['named']],
            $having,
        ));
    }

    // Kartsız ölçüm (eval de kullanır): stok / seçenek sorusu kalıbı + bir seçenek türü (renk, beden, numara).
    public static function isAvailabilityQuestion(string $message): bool
    {
        return preg_match(self::AVAILABILITY_CUES, TurkishText::normalize($message)) === 1 && ProductOptions::mentionsAnyOption($message);
    }

    // Tek ürün hakkında seçenek / stok cevabı.
    private function answerAbout(ChatConversation $conversation, array $card, string $message): array
    {
        $mentions = ProductOptions::mentions($card, $message);
        $named = $mentions['named'];

        if (($card['stock'] ?? 0) <= 0) {
            return $this->reply("{$card['name']} şu an stokta yok.", [$card]);
        }

        // Kartta olmayan değer: "Bu üründe pembe yok; mevcut renkler: Siyah, Gri, Lacivert."
        foreach ($mentions['absent'] as $option => $spoken) {
            $available = ProductOptions::values($card, $option, true);

            return $this->reply('Bu üründe '.mb_strtolower($spoken, 'UTF-8').' yok; mevcut '.ProductOptions::plural($option).': '
                .($available === [] ? 'stokta seçenek kalmadı' : ProductOptions::listText($available)).'.', [$card]);
        }

        // Sadece seçenek adı ("başka rengi var mı", "bedenleri neler").
        if ($named === []) {
            $parts = array_map(fn (string $option) => 'mevcut '.ProductOptions::plural($option).': '
                .ProductOptions::listText(ProductOptions::values($card, $option, true)), $mentions['asked']);

            return $this->reply(self::capitalize(implode('; ', $parts)).'.', [$card]);
        }

        $label = implode(' / ', $named);

        if (ProductOptions::inStockMatching($card, $named) !== []) {
            $others = array_values(array_diff(ProductOptions::names($card), array_keys($named)));
            $reply = "Evet, {$label} stokta.";
            foreach ($others as $other) {
                $values = ProductOptions::values($card, $other, true, $named);
                if (count($values) > 1) {
                    $reply .= ' Stoktaki '.ProductOptions::plural($other).': '.ProductOptions::listText($values).'.';
                }
            }

            return $this->reply($reply.' İstersen "sepete ekle" de, ekleyeyim.', [[...$card, 'preselected' => $named]]);
        }

        [$problem, $alternatives, $kept] = $this->alternatives($card, $named);

        return $this->reply("{$label} şu an stokta yok".($alternatives === [] ? '.' : '; '.$this->alternativesText($problem, $alternatives, $kept).'.'),
            [$kept === [] ? $card : [...$card, 'preselected' => $kept]]);
    }

    // --- Öneri (tek ürün) ---

    private function proposeFromCards(ChatConversation $conversation, array $cards, int $quantity, string $message, WidgetTurn $widget): array
    {
        if (count($cards) > 1) {
            $this->setPending($conversation, ['type' => 'product', 'intent' => 'add', 'ids' => array_column($cards, 'id'),
                'quantity' => $quantity, 'message' => $message]);
            $names = array_map(fn (array $card, int $i) => ($i + 1).') '.$card['name'], $cards, array_keys($cards));

            return $this->reply('Hangisini ekleyeyim? '.implode(' ', $names), $cards, $this->question('product', 'Hangisini ekleyeyim?',
                array_column($cards, 'name')));
        }

        return $this->propose($conversation, $cards[0], $quantity, $message, $widget);
    }

    // Hedef ürün belli: doğrudan ekleme, eksik seçenek sorusu ya da dürüst cevap. $preset: kartta seçilmiş ya da önceki
    // turda söylenmiş seçenekler (mesajda söylenen üstüne yazar).
    // $certain = false (mimari revizyon 7, A3): odak kesin değil — her şey belli olsa da doğrudan eklenmez, onay sorulur.
    private function propose(ChatConversation $conversation, array $card, int $quantity, string $message, WidgetTurn $widget, array $preset = [], bool $certain = true): array
    {
        $name = $card['name'];

        if (($card['stock'] ?? 0) <= 0) {
            return $this->reply("{$name} şu an stokta yok.");
        }

        // Gece işi 7c-2: fiyatı bayi girişine bağlı ürün sohbetten sepete eklenmez (aksiyon yok).
        if (($card['price_requires_login'] ?? false) === true) {
            return $this->reply(ChatTools::PRICE_REQUIRES_LOGIN_REPLY, [$card]);
        }

        // G3: satışa kapalı ürün sepete eklenmez.
        if (($card['not_for_sale'] ?? false) === true) {
            return $this->reply(ChatTools::NOT_FOR_SALE_REPLY, [$card]);
        }

        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            return $this->reply('Sohbetten tek seferde 1 ile '.self::MAX_QUANTITY.' adet arasında ekleyebilirim.');
        }

        $confirm = ['type' => 'add_to_cart', 'product_id' => $card['id'], 'variant_id' => null, 'quantity' => $quantity];
        $quantityText = " ×{$quantity}";

        if (($card['requires_product_page'] ?? false) === true) {
            $widget->actions[] = $confirm;

            return $this->reply("{$name} için seçim ürün sayfasında yapılıyor; karttaki \"Ürün sayfasında seç\" bağlantısından sepetine ekleyebilirsin.", [$card]);
        }

        $variants = $card['variants'] ?? [];
        if ($variants === []) {
            if (! $certain) {
                return $this->confirm($conversation, $card, null, '', $quantity, $widget);
            }
            $widget->actions[] = ['type' => 'cart_add', 'product_id' => $card['id'], 'variant_id' => null, 'quantity' => $quantity];

            return $this->reply("{$name}{$quantityText} sepetine ekleniyor.", [$card]);
        }

        $mentions = ProductOptions::mentions($card, $message);
        $names = ProductOptions::names($card);
        $named = [...array_intersect_key($preset, array_flip($names)), ...$mentions['named']];

        // Kartta olmayan değer ("pembe", "XXL"): söylenir, o seçenek sorulur.
        foreach ($mentions['absent'] as $option => $spoken) {
            unset($named[$option]);
            $available = ProductOptions::values($card, $option, true, $named);
            $widget->actions[] = $confirm;
            $this->setPending($conversation, ['type' => 'option', 'product_id' => $card['id'], 'named' => $named, 'quantity' => $quantity]);

            return $this->reply('Bu üründe '.mb_strtolower($spoken, 'UTF-8').' yok; mevcut '.ProductOptions::plural($option).': '
                .ProductOptions::listText($available).'. Hangisini istersin?', [$this->preselected($card, $named)],
                $this->question('option', 'Hangi '.mb_strtolower($option, 'UTF-8').'?', $available));
        }

        // Tek değeri kalan seçenekler kendiliğinden seçilir (tek seçenekli soru sorulmaz).
        if (ProductOptions::inStockMatching($card, $named) !== []) {
            foreach ($names as $option) {
                if (! isset($named[$option])) {
                    $values = ProductOptions::values($card, $option, true, $named);
                    if (count($values) === 1) {
                        $named[$option] = $values[0];
                    }
                }
            }
        }

        $matching = ProductOptions::inStockMatching($card, $named);

        if ($matching === []) {
            [$problem, $alternatives, $kept] = $this->alternatives($card, $named, array_keys($mentions['named']));
            $widget->actions[] = $confirm;
            $label = implode(' / ', $named);

            if ($alternatives === []) {
                return $this->reply("{$label} şu an stokta yok. {$name} için stoktaki seçenekler kartta.", [$card]);
            }

            $this->setPending($conversation, ['type' => 'option', 'product_id' => $card['id'], 'named' => $kept, 'quantity' => $quantity]);

            return $this->reply("{$label} şu an stokta yok; ".$this->alternativesText($problem, $alternatives, $kept).'.',
                [$this->preselected($card, $kept)], $this->question('option', 'Hangi '.mb_strtolower($problem, 'UTF-8').'?', $alternatives));
        }

        $missing = array_values(array_filter($names, fn (string $option) => ! isset($named[$option])));

        if ($missing === [] && count($matching) === 1) {
            $label = self::variantLabel($name, $matching[0]['options'] ?? []);
            if (! $certain) {
                return $this->confirm($conversation, $this->preselected($card, $named), $matching[0]['id'], $label, $quantity, $widget);
            }
            $widget->actions[] = ['type' => 'cart_add', 'product_id' => $card['id'], 'variant_id' => $matching[0]['id'], 'quantity' => $quantity];

            return $this->reply($name.($label !== '' ? " ({$label})" : '')."{$quantityText} sepetine ekleniyor.", [$card]);
        }

        // Eksik seçenek: bilinenler kartta seçili, ilk eksik olan sorulur ("Hangi beden: M, L, XL?").
        $ask = $missing[0] ?? $names[0];
        $values = ProductOptions::values($card, $ask, true, $named);
        $question = 'Hangi '.mb_strtolower($ask, 'UTF-8').': '.ProductOptions::listText($values).'?';
        $widget->actions[] = $confirm;
        $this->setPending($conversation, ['type' => 'option', 'product_id' => $card['id'], 'named' => $named, 'quantity' => $quantity]);
        $known = $named === [] ? "{$name} için ".mb_strtolower(mb_substr($question, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($question, 1, null, 'UTF-8')
            : "{$name}: ".implode(' / ', $named)." seçili. {$question}";

        return $this->reply($known, [$this->preselected($card, $named)], $this->question('option', $question, $values));
    }

    // Stokta olmayan kombinasyonda sorunlu seçenek ve onun stoktaki değerleri: önce müşterinin söylediği son seçenek
    // (diğerleri korunarak), olmazsa söylenenlerin herhangi biri. [sorunlu seçenek adı, stoktaki değerler, korunanlar].
    private function alternatives(array $card, array $named, ?array $order = null): array
    {
        $candidates = array_reverse($order ?? array_keys($named));
        foreach ([...$candidates, ...array_reverse(array_keys($named))] as $problem) {
            if (! isset($named[$problem])) {
                continue;
            }
            $kept = array_diff_key($named, [$problem => true]);
            if ($kept !== [] && ProductOptions::inStockMatching($card, $kept) === []) {
                continue;
            }
            $values = ProductOptions::values($card, $problem, true, $kept);
            if ($values !== []) {
                return [$problem, $values, $kept];
            }
        }

        return [array_key_last($named) ?? '', [], []];
    }

    private function alternativesText(string $problem, array $alternatives, array $kept): string
    {
        $for = $kept === [] ? '' : implode(' / ', $kept).' için ';

        return "{$for}stoktaki ".ProductOptions::plural($problem).': '.ProductOptions::listText($alternatives);
    }

    // --- Odak ---

    // ['cards' => [...], 'source' => ..., 'options' => kartta seçilmiş seçenekler, 'certain' => doğrudan eklenebilir mi].
    // Sıra (mimari revizyon 7, A1): sıra sözü > botun SON ürün gösteren cevabı tek ürünse o > kartta seçim yapılan kart >
    // ürün sayfası > son gösterilen kartlar. Ürün sayfası, sohbette başka ürünler gösterilmişken kesin değil (onay).
    private function focus(ChatConversation $conversation, string $message, WidgetTurn $widget): array
    {
        $lastShown = $this->tools->productCardsInOrder(self::lastShownProductIds($conversation));
        // Sıra sözü son çok kartlı listeye göre ("ikincisini ekle" — arada tek ürünlü bir cevap olsa da).
        $list = $this->tools->productCardsInOrder(self::lastListProductIds($conversation));

        if (count($list) > 1 && ($card = self::ordinal($list, $message)) !== null) {
            return ['cards' => [$card], 'source' => 'ordinal', 'options' => [], 'certain' => true];
        }

        $focusId = $widget->context['focus']['product_id'] ?? null;
        $selected = null;
        if (is_int($focusId) && in_array($focusId, self::shownProductIds($conversation), true)) {
            $selected = $this->tools->productCardsByIds([$focusId])[$focusId] ?? null;
        }
        $options = array_filter((array) ($widget->context['focus']['options'] ?? []), 'is_string');

        // Botun az önce gösterdiği tek ürün: müşterinin kartta seçtiği de oysa seçenekleriyle.
        if (count($lastShown) === 1) {
            return ['cards' => $lastShown, 'source' => 'single', 'certain' => true,
                'options' => $selected !== null && $selected['id'] === $lastShown[0]['id'] ? $options : []];
        }

        if ($selected !== null) {
            return ['cards' => [$selected], 'source' => 'selected', 'options' => $options, 'certain' => true];
        }

        $pageProductId = $widget->context['product']['id'] ?? null;
        if (is_string($pageProductId) && $pageProductId !== '') {
            $productId = $this->tools->productIdByExternalId($pageProductId);
            $card = $productId !== null ? ($this->tools->productCardsByIds([$productId])[$productId] ?? null) : null;

            if ($card !== null) {
                // Sohbette başka ürünler gösterildiyse müşteri onlardan birini kastediyor olabilir: onay.
                $certain = $lastShown === [] || in_array($card['id'], array_column($lastShown, 'id'), true);

                return ['cards' => [$card], 'source' => 'page', 'options' => [], 'certain' => $certain];
            }
            // Sayfadaki ürün katalogda yok: sohbette gösterilen varsa ona bakılır, yoksa dürüst cevap.
            if ($lastShown === []) {
                return ['cards' => [], 'source' => 'missing_page_product', 'options' => [], 'certain' => false];
            }
        }

        return ['cards' => $lastShown, 'source' => 'shown', 'options' => [], 'certain' => false];
    }

    // Bekleyen ürün seçiminin cevabı: butondaki ad (tam), sıra sözü ya da tek başına sayı ("1", "2"), ürün adı.
    private function pick(array $cards, string $message, ChatConversation $conversation, WidgetTurn $widget, bool $exact): ?array
    {
        if ($cards === []) {
            return null;
        }

        $normalized = trim(TurkishText::normalize($message));
        foreach ($cards as $card) {
            if ($exact && TurkishText::normalize($card['name']) === $normalized) {
                return $card;
            }
        }

        if (preg_match('/^\s*(\d{1,2})\s*[.)]?\s*$/u', $normalized, $match) === 1) {
            return $cards[(int) $match[1] - 1] ?? null;
        }

        if (($card = self::ordinal($cards, $message)) !== null) {
            return $card;
        }

        $search = app(ProductNameSearch::class);
        $name = $search->knownTokens($widget->store, ProductNameQuery::fromMessage($message)->without(StoreInfo::topicWords($message)));
        if ($name->isEmpty()) {
            return null;
        }
        $matching = array_values(array_filter($cards, fn (array $card) => $name->matches($card['name'])));

        return count($matching) === 1 ? $matching[0] : null;
    }

    // "ilki", "ikincisini", "sonuncusu", "en ucuzu", "en pahalısı" (kartların gösterildiği sırayla).
    public static function ordinal(array $cards, string $message): ?array
    {
        $normalized = TurkishText::normalize($message);

        if (preg_match('/(?<![\p{L}])en\s+(?:ucuz|uygun)/u', $normalized) === 1 || preg_match('/(?<![\p{L}])en\s+pahali/u', $normalized) === 1) {
            $cheapest = preg_match('/(?<![\p{L}])en\s+(?:ucuz|uygun)/u', $normalized) === 1;
            // G3: geçerli fiyat; fiyatı gösterilmeyen kart (bayi, satışa kapalı) sıralamaya girmez.
            $cards = array_values(array_filter($cards, fn (array $card) => ChatTools::effectivePrice($card) !== null));
            if ($cards === []) {
                return null;
            }
            usort($cards, fn (array $a, array $b) => $cheapest ? (float) ChatTools::effectivePrice($a) <=> (float) ChatTools::effectivePrice($b)
                : (float) ChatTools::effectivePrice($b) <=> (float) ChatTools::effectivePrice($a));

            return $cards[0];
        }

        // Ekli biçimler önekle: "ikincisini", "ilkinin", "sonuncusu".
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            foreach (self::ORDINALS as $ordinal => $index) {
                if (str_starts_with($word, $ordinal) && ($ordinal !== 'ilk' || preg_match('/^ilk(?:i|in|ini|inin|ine)?$/u', $word) === 1)) {
                    return $index === -1 ? $cards[count($cards) - 1] : ($cards[$index] ?? null);
                }
            }
        }

        return null;
    }

    // --- Yardımcılar ---

    // Mimari revizyon 7 (A3): kesin olmayan odakta kısa onay — kart seçenekleri seçili, Evet / Hayır butonları; cevap bekleyen
    // seçim olarak (pending_choice: confirm) bir sonraki turda.
    private function confirm(ChatConversation $conversation, array $card, ?string $variantId, string $label, int $quantity, WidgetTurn $widget): array
    {
        $widget->actions[] = ['type' => 'add_to_cart', 'product_id' => $card['id'], 'variant_id' => $variantId, 'quantity' => $quantity];
        $this->setPending($conversation, ['type' => 'confirm', 'product_id' => $card['id'], 'variant_id' => $variantId, 'label' => $label,
            'quantity' => $quantity]);
        $text = $card['name'].($label !== '' ? ", {$label}" : '').($quantity > 1 ? " ×{$quantity}" : '').' ekleyeyim mi?';

        return $this->reply($text, [$card], $this->question('confirm', $text, ['Evet, ekle', 'Hayır']));
    }

    // Evet / hayır cevabı (normalize; 1 harflik yazım hatası tolere: "evt", "hayir"). null = ikisi de değil.
    public static function yesNo(string $message): ?bool
    {
        $words = TurkishText::words($message);
        if ($words === [] || count($words) > 4) {
            return null;
        }
        // Yazım hatası: 1 harf fark, ilk ve son harf aynı ("evt" → evet; "eve" değil).
        $close = fn (string $word, string $target) => $word === $target || (mb_strlen($word) >= 3 && levenshtein($word, $target) <= 1
            && $word[0] === $target[0] && mb_substr($word, -1) === mb_substr($target, -1));
        foreach ($words as $word) {
            foreach (['evet', 'ekle', 'olur', 'tamam', 'ekleyebilirsin', 'onayla'] as $yes) {
                if ($close($word, $yes)) {
                    return true;
                }
            }
            foreach (['hayir', 'istemiyorum', 'vazgec', 'vazgectim', 'iptal', 'yok'] as $no) {
                if ($close($word, $no)) {
                    return false;
                }
            }
        }

        return null;
    }

    // Mimari revizyon 7 (A5): ürün adında zaten geçen seçenek değeri tekrar yazılmaz
    // ("Örnek Ürün 6 – İlişkili Ürün (Siyah)" + Siyah, M → "M").
    public static function variantLabel(string $name, array $options): string
    {
        $normalizedName = ' '.implode(' ', TurkishText::words($name)).' ';
        $values = array_filter(array_map(fn (array $option) => (string) ($option['value'] ?? ''), $options),
            fn (string $value) => $value !== '' && ! str_contains($normalizedName, ' '.implode(' ', TurkishText::words($value)).' '));

        return implode(', ', $values);
    }

    // Mimari revizyon 7 (A6): bulunamayan addaki seçenek sözleri (renk / beden) bir sonraki ekleme denemesine taşınır.
    private function rememberOptions(ChatConversation $conversation, string $message): void
    {
        $words = TurkishText::words($message);
        $kept = array_values(array_filter($words, fn (string $word) => isset(ProductOptions::COLOR_WORDS[$word])
            || in_array($word, ProductOptions::SIZE_TOKENS, true) || isset(ProductOptions::SIZE_ALIASES[$word])));

        $this->setContext($conversation, 'remembered_options', $kept === [] ? null : implode(' ', array_unique($kept)));
    }

    private function setContext(ChatConversation $conversation, string $key, mixed $value): void
    {
        $context = $conversation->context ?? [];
        if ($value === null) {
            unset($context[$key]);
        } else {
            $context[$key] = $value;
        }
        $conversation->update(['context' => $context]);
    }

    private function withMentionedOptions(array $cards, string $message): array
    {
        $mentioned = array_values(array_filter($cards, function (array $card) use ($message) {
            $named = ProductOptions::mentions($card, $message)['named'];

            return $named !== [] && ProductOptions::inStockMatching($card, $named) !== [];
        }));

        return $mentioned !== [] ? $mentioned : $cards;
    }

    private function mentionsSomething(array $mentions): bool
    {
        return $mentions['named'] !== [] || $mentions['absent'] !== [] || $mentions['asked'] !== [];
    }

    private function spokenValues(array $card, string $message): string
    {
        $mentions = ProductOptions::mentions($card, $message);
        $values = [...array_values($mentions['named']), ...array_values($mentions['absent'])];

        return $values === [] ? 'bu seçenek' : mb_strtolower(implode(' / ', $values), 'UTF-8');
    }

    private function preselected(array $card, array $named): array
    {
        $named = array_filter($named, fn ($value) => is_string($value) && $value !== '');

        return $named === [] ? $card : [...$card, 'preselected' => $named];
    }

    private function question(string $type, string $text, array $labels): array
    {
        return ['type' => $type, 'text' => $text, 'options' => array_map(fn ($label) => ['label' => (string) $label], array_values($labels))];
    }

    private function reply(string $text, array $products = [], ?array $question = null): array
    {
        return ['reply' => $text, 'products' => $products, 'question' => $question];
    }

    private function setPending(ChatConversation $conversation, array $pending): void
    {
        $conversation->update(['context' => [...($conversation->context ?? []), 'pending_choice' => $pending]]);
    }

    private function clearPending(ChatConversation $conversation): void
    {
        $context = $conversation->context ?? [];
        unset($context['pending_choice']);
        $conversation->update(['context' => $context]);
    }

    private static function capitalize(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($text, 1, null, 'UTF-8');
    }

    private static function refersToShown(string $message): bool
    {
        foreach (TurkishText::words($message) as $word) {
            foreach (['bunlar', 'onlar', 'sunlar', 'iclerinden', 'arasindan', 'aralarindan'] as $prefix) {
                if (str_starts_with($word, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    // Sohbette en son ürün gösteren asistan mesajının ürünleri.
    public static function lastShownProductIds(ChatConversation $conversation): array
    {
        return $conversation->messages()
            ->where('role', 'assistant')
            ->whereNotNull('product_ids')
            ->latest('id')
            ->first()?->product_ids ?? [];
    }

    // Sohbette en son birden çok ürün gösteren asistan mesajının ürünleri (sıra sözleri bu listeye göre).
    private static function lastListProductIds(ChatConversation $conversation): array
    {
        foreach ($conversation->messages()->where('role', 'assistant')->whereNotNull('product_ids')->latest('id')->take(10)->pluck('product_ids') as $ids) {
            if (is_array($ids) && count($ids) > 1) {
                return $ids;
            }
        }

        return [];
    }

    // Son 20 mesajda gösterilen ürünler (widget'ın bildirdiği odak kartı bunlardan biri olmalı).
    private static function shownProductIds(ChatConversation $conversation): array
    {
        return $conversation->messages()
            ->latest()
            ->take(20)
            ->pluck('product_ids')
            ->flatten()
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
