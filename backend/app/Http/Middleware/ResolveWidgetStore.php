<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Tenancy\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

// Widget isteğinin mağazasını bulur: anahtar aktif bir mağazanın olmalı VE Origin o mağazanın
// kayıtlı adreslerinden biri olmalı. Bütün başarısızlıklar aynı 403'ü alır; ayrıntı sadece log'da.
class ResolveWidgetStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->input('store_key');
        $rawOrigin = $request->headers->get('Origin');
        $origin = is_string($rawOrigin) ? Store::normalizeOrigin($rawOrigin) : null;

        $store = is_string($key) && $key !== ''
            ? Store::where('public_key', $key)->where('is_active', true)->first()
            : null;

        $reason = match (true) {
            $store === null => 'anahtar yok, yanlış ya da mağaza pasif',
            $origin === null => 'Origin yok ya da geçersiz',
            ! $store->origins()->where('origin', $origin)->exists() => 'Origin mağazaya kayıtlı değil',
            default => null,
        };

        if ($reason !== null) {
            Log::info('Widget mağaza doğrulaması başarısız: '.$reason, [
                'store_key' => is_string($key) ? $key : null,
                'origin' => $rawOrigin,
            ]);

            return response()->json(['message' => 'Mağaza doğrulanamadı.'], 403);
        }

        $request->attributes->set('widget_store', $store);

        // Mimari revizyon 1: isteğin geri kalanı (controller, cevap) bu mağazanın bağlamında; çıkışta bağlam geri alınır.
        return app(StoreContext::class)->run($store, fn () => $next($request));
    }
}
