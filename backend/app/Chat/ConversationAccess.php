<?php

namespace App\Chat;

use App\Models\ChatConversation;
use App\Widget\WidgetIdentity;
use Illuminate\Database\Eloquent\Builder;

// Widget sohbetine kim erişebilir (sprint Bölüm 2)? Mağaza aynı olmalı ve:
//   - üye kimliği varsa: o üyenin sohbetleri (hangi cihazda başlamış olursa olsun), artı bu ziyaretçinin henüz
//     üyeye bağlanmamış sohbetleri (VisitorMemberLink aynı istekte onları zaten bu üyeye bağlar);
//   - üye kimliği yoksa: sadece bu ziyaretçinin üyeye BAĞLANMAMIŞ sohbetleri. Ortak bilgisayarda üye çıkış yapınca
//     onun sohbetleri sonraki ziyaretçiye görünmez.
// Başkasının sohbeti hep "yok" (404) — varlığı sızmaz.
final class ConversationAccess
{
    public static function visible(WidgetIdentity $identity): Builder
    {
        return ChatConversation::query()
            ->where('store_id', $identity->store->id)
            ->where(function (Builder $query) use ($identity) {
                $query->where(fn (Builder $q) => $q->whereNull('member_id')->where('visitor_id', $identity->visitorId));

                if ($identity->memberId !== null) {
                    $query->orWhere('member_id', $identity->memberId);
                }
            });
    }

    public static function find(WidgetIdentity $identity, int $conversationId): ?ChatConversation
    {
        return self::visible($identity)->whereKey($conversationId)->first();
    }

    public static function start(WidgetIdentity $identity): ChatConversation
    {
        return ChatConversation::create([
            'store_id' => $identity->store->id,
            'visitor_id' => $identity->visitorId,
            'member_id' => $identity->memberId,
        ]);
    }
}
