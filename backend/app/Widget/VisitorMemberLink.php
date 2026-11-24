<?php

namespace App\Widget;

use App\Models\ChatConversation;
use App\Models\WidgetEvent;

// Ziyaretçi → üye bağlama (sprint Bölüm 2-4): ziyaretçi giriş yapmış olarak gelince, o ziyaretçi kimliğiyle
// toplanmış ve henüz bir üyeye bağlanmamış sohbetler ve olaylar bu üyeye bağlanır; profil üye anahtarında birleşir.
// Her widget isteğinde çalışır (ucuz: indeksli UPDATE; bağlanacak satır yoksa hiçbir şey yazmaz).
// Zaten başka bir üyeye bağlanmış satırlara dokunulmaz (ortak bilgisayar: ikinci üye ilkinin geçmişini almaz).
// Bilinen sınır: aynı tarayıcıda girişsiz başka biri sohbet ettiyse, sonra giriş yapan üye o sohbetleri de alır.
final class VisitorMemberLink
{
    // Bağlanan sohbet sayısı.
    public function link(WidgetIdentity $identity): int
    {
        if ($identity->memberId === null) {
            return 0;
        }

        // Olaylar (Bölüm 3): profil üye anahtarında birleşir.
        WidgetEvent::query()
            ->where('store_id', $identity->store->id)
            ->where('visitor_id', $identity->visitorId)
            ->whereNull('member_id')
            ->update(['member_id' => $identity->memberId]);

        // toBase(): updated_at değişmesin (bağlama "yeni mesaj" değil).
        return ChatConversation::query()
            ->where('store_id', $identity->store->id)
            ->where('visitor_id', $identity->visitorId)
            ->whereNull('member_id')
            ->toBase()
            ->update(['member_id' => $identity->memberId]);
    }
}
