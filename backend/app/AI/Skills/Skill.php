<?php

namespace App\AI\Skills;

// Mimari revizyon 3 (2026-11-24): resources/ai/skills/*.md dosyalarından biri. Ön bilgi (frontmatter):
//   ad          — dosya adıyla aynı (ör. urun-arama)
//   ne_zaman    — insan için açıklama: bu talimat ne zaman yüklenir
//   araclar     — modele bu skill'le açılan araçlar (ChatTools::definitions() adları)
//   her_zaman   — kanalda her çağrıda yüklenir
//   varsayilan  — tetiklenen (her_zaman olmayan) hiçbir skill yoksa yüklenir
//   kanallar    — widget (tek kanal; eski sitenin /api/chat'inin `site` kanalı ve sepet-sunucu skill'i repo ayırma
//                 aşama 2'de, 2026-12-15, kalktı). Yazılmazsa widget.
//   tetikler    — mesajdaki kelime başı (kök) ya da "=kelime" (tam kelime) ya da boşluklu ifade
//   kosullar    — kodun verdiği sinyaller (ör. gosterilen_urunler: sohbette ürün gösterildi)
//   gerektirir  — bu skill seçilirse birlikte yüklenecek skill'ler
//   sira        — talimatların sistem metnindeki sırası
final class Skill
{
    /**
     * @param  list<string>  $tools
     * @param  list<string>  $channels
     * @param  list<string>  $triggers
     * @param  list<string>  $conditions
     * @param  list<string>  $requires
     */
    public function __construct(
        public readonly string $name,
        public readonly string $when,
        public readonly array $tools,
        public readonly bool $always,
        public readonly bool $isDefault,
        public readonly array $channels,
        public readonly array $triggers,
        public readonly array $conditions,
        public readonly array $requires,
        public readonly int $order,
        public readonly string $body,
    ) {
    }
}
