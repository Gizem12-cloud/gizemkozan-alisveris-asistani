<?php

namespace Tests\Unit;

use App\Services\ChatTools;
use Tests\TestCase;

// 06 Tur 7: sohbetten sepete ekleme niyetini kod tanır (model devreye girmez). Sonuç: null (niyet yok) ya da
// ['explicit' => bool, 'quantity' => ?int]. explicit: "sepet" + ekle/at/koy, "sipariş ver" ya da gösterici
// ("bunu", "şunu"…) + "al" ailesi; tek başına "almak istiyorum" zayıf niyettir (mesajda ürün araması varsa
// arama sürer — karar controller'da).
class AddToCartIntentTest extends TestCase
{
    public function test_cart_verbs_and_order_phrase_are_explicit_intent(): void
    {
        $tools = new ChatTools();

        foreach (['sepete ekle', 'bunu sepetime at', 'sepete koyar mısın', 'sepete eklemek istiyorum', 'sipariş vermek istiyorum'] as $message) {
            $this->assertSame(true, $tools->addToCartIntent($message)['explicit'] ?? null, $message);
        }
    }

    public function test_al_family_with_pointer_word_is_explicit_intent(): void
    {
        $tools = new ChatTools();

        foreach (['bunu alayım', 'bunu almak istiyorum', 'şunu alırım', 'bunu alabilir miyim', 'bunu almak istiyorum ama M var mı?'] as $message) {
            $this->assertSame(true, $tools->addToCartIntent($message)['explicit'] ?? null, $message);
        }
    }

    public function test_al_family_alone_is_weak_intent(): void
    {
        $tools = new ChatTools();

        foreach (['almak istiyorum', 'mont almak istiyorum', 'alacağım'] as $message) {
            $this->assertSame(false, $tools->addToCartIntent($message)['explicit'] ?? null, $message);
        }
    }

    public function test_words_that_only_look_like_buying_are_not_intent(): void
    {
        $tools = new ChatTools();

        foreach (['alt giyim', 'alışveriş yapıyorum', 'almanya kargosu var mı', 'kadın mont', 'sepetimde ne var', 'sepetten çıkar', 'salı günü kargo'] as $message) {
            $this->assertNull($tools->addToCartIntent($message), $message);
        }
    }

    public function test_negated_wish_is_not_intent(): void
    {
        $tools = new ChatTools();

        foreach (['bunu almak istemiyorum', 'almayacağım', 'vazgeçtim almıyorum', 'bunu sepete atma'] as $message) {
            $this->assertNull($tools->addToCartIntent($message), $message);
        }
    }

    public function test_quantity_comes_from_number_words_and_digits_before_tane_or_adet(): void
    {
        $tools = new ChatTools();

        $this->assertSame(1, $tools->addToCartIntent('bir tane sepete ekle')['quantity']);
        $this->assertSame(2, $tools->addToCartIntent('iki tane sepete ekle')['quantity']);
        $this->assertSame(3, $tools->addToCartIntent('3 adet alayım')['quantity']);
        $this->assertSame(10, $tools->addToCartIntent('on tane bunu alayım')['quantity']);
        // Sınır dışı adet olduğu gibi döner; reddini controller yapar (1-10).
        $this->assertSame(15, $tools->addToCartIntent('15 tane sepete ekle')['quantity']);
        // "tane/adet" yoksa sayı adet değildir (beden, numara, fiyat).
        $this->assertNull($tools->addToCartIntent('42 numara bunu alayım')['quantity']);
        $this->assertNull($tools->addToCartIntent('sepete ekle')['quantity']);
    }
    
    public function test_advice_questions_are_not_intent_but_requests_are(): void
    {
        $tools = new ChatTools();

        // Tavsiye sorusu (Gizem, 2026-10-20): müşteri fikir soruyor, istemiyor; doğrudan ekleme yapılmaz.
        foreach (['bunu alayım mı', 'mavera montu alsam mı', 'alır mıyım sence', 'sence bunu alayım', 'bunu alsam mı acaba', 'sepete ekleyeyim mi'] as $message) {
            $this->assertNull($tools->addToCartIntent($message), $message);
        }

        // İstek olarak kalır: izin isteme, bota rica, ürün hakkında soru.
        foreach (['bunu alabilir miyim', 'sepete koyar mısın', 'bunu almak istiyorum ama M var mı?'] as $message) {
            $this->assertSame(true, $tools->addToCartIntent($message)['explicit'] ?? null, $message);
        }
    }
}