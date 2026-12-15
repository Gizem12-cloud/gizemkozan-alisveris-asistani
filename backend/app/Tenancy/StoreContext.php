<?php

namespace App\Tenancy;

use App\Models\Store;
use Closure;
use LogicException;

// Mimari revizyon 1 (2026-11-24): isteğin / komutun mağaza bağlamı — mağazaya ait bütün modellerin (BelongsToStore)
// otomatik filtresi buradan okunur. İki hâl:
//   - mağaza: sadece o mağazanın satırları (store_id = X); başka mağazalar görünmez.
//     Kaynağı: widget isteğinde ResolveWidgetStore, komutta açık {store} parametresi, MCP'de araç parametresi.
//   - yok: filtre yok (bakım komutları, migration, testlerin doğrudan sorguları). Asistanın hiçbir giriş noktası bu
//     hâlde çalışmaz; bunu izolasyon testleri bekler (StoreContextIsolationTest).
// Repo ayırma aşama 2 (2026-12-15): üçüncü hâl "site" (store_id NULL satırlar, eski sitenin uçları) site ayrı projeye
// taşınınca kalktı; store_id artık her satırda dolu (NOT NULL).
// Uygulamada tek örnek (scoped): istekler arasında taşınmasın diye set() yerine her zaman run() kullanılır, çıkışta
// önceki hâl geri yüklenir.
final class StoreContext
{
    private const NONE = 'none';

    private const STORE = 'store';

    private string $mode = self::NONE;

    private ?Store $store = null;

    public function store(): ?Store
    {
        return $this->mode === self::STORE ? $this->store : null;
    }

    public function id(): ?int
    {
        return $this->store()?->id;
    }

    public function isStore(): bool
    {
        return $this->mode === self::STORE;
    }

    public function isNone(): bool
    {
        return $this->mode === self::NONE;
    }

    /**
     * @template T
     *
     * @param  Closure(Store): T  $callback
     * @return T
     */
    public function run(Store $store, Closure $callback): mixed
    {
        if ($store->getKey() === null) {
            throw new LogicException('Kaydedilmemiş mağaza bağlam olamaz.');
        }

        return $this->swap(self::STORE, $store, fn () => $callback($store));
    }

    /**
     * Bağlamsız (bakım) çalışma — örneğin mağazaları dolaşan bir komutun dış döngüsü.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runWithout(Closure $callback): mixed
    {
        return $this->swap(self::NONE, null, $callback);
    }

    private function swap(string $mode, ?Store $store, Closure $callback): mixed
    {
        [$previousMode, $previousStore] = [$this->mode, $this->store];
        [$this->mode, $this->store] = [$mode, $store];

        try {
            return $callback();
        } finally {
            [$this->mode, $this->store] = [$previousMode, $previousStore];
        }
    }
}
