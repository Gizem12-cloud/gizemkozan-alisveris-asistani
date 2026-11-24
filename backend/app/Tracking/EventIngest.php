<?php

namespace App\Tracking;

use App\Models\Category;
use App\Models\Product;
use App\Models\WidgetEvent;
use App\Widget\WidgetIdentity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

// Olay paketini kaydeder (sprint Bölüm 3):
//   - Zaman: tarayıcının saati yanlış olabilir; paketin gönderme anı (sent_at) ile sunucunun saati arasındaki fark
//     her olaya eklenir. Sonuç son 24 saatin dışındaysa sunucunun "şimdi"si kullanılır.
//   - Oturum (ziyaret): aynı ziyaretçinin önceki olayıyla arasında 30 dakikadan az varsa aynı session_key, yoksa yeni.
//   - Ürün/kategori: platformdaki kimlikler bu mağazanın kayıtlarına çözülür (başka mağazanınki asla).
//   - Arama metni: e-posta ya da telefon gibi görünüyorsa (@, 7+ rakam) hiç tutulmaz; kısaltılır.
final class EventIngest
{
    public const SESSION_GAP_MINUTES = 30;

    private const MAX_AGE_HOURS = 24;

    // Kaydedilen olay sayısı.
    // $memberClaimed: paketi gönderen tarayıcı giriş yapmış üye olduğunu söyledi (doğrulanmamış; sadece raporda üye /
    // misafir ayrımı için — widget:events-report).
    public function ingest(WidgetIdentity $identity, int $sentAtMs, array $events, ?bool $memberClaimed = null): int
    {
        $now = Carbon::now();
        $offsetMs = $now->getTimestampMs() - $sentAtMs;
        $store = $identity->store;

        $rows = [];
        foreach ($events as $event) {
            $rows[] = $event + ['occurred_at' => $this->occurredAt((int) $event['at'] + $offsetMs, $now)];
        }
        usort($rows, fn (array $a, array $b) => $a['occurred_at'] <=> $b['occurred_at']);

        $products = $this->productIds($store->id, array_filter(array_column($rows, 'product_id')));
        $categories = $this->categoryIds($store->id, array_filter(array_column($rows, 'category_id')));

        $last = WidgetEvent::where('store_id', $store->id)
            ->where('visitor_id', $identity->visitorId)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first(['session_key', 'occurred_at']);
        $sessionKey = $last?->session_key;
        $lastAt = $last?->occurred_at;

        $insert = [];
        foreach ($rows as $row) {
            if ($sessionKey === null || $lastAt === null || $lastAt->diffInMinutes($row['occurred_at'], true) >= self::SESSION_GAP_MINUTES) {
                $sessionKey = (string) Str::uuid();
            }
            $lastAt = $row['occurred_at'];

            $productExternal = $row['product_id'] ?? null;
            $categoryExternal = $row['category_id'] ?? null;
            $productId = $productExternal !== null ? ($products[$productExternal]['id'] ?? null) : null;

            $insert[] = [
                'store_id' => $store->id,
                'visitor_id' => $identity->visitorId,
                'member_id' => $identity->memberId,
                'member_claimed' => $memberClaimed,
                'session_key' => $sessionKey,
                'type' => $row['type'],
                'page_type' => $row['page_type'] ?? null,
                'product_external_id' => $productExternal,
                'product_code' => $row['product_code'] ?? null,
                'variant_external_id' => $row['variant_id'] ?? null,
                'product_id' => $productId,
                'category_external_id' => $categoryExternal,
                // Kategori sayfası kendi kategorisini verir; ürün olayında ürünün kategorisi.
                'category_id' => $categoryExternal !== null
                    ? ($categories[$categoryExternal] ?? null)
                    : ($productExternal !== null ? ($products[$productExternal]['category_id'] ?? null) : null),
                'search_query' => self::cleanQuery($row['query'] ?? null),
                'quantity' => $row['quantity'] ?? null,
                'price' => $row['price'] ?? ($productExternal !== null ? ($products[$productExternal]['price'] ?? null) : null),
                'occurred_at' => $row['occurred_at'],
                'created_at' => $now,
            ];
        }

        WidgetEvent::insert($insert);

        return count($insert);
    }

    // Arama metni: boşluklar sadeleşir, 100 karakter; kişisel veri gibi görünüyorsa null.
    public static function cleanQuery(?string $query): ?string
    {
        if ($query === null) {
            return null;
        }

        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');

        if ($query === '' || str_contains($query, '@') || preg_match_all('/\d/', $query) >= 7) {
            return null;
        }

        return mb_substr($query, 0, 100);
    }

    private function occurredAt(int $ms, Carbon $now): Carbon
    {
        $at = Carbon::createFromTimestampMs($ms);

        return $at->lt($now->copy()->subHours(self::MAX_AGE_HOURS)) || $at->gt($now->copy()->addMinute()) ? $now->copy() : $at;
    }

    // [external_id => ['id', 'category_id', 'price']] — sadece bu mağazanın ürünleri.
    private function productIds(int $storeId, array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        return Product::where('store_id', $storeId)
            ->whereIn('external_id', array_values(array_unique($externalIds)))
            ->get(['id', 'external_id', 'category_id', 'price'])
            ->mapWithKeys(fn (Product $product) => [$product->external_id => [
                'id' => $product->id, 'category_id' => $product->category_id, 'price' => $product->price,
            ]])
            ->all();
    }

    private function categoryIds(int $storeId, array $externalIds): array
    {
        if ($externalIds === []) {
            return [];
        }

        return Category::where('store_id', $storeId)
            ->whereIn('external_id', array_values(array_unique($externalIds)))
            ->pluck('id', 'external_id')
            ->all();
    }
}
