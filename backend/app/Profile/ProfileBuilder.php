<?php

namespace App\Profile;

use App\Models\Category;
use App\Models\WidgetEvent;
use App\Tracking\EventIngest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// Olaylardan profil özeti (sprint Bölüm 4). Sadece son WINDOW_DAYS günün en fazla MAX_EVENTS olayı okunur.
// Üye anahtarında üyenin bütün olayları (cihazlar arası, giriş yapınca bağlananlar dahil); ziyaretçi anahtarında bu
// ziyaretçinin üyeye bağlanmamış olayları.
//
// Özet (summary) alanları:
//   this_visit   — son olay 30 dk içindeyse o ziyaretin (oturumun) özeti: bakılan ürünler (en yeni önce), açılan
//                  kategoriler, aramalar, sepete eklenenler; bot "az önce baktığın X" diyebilsin.
//   previous     — önceki ziyaretlerin toplamı: ilgilendiği kategoriler ve markalar, fiyat aralığı.
//   overall      — bütün olaylar (öneri servisi kullanır): kategoriler, markalar, fiyat aralığı, son ürünler.
//   abandoned    — sepete ekleyip almadıkları (sonradan sipariş ya da sepetten çıkarma yoksa; son 14 gün).
//   purchased    — sipariş tamamlandı olaylarındaki ürünler (öneriden çıkarılır).
// Ağırlık: bakma 1, sepete ekleme 3, sipariş 5 (ilgiyi bakmadan daha güçlü gösterir).
final class ProfileBuilder
{
    public const WINDOW_DAYS = 30;

    public const ABANDONED_DAYS = 14;

    private const MAX_EVENTS = 1000;

    private const WEIGHTS = ['product_view' => 1, 'category_view' => 1, 'add_to_cart' => 3, 'order_complete' => 5];

    private const TOP = 3;

    private const RECENT = 5;

    /** @var array<int, Collection> mağaza → kategoriler (yol üretmek için) */
    private array $categories = [];

    public function summary(int $storeId, ?string $memberId, ?string $visitorId, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        $events = $this->events($storeId, $memberId, $visitorId, $now);

        if ($events->isEmpty()) {
            return null;
        }

        $latest = $events->first();
        $current = $latest->occurred_at->diffInMinutes($now, true) < EventIngest::SESSION_GAP_MINUTES ? $latest->session_key : null;
        [$thisVisit, $previous] = $events->partition(fn (WidgetEvent $event) => $current !== null && $event->session_key === $current);

        return [
            'events_count' => $events->count(),
            'visits' => $events->pluck('session_key')->unique()->count(),
            'last_event_at' => $latest->occurred_at->toIso8601String(),
            'this_visit' => $current !== null ? $this->visit($storeId, $thisVisit) : null,
            'previous' => $previous->isEmpty() ? null : [
                'visits' => $previous->pluck('session_key')->unique()->count(),
                ...$this->aggregate($storeId, $previous),
            ],
            'overall' => $this->aggregate($storeId, $events),
            'abandoned' => $this->abandoned($events, $now),
            'purchased' => $events->where('type', 'order_complete')->pluck('product_id')->filter()->unique()->values()->all(),
        ];
    }

    // Bu ziyaretçi/üyenin olayları, en yeniden eskiye.
    public function events(int $storeId, ?string $memberId, ?string $visitorId, Carbon $now): Collection
    {
        return WidgetEvent::query()
            ->where('store_id', $storeId)
            ->when(
                $memberId !== null,
                fn ($query) => $query->where('member_id', $memberId),
                fn ($query) => $query->where('visitor_id', $visitorId)->whereNull('member_id'),
            )
            ->where('occurred_at', '>=', $now->copy()->subDays(self::WINDOW_DAYS))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(self::MAX_EVENTS)
            ->with(['product:id,external_id,name,brand,price,category_id'])
            ->get();
    }

    private function visit(int $storeId, Collection $events): array
    {
        $viewed = $events->whereIn('type', ['product_view', 'add_to_cart'])->filter(fn ($e) => $e->product !== null);

        return [
            'products' => $viewed->unique('product_id')->take(self::RECENT)->map(fn (WidgetEvent $e) => [
                'id' => $e->product_id,
                'external_id' => $e->product->external_id,
                'name' => $e->product->name,
                'at' => $e->occurred_at->toIso8601String(),
            ])->values()->all(),
            'categories' => $this->topCategories($storeId, $events),
            'searches' => $this->searches($events),
            'added' => $events->where('type', 'add_to_cart')->filter(fn ($e) => $e->product !== null)
                ->unique('product_id')->map(fn (WidgetEvent $e) => ['id' => $e->product_id, 'name' => $e->product->name])->values()->all(),
        ];
    }

    private function aggregate(int $storeId, Collection $events): array
    {
        return [
            'categories' => $this->topCategories($storeId, $events),
            'brands' => $this->topBrands($events),
            'price_range' => $this->priceRange($events),
            // Fiyat aralığının dayandığı farklı ürün sayısı (bütçe ipucu az veriyle gösterilmesin — ProfileHints).
            'price_products' => $this->pricedProducts($events),
            'recent_products' => $events->whereIn('type', ['product_view', 'add_to_cart'])
                ->filter(fn ($e) => $e->product !== null)
                ->unique('product_id')
                ->take(self::RECENT)
                ->map(fn (WidgetEvent $e) => ['id' => $e->product_id, 'external_id' => $e->product->external_id, 'name' => $e->product->name])
                ->values()
                ->all(),
            'searches' => $this->searches($events),
        ];
    }

