<?php

namespace App\Profile;

use Illuminate\Support\Carbon;

// Profilin modele giden kısa bağlam metni (sprint Bölüm 4A). Okuma anında üretilir ("az önce" güncel kalsın).
// Örnek: "Bu ziyarette: Nehir Deri Omuz Çantası ürününe baktı (az önce), Aksesuar > Çanta kategorisini açtı.
// Önceki ziyaretlerde (2 ziyaret): Kadın > Üst Giyim > Tişört ve Aksesuar > Çanta kategorilerine baktı; Lina ve Nehir
// markalarını açtı; 300-900 TL aralığında ürünler inceledi. Sepete ekleyip almadığı: LN-0008 (Lina Kazak)."
// Kişisel veri yok; en çok MAX_CHARS karakter (≈150 token).
final class ProfileContextText
{
    public const MAX_CHARS = 450;

    // "Az önce": bu ziyaretteki son ürüne en çok bu kadar dakika önce bakıldıysa.
    private const JUST_NOW_MINUTES = 10;

    public static function from(?array $summary, ?Carbon $now = null): ?string
    {
        if ($summary === null) {
            return null;
        }

        $now ??= Carbon::now();
        $sentences = [];

        $visit = $summary['this_visit'] ?? null;
        $lastEvent = isset($summary['last_event_at']) ? Carbon::parse($summary['last_event_at']) : null;
        // Özet eskidiyse (ziyaret bitti) "bu ziyaret" yok sayılır.
        $visitIsCurrent = $visit !== null && $lastEvent !== null && $lastEvent->diffInMinutes($now, true) < 30;

        if ($visitIsCurrent) {
            $parts = [];
            foreach (array_slice($visit['products'] ?? [], 0, 2) as $i => $product) {
                $justNow = $i === 0 && isset($product['at']) && Carbon::parse($product['at'])->diffInMinutes($now, true) <= self::JUST_NOW_MINUTES;
                $parts[] = "{$product['name']} ürününe baktı".($justNow ? ' (az önce)' : '');
            }
            $categories = array_column(array_slice($visit['categories'] ?? [], 0, 2), 'path');
            if ($categories !== []) {
                $parts[] = self::join($categories).' kategorisini açtı';
            }
            foreach (array_slice($visit['searches'] ?? [], 0, 2) as $query) {
                $parts[] = '"'.mb_substr($query, 0, 30).'" aradı';
            }
            $added = array_column(array_slice($visit['added'] ?? [], 0, 2), 'name');
            if ($added !== []) {
                $parts[] = self::join($added).' ürününü sepete ekledi';
            }
            if ($parts !== []) {
                $sentences[] = 'Bu ziyarette: '.implode(', ', $parts).'.';
            }
        }

        $previous = $visitIsCurrent ? ($summary['previous'] ?? null) : ($summary['overall'] ?? null);
        if ($previous !== null) {
            $parts = [];
            $categories = array_column(array_slice($previous['categories'] ?? [], 0, 2), 'path');
            if ($categories !== []) {
                $parts[] = self::join($categories).' kategorilerine baktı';
            }
            $brands = array_slice($previous['brands'] ?? [], 0, 2);
            if ($brands !== []) {
                $parts[] = self::join($brands).' markalarını açtı';
            }
            if (isset($previous['price_range']['min'], $previous['price_range']['max'])) {
                // Alt ve üst sınır aynıysa aralık değil tek fiyat ("800-800" yazılmaz — 2026-11-23).
                $parts[] = $previous['price_range']['min'] < $previous['price_range']['max']
                    ? "{$previous['price_range']['min']}-{$previous['price_range']['max']} TL aralığında ürünler inceledi"
                    : "yaklaşık {$previous['price_range']['max']} TL'lik ürünler inceledi";
            }
            if ($parts !== []) {
                $visits = $visitIsCurrent ? ($previous['visits'] ?? null) : ($summary['visits'] ?? null);
                $label = $visits ? "Önceki ziyaretlerde ({$visits} ziyaret, son ".ProfileBuilder::WINDOW_DAYS.' gün)' : 'Önceki ziyaretlerde';
                $sentences[] = $label.': '.implode('; ', $parts).'.';
            }
        }

        $abandoned = array_slice($summary['abandoned'] ?? [], 0, 2);
        if ($abandoned !== []) {
            $sentences[] = 'Sepete ekleyip almadığı: '.implode(', ', array_map(
                fn (array $p) => ($p['external_id'] ?? '') !== '' ? "{$p['external_id']} ({$p['name']})" : $p['name'],
                $abandoned
            )).'.';
        }

        if ($sentences === []) {
            return null;
        }

        $text = implode(' ', $sentences);

        return mb_strlen($text) <= self::MAX_CHARS ? $text : rtrim(mb_substr($text, 0, self::MAX_CHARS - 1)).'…';
    }

    private static function join(array $items): string
    {
        return count($items) <= 1 ? (string) ($items[0] ?? '') : implode(', ', array_slice($items, 0, -1)).' ve '.end($items);
    }
}
