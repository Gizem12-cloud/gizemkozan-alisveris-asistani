<?php

namespace App\Services;

// Sohbetten sepete ekleme niyetinin kelimeleri (06 Tur 7, karar F). Normalize hâlleri (TurkishText::normalize):
// ı→i, ğ→g, ü→u, ş→s, ö→o, ç→c. Kapalı listeler: "al" ile başlayan her kelime değil ("alt", "alışveriş",
// "almanya" niyet değil). ChatTools::addToCartIntent() ve ProductNameQuery (ad parçası sayılmasın diye) kullanır.
final class AddToCartWords
{
    // "al" ailesi: tek başına zayıf niyet ("mont almak istiyorum" bir aramadır), göstericiyle güçlü ("bunu alayım").
    public const BUY_FORMS = [
        'al', 'alayim', 'alalim', 'alirim', 'aliriz', 'alacagim', 'alicam', 'alcam', 'alacam', 'alicagim',
        'almak', 'almaya', 'almayi', 'aliyorum', 'aliyoruz', 'alsam', 'alsak', 'alabilir', 'alabilirmiyim',
        'alabilirim', 'alsana', 'alin', 'aliver',
    ];

    // "sepet" ile birlikte güçlü niyet: ekle* (önek), at, koy (koyu = renk, bu yüzden kapalı liste).
    public const PUT_FORMS = [
        'at', 'atar', 'atsana', 'atabilir', 'atabilirmisin', 'atin', 'ativer',
        'koy', 'koyar', 'koysana', 'koyabilir', 'koyabilirmisin', 'koyun', 'koymak', 'koyalim', 'koyuver',
    ];

    // Gösterici: "al" ailesini güçlü niyete çevirir.
    public const POINTERS = ['bu', 'su', 'bunu', 'sunu', 'onu', 'bundan', 'sundan', 'ondan', 'bunlardan', 'sunlardan'];

    // Olumsuz istek: niyet değil (model ya da bugünkü akış).
    public const NEGATIONS = [
        'istemiyorum', 'istemem', 'istemiyoruz', 'almayacagim', 'almayacam', 'almiyorum', 'almam', 'almayalim',
        'almayayim', 'vazgectim', 'vazgec', 'ekleme', 'eklemeyin', 'eklemesin', 'atma', 'atmayin', 'koyma', 'koymayin',
    ];

    // Tavsiye sorusu (Gizem, 2026-10-20): "bunu alayım mı", "alsam mı", "sence", "ekleyeyim mi" — müşteri fikir
    // soruyor, istemiyor: sepete ekleme isteği sayılmaz (doğrudan ekleme yapılmaz; akış/model cevaplar).
    // "bunu alabilir miyim" ve "sepete koyar mısın" istektir: bu listelerde değiller.
    public const ADVICE_WORDS = [
        'sence', 'acaba', 'tavsiye', 'tavsiyen', 'tavsiyeniz', 'onerir', 'onerirsin', 'onerirmisin', 'onerin',
        'onerisi', 'mantikli', 'deger', 'dersin',
    ];

    // Birinci şahıs alma/ekleme biçimleri: ardından soru eki gelirse tavsiye sorusu ("alayım mı", "eklesem mi").
    public const FIRST_PERSON_FORMS = [
        'alayim', 'alalim', 'alsam', 'alsak', 'alirim', 'aliriz', 'alir', 'alacagim', 'alicam', 'alcam', 'alacam',
        'alicagim', 'almali', 'almaliyim', 'ekleyeyim', 'ekleyelim', 'eklesem', 'eklesek', 'eklerim', 'atayim',
        'atsam', 'koyayim', 'koysam',
    ];

    public const QUESTION_PARTICLES = ['mi', 'mu', 'miyim', 'muyum', 'miyiz', 'muyuz', 'midir', 'mudur'];

    // Adet sözleri (sadece ardından "tane"/"adet" gelirse adet sayılır).
    public const NUMBER_WORDS = [
        'bir' => 1, 'iki' => 2, 'uc' => 3, 'dort' => 4, 'bes' => 5,
        'alti' => 6, 'yedi' => 7, 'sekiz' => 8, 'dokuz' => 9, 'on' => 10,
    ];

    public const QUANTITY_UNITS = ['tane', 'adet'];

    // "favorilere ekle", "beğendiklerime ekle", "alışveriş listeme ekle": sepete ekleme değil (önek).
    public const NOT_CART_TARGETS = ['favori', 'begendik', 'listem', 'listeye'];
}