    private function topCategories(int $storeId, Collection $events): array
    {
        $scores = [];
        foreach ($events as $event) {
            $weight = self::WEIGHTS[$event->type] ?? 0;
            if ($weight > 0 && $event->category_id !== null) {
                $scores[$event->category_id] = ($scores[$event->category_id] ?? 0) + $weight;
            }
        }
        arsort($scores);
        $categories = $this->categoriesOf($storeId);

        return collect(array_slice($scores, 0, self::TOP, true))
            ->map(fn (int $score, int $id) => $categories->has($id) ? [
                'id' => $id,
                'name' => $categories[$id]->name,
                'path' => $this->path($categories, $id),
                'score' => $score,
            ] : null)
            ->filter()
            ->values()
            ->all();
    }

    private function topBrands(Collection $events): array
    {
        $scores = [];
        foreach ($events as $event) {
            $weight = self::WEIGHTS[$event->type] ?? 0;
            $brand = $event->product?->brand;
            if ($weight > 0 && is_string($brand) && trim($brand) !== '') {
                $scores[$brand] = ($scores[$brand] ?? 0) + $weight;
            }
        }
        arsort($scores);

        return array_keys(array_slice($scores, 0, self::TOP, true));
    }

    // İncelenen fiyatların orta bandı: 4+ fiyatta %20-%80 dilimi, azsa en düşük-en yüksek; en yakın 50'ye yuvarlanır.
    private function priceRange(Collection $events): ?array
    {
        $prices = $events->whereIn('type', ['product_view', 'add_to_cart', 'order_complete'])
            ->pluck('price')
            ->filter(fn ($price) => $price !== null && (float) $price > 0)
            ->map(fn ($price) => (float) $price)
            ->sort()
            ->values();

        if ($prices->isEmpty()) {
            return null;
        }

        $count = $prices->count();
        [$low, $high] = $count >= 4
            ? [$prices[(int) floor(($count - 1) * 0.2)], $prices[(int) ceil(($count - 1) * 0.8)]]
            : [$prices->first(), $prices->last()];

        return ['min' => (int) (round($low / 50) * 50), 'max' => (int) (round($high / 50) * 50)];
    }

    private function pricedProducts(Collection $events): int
    {
        return $events->whereIn('type', ['product_view', 'add_to_cart', 'order_complete'])
            ->filter(fn ($event) => $event->product_id !== null && $event->price !== null && (float) $event->price > 0)
            ->pluck('product_id')
            ->unique()
            ->count();
    }

    private function searches(Collection $events): array
    {
        return $events->where('type', 'search')
            ->pluck('search_query')
            ->map(fn ($query) => EventIngest::cleanQuery($query))
            ->filter()
            ->unique()
            ->take(self::TOP)
            ->values()
            ->all();
    }

    // Sepete eklenip sonra sipariş edilmeyen ve sepetten çıkarılmayan ürünler (son ABANDONED_DAYS gün).
    private function abandoned(Collection $events, Carbon $now): array
    {
        $since = $now->copy()->subDays(self::ABANDONED_DAYS);
        $result = [];

        foreach ($events->where('type', 'add_to_cart') as $add) {
            if ($add->product === null || isset($result[$add->product_id]) || $add->occurred_at->lt($since)) {
                continue;
            }

            $keys = self::keys($add);
            $closed = $events->contains(fn (WidgetEvent $later) => in_array($later->type, ['order_complete', 'remove_from_cart'], true)
                && $later->occurred_at->gte($add->occurred_at)
                && array_intersect($keys, self::keys($later)) !== []);

            if (! $closed) {
                $result[$add->product_id] = [
                    'id' => $add->product_id,
                    'external_id' => $add->product->external_id,
                    'name' => $add->product->name,
                    'visitor_id' => $add->visitor_id,
                ];
            }
        }

        return array_values($result);
    }

    // Aynı ürünü farklı kimliklerle anan olaylar eşleşsin (sipariş kancası bazen sadece ürün kodu verir).
    private static function keys(WidgetEvent $event): array
    {
        return array_values(array_filter([
            $event->product_id !== null ? 'p:'.$event->product_id : null,
            $event->product_external_id !== null ? 'x:'.$event->product_external_id : null,
            $event->product_code !== null ? 'c:'.$event->product_code : null,
        ]));
    }

    private function categoriesOf(int $storeId): Collection
    {
        return $this->categories[$storeId] ??= Category::where('store_id', $storeId)->get(['id', 'name', 'parent_id'])->keyBy('id');
    }

    private function path(Collection $categories, int $id): string
    {
        $names = [];
        $seen = [];
        $current = $categories->get($id);

        while ($current !== null && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;
            array_unshift($names, $current->name);
            $current = $current->parent_id !== null ? $categories->get($current->parent_id) : null;
        }

        return implode(' > ', $names);
    }
}
