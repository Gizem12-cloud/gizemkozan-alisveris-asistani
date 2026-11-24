<?php

namespace Tests\Unit;

use App\Search\ProductNameQuery;
use Tests\TestCase;

// 06 Tur 7 (B): müşteri ürünü adıyla ya da adının bir parçasıyla anar ("ürün 7 yi", "keten gömleği",
// "iPhone 13'ü"). ProductNameQuery mesajdan ad parçalarını çıkarır ve bir ürün adına uyup uymadığını söyler.
// Arama katmanından bağımsız (Postgres bugün, Typesense geçişinde aynı parçalar kullanılır).
class ProductNameQueryTest extends TestCase
{
    public function test_name_tokens_drop_intent_filler_and_detached_suffixes(): void
    {
        $this->assertSame(['urun', '7'], ProductNameQuery::fromMessage('ürün 7 yi almak istiyorum')->tokens());
        $this->assertSame(['keten', 'gomlegi'], ProductNameQuery::fromMessage('keten gömleği sepete ekle')->tokens());
        $this->assertSame([], ProductNameQuery::fromMessage('bunu sepete ekle')->tokens());
        $this->assertSame([], ProductNameQuery::fromMessage('iki tane bunu alayım')->tokens());
        // Tek harfli seçenek değerleri (beden "M") ad parçası değildir; soru ve bağlaç kelimeleri atılır.
        $this->assertSame([], ProductNameQuery::fromMessage('bunu almak istiyorum ama M var mı?')->tokens());
        $this->assertTrue(ProductNameQuery::fromMessage('sepete ekle')->isEmpty());
    }

    public function test_numbers_are_kept_and_suffix_after_apostrophe_or_digits_is_dropped(): void
    {
        $this->assertSame(['iphone', '13'], ProductNameQuery::fromMessage("iPhone 13'ü alayım")->tokens());
        $this->assertSame(['iphone', '13'], ProductNameQuery::fromMessage('iphone 13ü alayım')->tokens());
    }

    public function test_name_matches_word_starts_with_turkish_suffixes_and_whole_numbers(): void
    {
        $urun7 = ProductNameQuery::fromMessage('ürün 7 yi almak istiyorum');
        $this->assertTrue($urun7->matches('Örnek Ürün 7 - Bayi & Tanıtım Ürünü'));
        $this->assertFalse($urun7->matches('Örnek Ürün 17'));
        $this->assertFalse($urun7->matches('Örnek Ürün 1'));

        $keten = ProductNameQuery::fromMessage('keten gömleği sepete ekle');
        $this->assertTrue($keten->matches('Keten Gömlek'));
        $this->assertFalse($keten->matches('Kaban Mont'));

        $this->assertTrue(ProductNameQuery::fromMessage("iPhone 13'ü alayım")->matches('Apple iPhone 13 128 GB'));
    }
    
    public function test_quantity_numbers_and_case_suffixes_are_not_name_parts(): void
    {
        // Elle kontrol 3 (Gizem, 2026-10-20): "2 tane" adet, "den" hâl eki — ikisi de ürün adı değil.
        $this->assertSame(['urun', '1'], ProductNameQuery::fromMessage('ürün 1 den 2 tane almak istiyorum')->tokens());
        $this->assertSame(['urun', '1'], ProductNameQuery::fromMessage("ürün 1'den 3 tane alayım")->tokens());
        $this->assertSame(['urun', '1'], ProductNameQuery::fromMessage('ürün 1 dan iki tane alayım')->tokens());
        $this->assertSame(['urun', '3'], ProductNameQuery::fromMessage('ürün 3 te var mı')->tokens());
        $this->assertSame(['urun', '4'], ProductNameQuery::fromMessage('ürün 4 e ekle')->tokens());
        // Tavsiye kelimeleri de ad parçası değil (elle kontrol 14).
        $this->assertSame(['urun', '1'], ProductNameQuery::fromMessage('sence ürün 1 i alayım mı')->tokens());
    }

    public function test_tokens_side_by_side_pick_the_closest_name(): void
    {
        $query = ProductNameQuery::fromMessage('ürün 1 i almak istiyorum');

        $this->assertTrue($query->matches('Örnek Ürün 10 - Paket 1'));        // parçalar adda var…
        $this->assertFalse($query->matchesInOrder('Örnek Ürün 10 - Paket 1')); // …ama yan yana değil
        $this->assertTrue($query->matchesInOrder('Örnek Ürün 1'));
        // "1", "10" ya da "11"i tutmaz.
        $this->assertFalse($query->matches('Örnek Ürün 10 - Ürün Paketi'));
        $this->assertFalse($query->matches('Örnek Ürün 11 - Karışık'));
    }
}