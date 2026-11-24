<?php

namespace App\Chat;

use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Models\Store;
use App\Search\SemanticProductSearch;
use App\Services\ChatTools;
use App\Services\TurkishText;
use Illuminate\Support\Facades\Log;
use Throwable;

// Mimari revizyon 4 (2026-11-24): anahtar kelime / kategori eşleşmesi sonuç vermediğinde ya da müşteri ürünü tarif
// ettiğinde ("yazlık hafif bir şey", "kışın sıcak tutan") hibrit anlamsal arama. Model çağrılmadan önce, kodun yapılandırılmış
// karar akışı hiçbir aday bulamadığında çalışır.
//
// KAPI DETERMİNİSTİK (KARARLAR → 4, ölçüm): vektör benzerliği tek başına ilgisiz sorguyu ayıramıyor ("laptop" 0,49 ≈
// "kışın sıcak tutan" 0,49). Bu yüzden anlamsal aramaya sadece şu iki durumda gidilir, sonra benzerlik eşiği uygulanır:
//   (a) ürün sözlüğü: mesajın bir içerik kelimesi mağazanın aktif ürün adlarında / markalarında geçiyor ("bere", "hasır");
//   (b) tarif dili: "bir şey", "için", "gibi", -lık/-lik (yazlık, kışlık), -acak/-ecek (giyilecek), -ken (yaparken),
//       mevsim / hava sözleri (kışın, yağmur, soğuk…). Bunlar dilin kalıpları, katalogdan bağımsız.
// Selamlaşma / teşekkür, mağaza bilgisi konuları (kargo, iade… — 5. bölüm) ve sohbette gösterilen kartlara gönderme
// ("bunu", "ikincisi") anlamsal aramaya gitmez.
class SemanticSearch
{
    public const LIMIT = 6;

    // Benzerliğe göre aday havuzu (süzgeçlerden önce).
    private const CANDIDATES = 30;

    // Sonuç kuyruğu: süzgeçten geçen ilk sonucun hibrit skoruna bu kadar yakın olanlar gösterilir (ölçüm: benzerlikle 0,05
    // ilgisizleri de alıyordu — "ofiste giyilecek klasik" → bere; hibrit skor kelimesi tutanı öne alıyor).
    private const TAIL_MARGIN = 0.035;

    // Ürün sözlüğü kapısında en kısa kök (3 harfli kökler yanlış açıyordu: "kışın" → "kış" ↔ "Kısa").
    private const MIN_VOCABULARY_STEM = 4;

    private const SMALLTALK = ['merhaba', 'merhabalar', 'selam', 'selamlar', 'gunaydin', 'tesekkur', 'tesekkurler', 'tesekkurederim',
        'sagol', 'sagolun', 'eyvallah', 'tamam', 'tamamdir', 'peki', 'evet', 'hayir', 'olur', 'nasilsin', 'nasilsiniz', 'kimsin',
        'naber', 'gorusuruz', 'hoscakal', 'iyiyim', 'harika', 'super', 'guzel', 'ok', 'okey'];

    // Mağaza bilgisi (5. bölüm, RAG) ve sipariş / sepet konuları: ürün araması değil.
    private const NOT_PRODUCT = ['kargo', 'kargom', 'kargoya', 'iade', 'teslimat', 'garanti', 'degisim', 'iletisim', 'gizlilik', 'kvkk',
        'odeme', 'taksit', 'fatura', 'siparis', 'siparisim', 'sepet', 'sepetim', 'sozlesme', 'magaza', 'adres', 'adresim', 'telefon',
        'hava', 'saat', 'kac', 'kimsin', 'adin'];

    private const REFERENCES = ['bunu', 'sunu', 'onu', 'bunlar', 'bunlari', 'bunlardan', 'sunlar', 'onlar', 'onlari', 'onlardan', 'ilki',
        'ilkini', 'ikincisi', 'ikinciyi', 'ucuncusu', 'sonuncusu', 'digeri', 'digerini', 'oburu', 'bunun', 'onun'];

