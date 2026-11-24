<?php

namespace App\Http\Middleware;

use App\Models\StoreOrigin;
use Closure;
use Fruitcake\Cors\CorsService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// api/widget/* için mağaza bazlı CORS. Global middleware: Laravel OPTIONS'a kendi rotasıyla cevap
// verdiği için route middleware preflight'ta çalışmaz. Global HandleCors bu yolları atlar
// (AppServiceProvider); api/* geri kalanı (React sitesi) config'deki '*' ile kalır.
class WidgetCors
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/widget/*')) {
            return $next($request);
        }

        $cors = new CorsService($this->options($request));

        if ($cors->isPreflightRequest($request)) {
            $response = $cors->handlePreflightRequest($request);
            $cors->varyHeader($response, 'Access-Control-Request-Method');
        } else {
            $response = $cors->addActualRequestHeaders($next($request), $request);
        }

        // CorsService tek izinli origin'de Vary: Origin eklemiyor; cevap Origin'e göre değiştiği için elle.
        return $cors->varyHeader($response, 'Origin');
    }

    private function options(Request $request): array
    {
        $origin = $request->headers->get('Origin');

        // CorsService tek izinli origin verilince isteğin Origin'ine bakmadan header basıyor;
        // bu yüzden sadece aktif bir mağazaya kayıtlı Origin gelirse [$origin], yoksa [].
        $registered = is_string($origin) && StoreOrigin::where('origin', $origin)
            ->whereHas('store', fn ($q) => $q->where('is_active', true))
            ->exists();

        return [
            'allowed_origins' => $registered ? [$origin] : [],
            'allowed_methods' => ['GET', 'POST'],
            'allowed_headers' => ['content-type', 'accept', 'ngrok-skip-browser-warning'],
            'exposed_headers' => ['Retry-After'],
            'max_age' => 600,
            'supports_credentials' => false,
        ];
    }
}
