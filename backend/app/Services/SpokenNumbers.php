<?php

namespace App\Services;

// Fiyat okuması için yazıyla sayılar ve "1k" (sprint Bölüm 1 — "bin lira altı olanlar" hatası, KARARLAR.md →
// Fiyat virgül kuralı). Girdi TurkishText::normalize edilmiş metin (küçük harf, ı→i, ü→u…); çıktı aynı metin, sayı
// kelimeleri rakamla: "bin bes yuz lira alti" → "1500 lira alti". Sadece matchPrice kullanır; kategori/marka
// eşleştirmesi özgün kelimelerle çalışır.
//
// Yanlış pozitife karşı kurallar (sözlük küçük, bilinçli):
// - Bir sayı dizisi (art arda sayı kelimeleri) ancak şu durumlarda çevrilir: içinde "bin"/"milyon" var; ya da
//   "yüz" ile birlikte en az iki kelime ("beş yüz"); ya da hemen ardından para birimi (tl, lira) veya fiyat
//   ipucu (kadar, altı, üstü, civarı…) geliyor. "bir çanta", "iki tane", "yüz kremi" çevrilmez.
// - Dizinin sonundaki çıplak "altı" ipucudur, sayı değil ("bin altı olanlar" = 1000 altı), ardından para birimi
//   gelmiyorsa ("bin altı lira" = 1006 lira; "bin altı yüz" = 1600).
// - Ek sadece son kelimede olur ("bin beş yüze kadar"); ekli kelime diziyi bitirir.
// - "1k" sadece para birimi ya da fiyat ipucu yanında binlerdir ("1k altı"; "4k televizyon" çözünürlük).
// - Ölçü biriminden önceki sayı fiyat değildir ("128 gb altında", "500 gram altı", "38 beden"): sayı "olcu"
//   kelimesiyle değiştirilir (diğer oturumun teşhisi, 2026-11-22).
class SpokenNumbers
{
    private const UNITS = [
        'sifir' => 0, 'bir' => 1, 'iki' => 2, 'uc' => 3, 'dort' => 4, 'bes' => 5, 'alti' => 6, 'yedi' => 7,
        'sekiz' => 8, 'dokuz' => 9, 'on' => 10, 'yirmi' => 20, 'otuz' => 30, 'kirk' => 40, 'elli' => 50,
        'altmis' => 60, 'yetmis' => 70, 'seksen' => 80, 'doksan' => 90,
    ];

    private const SCALES = ['yuz' => 100, 'bin' => 1000, 'milyon' => 1000000];

    private const HALF = 'bucuk';

    // Ünlü uyumu: [iki yollu ek ünlüsü (a/e), dört yollu ek ünlüsü (normalize: ı/i → i, u/ü → u)]. "bine" sayı,
    // "bina" değil.
    private const HARMONY = [
        'sifir' => ['e', 'i'], 'bir' => ['e', 'i'], 'iki' => ['e', 'i'], 'uc' => ['e', 'u'], 'dort' => ['e', 'u'],
        'bes' => ['e', 'i'], 'alti' => ['a', 'i'], 'yedi' => ['e', 'i'], 'sekiz' => ['e', 'i'], 'dokuz' => ['a', 'u'],
        'on' => ['a', 'u'], 'yirmi' => ['e', 'i'], 'otuz' => ['a', 'u'], 'kirk' => ['a', 'i'], 'elli' => ['e', 'i'],
        'altmis' => ['a', 'i'], 'yetmis' => ['e', 'i'], 'seksen' => ['e', 'i'], 'doksan' => ['a', 'i'],
        'yuz' => ['e', 'u'], 'bin' => ['e', 'i'], 'milyon' => ['a', 'u'], 'bucuk' => ['a', 'u'],
    ];

    // Son kelimenin ekleri (uzundan kısaya); normalize metinde ı→i, ü→u.
    private const SUFFIXES = ['nin', 'nun', 'den', 'dan', 'ten', 'tan', 'lik', 'luk', 'ye', 'ya', 'yi', 'yu',
        'in', 'un', 'de', 'da', 'te', 'ta', 'e', 'a', 'i', 'u'];

    // Ünlüyle başlayan ekte yumuşamış son ünsüz: dörde → dort, buçuğa → bucuk.
    private const HARDENED = ['d' => 't', 'g' => 'k'];

    private const UNIT_WORD = '/^(?:tl|lira\w*|₺)$/u';

    private const CUE_WORD = '/^(?:kadar|alti|altinda|altindaki|ustu|ustunde|ustundeki|uzeri|uzerinde|uzerindeki|civar\w*|band\w*|aras\w*|ile|dan|den|ve)$/u';

    // Ölçü birimleri (normalize). "m" yok: beden M ile karışır; "numara" matchPrice'ta zaten ayrıca atlanıyor.
    private const MEASURE_UNITS = 'gb|mb|tb|kb|gr|g|gram\w*|kg|kilo\w*|mg|ml|cl|lt|litre\w*|cm|mm|metre\w*|inc\w*|mah|w|watt\w*|kw|hz|ghz|mhz|mp|piksel\w*|yas\w*|numara\w*|beden\w*|adet\w*|tane\w*';

