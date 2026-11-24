<?php

namespace App\Chat;

use App\Services\TurkishText;

// Bir ürün kartının seçenekleri (varyantları) ve mesajda söylenen seçenek değerleri (2026-11-23 gece — yazılı/sesli
// komutla ürün işlemleri). Saf: veritabanına bakmaz, kartın `variants` alanıyla çalışır. Seçenek adları ve değerleri
// koda yazılmaz (KARARLAR → "Sepet ve sipariş: sektörden bağımsızlık"); kodda sadece söyleyişler var:
//   - beden takma adları (small → S, medium / orta → M, large → L, extra large → XL…): sadece kartta o değer varsa,
//   - genel renk sözlüğü: kartta OLMAYAN bir rengi tanımak için ("pembe rengi yok mu" → "Bu üründe pembe yok").
// İkisi de giyim/genel perakendeye dair bir varsayımdır; başka bir katalogda (market, elektronik) kartın seçeneklerine
// uymadığı için devreye girmez — rapor edildi (CLAUDE.md, genellenebilirlik).
final class ProductOptions
{
    // Söyleyiş → beden (normalize). Çok kelimeliler önce.
    public const SIZE_ALIASES = [
        'extra extra large' => 'xxl', 'ekstra ekstra large' => 'xxl', 'xx large' => 'xxl',
        'extra large' => 'xl', 'ekstra large' => 'xl', 'x large' => 'xl', 'xlarge' => 'xl',
        'extra small' => 'xs', 'ekstra small' => 'xs', 'x small' => 'xs', 'xsmall' => 'xs',
        'small' => 's', 'smal' => 's', 'medium' => 'm', 'midyum' => 'm', 'orta' => 'm', 'large' => 'l', 'lardj' => 'l',
    ];

    public const SIZE_TOKENS = ['xxs', 'xs', 's', 'm', 'l', 'xl', 'xxl', '2xl', 'xxxl', '3xl'];

    // Genel renk sözlüğü (normalize → yazılış). "altın" yok: "1000 TL altında" ile karışır.
    public const COLOR_WORDS = [
        'siyah' => 'Siyah', 'beyaz' => 'Beyaz', 'gri' => 'Gri', 'lacivert' => 'Lacivert', 'mavi' => 'Mavi',
        'kirmizi' => 'Kırmızı', 'yesil' => 'Yeşil', 'sari' => 'Sarı', 'turuncu' => 'Turuncu', 'mor' => 'Mor',
        'pembe' => 'Pembe', 'kahverengi' => 'Kahverengi', 'bej' => 'Bej', 'krem' => 'Krem', 'ekru' => 'Ekru',
        'haki' => 'Haki', 'bordo' => 'Bordo', 'lila' => 'Lila', 'turkuaz' => 'Turkuaz', 'fume' => 'Füme',
        'antrasit' => 'Antrasit', 'vizon' => 'Vizon', 'taba' => 'Taba', 'hardal' => 'Hardal', 'mint' => 'Mint',
        'indigo' => 'İndigo', 'gumus' => 'Gümüş', 'pudra' => 'Pudra', 'somon' => 'Somon', 'mercan' => 'Mercan',
        'fusya' => 'Fuşya', 'petrol' => 'Petrol', 'kahve' => 'Kahve',
    ];

