<?php

namespace App\Http\Controllers;

use App\Http\Requests\WidgetEventsRequest;
use App\Profile\VisitorProfiles;
use App\Tracking\EventIngest;
use App\Widget\VisitorMemberLink;
use App\Widget\WidgetIdentity;
use Illuminate\Http\Response;

// POST /api/widget/events (sprint Bölüm 3). Mağaza + Origin doğrulaması ve hız sınırı diğer widget uçlarıyla aynı
// (routes/api.php). Cevap gövdesizdir (204): sendBeacon cevabı okumaz.
class WidgetEventController extends Controller
{
    public function store(WidgetEventsRequest $request, EventIngest $ingest, VisitorMemberLink $link, VisitorProfiles $profiles): Response
    {
        $validated = $request->validated();
        $identity = WidgetIdentity::from($request->attributes->get('widget_store'), $validated);

        // Giriş yapan ziyaretçinin önceki olayları ve sohbetleri üyeye bağlanır (profil birleşir).
        $link->link($identity);
        $ingest->ingest($identity, (int) $validated['sent_at'], $validated['events'], ($validated['member_id'] ?? null) !== null);
        // Bölüm 4: profil olay geldikçe yenilenir (zamanlayıcı da saatlik tazeler — profiles:refresh).
        $profiles->refresh($identity);

        return response()->noContent();
    }
}
