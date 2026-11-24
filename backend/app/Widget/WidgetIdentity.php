<?php

namespace App\Widget;

use App\Models\Store;

// Widget isteğinin kimliği (sprint Bölüm 2-4): mağaza (ResolveWidgetStore), ziyaretçi (tarayıcıdaki rastgele kimlik)
// ve varsa mağazanın üye kimliği (MEMBER_INFO.ID). Üye kimliği DOĞRULANMAMIŞTIR: tarayıcıdan gelir, isteyen
// uydurabilir. Bu yüzden services.widget.trust_member_id VARSAYILAN KAPALI: gelen member_id yok sayılır, memberId null
// olur; sohbet erişimi, olay ve profil yazımı sadece ziyaretçi kimliğiyle (KARARLAR.md → "Üye kimliği güvenilmez").
// Bayrak ancak T-Soft'tan sunucunun doğrulayabileceği bir imza gelince açılmalı.
final class WidgetIdentity
{
    public function __construct(
        public readonly Store $store,
        public readonly string $visitorId,
        public readonly ?string $memberId = null,
    ) {
    }

    // $validated: WidgetChatRequest / WidgetHistoryRequest / WidgetEventsRequest'in doğruladığı alanlar.
    public static function from(Store $store, array $validated): self
    {
        $member = config('services.widget.trust_member_id', false) === true ? ($validated['member_id'] ?? null) : null;

        return new self($store, (string) $validated['visitor_id'], is_string($member) && $member !== '' ? $member : null);
    }

    // Profilin anahtarı: üye varsa üye (cihazlar arası), yoksa ziyaretçi.
    public function profileKey(): string
    {
        return $this->memberId !== null ? 'member:'.$this->memberId : 'visitor:'.strtolower($this->visitorId);
    }

    // Üye kimliği kuralı (bütün widget istekleri aynı): harf, rakam, - ve _; en fazla 64.
    public const MEMBER_ID_RULE = 'nullable|string|max:64|regex:/^[A-Za-z0-9_-]+$/';
}
