<?php

namespace App\Services;

use App\Search\ProductNameQuery;
use App\Search\ProductNameSearch;

// Sohbetten sipariş akışı, Tur B: müşteri siparişi tamamlamak istiyor mu? Kod tanır, model çağrılmaz. Tanınırsa
// widget'a start_checkout eylemi gider; sipariş hazırlığını widget yürütür (özet, indirim kodu, adres, telefon →
// mağazanın ödeme sayfası). Backend sepete, adrese, müşteriye hiç bağlanmaz (ana kural).
//
// Güçlü ifadeler: "siparişi / alışverişi tamamla", "ödeme yap / ödemeye geç", "siparişi / sepeti onayla",
// "sepeti tamamla". Zayıf: "satın almak istiyorum" — sadece belirli bir ürünü göstermiyorsa (gösterici, ürün adı,
// katalog araması ya da ürün sayfası yoksa); "bunu satın almak istiyorum" sepete ekleme olarak kalır.
// Gün işi G7b (2026-12-01): "sipariş" (ekli biçimleriyle) + işlem fiili (ver, tamamla, oluştur, bitir, geç, onayla) birlikte →
// sipariş kartı ("siparişi ver", "siparişimi oluştur", "siparişe geçelim"). "sipariş vermek istiyorum" sepete ekleme dalının
// da açık isteği olduğu için IntentRouter'da bugünkü sıra korunur (önce sepete ekleme; doğrudan ekleme çıkarsa kart).
// H1 (2026-12-15, Gizem onaylı): sepette ürün varken (widget'ın sayfa bağlamı: context.cart.count > 0) hedef ürünü olmayan
// "sipariş ver / vereyim / verelim / vermek istiyorum" sepetin siparişidir → kart (ordersFilledCart). Sepet boş ya da
// bilinmiyorsa bugünkü davranış ("Hangi ürünü eklemek istersin?"). Dışlamalar matches()'te, önce.
//
// Sipariş başlatmayanlar (inceleme, 2026-10-21): geçmiş zaman ("ödeme yaptım", "siparişi tamamladım"), "-madan /
// -meden", yapamama ("geçemedim", "yapamıyorum"), şikâyet ve soru ("hata alıyorum", "ne kadar", "öğrenmek
// istiyorum", "nasıl"). İstek bildiren "…tamamlar mısın" sipariş başlatır.
final class CheckoutIntent
{
    public const REPLY = 'Siparişini birlikte hazırlayalım.';

    // Normalize kökler (TurkishText::normalize).
    private const ORDER_OBJECTS = ['siparis', 'alisveris', 'odeme', 'satin'];
    private const PAYMENT_VERBS = ['yap', 'gec', 'adim'];

    // Fiil kökleri: kökten sonraki kısım zaman/olumsuzluk için denetlenir ("yap|tim", "gec|emedim", "tamamla|madan").
    private const VERB_STEMS = ['tamamla', 'onayla', 'yap', 'gec', 'ode', 'ver', 'olustur', 'bitir'];

    // G7b: siparişle birlikte işlem fiilleri ve istek bildiren ekleri (normalize; fiilin kendisi, -in/-iniz, -elim, -ebilir,
    // -mek / -meyi, geniş zaman "verir misin", -sene, gelecek, şimdiki). Edilgen ("verildi"), olumsuz emir ("verme"),
    // "gece" / "gecikme" gibi aynı harflerle başlayan başka sözler bu eklere uymaz; geçmiş / -madan / yapamama ayrıca engelli.
    private const ORDER_ACTION_VERBS = ['ver', 'tamamla', 'olustur', 'bitir', 'gec', 'onayla'];
    // H1: birinci şahıs istek "-eyim / -ayım" ("sipariş vereyim", "siparişi tamamlayayım"; soru eki gelirse matches() engeller).
    private const ORDER_ACTION_SUFFIX = '/^(?:|[iu]n|[iu]n[iu]z|y?[ae]l[iu]m|y?[ae]y[iu]m|y?[ae]bil\p{L}*|m[ae]k\p{L}*|m[ae]y[iu]|[iaeu]?r|s[ae]n[ae]|y?[ae]c[ae][gk]\p{L}*|[iu]?yor\p{L}*)$/u';