    // Seçenek adları kartın varyant sırasıyla.
    public static function names(array $card): array
    {
        $names = [];
        foreach ($card['variants'] ?? [] as $variant) {
            foreach ($variant['options'] ?? [] as $option) {
                $name = (string) ($option['name'] ?? '');
                if ($name !== '' && ! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    // Bir seçeneğin değerleri (kart sırasıyla). $inStock: sadece stoktaki varyantlarda; $given: bu seçimlerle birlikte.
    public static function values(array $card, string $name, bool $inStock = false, array $given = []): array
    {
        $values = [];
        foreach ($card['variants'] ?? [] as $variant) {
            if ($inStock && ($variant['in_stock'] ?? false) !== true) {
                continue;
            }
            if (! self::variantHas($variant, array_diff_key($given, [$name => true]))) {
                continue;
            }
            $value = self::optionValue($variant, $name);
            if ($value !== null && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return self::sortValues($values);
    }

    // Stokta olup verilen seçimlerin hepsini taşıyan varyantlar.
    public static function inStockMatching(array $card, array $named): array
    {
        return array_values(array_filter($card['variants'] ?? [], fn (array $variant) => ($variant['in_stock'] ?? false) === true
            && self::variantHas($variant, $named)));
    }

    public static function variantHas(array $variant, array $named): bool
    {
        foreach ($named as $name => $value) {
            if (self::optionValue($variant, (string) $name) !== $value) {
                return false;
            }
        }

        return true;
    }

    // Mesajda söylenenler:
    //   named: kartta bulunan değerler [seçenek adı => katalogdaki değer] (stokta olmasa da),
    //   absent: kartta olmayan ama o seçeneğin türünden bir değer [seçenek adı => söylenen] ("pembe", "XXL"),
    //   asked: değer söylenmeden adı geçen seçenekler ("başka rengi var mı", "bedenleri neler").
    public static function mentions(array $card, string $message): array
    {
        $normalized = self::expandSizeAliases(TurkishText::normalize($message));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        $named = [];
        $absent = [];
        $asked = [];

        foreach (self::names($card) as $name) {
            $all = self::values($card, $name);
            $found = null;

            foreach ($all as $value) {
                if (self::mentioned(TurkishText::normalize($value), $words, $normalized)) {
                    $found = $value;
                    break;
                }
            }

            if ($found !== null) {
                $named[$name] = $found;

                continue;
            }

            $spoken = self::absentValue($all, $words);
            if ($spoken !== null) {
                $absent[$name] = $spoken;
            } elseif (self::nameMentioned($name, $words)) {
                $asked[] = $name;
            }
        }

        return ['named' => $named, 'absent' => $absent, 'asked' => $asked];
    }

    // "Renk" → "renkler", "Beden" → "bedenler", "Numara" → "numaralar" (son ünlüye göre).
    public static function plural(string $name): string
    {
        $lower = mb_strtolower($name, 'UTF-8');
        preg_match_all('/[aıoueiöü]/u', $lower, $vowels);
        $last = end($vowels[0]) ?: 'e';

        return $lower.(in_array($last, ['a', 'ı', 'o', 'u'], true) ? 'lar' : 'ler');
    }

    // "Siyah, Gri ve Lacivert" yerine düz liste: sesle okunurken de anlaşılır.
    public static function listText(array $values): string
    {
        return implode(', ', $values);
    }

    public static function sortValues(array $values): array
    {
        $order = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', 'XXXL', '3XL'];
        $allSizes = $values !== [] && array_diff(array_map('strtoupper', $values), $order) === [];
        $allNumbers = $values !== [] && array_filter($values, fn ($v) => ! is_numeric($v)) === [];

        if ($allSizes) {
            usort($values, fn ($a, $b) => array_search(strtoupper($a), $order, true) <=> array_search(strtoupper($b), $order, true));
        } elseif ($allNumbers) {
            usort($values, fn ($a, $b) => (float) $a <=> (float) $b);
        }

        return $values;
    }

    // Mesaj bir seçenek türünden söz ediyor mu (eval için kartsız ölçüm): genel renk, beden ya da "renk / beden /
    // numara" sözcüğü.
    public static function mentionsAnyOption(string $message): bool
    {
        $normalized = self::expandSizeAliases(TurkishText::normalize($message));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($words as $word) {
            if (in_array($word, self::SIZE_TOKENS, true) || self::colorOf($word) !== null) {
                return true;
            }
            foreach (TurkishText::stems($word) as $stem) {
                if (in_array($stem, ['renk', 'beden', 'numara', 'olcu'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function optionValue(array $variant, string $name): ?string
    {
        foreach ($variant['options'] ?? [] as $option) {
            if (($option['name'] ?? null) === $name) {
                return (string) $option['value'];
            }
        }

        return null;
    }

    private static function expandSizeAliases(string $normalized): string
    {
        foreach (self::SIZE_ALIASES as $spoken => $size) {
            $normalized = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($spoken, '/').'(?![\p{L}\p{N}])/u', $size, $normalized);
        }

        return $normalized;
    }

    // Tek kelimelik değer: kelimeye eşit ya da (3+ harfte) ekli hâli ("siyahı", "grisi", "lacivertini"); çok kelimeli
    // değer ("512 GB") kelime sınırlarıyla.
    private static function mentioned(string $value, array $words, string $normalized): bool
    {
        if ($value === '') {
            return false;
        }

        if (str_contains($value, ' ')) {
            return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($value, '/').'(?![\p{L}\p{N}])/u', $normalized) === 1;
        }

        foreach ($words as $word) {
            if ($word === $value) {
                return true;
            }
            if (mb_strlen($value) >= 3 && in_array($value, TurkishText::stems($word), true)) {
                return true;
            }
        }

        return false;
    }

    // Kartta olmayan bir değer: seçenek renk türündense (değerlerinden biri sözlükte) sözlükteki başka bir renk;
    // beden türündense başka bir beden; sayı türündense "46 numara / 46 beden" gibi bir sayı.
    private static function absentValue(array $values, array $words): ?string
    {
        $normalizedValues = array_map(fn ($v) => TurkishText::normalize($v), $values);
        $isColor = array_filter($normalizedValues, fn ($v) => isset(self::COLOR_WORDS[$v])) !== [];
        $isSize = array_filter($normalizedValues, fn ($v) => in_array($v, self::SIZE_TOKENS, true)) !== [];
        $isNumber = $values !== [] && array_filter($values, fn ($v) => ! is_numeric($v)) === [];

        foreach ($words as $index => $word) {
            if ($isColor && ($color = self::colorOf($word)) !== null && ! in_array(TurkishText::normalize($color), $normalizedValues, true)) {
                return $color;
            }
            if ($isSize && in_array($word, self::SIZE_TOKENS, true) && ! in_array($word, $normalizedValues, true)) {
                return strtoupper($word);
            }
            if ($isNumber && ctype_digit($word) && ! in_array($word, $normalizedValues, true)
                && in_array($words[$index + 1] ?? null, ['numara', 'beden', 'numarasi', 'bedeni', 'no'], true)) {
                return $word;
            }
        }

        return null;
    }

    // Sözlükteki renk (ekli hâli de: "pembesi", "moru").
    private static function colorOf(string $word): ?string
    {
        if (isset(self::COLOR_WORDS[$word])) {
            return self::COLOR_WORDS[$word];
        }
        foreach (TurkishText::stems($word) as $stem) {
            if (isset(self::COLOR_WORDS[$stem])) {
                return self::COLOR_WORDS[$stem];
            }
        }

        return null;
    }

    private static function nameMentioned(string $name, array $words): bool
    {
        $target = TurkishText::normalize($name);
        if (mb_strlen($target) < 3) {
            return false;
        }

        foreach ($words as $word) {
            if ($word === $target || in_array($target, TurkishText::stems($word), true)) {
                return true;
            }
        }

        return false;
    }
}
