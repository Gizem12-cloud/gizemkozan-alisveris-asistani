<?php

namespace App\Profile;

use App\Models\VisitorProfile;
use App\Widget\WidgetIdentity;
use Illuminate\Support\Carbon;

// Profil kaydı (sprint Bölüm 4): olay paketi geldikçe (WidgetEventController) ve zamanlayıcıyla (profiles:refresh)
// yenilenir; sohbet (ModelContext, bütçe ipucu) ve öneri servisi buradan okur.
final class VisitorProfiles
{
    public function __construct(private readonly ProfileBuilder $builder)
    {
    }

    public function refresh(WidgetIdentity $identity): ?VisitorProfile
    {
        $profile = $this->refreshKey($identity->store->id, $identity->memberId, $identity->memberId === null ? $identity->visitorId : null);

        // Ziyaretçi giriş yaptıysa olayları üyeye bağlandı (VisitorMemberLink): ziyaretçi profili üyeninkine katıldı.
        if ($identity->memberId !== null) {
            VisitorProfile::where('store_id', $identity->store->id)
                ->where('profile_key', 'visitor:'.strtolower($identity->visitorId))
                ->delete();
        }

        return $profile;
    }

    // Olay yoksa profil silinir (null döner).
    public function refreshKey(int $storeId, ?string $memberId, ?string $visitorId): ?VisitorProfile
    {
        $key = $memberId !== null ? 'member:'.$memberId : 'visitor:'.strtolower((string) $visitorId);
        $summary = $this->builder->summary($storeId, $memberId, $visitorId);

        if ($summary === null) {
            VisitorProfile::where('store_id', $storeId)->where('profile_key', $key)->delete();

            return null;
        }

        return VisitorProfile::updateOrCreate(
            ['store_id' => $storeId, 'profile_key' => $key],
            [
                'member_id' => $memberId,
                'visitor_id' => $memberId === null ? $visitorId : null,
                'summary' => $summary,
                'context_text' => ProfileContextText::from($summary),
                'events_count' => $summary['events_count'],
                'last_event_at' => Carbon::parse($summary['last_event_at']),
            ],
        );
    }

    public function summary(WidgetIdentity $identity): ?array
    {
        return VisitorProfile::where('store_id', $identity->store->id)
            ->where('profile_key', $identity->profileKey())
            ->value('summary');
    }

    // Modele giden kısa bağlam metni (ModelContext); profil yoksa null.
    public function contextText(WidgetIdentity $identity): ?string
    {
        $summary = $this->summary($identity);

        return is_array($summary) ? ProfileContextText::from($summary) : null;
    }
}
