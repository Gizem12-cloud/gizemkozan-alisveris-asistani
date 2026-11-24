<?php

namespace App\Profile;

use App\Models\Category;
use App\Models\Product;
use App\Models\WidgetEvent;
use App\Services\ChatTools;
use App\Widget\WidgetIdentity;
use Illuminate\Support\Carbon;

// Profile göre ürün önerisi (sprint Bölüm 4). Widget'ın karşılama mesajı (POST /api/widget/recommendations — tek yol)
// ve ileride bot kullanır:
//   $result = app(Recommendations::class)->forIdentity($identity, 3);
//   // ['source' => 'profile'|'popular', 'products' => [ürün kartı, …], 'reasons' => [ürün id => "Sepetinde bıraktığın"]]
// Kartlar sohbet cevabındaki kartlarla aynı biçim (ChatTools::productCardsInOrder): widget aynen çizer.
//
// Sıra: (1) bu tarayıcıda sepete eklenip alınmayan, (2) ilgi kategorilerinden, fiyat aralığında, sevdiği markalar önde,
// henüz bakmadığı ürünler, (3) bu tarayıcıda son baktıkları, (4) popüler (mağazanın son 30 gündeki olayları), yoksa en
// yeni ürünler. Hepsi aktif ve stokta; sipariş ettikleri çıkarılır.
//
// Gizlilik (üye kimliği doğrulanmamış — KARARLAR.md açık soru): ürün düzeyindeki öneriler (1) ve (3) SADECE bu
// tarayıcının (ziyaretçi kimliğinin) olaylarından gelir; başka cihazların olaylarından sadece kategori, marka ve fiyat
// tercihi taşınır. Üstelik başka cihazdaki olaylarda geçen ürünler bu kimliğin HİÇBİR önerisinde yer almaz (dar fiyat
// aralığı ya da tek ziyaretçili "popüler" listesi o ürünü yine öne çıkarmasın). Böylece üye kimliğini uyduran biri o
// üyenin baktığı ürünleri öneri listesinden okuyamaz.
final class Recommendations
{
    private const POPULAR_DAYS = 30;

    public const REASON_ABANDONED = 'Sepetine eklemiştin';

    public const REASON_INTEREST = 'İlgilendiğin kategoriden';

    public const REASON_RECENT = 'Son baktıkların arasında';

    public const REASON_POPULAR = 'Mağazada çok bakılanlardan';

    // Olay yokken (yeni mağaza) dolgu olarak en yeni ürünler: "çok bakılan" demek yanlış olurdu (2026-11-22).
    public const REASON_NEW = 'Yeni gelenlerden';

    public function __construct(
        private readonly ChatTools $tools,
        private readonly VisitorProfiles $profiles,
    ) {
    }

    public function forIdentity(WidgetIdentity $identity, int $limit = 3): array
    {
        $storeId = $identity->store->id;
        $summary = $this->profiles->summary($identity);
        $picked = [];
        $exclude = [...array_map('intval', $summary['purchased'] ?? []), ...$this->otherDeviceProducts($identity)];

        if ($summary !== null) {
            $browser = $this->browserProducts($identity, $summary);

            $this->add($picked, $this->available($storeId, $browser['abandoned'], $exclude), 1, self::REASON_ABANDONED);
            $this->add($picked, $this->interest($storeId, $summary['overall'] ?? [], [...$exclude, ...array_keys($picked), ...$browser['recent']], $limit), $limit, self::REASON_INTEREST);
            $this->add($picked, $this->available($storeId, $browser['recent'], [...$exclude, ...array_keys($picked)]), $limit, self::REASON_RECENT);
        }

        $source = $picked === [] ? 'popular' : 'profile';
        $fallback = $this->popular($storeId, [...$exclude, ...array_keys($picked)], $limit);
        $this->add($picked, $fallback['popular'], $limit, self::REASON_POPULAR);
        $this->add($picked, $fallback['newest'], $limit, self::REASON_NEW);

        $ids = array_slice(array_keys($picked), 0, $limit);

        return [
            'source' => $source,
            'products' => $this->tools->forStore($identity->store)->productCardsInOrder($ids),
            'reasons' => array_intersect_key($picked, array_flip($ids)),
        ];
    }

