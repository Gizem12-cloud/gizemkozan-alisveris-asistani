<?php

namespace App\Services;

// Kategori eşleştirmesi için Türkçe metin yardımcıları: normalize, kelimeler, kökler (ek atma).
// Sözlük yok; kurallar kasıtlı olarak küçük. Bir kök yanlış bir kategoriye kayarsa dur-listesine girer
// (STATE.md → Kategori yazım toleransı, Dilim 2 alanlar planı).
class TurkishText
{
    // [ek, ünlü sınıfı] — uzundan kısaya. 'ae': iki yollu (a/e), 'iu': dört yollu (ı/i/u/ü; normalize
    // edilince i/u). İsim çekim ekleri: çoğul, iyelik (3. tekil), hal ekleri, -daki.
    private const SUFFIXES = [
        ['daki', 'ae'], ['deki', 'ae'], ['taki', 'ae'], ['teki', 'ae'],
        ['lar', 'ae'], ['ler', 'ae'],
        ['dan', 'ae'], ['den', 'ae'], ['tan', 'ae'], ['ten', 'ae'],
        ['nin', 'iu'], ['nun', 'iu'],
        ['da', 'ae'], ['de', 'ae'], ['ta', 'ae'], ['te', 'ae'],
        ['ya', 'ae'], ['ye', 'ae'],
        ['yi', 'iu'], ['yu', 'iu'],
        ['si', 'iu'], ['su', 'iu'],
        ['in', 'iu'], ['un', 'iu'],
        ['a', 'ae'], ['e', 'ae'],
        ['i', 'iu'], ['u', 'iu'],
    ];

    // Ünlüyle başlayan ek atılınca yumuşamış son ünsüzün sert hali (kitab-ı → kitap, gömleğ-i → gömlek).
    // ç/c normalize edilince aynı harf olduğu için listede yok.
    private const HARDENED = ['b' => 'p', 'd' => 't', 'g' => 'k'];

    private const MIN_STEM_LENGTH = 3;

    private const MAX_SUFFIXES = 3;

    private static array $stemCache = [];

    public static function normalize(string $text): string
    {
        // Büyük "İ" mb_strtolower'da "i" + birleşik nokta (U+0307) olur ("LACİVERT" → "laci̇vert"): önce düz "i".
        return strtr(mb_strtolower(strtr($text, ['İ' => 'i']), 'UTF-8'), [
            'ı' => 'i', 'ğ' => 'g', 'ü' => 'u', 'ş' => 's', 'ö' => 'o', 'ç' => 'c', "\u{0307}" => '',
        ]);
    }

    // Normalize edilmiş, sadece harflerden oluşan kelimeler ("Ev & Yaşam" → ["ev", "yasam"]).
    public static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{M}]+/u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    // Normalize bir kelimenin kendisi + eklerden arındırılmış kökleri ("erkekler" → erkekler, erkek;
    // "gomlegi" → gomlegi, gomleg, gomlek). Kök en az 3 harf ve ünlü içerir; ekin ünlüsü kökün son
    // ünlüsüne uymalı (normalize metinde ayırt edilebildiği kadar: a/e kalın-ince, i/u düz-yuvarlak).
    public static function stems(string $word): array
    {
        if (isset(self::$stemCache[$word])) {
            return self::$stemCache[$word];
        }

        $stems = [$word => true];
        $frontier = [$word];

        for ($round = 0; $round < self::MAX_SUFFIXES && $frontier !== []; $round++) {
            $next = [];

            foreach ($frontier as $form) {
                foreach (self::SUFFIXES as [$suffix, $vowelClass]) {
                    $stem = self::stripSuffix($form, $suffix, $vowelClass);

                    if ($stem === null) {
                        continue;
                    }

                    $candidates = [$stem];
                    $last = mb_substr($stem, -1);

                    if (self::isVowel(mb_substr($suffix, 0, 1)) && isset(self::HARDENED[$last])) {
                        $candidates[] = mb_substr($stem, 0, -1).self::HARDENED[$last];
                    }

                    foreach ($candidates as $candidate) {
                        if (! isset($stems[$candidate])) {
                            $stems[$candidate] = true;
                            $next[] = $candidate;
                        }
                    }
                }
            }

            $frontier = $next;
        }

        return self::$stemCache[$word] = array_keys($stems);
    }

    private static function stripSuffix(string $form, string $suffix, string $vowelClass): ?string
    {
        if (! str_ends_with($form, $suffix)) {
            return null;
        }

        $stem = mb_substr($form, 0, mb_strlen($form) - mb_strlen($suffix));
        $stemVowel = self::lastVowel($stem);

        if (mb_strlen($stem) < self::MIN_STEM_LENGTH || $stemVowel === null) {
            return null;
        }

        // Uyumu belirleyen, ekin ilk ünlüsü (-daki'de a, -nin'de i).
        $suffixVowel = preg_match('/[aeiou]/u', $suffix, $m) === 1 ? $m[0] : null;

        $harmonious = $vowelClass === 'ae'
            ? ! ($stemVowel === 'a' && $suffixVowel === 'e') && ! ($stemVowel === 'e' && $suffixVowel === 'a')
            : ($suffixVowel === 'i' ? in_array($stemVowel, ['a', 'e', 'i'], true) : in_array($stemVowel, ['o', 'u'], true));

        return $harmonious ? $stem : null;
    }

    private static function lastVowel(string $text): ?string
    {
        for ($i = mb_strlen($text) - 1; $i >= 0; $i--) {
            $char = mb_substr($text, $i, 1);

            if (self::isVowel($char)) {
                return $char;
            }
        }

        return null;
    }

    private static function isVowel(string $char): bool
    {
        return in_array($char, ['a', 'e', 'i', 'o', 'u'], true);
    }

    // Mimari revizyon 7: OSA (yer değiştirmeli Levenshtein) uzaklığı — komut sözcüklerinde yazım toleransı için
    // ("tmamala" ↔ "tamamla" = 2 yer değiştirme). Çok baytlı harf güvenli.
    public static function osaDistance(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $n = count($x);
        $m = count($y);
        $d = [];
        for ($i = 0; $i <= $n; $i++) {
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $m; $j++) {
            $d[0][$j] = $j;
        }
        for ($i = 1; $i <= $n; $i++) {
            for ($j = 1; $j <= $m; $j++) {
                $cost = $x[$i - 1] === $y[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $x[$i - 1] === $y[$j - 2] && $x[$i - 2] === $y[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $d[$n][$m];
    }
}
