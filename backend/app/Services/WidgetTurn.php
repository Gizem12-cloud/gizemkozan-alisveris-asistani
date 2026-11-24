<?php

namespace App\Services;

use App\Models\Store;
use App\Widget\WidgetIdentity;

// Widget ucundan gelen tek bir mesaj turu: mağaza, sayfa bağlamı ve cevaba eklenecek tarayıcı aksiyonları.
// /api/chat yolunda hiç oluşturulmaz (handleMessage'a null geçer).
class WidgetTurn
{
    public array $actions = [];

    // "bunu sepete ekle ve ödemeye geç" (Tur B): sepete doğrudan ekleme çıkarsa ardından sipariş kartı.
    public bool $checkoutAfterCart = false;

    public function __construct(
        public readonly Store $store,
        // Tarayıcıdan gelen sayfa bağlamı (page_type, product, cart, logged_in); DB'ye yazılmaz.
        public readonly array $context = [],
        // Sprint Bölüm 2: ziyaretçi + (varsa) üye kimliği; modele giden ziyaretçi bağlamı bununla bulunur.
        public readonly ?WidgetIdentity $identity = null,
    ) {
    }
}