    // Üyenin başka tarayıcılardaki olaylarında geçen ürünler (bu kimliğin önerilerinden çıkarılır).
    private function otherDeviceProducts(WidgetIdentity $identity): array
    {
        if ($identity->memberId === null) {
            return [];
        }

        return WidgetEvent::where('store_id', $identity->store->id)
            ->where('member_id', $identity->memberId)
            ->where('visitor_id', '!=', $identity->visitorId)
            ->whereNotNull('product_id')
            ->where('occurred_at', '>=', Carbon::now()->subDays(ProfileBuilder::WINDOW_DAYS))
            ->distinct()
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function add(array &$picked, array $ids, int $limit, string $reason): void
    {
        foreach ($ids as $id) {
            if (count($picked) >= $limit) {
                return;
            }
            $picked[$id] ??= $reason;
        }
    }

    // Bu tarayıcının (ziyaretçi kimliği) VE bu kimliğin olaylarından: sepette bırakılanlar ve son bakılanlar. Ortak
    // bilgisayarda önceki üyenin olayları (başka member_id) gelmez.
    private function browserProducts(WidgetIdentity $identity, ?array $summary): array
    {
        $abandoned = array_values(array_filter(array_map(
            fn (array $p) => strcasecmp((string) ($p['visitor_id'] ?? ''), $identity->visitorId) === 0 ? (int) $p['id'] : null,
            $summary['abandoned'] ?? []
        )));

        $recent = WidgetEvent::where('store_id', $identity->store->id)
            ->where('visitor_id', $identity->visitorId)
            ->when($identity->memberId !== null, fn ($q) => $q->where('member_id', $identity->memberId), fn ($q) => $q->whereNull('member_id'))
            ->whereIn('type', ['product_view', 'add_to_cart'])
            ->whereNotNull('product_id')
            ->where('occurred_at', '>=', Carbon::now()->subDays(ProfileBuilder::WINDOW_DAYS))
            ->orderByDesc('occurred_at')
            ->limit(200)
            ->pluck('product_id')
            ->unique()
            ->take(5)
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return ['abandoned' => $abandoned, 'recent' => $recent];
    }

    // İlgi kategorileri (alt kategorileriyle) + fiyat aralığı (±%20) + sevdiği markalar önde; bakılmamışlar.
    private function interest(int $storeId, array $overall, array $exclude, int $limit): array
    {
        $categoryIds = [];
        foreach ($overall['categories'] ?? [] as $category) {
            $model = Category::where('store_id', $storeId)->find($category['id']);
            if ($model !== null) {
                $categoryIds = [...$categoryIds, $model->id, ...$model->descendantIds()];
            }
        }

        if ($categoryIds === []) {
            return [];
        }

        $query = Product::where('store_id', $storeId)
            ->where('is_active', true)
            ->where('stock', '>', 0)
            ->whereIn('category_id', array_unique($categoryIds))
            ->whereNotIn('id', $exclude === [] ? [0] : $exclude);

        if (isset($overall['price_range']['min'], $overall['price_range']['max'])) {
            $query->whereBetween('price', [$overall['price_range']['min'] * 0.8, $overall['price_range']['max'] * 1.2]);
        }

        $brands = array_values(array_filter($overall['brands'] ?? [], 'is_string'));
        if ($brands !== []) {
            // Sevdiği markalar önce (parametreli; marka adları veriden).
            $placeholders = implode(',', array_fill(0, count($brands), '?'));
            $query->orderByRaw("CASE WHEN brand IN ({$placeholders}) THEN 0 ELSE 1 END", $brands);
        }

        return $query->orderByDesc('id')->limit($limit * 3)->pluck('id')->all();
    }

    private function available(int $storeId, array $ids, array $exclude): array
    {
        $ids = array_values(array_diff(array_map('intval', $ids), array_map('intval', $exclude)));

        if ($ids === []) {
            return [];
        }

        $active = Product::where('store_id', $storeId)->where('is_active', true)->where('stock', '>', 0)
            ->whereIn('id', $ids)->pluck('id')->all();

        return array_values(array_filter($ids, fn (int $id) => in_array($id, $active, true)));
    }

    // Mağazanın son 30 günündeki olaylardan en çok ilgi görenler; yetmezse en yeni ürünler (ayrı listede: etiketleri farklı).
    private function popular(int $storeId, array $exclude, int $limit): array
    {
        $scored = WidgetEvent::query()
            ->where('store_id', $storeId)
            ->whereNotNull('product_id')
            ->where('occurred_at', '>=', Carbon::now()->subDays(self::POPULAR_DAYS))
            ->selectRaw("product_id, SUM(CASE type WHEN 'order_complete' THEN 5 WHEN 'add_to_cart' THEN 3 ELSE 1 END) AS score")
            ->groupBy('product_id')
            ->orderByDesc('score')
            ->limit(50)
            ->pluck('product_id')
            ->all();

        $popular = $this->available($storeId, $scored, $exclude);

        if (count($popular) >= $limit) {
            return ['popular' => $popular, 'newest' => []];
        }

        $newest = Product::where('store_id', $storeId)->where('is_active', true)->where('stock', '>', 0)
            ->whereNotIn('id', [...$exclude, ...$popular, 0])
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        return ['popular' => $popular, 'newest' => $newest];
    }
}
