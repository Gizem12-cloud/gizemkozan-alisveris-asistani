<?php

namespace App\Providers;

use App\Catalog\CatalogSource;
use App\Catalog\Tsoft\TsoftCatalogSource;
use App\Search\PostgresProductNameSearch;
use App\Search\ProductNameSearch;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // tsoft:sync-catalog bu bağlamayla çalışır. Platforma göre seçim (tsoft / json) CatalogSourceResolver'da,
        // catalog:sync onu kullanır.
        $this->app->bind(CatalogSource::class, TsoftCatalogSource::class);

        // Ada göre ürün arama (06 Tur 7); Typesense geçişinde bu bağlama değişir.
        $this->app->bind(ProductNameSearch::class, PostgresProductNameSearch::class);

        // Mimari revizyon 1: isteğin / komutun mağaza bağlamı (BelongsToStore modellerinin otomatik filtresi).
        // scoped: kuyruk işçisi ve uzun süreli süreçte her iş / istek temiz başlar.
        $this->app->scoped(\App\Tenancy\StoreContext::class);

        // Mimari revizyon 4: gömme modeli (anlamsal arama). Testler sahte bir uygulama bağlar.
        $this->app->bind(\App\AI\Embeddings\EmbeddingModel::class, \App\AI\Embeddings\OllamaEmbeddingModel::class);

        // Mimari revizyon 3: skill dosyaları süreç başına bir kez okunur.
        $this->app->singleton(\App\AI\Skills\SkillRegistry::class);

        // Mimari revizyon 2: model sağlayıcısı (services.ai.driver). OpenAI eklenince buraya bir dal (KARARLAR.md).
        $this->app->bind(\App\AI\ChatModel::class, function ($app) {
            return match (config('services.ai.driver')) {
                'ollama' => $app->make(\App\AI\OllamaChatModel::class),
                default => throw new \InvalidArgumentException('Desteklenmeyen model sağlayıcısı: '.config('services.ai.driver')),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // api/widget/* CORS'u WidgetCors'ta (kayıtlı mağaza adresleri); global '*' oraya uygulanmaz.
        HandleCors::skipWhen(fn (Request $request) => $request->is('api/widget/*'));

        // Ziyaretçi başına 20/dk + IP başına 60/dk: NAT arkasındaki müşteriler kotayı paylaşmaz,
        // ziyaretçi ID'si döndürülerek de IP kotası aşılamaz. visitor_id yok/geçersizse (doğrulama
        // throttle'dan sonra çalışıyor) ortak bir kovaya düşmesin diye sadece IP limiti uygulanır.
        RateLimiter::for('widget-chat', function (Request $request) {
            $visitor = $request->input('visitor_id');
            $limits = [Limit::perMinute(60)->by('widget-ip:'.$request->ip())];

            if (is_string($visitor) && Str::isUuid($visitor)) {
                $limits[] = Limit::perMinute(20)->by('widget-visitor:'.strtolower($visitor));
            }

            return $limits;
        });

        // Sprint uçları (geçmiş, olaylar, öneriler): aynı kural, ayrı kovalar.
        \App\Widget\WidgetRateLimits::register();
    }
}
