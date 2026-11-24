<?php

namespace Tests\Unit;

use App\Services\ChatTools;
use App\Services\SpokenNumbers;
use App\Services\TurkishText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// Sprint Bölüm 1: yazıyla sayılar ve "1k" fiyat olarak okunur ("bin lira altı olanlar" hatası). Yanlış pozitif
// kuralları: "bir çanta", "iki tane", "yüz kremi" fiyat değildir; sondaki çıplak "altı" ipucudur.
class SpokenNumbersTest extends TestCase
{
    /** @return array<string, array{string, ?float, ?float}> */
    public static function prices(): array
    {
        return [
            'bin' => ['bin lira altı olanlar', null, 1000.0],
            'bin beş yüz' => ['bin beş yüz lira altı', null, 1500.0],
            'iki bin üstü' => ['iki bin tl üstü', 2000.0, null],
            'beş yüz -den ucuz' => ['beş yüz liradan ucuz', null, 500.0],
            'noktalı binlik' => ['1.000 tl altı', null, 1000.0],
            '1k' => ['1k altı', null, 1000.0],
            '1,5k' => ['1,5k altı çanta', null, 1500.0],
            'bin altı = 1000 altı' => ['bin altı olanlar', null, 1000.0],
            'bin altı yüz' => ['bin altı yüz liraya kadar', null, 1600.0],
            'ekli: bine kadar' => ['bine kadar', null, 1000.0],
            'ekli: beş yüze kadar' => ['beş yüze kadar', null, 500.0],
            'bin buçuk' => ['bin buçuk lira altı', null, 1500.0],
            'iki buçuk bin' => ['iki buçuk bin tl altı', null, 2500.0],
            'on bin' => ['on bin liraya kadar', null, 10000.0],
            'rakam + kelime' => ['2 bin beş yüz tl altı', null, 2500.0],
            'aralık' => ['beş yüz ile bin lira arası', 500.0, 1000.0],
            'yaklaşık' => ['dört yüz elli lira civarı', 360.0, 540.0],
            // Var olan davranış korunur.
            'rakam + bin (eski)' => ['2,5 bine kadar ürün', null, 2500.0],
            'rakam (eski)' => ['3000 tl civarındaki ürünler', 2400.0, 3600.0],
            // Fiyat değil.
            'yüz kremi' => ['yüz kremi', null, null],
            'iki tane' => ['iki tane sepete koy', null, null],
            'bir çanta + rakamlı fiyat' => ['bir çanta istiyorum 500 tl altında', null, 500.0],
            // Ölçü biriminden önceki sayı fiyat değildir; "4k" çözünürlük (diğer oturumun teşhisi).
            'gb altında' => ['128 gb altında telefon', null, null],
            'gram altı' => ['500 gram altı kahve', null, null],
            'gb üstü + fiyat' => ['64 gb üstü telefon 10 bin altı', null, 10000.0],
            'yazıyla gb' => ['yüz yirmi sekiz gb altında', null, null],
            '4k ekran' => ['4k televizyon', null, null],
            '1k-2k arası' => ['1k-2k arası çanta', 1000.0, 2000.0],
            'altı yüz' => ['altı yüz lira altı çanta', null, 600.0],
            'binin üstünde' => ['bin liranın üstünde çanta', 1000.0, null],
            'on iki bin beş yüz' => ['on iki bin beş yüz liraya kadar', null, 12500.0],
            'ön cepli' => ['ön cepli çanta', null, null],
            'on tane' => ['on tane çorap', null, null],
        ];
    }

    #[DataProvider('prices')]
    public function test_match_price_reads_spoken_numbers(string $message, ?float $min, ?float $max): void
    {
        $price = (new ChatTools())->matchPrice($message);

        $this->assertSame($min, $price['min'], "min: {$message}");
        $this->assertSame($max, $price['max'], "max: {$message}");
    }

    public function test_to_digits_keeps_suffix_and_other_words(): void
    {
        $this->assertSame('500den ucuz canta', SpokenNumbers::toDigits(TurkishText::normalize('beş yüzden ucuz çanta')));
        $this->assertSame('bir canta', SpokenNumbers::toDigits(TurkishText::normalize('bir çanta')));
        $this->assertSame('1000 alti olanlar', SpokenNumbers::toDigits(TurkishText::normalize('bin altı olanlar')));
    }

    public function test_number_words_are_recognised_with_suffixes(): void
    {
        $this->assertTrue(SpokenNumbers::isNumberWord('bine'));
        $this->assertTrue(SpokenNumbers::isNumberWord('dorde'));
        $this->assertTrue(SpokenNumbers::isNumberWord('bucuga'));
        $this->assertFalse(SpokenNumbers::isNumberWord('canta'));
        $this->assertFalse(SpokenNumbers::isNumberWord('bina'));
    }
}
