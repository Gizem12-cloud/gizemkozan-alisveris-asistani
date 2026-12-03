<?php

namespace App\Chat;

use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\TurkishText;

// Gösterilen sonuçlar üzerinde takip sorusu (sprint Bölüm 1; sadece widget yolu): "onlardan siyah olanı",
// "bunların en ucuzu", "en pahalısı hangisi". Ürün aranmaz: sohbette en son gösterilen kartlar bu turun
// süzgeçleriyle (renk, marka, fiyat) süzülür, gerekirse fiyata göre en ucuzu/pahalısı seçilir. Renk varyantlarda
// da aranır (çok renkli üründe products.color boş; aramanın kendisi değişmedi — Tur 6 iptali, Typesense).
//
// Hafıza (mergeState) her zamanki gibi güncellenir: "siyah" sonraki turlarda da geçerli ve kartta hazır seçili.
// Ne zaman devreye girer (intent): mesajda yeni kategori/cinsiyet yok VE
//   - en ucuz / en pahalı ifadesi var, ya da
//   - süzgeç (renk/marka/fiyat) var ve mesaj gösterilenlere gönderme yapıyor ("onlardan", "bunların",
//     "içlerinden") ya da hafızada kategori/marka yok (kartlar modelin aramasından geldi).
// Kartlarda uyan yoksa null: akış bugünkü gibi sürer (hafızadaki kategoriyle yeniden arama).
class ShownResultsFollowUp
{
    public const FILTER = 'filter';

    public const CHEAPEST = 'cheapest';

    public const MOST_EXPENSIVE = 'most_expensive';

    private const REFERENCE_PREFIXES = ['bunlar', 'onlar', 'sunlar', 'gosterdik', 'gosterdig'];

    private const REFERENCE_WORDS = ['iclerinden', 'icinden', 'arasindan', 'aralarindan'];

    public function __construct(private readonly ChatTools $tools)
    {
    }

    // Bu turun cevabı (['reply' => ..., 'products' => [...]]) ya da null (bu sınıf karar vermedi).
    public function answer(ChatConversation $conversation, string $message, array $filters): ?array
    {
        $state = $conversation->context ?? $this->tools->emptyState();
        $cards = $this->tools->productCardsInOrder(self::lastShownProductIds($conversation));

        if ($cards === []) {
            return null;
        }

        // Sadece varyantta geçen renk ("mor"; renk sözlüğü products.color'dan, çok renkli üründe boş) gösterilen
        // kartlardan tanınır. Hafızaya yazılmaz: arama products.color'a baktığı için sonraki aramada çok renkli
        // ürünleri gizlerdi; kartta hazır seçili gelir.
        $cardColor = ($filters['color'] ?? null) === null ? self::colorFromCards($message, $cards) : null;
        $refinement = $cardColor === null ? $filters : [...$filters, 'color' => $cardColor];
        $intent = self::intent($message, $refinement, $state);

        if ($intent === null) {
            return null;
        }

        $matching = array_values(array_filter($cards, fn (array $card) => self::cardMatches($card, $refinement)));

        if ($matching === []) {
            return null;
        }

        $conversation->update(['context' => $this->tools->mergeState($state, $filters, $message)]);
        $description = self::describe($refinement);

        if ($cardColor !== null) {
            $matching = $this->tools->preselectColor($matching, $cardColor);
        }

        if ($intent === self::FILTER) {
            return [
                'reply' => "Gösterdiğim ürünlerden {$description} olanlar aşağıda.",
                'products' => $matching,
            ];
        }

        // 7c-2: fiyatı olmayan kartlar (bayi girişi, 0 / boş) fiyat sıralamasına girmez.
        $matching = array_values(array_filter($matching, fn (array $card) => ChatTools::effectivePrice($card) !== null));
        if ($matching === []) {
            return null;
        }

        // G2: eşit fiyatta ürün id'si artan.
        // G3: geçerli fiyat (indirimli varsa o).
        usort($matching, fn (array $a, array $b) => ($intent === self::CHEAPEST
            ? (float) ChatTools::effectivePrice($a) <=> (float) ChatTools::effectivePrice($b)
            : (float) ChatTools::effectivePrice($b) <=> (float) ChatTools::effectivePrice($a)) ?: $a['id'] <=> $b['id']);
        $pick = $matching[0];
        $word = $intent === self::CHEAPEST ? 'en ucuzu' : 'en pahalısı';
        $scope = $description === '' ? 'Gösterdiğim ürünlerin' : "Gösterdiğim ürünlerden {$description} olanların";

        return [
            'reply' => "{$scope} {$word}: {$pick['name']} (".self::price(ChatTools::effectivePrice($pick)).' TL).',
            'products' => [$pick],
        ];
    }