    // Tarif dili: ihtiyaç, mevsim / hava, durum / ortam ve nitelik sözleri (katalogdan bağımsız; normalize).
    private const CUE_WORDS = ['sey', 'seyler', 'birsey', 'bisey', 'icin', 'gibi', 'tutan', 'tutsun', 'tutar', 'olan', 'olsun',
        'kisin', 'yazin', 'kis', 'yaz', 'kislik', 'yazlik', 'mevsim', 'mevsimlik', 'bahar', 'sonbahar', 'yagmur', 'yagmurda', 'yagmurlu',
        'kar', 'karda', 'karli', 'soguk', 'soguktan', 'sicak', 'sicakta', 'serin', 'ruzgar', 'ruzgarli', 'islanmayan', 'islanmaz',
        'hafif', 'rahat', 'sik', 'kalin', 'ince', 'sade', 'gunluk', 'ozel', 'gun', 'gece', 'aksam', 'sabah',
        'ofis', 'ofiste', 'is', 'iste', 'okul', 'okula', 'dugun', 'dugune', 'nisan', 'parti', 'davet', 'tatil', 'tatilde', 'plaj', 'plajda',
        'deniz', 'denizde', 'kamp', 'kampta', 'gezi', 'yuruyus', 'kosu', 'mezuniyet', 'toplanti', 'havada'];

    // Sözlükte sayılmayan, her mağazada çok geçen sözler (cinsiyet kategorilerle zaten eşleşir); kapıda "bilinen" sayılır.
    private const VOCABULARY_STOP = ['kadin', 'erkek', 'cocuk', 'unisex', 'bayan', 'bay', 'kiz', 'oglan', 'kadinlar', 'erkekler'];

    // Genel renk adları (normalize) — kapıda "bilinen" sayılır; renk süzgeci ChatTools'tan.
    private const COLORS = ['siyah', 'beyaz', 'kirmizi', 'mavi', 'lacivert', 'yesil', 'sari', 'mor', 'pembe', 'gri', 'bej', 'krem',
        'kahverengi', 'kahve', 'turuncu', 'bordo', 'haki', 'ekru', 'vizon', 'antrasit', 'renkli', 'acik', 'koyu'];

    /** @var array<int, array<string, true>> mağaza → ürün sözlüğü (kökler) */
    private array $vocabulary = [];

    public function __construct(private readonly SemanticProductSearch $search)
    {
    }

    /**
     * Kod karar veremediğinde (aday kategori yok) anlamsal sonuç. null = anlamsal aramaya uygun değil ya da yeterince
     * yakın ürün yok → akış modele devam eder.
     *
     * @return array{reply: string, products: list<array>, path: string}|null  path: a = sözlük, b = tarif dili
     */
    public function answer(ChatTools $tools, Store $store, string $message, array $filters): ?array
    {
        if (! config('services.ai.embeddings.enabled', true) || ! $this->hasEmbeddings($store)) {
            return null;
        }

        $path = $this->gate($store, $message);
        if ($path === null) {
            return null;
        }

        try {
            $ranked = $this->search->search($store, $this->queryText($message), self::CANDIDATES);
        } catch (Throwable $e) {
            Log::warning('Anlamsal arama yapılamadı (modele düşülüyor): '.$e->getMessage(), ['store_id' => $store->id]);

            return null;
        }

        // Önce yapılandırılmış süzgeçler (cinsiyet, renk, marka, fiyat), sonra eşik ve kuyruk: "1000 TL altı" gibi bir süzgeç
        // en yakın ürünleri elerse, süzgeçten geçen en yakınlar gösterilir.
        $scores = array_column($ranked, null, 'product_id');
        $cards = $tools->filterCardsByStructuredFilters($tools->productCardsInOrder(array_column($ranked, 'product_id')), $filters);

        $floor = (float) config($path === 'a' ? 'services.ai.embeddings.min_similarity_keyword' : 'services.ai.embeddings.min_similarity');
        $top = $cards === [] ? 0.0 : $scores[$cards[0]['id']]['similarity'];
        if ($top < $floor) {
            return null;
        }

        $topScore = $scores[$cards[0]['id']]['score'];
        $cards = array_values(array_filter($cards, fn (array $card) => $scores[$card['id']]['score'] >= $topScore - self::TAIL_MARGIN));

        return ['reply' => 'Anlattığına en yakın bulduğum ürünler bunlar.', 'products' => array_slice($cards, 0, self::LIMIT), 'path' => $path];
    }

