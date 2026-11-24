<?php

namespace App\Http\Controllers;

use App\Http\Requests\WidgetRecommendationsRequest;
use App\Profile\Recommendations;
use App\Widget\VisitorMemberLink;
use App\Widget\WidgetFeatures;
use App\Widget\WidgetIdentity;
use Illuminate\Http\JsonResponse;

// POST /api/widget/recommendations (sprint Bölüm 4): ziyaretçi/üye profiline göre ürün önerisi (varsayılan 3); profil
// yoksa popüler ürünler. Karşılama mesajı (diğer oturum) kullanır. Cevap:
//   {"source": "profile"|"popular", "products": [ürün kartı…], "reasons": {"68": "Sepetine eklemiştin"}, "platform": "tsoft"}
class WidgetRecommendationController extends Controller
{
    public function __invoke(WidgetRecommendationsRequest $request, Recommendations $recommendations, VisitorMemberLink $link): JsonResponse
    {
        $validated = $request->validated();
        $store = $request->attributes->get('widget_store');
        $identity = WidgetIdentity::from($store, $validated);
        $link->link($identity);

        $result = $recommendations->forIdentity($identity, (int) ($validated['limit'] ?? 3));

        return response()->json([...$result, 'reasons' => (object) $result['reasons'], 'platform' => $store->platform, 'features' => WidgetFeatures::all()]);
    }
}