    public static function toDigits(string $normalized): string
    {
        return self::stripMeasures(self::wordsToDigits(self::thousandsShorthand($normalized)));
    }

    // "128 gb", "500 gram", "2 adet" → "olcu" (fiyat sayısı değil).
    private static function stripMeasures(string $text): string
    {
        return preg_replace('/(?<![\p{L}\p{N}.,])\d+(?:[.,]\d+)*\s*(?:'.self::MEASURE_UNITS.')(?![\p{L}\p{N}])/u', 'olcu', $text) ?? $text;
    }

    private static function wordsToDigits(string $text): string
    {
        $tokens = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        // Çift indeksler kelime, tek indeksler boşluk.
        $words = [];
        foreach ($tokens as $i => $token) {
            if ($i % 2 === 0) {
                $words[] = $token;
            }
        }

        $out = $words;
        $count = count($words);
        $i = 0;

        while ($i < $count) {
            $run = self::runAt($words, $i);

            if ($run === null) {
                $i++;

                continue;
            }

            [$length, $parsed] = $run;
            $next = $words[$i + $length] ?? '';
            // "2 bin", "2,5 bine kadar": rakam + ölçek kelimesini matchPrice zaten okuyor; dokunulmaz.
            $afterDigits = $i > 0 && isset(self::SCALES[$parsed[0][0]])
                && preg_match('/^\d+(?:[.,]\d+)*$/', self::bare($words[$i - 1])) === 1;

            if (! $afterDigits && self::shouldConvert($parsed, $next)) {
                // Ek korunur ("beş yüzden ucuz" → "500den ucuz": "-den ucuz" ipucu kaybolmasın).
                $out[$i] = self::format(self::value($parsed)).end($parsed)[1].self::trailingPunctuation($words[$i + $length - 1]);
                for ($k = $i + 1; $k < $i + $length; $k++) {
                    $out[$k] = null;
                }
            }

            $i += $length;
        }

        $result = '';
        foreach ($out as $index => $word) {
            if ($word === null) {
                continue;
            }

            $result .= ($result === '' ? '' : ' ').$word;
        }

        // Baştaki/sondaki boşluk ve kelime aralarındaki çoklu boşluk sonucu değiştirmez (fiyat okuması kelime bazlı).
        return $result;
    }

    // Gün işi G5: metindeki yazıyla sayıların değerleri (ayraçsız: "on dört" → "14", "iki buçuk" → "25" — StoreInfo'nun
    // rakam listesiyle aynı biçim). Fiyat bağlamı aranmaz (mağaza bilgisi cevabının sayı denetimi için). Tek kelimelik "bir"
    // (belirsizlik sözü: "bir hafta") ve tek başına "altı" (edat: "750 TL ve altı") sayı sayılmaz — toDigits'in "bir çanta"
    // ve çıplak "altı" kuralıyla aynı belirsizlik.
    /** @return list<string> */
    public static function spokenValues(string $normalized): array
    {
        $words = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $values = [];
        for ($i = 0; $i < count($words);) {
            $run = preg_match('/^\d+$/', $words[$i]) === 1 ? null : self::runAt($words, $i);
            if ($run === null) {
                $i++;

                continue;
            }
            [$length, $parsed] = $run;
            if ($length > 1 || ! in_array($parsed[0][0], ['bir', 'alti'], true)) {
                $values[] = str_replace(['.', ','], '', self::format(self::value($parsed)));
            }
            $i += max(1, $length);
        }

        return array_values(array_unique($values));
    }

    // Kelime fiyat ifadesinin parçası mı (kategori yazım düzeltmesi bu kelimeleri atlar)?
    public static function isNumberWord(string $normalizedWord): bool
    {
        return self::parseWord($normalizedWord) !== null;
    }

    // "1k", "1,5k", "2.5k" → binler; sadece ardından para birimi ya da fiyat ipucu geliyorsa.
    private static function thousandsShorthand(string $text): string
    {
        $cue = '(?=\s*(?:-|tl\b|lira|₺|kadar\b|alt|ust|uzer|civar|band|aras|ile\b|dan\b|den\b))';

        return preg_replace_callback('/\b(\d+)(?:[.,](\d))?\s?k\b'.$cue.'/u', function (array $m) {
            $value = ((int) $m[1] + (isset($m[2]) && $m[2] !== '' ? ((int) $m[2]) / 10 : 0)) * 1000;

            return self::format($value);
        }, $text) ?? $text;
    }

