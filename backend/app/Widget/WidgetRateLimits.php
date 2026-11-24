<?php

namespace App\Widget;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

// Sprint uçlarının hız sınırları (AppServiceProvider::boot çağırır). Kural widget-chat ile aynı: ziyaretçi başına +
// IP başına; visitor_id yok/geçersizse sadece IP. Ayrı kovalar: geçmiş paneli ya da olay gönderimi sohbet kotasını
// yemesin.
final class WidgetRateLimits
{
    public const LIMITS = [
        // Panel açılışı + sohbet seçimi.
        'widget-history' => ['visitor' => 20, 'ip' => 60],
        // Olaylar toplu gelir (birkaç saniyede bir paket + sayfa kapanırken bir paket).
        'widget-events' => ['visitor' => 30, 'ip' => 120],
        // Karşılama önerisi (panel açılışında bir kez).
        'widget-recommendations' => ['visitor' => 20, 'ip' => 60],
    ];

    public static function register(): void
    {
        foreach (self::LIMITS as $name => $limit) {
            RateLimiter::for($name, function (Request $request) use ($name, $limit) {
                $visitor = $request->input('visitor_id');
                $limits = [Limit::perMinute($limit['ip'])->by("{$name}-ip:".$request->ip())];

                if (is_string($visitor) && Str::isUuid($visitor)) {
                    $limits[] = Limit::perMinute($limit['visitor'])->by("{$name}-visitor:".strtolower($visitor));
                }

                return $limits;
            });
        }
    }
}
