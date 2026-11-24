<?php

namespace App\Knowledge;

// Mimari revizyon 5: sayfa metnini satır (paragraf / başlık) sınırlarından parçalara böler. Başlık satırı (kısa, nokta ile
// bitmeyen) bir sonraki paragrafa yapışır — "İade süresi" başlığı tek başına parça olmasın. Çok uzun paragraf cümle
// sınırından bölünür.
final class Chunker
{
    public const MAX_CHARS = 700;

    /** @return list<string> */
    public static function split(string $text, int $max = self::MAX_CHARS): array
    {
        $units = [];
        $pendingHeading = '';

        foreach (preg_split('/\n+/u', trim($text)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (mb_strlen($line) <= 60 && ! preg_match('/[.!:]$/u', $line)) {
                $pendingHeading = trim($pendingHeading.' '.$line);

                continue;
            }
            foreach (self::sentences(trim($pendingHeading.($pendingHeading !== '' ? "\n" : '').$line), $max) as $piece) {
                $units[] = $piece;
            }
            $pendingHeading = '';
        }
        if ($pendingHeading !== '') {
            $units[] = $pendingHeading;
        }

        $chunks = [];
        $current = '';
        foreach ($units as $unit) {
            if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($unit) > $max) {
                $chunks[] = $current;
                $current = '';
            }
            $current = $current === '' ? $unit : $current."\n".$unit;
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /** @return list<string> */
    private static function sentences(string $paragraph, int $max): array
    {
        if (mb_strlen($paragraph) <= $max) {
            return [$paragraph];
        }

        $pieces = [];
        $current = '';
        foreach (preg_split('/(?<=[.!?])\s+/u', $paragraph) ?: [] as $sentence) {
            if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > $max) {
                $pieces[] = $current;
                $current = '';
            }
            $current = $current === '' ? $sentence : $current.' '.$sentence;
        }
        if ($current !== '') {
            $pieces[] = $current;
        }

        return $pieces;
    }
}
