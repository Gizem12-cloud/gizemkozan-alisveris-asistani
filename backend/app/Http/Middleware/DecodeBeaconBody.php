<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Sprint Bölüm 3: olay paketi sayfa kapanırken navigator.sendBeacon ile gelir. sendBeacon özel başlık koyamaz ve
// application/json gövde CORS ön isteği (preflight) gerektirir; bu yüzden widget gövdeyi text/plain JSON olarak yollar.
// Bu ara katman o gövdeyi çözüp isteğin girdisi yapar — hız sınırı (visitor_id) ve mağaza doğrulaması (store_key)
// ondan sonra çalışır. Sadece olay rotasında. Çözülemeyen gövde olduğu gibi kalır (doğrulama 422/403 verir).
class DecodeBeaconBody
{
    public const MAX_BYTES = 65536;

    public function handle(Request $request, Closure $next): Response
    {
        if (str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'text/plain')) {
            $raw = $request->getContent();

            if (strlen($raw) > self::MAX_BYTES) {
                return response()->json(['message' => 'Paket çok büyük.'], 413);
            }

            $data = json_decode($raw, true);

            if (is_array($data)) {
                $request->merge($data);
            }
        }

        return $next($request);
    }
}
