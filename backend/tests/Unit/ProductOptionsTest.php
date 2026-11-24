<?php

namespace Tests\Unit;

use App\Chat\ProductOptions;
use App\Chat\ProductTalk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Mesajda söylenen seçenek değerleri (2026-11-23 gece): beden takma adları, ekli renkler, kartta olmayan değerler.
class ProductOptionsTest extends TestCase
{
    // Rota Erkek Kumaş Klasik Pantolon gibi: Renk (Siyah, Gri, Lacivert) × Beden (S, M, L, XL); Siyah S stokta yok.
    private function card(): array
    {
        $variants = [];
        foreach (['Siyah', 'Gri', 'Lacivert'] as $color) {
            foreach (['S', 'M', 'L', 'XL'] as $size) {
                $variants[] = [
                    'id' => "{$color}-{$size}",
                    'options' => [['name' => 'Renk', 'value' => $color], ['name' => 'Beden', 'value' => $size]],
                    'in_stock' => ! ($color === 'Siyah' && $size === 'S'),
                    'price' => 1099.9,
                ];
            }
        }

        return ['id' => 1, 'name' => 'Rota Erkek Kumaş Klasik Pantolon', 'stock' => 1, 'variants' => $variants];
    }

    public static function spoken(): array
    {
        return [
            'small' => ['siyah renk small beden ekle', ['Renk' => 'Siyah', 'Beden' => 'S']],
            'medium' => ['medium bedenini sepete ekle', ['Beden' => 'M']],
            'orta' => ['orta beden gri', ['Renk' => 'Gri', 'Beden' => 'M']],
            'large' => ['large olsun', ['Beden' => 'L']],
            'extra large' => ['extra large lacivert', ['Renk' => 'Lacivert', 'Beden' => 'XL']],
            'xl' => ['XL kaldı mı', ['Beden' => 'XL']],
            'tek harf' => ['m beden var mı', ['Beden' => 'M']],
            'ekli renk' => ['siyahını ekle', ['Renk' => 'Siyah']],
            'iyelik eki' => ['grisi var mı', ['Renk' => 'Gri']],
            'büyük harf' => ['LACİVERT L', ['Renk' => 'Lacivert', 'Beden' => 'L']],
            'hiçbiri' => ['sepete ekle', []],
        ];
    }

    #[DataProvider('spoken')]
    public function test_named_values_from_message(string $message, array $expected): void
    {
        $this->assertSame($expected, ProductOptions::mentions($this->card(), $message)['named']);
    }

    public function test_values_missing_from_the_card_are_recognised_by_kind(): void
    {
        $this->assertSame(['Renk' => 'Pembe'], ProductOptions::mentions($this->card(), 'pembe rengi yok mu')['absent']);
        $this->assertSame(['Beden' => 'XXL'], ProductOptions::mentions($this->card(), 'XXL var mı')['absent']);
        $this->assertSame(['Renk'], ProductOptions::mentions($this->card(), 'başka rengi var mı')['asked']);
        // "1000 TL altında" altın rengi sanılmaz (sözlükte altın yok).
        $this->assertSame([], ProductOptions::mentions($this->card(), '1000 TL altında var mı')['absent']);
    }

    public function test_in_stock_values_respect_other_choices(): void
    {
        $card = $this->card();
        $this->assertSame(['M', 'L', 'XL'], ProductOptions::values($card, 'Beden', true, ['Renk' => 'Siyah']));
        $this->assertSame(['S', 'M', 'L', 'XL'], ProductOptions::values($card, 'Beden'));
        $this->assertSame([], ProductOptions::inStockMatching($card, ['Renk' => 'Siyah', 'Beden' => 'S']));
        $this->assertCount(1, ProductOptions::inStockMatching($card, ['Renk' => 'Siyah', 'Beden' => 'M']));
    }

    public function test_plural_follows_vowel_harmony(): void
    {
        $this->assertSame('renkler', ProductOptions::plural('Renk'));
        $this->assertSame('bedenler', ProductOptions::plural('Beden'));
        $this->assertSame('numaralar', ProductOptions::plural('Numara'));
        $this->assertSame('hafızalar', ProductOptions::plural('Hafıza'));
    }

    public static function questions(): array
    {
        return [
            ['pembe rengi yok mu', true],
            ['M bedeni var mı', true],
            ['XL kaldı mı', true],
            ['siyahı var mı', true],
            ['hangi bedenler var', true],
            ['kargo ne zaman gelir', false],
            ['indirim var mı', false],
            ['siyah renk small beden ekle', false],
            ['sepetimde ne var', false],
        ];
    }

    #[DataProvider('questions')]
    public function test_availability_question_pattern(string $message, bool $expected): void
    {
        $this->assertSame($expected, ProductTalk::isAvailabilityQuestion($message));
    }

    public function test_ordinals_pick_from_the_shown_list(): void
    {
        $cards = [
            ['id' => 1, 'name' => 'A', 'price' => 900],
            ['id' => 2, 'name' => 'B', 'price' => 500],
            ['id' => 3, 'name' => 'C', 'price' => 1200],
        ];
        $this->assertSame(2, ProductTalk::ordinal($cards, 'ikincisini sepete ekle')['id']);
        $this->assertSame(1, ProductTalk::ordinal($cards, 'ilkinin siyahı var mı')['id']);
        $this->assertSame(3, ProductTalk::ordinal($cards, 'sonuncusu')['id']);
        $this->assertSame(2, ProductTalk::ordinal($cards, 'en ucuzunu ekle')['id']);
        $this->assertSame(3, ProductTalk::ordinal($cards, 'en pahalısı')['id']);
        $this->assertNull(ProductTalk::ordinal($cards, 'sepete ekle'));
    }
}