    // Gömülecek sorgu: fiyat sözleri ve sayılar çıkar (fiyat yapılandırılmış süzgeçle uygulanır; "1000 tl altı" vektörü
    // anlamsız yöne çekiyordu — ölçüm).
    public function queryText(string $message): string
    {
        $text = preg_replace('/\d+([.,]\d+)?\s*(k|bin)?/iu', ' ', $message) ?? $message;
        $text = preg_replace('/(?<!\p{L})(tl|lira|liralık|altı|altında|üstü|üstünde|üzeri|arası|kadar|civarı|bütçe|bütçem|bütçeli|fiyatlı)(?!\p{L})/iu', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text) ?: $message;
    }

    // 'a' (ürün sözlüğünde geçen kelime), 'b' (tarif dili) ya da null.
    // Her içerik kelimesi "bilinen" olmalı: ürün sözlüğünde (a), tarif dilinde (b) ya da renk / cinsiyet sözü. Bilinmeyen
    // bir isim varsa ("çocuğum için oyuncak", "hediyelik eşya", "laptop") istenen şey katalogda olmayabilir — vektör
    // benzerliği bunu ayıramıyor (ölçüm), anlamsal arama yapılmaz.
    public function gate(Store $store, string $message): ?string
    {
        $words = TurkishText::words($this->queryText($message));
        if ($words === [] || array_intersect($words, [...self::SMALLTALK, ...self::NOT_PRODUCT, ...self::REFERENCES]) !== []) {
            return null;
        }

        $terms = $this->search->terms($this->queryText($message));
        if ($terms === []) {
            return null;
        }

        $vocabulary = $this->vocabulary($store);
        $inVocabulary = false;
        $cue = false;

        foreach ($terms as $term) {
            if ($this->inVocabulary($term, $vocabulary)) {
                $inVocabulary = true;
            } elseif (in_array($term, self::CUE_WORDS, true) || $this->hasCueSuffix($term)) {
                $cue = true;
            } elseif (! in_array($term, self::VOCABULARY_STOP, true) && ! $this->isColor($term)) {
                return null;
            }
        }

        foreach ($words as $word) {
            $cue = $cue || in_array($word, self::CUE_WORDS, true);
        }

        return match (true) {
            $inVocabulary => 'a',
            $cue => 'b',
            default => null,
        };
    }

    /** @param array<string, true> $vocabulary */
    private function inVocabulary(string $term, array $vocabulary): bool
    {
        foreach (TurkishText::stems($term) as $stem) {
            if (mb_strlen($stem) >= self::MIN_VOCABULARY_STEM && isset($vocabulary[$stem])) {
                return true;
            }
        }

        return false;
    }

    private function isColor(string $term): bool
    {
        return in_array($term, self::COLORS, true);
    }

    // -acak / -ecek (giyilecek, giyebileceğim), -ken (yaparken), -mak / -mek (yürümek), -an / -en sıfat-fiil ancak
    // olumsuzla (ıslanmayan, solmayan) — tek başına -an/-en çok kelimede var.
    private function hasCueSuffix(string $word): bool
    {
        return mb_strlen($word) >= 5 && (
            preg_match('/(acak|ecek|acag|eceg)/u', $word) === 1
            || (mb_strlen($word) >= 6 && str_ends_with($word, 'ken'))
            || preg_match('/(mak|mek)$/u', $word) === 1
            || preg_match('/(mayan|meyen)$/u', $word) === 1
        );
    }

    /** @return array<string, true> */
    private function vocabulary(Store $store): array
    {
        if (isset($this->vocabulary[$store->id])) {
            return $this->vocabulary[$store->id];
        }

        $stems = [];
        $rows = Product::acrossStores()->where('store_id', $store->id)->where('is_active', true)->get(['name', 'brand']);
        foreach ($rows as $row) {
            foreach (TurkishText::words($row->name.' '.$row->brand) as $word) {
                if (mb_strlen($word) < 3 || in_array($word, self::VOCABULARY_STOP, true)) {
                    continue;
                }
                foreach (TurkishText::stems($word) as $stem) {
                    $stems[$stem] = true;
                }
            }
        }

        return $this->vocabulary[$store->id] = $stems;
    }

    private function hasEmbeddings(Store $store): bool
    {
        return ProductEmbedding::acrossStores()->where('store_id', $store->id)->exists();
    }
}
