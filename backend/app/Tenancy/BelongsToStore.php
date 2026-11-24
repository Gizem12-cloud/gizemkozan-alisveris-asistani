<?php

namespace App\Tenancy;

use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

// Mimari revizyon 1: mağazaya ait model. Okumada StoreScope (bağlamdaki mağaza), yazmada:
//   - store_id boşsa önce üst kayıttan (storeIdFromParent: varyant → ürün, mesaj → sohbet), yoksa bağlamdan doldurulur;
//   - bağlam bir mağazaysa başka mağazaya (ya da siteye) satır yazılamaz — LogicException.
trait BelongsToStore
{
    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope(new StoreScope);

        static::creating(function (self $model): void {
            $context = app(StoreContext::class);

            if ($model->getAttribute('store_id') === null) {
                $model->setAttribute('store_id', $model->storeIdFromParent() ?? $context->id());
            }

            if ($context->isStore() && (int) $model->getAttribute('store_id') !== $context->id()) {
                throw new LogicException(static::class.': bağlamdaki mağazadan ('.$context->id().') başka mağazaya satır yazılamaz.');
            }

            if ($context->isSite() && $model->getAttribute('store_id') !== null) {
                throw new LogicException(static::class.': site bağlamında mağaza satırı yazılamaz.');
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    // Üst kayıttan mağaza (alt sınıflar ezer; üst kayıt bağlamdan bağımsız okunur, sonra bağlam kontrolü yapılır).
    protected function storeIdFromParent(): ?int
    {
        return null;
    }

    // Bağlamdan bağımsız sorgu: sadece bakım (saklama süresi temizliği, mağazaları dolaşan raporlar) ve testler için.
    public static function acrossStores(): Builder
    {
        return static::withoutGlobalScope(StoreScope::class);
    }
}
