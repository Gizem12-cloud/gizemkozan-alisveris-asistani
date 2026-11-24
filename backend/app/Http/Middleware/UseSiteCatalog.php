<?php

namespace App\Http\Middleware;

use App\Tenancy\StoreContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Mimari revizyon 1: eski sitenin ortak / belirsiz uçları (/api/chat, /api/products, /api/categories) site bağlamında
// çalışır — mağazaya ait modellerde sadece store_id NULL satırlar görünür, mağaza satırı yazılamaz.
class UseSiteCatalog
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(StoreContext::class)->runAsSite(fn () => $next($request));
    }
}
