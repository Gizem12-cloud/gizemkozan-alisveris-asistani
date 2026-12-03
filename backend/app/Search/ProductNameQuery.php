<?php

namespace App\Search;

use App\Services\AddToCartWords;
use App\Services\TurkishText;

// Müşterinin ürünü adıyla ya da adının bir parçasıyla anması ("ürün 7 yi", "keten gömleği", "iPhone 13'ü"):
// mesajdan ad parçalarını çıkarır ve bir ürün adına uyup uymadığını söyler (06 Tur 7). Arama katmanından bağımsız:
// bugün PostgresProductNameSearch, Typesense geçişinde onun Typesense uygulaması aynı parçaları kullanır.
final class ProductNameQuery
{
    // Sepete ekleme niyeti, adet, gösterici ve dolgu kelimeleri: ad parçası değil (normalize hâlleri).
    private const STOP_WORDS = [
        'bu', 'su', 'o', 'bunu', 'sunu', 'onu', 'bunun', 'sunun', 'onun', 'bundan', 'sundan', 'ondan', 'bunlardan', 'bunlar', 'sunlar',
        'ama', 've', 'ile', 'veya', 'ya', 'da', 'de', 'ki', 'var', 'yok', 'mi', 'mu', 'misin', 'musun', 'miyim',
        'muyum', 'miyiz', 'ne', 'nasil', 'icin', 'lutfen', 'bana', 'benim', 'simdi', 'hemen', 'acaba', 'tamam',
        'evet', 'olsun', 'tane', 'adet', 'istiyorum', 'isterim', 'istiyoruz', 'istiyordum', 'isterdim', 'beden',
        'numara', 'renk', 'renkli', 'siparis', 'ver', 'vermek', 'verecegim', 'veriyorum', 'verebilir', 'verir',
        'at', 'atar', 'atsana', 'atabilir', 'atin', 'koy', 'koyar', 'koysana', 'koyabilir', 'koyun', 'koymak',
        'bir', 'iki', 'uc', 'dort', 'bes', 'alti', 'yedi', 'sekiz', 'dokuz', 'on',
    ];

    // Ayrı yazılmış hâl ekleri ("ürün 7 yi", "ürün 1 den", "3 te", "4 e"): ad parçası değil. Normalize hâlleri
    // (ı→i, ü→u): belirtme (-ı/-yı/-nı), yönelme (-a/-ya/-na), bulunma (-da/-ta/-nda), ayrılma (-dan/-tan/-ndan),
    // ilgi (-ın/-nın), vasıta (-la/-yla), iyelik + hâl (-ını, -ına, -ında, -ından). Tek harfliler zaten atılıyor.
    private const DETACHED_SUFFIXES = [
        'yi', 'yu', 'ni', 'nu', 'ya', 'ye', 'na', 'ne', 'da', 'de', 'ta', 'te', 'nda', 'nde',
        'dan', 'den', 'tan', 'ten', 'ndan', 'nden', 'nin', 'nun', 'in', 'un', 'la', 'le', 'yla', 'yle',
        'si', 'su', 'ini', 'unu', 'ina', 'una', 'ine', 'une', 'inda', 'unda', 'inde', 'unde', 'indan', 'undan',
        'inden', 'unden', 'lik', 'luk',
    ];

    // G1: kelime başı (ön ek) eşleşmesi için parçanın en kısa uzunluğu; daha kısa parça ve ekten arındırılmış kökler tam kelime.
    public const MIN_PREFIX_LENGTH = 4;

    /**
     * @param  list<string>  $tokens  normalize edilmiş ad parçaları
     */
    private function __construct(private readonly array $tokens)
    {
    }

    public static function fromMessage(string $message): self
    {
        $text = TurkishText::normalize($message);
        // Kesme işaretinden sonraki ek atılır: "13'ü" → "13".
        $text = preg_replace("/['’`]\p{L}+/u", '', $text) ?? $text;
        $tokens = [];
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        foreach ($words as $index => $word) {
            // Rakama bitişik ek atılır: "13u" → "13".
            if (preg_match('/^(\d+)\p{L}+$/u', $word, $match)) {
                $word = $match[1];
            }

            // Adet ("2 tane", "3 adet") ad parçası değil: "ürün 1 den 2 tane" → "urun", "1".
            if (ctype_digit($word) && in_array($words[$index + 1] ?? null, AddToCartWords::QUANTITY_UNITS, true)) {
                continue;
            }

            if (self::isFiller($word)) {
                continue;
            }

            // "satın almak / satın alayım": fiil öbeği, ad parçası değil (yoksa "satin" katalogdaki "Saten"e uyuyordu —
            // 2026-10-21). Tek başına "satin" (ör. İngilizce kumaş adı) ad parçası olarak kalır.
            if ($word === 'satin' && in_array($words[$index + 1] ?? null, AddToCartWords::BUY_FORMS, true)) {
                continue;
            }

            $tokens[$word] = true;
        }

        // PHP sayısal anahtarları tam sayıya çevirir ("7" → 7); parçalar hep metin kalmalı.
        return new self(array_map('strval', array_keys($tokens)));
    }

