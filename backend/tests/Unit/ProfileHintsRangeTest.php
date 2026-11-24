<?php

namespace Tests\Unit;

use App\Profile\ProfileHints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Bütçe ipucunun aralık kuralı (Gizem, 2026-11-23): en az 3 farklı ürünün fiyatı ve alt sınır < üst sınır.
class ProfileHintsRangeTest extends TestCase
{
    public static function ranges(): array
    {
        return [
            'anlamlı aralık, 3 ürün' => [['price_range' => ['min' => 650, 'max' => 1300], 'price_products' => 3], ['min' => 650, 'max' => 1300]],
            'tek sayı (800-800)' => [['price_range' => ['min' => 800, 'max' => 800], 'price_products' => 5], null],
            'az veri (2 ürün)' => [['price_range' => ['min' => 900, 'max' => 1300], 'price_products' => 2], null],
            'ürün sayısı yok (eski profil kaydı)' => [['price_range' => ['min' => 900, 'max' => 1300]], null],
            'aralık yok' => [['price_range' => null, 'price_products' => 4], null],
            'ters aralık' => [['price_range' => ['min' => 1300, 'max' => 900], 'price_products' => 4], null],
            'profil yok' => [null, null],
        ];
    }

    #[DataProvider('ranges')]
    public function test_meaningful_range(?array $aggregate, ?array $expected): void
    {
        $this->assertSame($expected, ProfileHints::meaningfulRange($aggregate));
    }
}