    // Geçmiş zaman (-dı/-tı + kişi), duyulan geçmiş (-mış), -madan/-meden, yapamama (-amıyor/-emiyor), olumsuz şimdiki
    // zaman (-mıyor) ve gelecek (-mayacak). Normalize: ı→i, ü→u.
    private const BLOCKED_ENDINGS = '/(?:[dt][iu](?:m|k|n|niz|nuz)?|m[iu]s(?:im|ik|sin)?)$/';
    private const BLOCKED_PARTS = ['madan', 'meden', 'amiyor', 'emiyor', 'miyor', 'muyor', 'mayacag', 'meyeceg', 'amad', 'emed'];

    // Şikâyet ve soru sözcükleri (kelime başı); "ne kadar" ayrıca.
    private const COMPLAINT_STEMS = ['hata', 'sorun', 'problem', 'sikayet', 'ogren', 'nasil', 'neden', 'niye', 'hangi', 'nerede', 'nedir', 'kac'];
    // Soru ekleri (normalize); "misin / musun / misiniz" müşterinin istediği bir şeydir ("tamamlar mısın") — engel değil.
    private const QUESTION_WORDS = ['mi', 'mu', 'miyim', 'muyum', 'miyiz', 'muyuz', 'midir', 'mudur'];

    public function __construct(private readonly ProductNameSearch $names)
    {
    }

    // Mimari revizyon 7 (demo kontrolü A7: "siparişi tmamala" anlaşılmadı): komut sözcüklerinde 1-2 harflik yazım hatası
    // düzeltilir. Uzunluk koşullu — "tamam" (5) "tamamla"ya (7) dönmesin: aynı uzunlukta ve kök ≥ 7 harfse uzaklık ≤ 2
    // (çift yer değiştirme), değilse uzunluk farkı ≤ 1 ve uzaklık ≤ 1.
    private const TYPO_STEMS = ['tamamla', 'onayla', 'siparis', 'siparisi', 'alisveris', 'alisverisi', 'odeme', 'odemeye', 'sepeti'];

    public function matches(string $message, array $filters, WidgetTurn $widget, ChatTools $tools): bool
    {
        $words = array_map(fn (string $word) => self::corrected($word),
            preg_split('/[^\p{L}\p{N}]+/u', TurkishText::normalize($message), -1, PREG_SPLIT_NO_EMPTY));

        if ($words === [] || array_intersect($words, AddToCartWords::NEGATIONS) !== [] || $tools->isAdviceQuestion($message)) {
            return false;
        }

        if ($this->isComplaintOrQuestion($words) || $this->hasBlockedVerbForm($words)) {
            return false;
        }

        if ($this->isExplicit($words)) {
            return true;
        }

        return $this->buysWithoutTarget($words, $message, $filters, $widget, $tools);
    }

    public static function corrected(string $word): string
    {
        if (mb_strlen($word) < 5 || ctype_digit($word)) {
            return $word;
        }

        foreach (self::TYPO_STEMS as $stem) {
            if (str_starts_with($word, $stem)) {
                return $word;
            }
        }

        foreach (self::TYPO_STEMS as $stem) {
            $length = mb_strlen($stem);
            $distance = TurkishText::osaDistance($word, $stem);
            if (($length >= 7 && mb_strlen($word) === $length && $distance <= 2)
                || (abs(mb_strlen($word) - $length) <= 1 && $distance <= 1)) {
                return $stem;
            }
        }

        return $word;
    }

    // Güçlü ifadeler: kelimeler herhangi bir sırada, ekli biçimler dahil (kelime başı). Edilgen biçimler durum
    // sorusudur ("siparişim tamamlandı mı", "onaylandı mı"), istek değil.
    public function isExplicit(array $words): bool
    {
        $completes = $this->anyActive($words, 'tamamla');
        $confirms = $this->anyActive($words, 'onayla');

        return ($completes && $this->anyStartsWith($words, [...self::ORDER_OBJECTS, 'sepet']))
            || ($confirms && $this->anyStartsWith($words, ['siparis', 'sepet']))
            || ($this->anyStartsWith($words, ['odeme']) && $this->anyStartsWith($words, self::PAYMENT_VERBS))
            || ($this->anyStartsWith($words, ['siparis']) && $this->hasOrderAction($words));
    }

