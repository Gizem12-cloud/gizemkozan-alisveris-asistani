<?php

namespace App\Widget;

// Widget'a cevaplarla giden özellik bayrakları (2026-11-24). in_chat_order: sohbet içi son onay — havale / EFT ve
// kapıda ödemede siparişin widget'ta oluşturulması (sözleşme metinleri + işaretsiz onay kutusu + elle buton). VARSAYILAN
// KAPALI (WIDGET_IN_CHAT_ORDER=false): canlıda açmak için mentor / hukuk onayı gerekir (KARARLAR.md). Kartla ödeme
// bayraktan bağımsız olarak HER ZAMAN mağazanın ödeme sayfasında (PCI-DSS, 3D Secure).
final class WidgetFeatures
{
    /** @return array{in_chat_order: bool} */
    public static function all(): array
    {
        return ['in_chat_order' => (bool) config('services.widget.in_chat_order', false)];
    }
}
