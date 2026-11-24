<?php

namespace Tests\Unit;

use App\Services\ChatTools;
use Tests\TestCase;

// 06 karar 2: state'teki renk, kartta o rengin stokta olan varyant değeri olarak hazır seçili gelir.
class CardPreselectionTest extends TestCase
{
    public function test_preselects_variant_value_matching_color_ignoring_case_and_turkish_letters(): void
    {
        $cards = [
            $this->card(1, [['Renk' => 'Siyah', 'Beden' => 'S'], ['Renk' => 'Beyaz', 'Beden' => 'S']]),
            $this->card(2, [['Renk' => 'Kırmızı'], ['Renk' => 'Mavi']]),
        ];

        $siyah = (new ChatTools)->preselectColor($cards, 'siyah');
        $kirmizi = (new ChatTools)->preselectColor($cards, 'kirmizi');

        $this->assertSame(['Renk' => 'Siyah'], $siyah[0]['preselected']);
        $this->assertArrayNotHasKey('preselected', $siyah[1]);
        $this->assertSame(['Renk' => 'Kırmızı'], $kirmizi[1]['preselected']);
    }

    public function test_color_with_only_out_of_stock_variants_is_not_preselected(): void
    {
        $cards = [$this->card(1, [['Renk' => 'Siyah'], ['Renk' => 'Beyaz']], outOfStock: ['Siyah'])];

        $this->assertArrayNotHasKey('preselected', (new ChatTools)->preselectColor($cards, 'Siyah')[0]);
    }

    public function test_cards_are_unchanged_without_color_or_match(): void
    {
        $cards = [
            $this->card(1, [['Renk' => 'Siyah'], ['Renk' => 'Beyaz']]),
            ['id' => 2, 'name' => 'Varyantsız', 'variants' => []],
            ['id' => 3, 'name' => 'Site ürünü'], // site kartında variants anahtarı yok
        ];

        $this->assertSame($cards, (new ChatTools)->preselectColor($cards, null));
        $this->assertSame($cards, (new ChatTools)->preselectColor($cards, 'Yeşil'));
    }

    // $variants: [['Renk' => 'Siyah', 'Beden' => 'S'], ...]; $outOfStock: stoksuz renk değerleri.
    private function card(int $id, array $variants, array $outOfStock = []): array
    {
        return [
            'id' => $id,
            'name' => "Ürün {$id}",
            'variants' => array_map(fn (array $options, int $i) => [
                'id' => "{$id}-{$i}",
                'options' => array_map(
                    fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                    array_keys($options),
                    array_values($options)
                ),
                'in_stock' => ! in_array($options['Renk'] ?? null, $outOfStock, true),
                'price' => '100.00',
            ], $variants, array_keys($variants)),
        ];
    }
}