    // $i'den başlayan sayı dizisi: [kelime sayısı, [[ad, ek], …]] ya da null (ek: '' = eksiz).
    private static function runAt(array $words, int $i): ?array
    {
        $parsed = [];
        $length = 0;

        // "2 bin beş yüz": rakamla başlayıp ardından ölçek kelimesi ve en az bir sayı kelimesi gelen dizi.
        if (preg_match('/^\d+$/', $words[$i]) === 1) {
            $scale = self::parseWord($words[$i + 1] ?? '');
            $after = self::parseWord($words[$i + 2] ?? '');

            if ($scale === null || ! isset(self::SCALES[$scale[0]]) || $scale[1] !== '' || $after === null) {
                return null;
            }

            $parsed[] = ['#'.$words[$i], ''];
            $length = 1;
        }

        while (isset($words[$i + $length])) {
            $word = self::parseWord($words[$i + $length]);

            if ($word === null) {
                break;
            }

            $parsed[] = $word;
            $length++;

            if ($word[1] !== '') {
                break; // ekli kelime diziyi bitirir
            }
        }

        if ($parsed === [] || ($parsed[0][0][0] === '#' && count($parsed) === 1)) {
            return null;
        }

        // Sondaki çıplak "altı" ipucudur ("bin altı olanlar"), ardından para birimi gelmiyorsa.
        $last = end($parsed);
        if (count($parsed) > 1 && $last[0] === 'alti' && $last[1] === ''
            && preg_match(self::UNIT_WORD, self::bare($words[$i + $length] ?? '')) !== 1) {
            array_pop($parsed);
            $length--;
        }

        return [$length, $parsed];
    }

    private static function shouldConvert(array $parsed, string $next): bool
    {
        $names = array_column($parsed, 0);

        if (in_array('bin', $names, true) || in_array('milyon', $names, true)) {
            return true;
        }

        if (in_array('yuz', $names, true) && count($names) >= 2) {
            return true;
        }

        $next = self::bare($next);

        return preg_match(self::UNIT_WORD, $next) === 1 || preg_match(self::CUE_WORD, $next) === 1;
    }

    // [ad, ek] ya da null. Noktalama ("bin,") kelimeden ayrılır; yumuşamış ünsüz ekin değil kökün parçası sayılır
    // ("dörde" → ["dort", "e"]).
    private static function parseWord(string $token): ?array
    {
        $word = self::bare($token);

        if ($word === '') {
            return null;
        }

        if (self::known($word)) {
            return [$word, ''];
        }

        foreach (self::SUFFIXES as $suffix) {
            if (! str_ends_with($word, $suffix) || strlen($word) <= strlen($suffix)) {
                continue;
            }

            $stem = substr($word, 0, -strlen($suffix));

            if (self::known($stem) && self::harmonizes($stem, $suffix)) {
                return [$stem, $suffix];
            }

            $last = substr($stem, -1);
            $hardened = substr($stem, 0, -1).(self::HARDENED[$last] ?? $last);
            if (isset(self::HARDENED[$last]) && self::known($hardened) && self::harmonizes($hardened, $suffix)) {
                return [$hardened, $suffix];
            }
        }

        return null;
    }

    private static function harmonizes(string $stem, string $suffix): bool
    {
        if (preg_match('/[aeiu]/', $suffix, $m) !== 1) {
            return true;
        }

        [$twoWay, $fourWay] = self::HARMONY[$stem];

        return in_array($m[0], ['a', 'e'], true) ? $m[0] === $twoWay : $m[0] === $fourWay;
    }

    private static function known(string $word): bool
    {
        return isset(self::UNITS[$word]) || isset(self::SCALES[$word]) || $word === self::HALF;
    }

    private static function value(array $parsed): float
    {
        $total = 0.0;
        $current = 0.0;
        $previous = null;

        foreach (array_column($parsed, 0) as $name) {
            if ($name[0] === '#') {
                $current += (float) substr($name, 1);
            } elseif (isset(self::UNITS[$name])) {
                $current += self::UNITS[$name];
            } elseif ($name === 'yuz') {
                $current = ($current === 0.0 ? 1.0 : $current) * 100;
            } elseif ($name === self::HALF) {
                // "bin buçuk" = 1500, "iki buçuk" = 2,5.
                if ($previous === 'bin' || $previous === 'milyon') {
                    $total += self::SCALES[$previous] / 2;
                } elseif ($previous === 'yuz') {
                    $current += 50;
                } else {
                    $current += 0.5;
                }
            } else {
                $total += ($current === 0.0 ? 1.0 : $current) * self::SCALES[$name];
                $current = 0.0;
            }

            $previous = $name;
        }

        return $total + $current;
    }

    // Tam sayı rakamla; küsuratlı virgülle ("2,5" — matchPrice ondalık okur).
    private static function format(float $value): string
    {
        if (floor($value) === $value) {
            return (string) (int) $value;
        }

        return str_replace('.', ',', rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.'));
    }

    private static function bare(string $token): string
    {
        return preg_replace('/[^\p{L}\p{N}₺]+$/u', '', $token) ?? $token;
    }

    private static function trailingPunctuation(string $token): string
    {
        return preg_match('/[^\p{L}\p{N}₺]+$/u', $token, $m) === 1 ? $m[0] : '';
    }
}