    // G7b: işlem fiili istek bildiren bir biçimde ("ver", "verelim", "oluştur", "geçebilir", "tamamlar").
    private function hasOrderAction(array $words): bool
    {
        foreach ($words as $word) {
            foreach (self::ORDER_ACTION_VERBS as $stem) {
                if (str_starts_with($word, $stem) && preg_match(self::ORDER_ACTION_SUFFIX, substr($word, strlen($stem))) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isComplaintOrQuestion(array $words): bool
    {
        if (array_intersect($words, self::QUESTION_WORDS) !== [] || $this->anyStartsWith($words, self::COMPLAINT_STEMS)) {
            return true;
        }

        // "ne kadar"
        foreach ($words as $index => $word) {
            if ($word === 'ne' && ($words[$index + 1] ?? null) === 'kadar') {
                return true;
            }
        }

        return false;
    }

    // Sipariş fiilinin geçmiş / olumsuz / "-madan" biçimi ("yaptım", "geçemedim", "tamamlamadan"); satın almada "aldım".
    private function hasBlockedVerbForm(array $words): bool
    {
        foreach ($words as $word) {
            if (str_starts_with($word, 'ald') || str_starts_with($word, 'almis')) {
                return true;
            }

            foreach (self::VERB_STEMS as $stem) {
                if (! str_starts_with($word, $stem) || $word === $stem) {
                    continue;
                }

                $rest = substr($word, strlen($stem));
                if (preg_match(self::BLOCKED_ENDINGS, $rest) === 1) {
                    return true;
                }
                foreach (self::BLOCKED_PARTS as $part) {
                    if (str_contains($rest, $part)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    // Kökle başlayan ama edilgen olmayan biçim ("tamamla", "tamamlamak"; "tamamlandı" değil).
    private function anyActive(array $words, string $stem): bool
    {
        foreach ($words as $word) {
            if (str_starts_with($word, $stem) && ! str_starts_with($word, $stem.'n')) {
                return true;
            }
        }

        return false;
    }

    // H1 (2026-12-15): matches() doğru ve mesaj sepete ekleme dalının da açık isteğiyse ("sipariş vermek istiyorum") —
    // sepette ürün varsa ve mesaj kendi hedefini göstermiyorsa (sepet sözü / ekle, gösterici, katalog araması, ürün sayfası,
    // katalogda geçen ad parçası yok) sepetin siparişi: kart doğrudan açılır. Sepet adedi tarayıcının sayfa bağlamından
    // (sadece bu karar; modele gitmez).
    public function ordersFilledCart(string $message, array $filters, WidgetTurn $widget, ChatTools $tools): bool
    {
        $count = $widget->context['cart']['count'] ?? null;
        if (! is_numeric($count) || (int) $count <= 0) {
            return false;
        }

        $words = array_map(fn (string $word) => self::corrected($word),
            preg_split('/[^\p{L}\p{N}]+/u', TurkishText::normalize($message), -1, PREG_SPLIT_NO_EMPTY));

        if ($this->anyStartsWith($words, ['sepet', 'ekle']) || array_intersect($words, AddToCartWords::POINTERS) !== []
            || $tools->hasCatalogSignal($filters)) {
            return false;
        }

        $pageProduct = $widget->context['product']['id'] ?? null;
        if (is_string($pageProduct) && $pageProduct !== '') {
            return false;
        }

        return $this->names->knownTokens($widget->store, ProductNameQuery::fromMessage($message))->isEmpty();
    }

    // "satın almak istiyorum": hedef ürün yoksa sipariş isteği.
    private function buysWithoutTarget(array $words, string $message, array $filters, WidgetTurn $widget, ChatTools $tools): bool
    {
        $buys = in_array('satin', $words, true) && array_intersect($words, AddToCartWords::BUY_FORMS) !== [];

        if (! $buys || array_intersect($words, AddToCartWords::POINTERS) !== [] || $tools->hasCatalogSignal($filters)) {
            return false;
        }

        $pageProduct = $widget->context['product']['id'] ?? null;
        if (is_string($pageProduct) && $pageProduct !== '') {
            return false;
        }

        return $this->names->knownTokens($widget->store, ProductNameQuery::fromMessage($message))->isEmpty();
    }

    private function anyStartsWith(array $words, array $prefixes): bool
    {
        foreach ($words as $word) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($word, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
