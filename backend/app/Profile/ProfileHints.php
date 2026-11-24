<?php

namespace App\Profile;

use App\Services\WidgetTurn;

// Bot filtre önerilerinde profil (sprint Bölüm 4): ürün gösterildiğinde ve müşteri bütçe söylemediyse, profildeki fiyat
// aralığı ÖNERİ olarak cevaba eklenir. Sessizce süzgeç olarak uygulanmaz (STATE.md → "sessizce eski context" riski):
// müşteri görür, isterse "300-900 TL arası" yazar. Profil yoksa ya da /api/chat ise boş metin.
//
// Az veriyle ya da tek bir sayıyla ipucu yok (Gizem, 2026-11-23): aralık en az MIN_PRODUCTS farklı ürünün fiyatına
// dayanmalı ve alt sınır üst sınırdan küçük olmalı ("Genelde 800-800 TL arası" gibi anlamsız bir aralık gösterilmez).
final class ProfileHints
{
    public const MIN_PRODUCTS = 3;

    public static function budget(?WidgetTurn $widget, array $state, array $products): string
    {
        if ($widget?->identity === null || $products === [] || ($state['min_price'] ?? null) !== null || ($state['max_price'] ?? null) !== null) {
            return '';
        }

        $overall = app(VisitorProfiles::class)->summary($widget->identity)['overall'] ?? null;
        $range = self::meaningfulRange($overall);

        if ($range === null) {
            return '';
        }

        return " Genelde {$range['min']}-{$range['max']} TL arası ürünlere bakıyorsun; istersen \"{$range['min']}-{$range['max']} TL arası\" yazarak bütçene göre süzebilirim.";
    }

    // Profil özetinin (overall / previous) fiyat aralığı ipucuna uygunsa; değilse null.
    public static function meaningfulRange(?array $aggregate): ?array
    {
        $range = $aggregate['price_range'] ?? null;
        $count = (int) ($aggregate['price_products'] ?? 0);

        if (! isset($range['min'], $range['max']) || $count < self::MIN_PRODUCTS) {
            return null;
        }

        $min = (int) $range['min'];
        $max = (int) $range['max'];

        return $min >= 0 && $max > 0 && $min < $max ? ['min' => $min, 'max' => $max] : null;
    }
}