    /**
     * @return list<string>
     */
    public function tokens(): array
    {
        return $this->tokens;
    }

    public function isEmpty(): bool
    {
        return $this->tokens === [];
    }

    // Sadece verilen parçalarla yeni sorgu (ör. katalogda hiçbir ürün adında geçmeyenler atıldıktan sonra).
    public function only(array $tokens): self
    {
        return new self(array_values(array_filter($this->tokens, fn (string $token) => in_array($token, $tokens, true))));
    }

    // Verilen kelimeler (normalize) atılmış yeni sorgu — G1 (b): mağaza bilgisi konu sözleri ("kapıda ödeme") ad parçası değil.
    public function without(array $words): self
    {
        return new self(array_values(array_filter($this->tokens, fn (string $token) => ! in_array($token, $words, true))));
    }

    // Dolgu kelimesi mi (niyet, adet, gösterici, ayrı yazılmış ek…): renk eşleştirmesinin tamlama denetimi de kullanır.
    public static function isFillerWord(string $word): bool
    {
        return self::isFiller($word);
    }

    // Parçalar adda yan yana ve aynı sırada mı ("ürün 1" → "Örnek Ürün 1" evet, "Örnek Ürün 10 - Paket 1" hayır).
    // Birden fazla ürün matches() olduğunda en yakın adı seçmek için.
    public function matchesInOrder(string $name): bool
    {
        if ($this->tokens === []) {
            return false;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', TurkishText::normalize($name), -1, PREG_SPLIT_NO_EMPTY);
        $count = count($this->tokens);

        for ($start = 0; $start + $count <= count($words); $start++) {
            $all = true;
            foreach ($this->tokens as $offset => $token) {
                if (! self::tokenInWords($token, [$words[$start + $offset]])) {
                    $all = false;
                    break;
                }
            }

            if ($all) {
                return true;
            }
        }

        return false;
    }

    // Her parça adda geçmeli: sayılar tam kelime ("7", "17"'yi tutmaz). Harfli parça (G1, 2026-12-01): yazıldığı hâliyle
    // tam kelime ya da — en az 4 harfliyse — bir kelimenin başı ("kapüşon" → Kapüşonlu); Türkçe ekten arındırılmış kökü
    // (TurkishText::stems: "gomlegi" → gomlek, "botu" → bot) yalnız tam kelime ("kapıda" → "kap" Kapüşonlu'ya uymaz).
    public function matches(string $name): bool
    {
        if ($this->tokens === []) {
            return false;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', TurkishText::normalize($name), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($this->tokens as $token) {
            if (! self::tokenInWords($token, $words)) {
                return false;
            }
        }

        return true;
    }

    // Arama katmanları için: harfli parçanın denenecek kökleri (en az 3 harfli olanlar; parçanın kendisi dahil).
    /**
     * @return list<string>
     */
    public static function stemsOf(string $token): array
    {
        if (ctype_digit($token)) {
            return [$token];
        }

        return array_values(array_filter(
            TurkishText::stems($token),
            fn (string $stem) => $stem === $token || mb_strlen($stem) >= 3
        ));
    }

    private static function tokenInWords(string $token, array $words): bool
    {
        foreach ($words as $word) {
            if (ctype_digit($token)) {
                if ($word === $token) {
                    return true;
                }

                continue;
            }

            if ($word === $token || (mb_strlen($token) >= self::MIN_PREFIX_LENGTH && str_starts_with($word, $token))) {
                return true;
            }

            foreach (self::stemsOf($token) as $stem) {
                if ($stem === $word) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isFiller(string $word): bool
    {
        if (mb_strlen($word) < 2 && ! ctype_digit($word)) {
            return true; // tek harf: beden ("M") ya da kopuk ek
        }

        return in_array($word, self::STOP_WORDS, true)
            || in_array($word, self::DETACHED_SUFFIXES, true)
            || in_array($word, AddToCartWords::BUY_FORMS, true)
            || in_array($word, AddToCartWords::NEGATIONS, true)
            || in_array($word, AddToCartWords::ADVICE_WORDS, true)
            || in_array($word, AddToCartWords::FIRST_PERSON_FORMS, true)
            || str_starts_with($word, 'sepet')
            || str_starts_with($word, 'ekle');
    }
}