    // Eval de kullanır (chat:catalog-eval → follow_up): kartlardan bağımsız, sadece mesaj + süzgeç + hafıza.
    public static function intent(string $message, array $filters, array $state): ?string
    {
        if (($filters['category_candidates'] ?? []) !== [] || ($filters['gender'] ?? null) !== null) {
            return null;
        }

        $normalized = TurkishText::normalize($message);

        if (preg_match('/\ben\s+(?:ucuz\w*|dusuk\s+fiyat\w*|uygun\s+fiyat\w*)/u', $normalized) === 1) {
            return self::CHEAPEST;
        }

        if (preg_match('/\ben\s+(?:pahali\w*|yuksek\s+fiyat\w*)/u', $normalized) === 1) {
            return self::MOST_EXPENSIVE;
        }

        $hasRefinement = ($filters['color'] ?? null) !== null || ($filters['brand'] ?? null) !== null
            || ($filters['min_price'] ?? null) !== null || ($filters['max_price'] ?? null) !== null;

        if (! $hasRefinement) {
            return null;
        }

        $scopeInMemory = ($state['category_candidates'] ?? []) !== [] || ($state['brand'] ?? null) !== null;

        return self::refersToShown(TurkishText::words($message)) || ! $scopeInMemory ? self::FILTER : null;
    }

    private static function refersToShown(array $words): bool
    {
        foreach ($words as $word) {
            if (in_array($word, self::REFERENCE_WORDS, true)) {
                return true;
            }

            foreach (self::REFERENCE_PREFIXES as $prefix) {
                if (str_starts_with($word, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    // Mesajda gösterilen kartların stoktaki varyant değerlerinden biri (en uzunu) kelime başında geçiyor mu
    // ("moru", "mor olanı"). Seçenek adına bakılmaz (preselectColor gibi); renk olmayan değerler (beden "M")
    // en az 3 harf şartıyla elenir.
    private static function colorFromCards(string $message, array $cards): ?string
    {
        $normalized = TurkishText::normalize($message);
        $best = null;

        foreach ($cards as $card) {
            foreach ($card['variants'] ?? [] as $variant) {
                foreach (($variant['in_stock'] ?? false) === true ? $variant['options'] ?? [] : [] as $option) {
                    $value = trim((string) ($option['value'] ?? ''));
                    $needle = TurkishText::normalize($value);

                    if (mb_strlen($needle) >= 3 && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'/u', $normalized) === 1
                        && ($best === null || mb_strlen($value) > mb_strlen($best))) {
                        $best = $value;
                    }
                }
            }
        }

        return $best;
    }

    // Renk: kartın rengi ya da stoktaki bir varyantın seçenek değeri (büyük/küçük ve Türkçe harf duyarsız, tam
    // eşitlik — preselectColor ile aynı kural). Marka tam eşitlik; fiyat kartın fiyatı.
    private static function cardMatches(array $card, array $filters): bool
    {
        $color = $filters['color'] ?? null;

        if ($color !== null && ! self::hasColor($card, TurkishText::normalize(trim($color)))) {
            return false;
        }

        $brand = $filters['brand'] ?? null;

        if ($brand !== null && TurkishText::normalize((string) $card['brand']) !== TurkishText::normalize($brand)) {
            return false;
        }

        if ((($filters['min_price'] ?? null) !== null || ($filters['max_price'] ?? null) !== null) && ($card['price'] ?? null) === null) {
            return false;
        }

        $price = (float) $card['price'];

        if (($filters['min_price'] ?? null) !== null && $price < (float) $filters['min_price']) {
            return false;
        }

        return ($filters['max_price'] ?? null) === null || $price <= (float) $filters['max_price'];
    }

    private static function hasColor(array $card, string $target): bool
    {
        if ($card['color'] !== null && TurkishText::normalize($card['color']) === $target) {
            return true;
        }

        foreach ($card['variants'] ?? [] as $variant) {
            if (($variant['in_stock'] ?? false) !== true) {
                continue;
            }

            foreach ($variant['options'] ?? [] as $option) {
                if (TurkishText::normalize((string) ($option['value'] ?? '')) === $target) {
                    return true;
                }
            }
        }

        return false;
    }

    // "Siyah, Nehir markalı, 1.000 TL altı" — bu turun süzgeçleri.
    private static function describe(array $filters): string
    {
        $parts = [];

        if (($filters['color'] ?? null) !== null) {
            $parts[] = mb_strtolower($filters['color']);
        }

        if (($filters['brand'] ?? null) !== null) {
            $parts[] = "{$filters['brand']} markalı";
        }

        $min = $filters['min_price'] ?? null;
        $max = $filters['max_price'] ?? null;

        if ($min !== null && $max !== null) {
            $parts[] = self::price($min).'-'.self::price($max).' TL arası';
        } elseif ($max !== null) {
            $parts[] = self::price($max).' TL altı';
        } elseif ($min !== null) {
            $parts[] = self::price($min).' TL üstü';
        }

        return implode(', ', $parts);
    }

    // G2: fiyat sorusunun cevabı da aynı biçimi kullanır ("699 TL", "899,90 TL").
    public static function priceText(mixed $value): string
    {
        return self::price($value).' TL';
    }

    private static function price(mixed $value): string
    {
        $number = (float) $value;

        return floor($number) === $number
            ? number_format($number, 0, ',', '.')
            : number_format($number, 2, ',', '.');
    }

    // Sohbette en son ürün gösteren asistan mesajının ürünleri (ChatController::lastShownProductIds ile aynı kural).
    private static function lastShownProductIds(ChatConversation $conversation): array
    {
        return $conversation->messages()
            ->where('role', 'assistant')
            ->whereNotNull('product_ids')
            ->latest('id')
            ->first()?->product_ids ?? [];
    }
}
