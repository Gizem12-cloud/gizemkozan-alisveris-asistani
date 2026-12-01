<?php

namespace App\Mcp;

use App\Guardrails\PersonalDataMasker;
use App\Models\Category;
use App\Models\Store;
use App\Services\TurkishText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 6 (2026-11-24): MCP analitik araçlarının sorguları. Kurallar:
//   - Sayılar SQL'de hesaplanır (modele saydırılmaz); her sorgu store_id'yi AÇIKÇA alır (ham SQL — global scope yok).
//   - Sadece TOPLU sonuç: ziyaretçi / üye / sohbet kimliği, IP, tek kişinin mesajı dönmez.
//   - Serbest metin (arama sözü, mesaj) ancak en az services.mcp.min_group farklı ziyaretçide / sohbette görüldüyse ve
//     PersonalDataMasker'dan geçerek döner (tek kişiye ait bir cümle sızmasın).
class StoreAnalytics
{
    // Sohbette "sonuç yok" sayılan bot cevaplarının başları (ürün araması; mağaza bilgisi ayrı).
    public const NO_RESULT_REPLIES = [
        'Bu kriterlere uygun stokta bir ürün bulamadım',
        'Bu adla bir ürün bulamadım',
        'Bu ürünü kataloğumda bulamadım',
        'Sana uygun ürünleri bulmam için',
        // Gece işi 7c-1: art arda ikinci "sonuç yok" (kategori önerileriyle).
        'Bunu da bulamadım',
    ];

    public static function isNoResultReply(string $reply): bool
    {
        foreach (self::NO_RESULT_REPLIES as $prefix) {
            if (str_starts_with($reply, $prefix)) {
                return true;
            }
        }

        return false;
    }

    // Mağaza bilgisi ve alışveriş konuları (normalize kök → konu). Kategoriler mağazanın kendi ağacından eklenir.
    private const TOPICS = [
        'Kargo / teslimat' => ['kargo', 'teslim', 'gonderi'],
        'İade / değişim' => ['iade', 'degis', 'cayma'],
        'Ödeme / taksit' => ['odeme', 'taksit', 'kapida', 'havale'],
        'Sipariş' => ['siparis'],
        'Sepet' => ['sepet'],
        'Beden / numara' => ['beden', 'numara', 'olcu'],
        'Fiyat / indirim' => ['indirim', 'kampanya', 'ucuz', 'fiyat'],
        'Garanti' => ['garanti'],
        'İletişim' => ['iletisim', 'musteri hizmet', 'telefon'],
    ];

    public function __construct(private readonly PersonalDataMasker $masker)
    {
    }

    /** @return array{0: Carbon, 1: Carbon} [başlangıç, bitiş) */
    public static function period(?int $days, ?string $from = null, ?string $to = null): array
    {
        if ($from !== null) {
            $start = Carbon::parse($from)->startOfDay();
            $end = ($to !== null ? Carbon::parse($to) : Carbon::now())->startOfDay()->addDay();

            return [$start, $end];
        }

        // Son N gün = bugün dahil N takvim günü: [bugün − (N−1) 00:00, yarın 00:00).
        $days = max(1, min(365, $days ?? 30));

        return [Carbon::today()->subDays($days - 1), Carbon::tomorrow()];
    }

    /** @return list<array{urun_id: int, ad: ?string, kategori: ?string, goruntulenme: int, ziyaretci: int}> */
    public function mostViewed(Store $store, Carbon $start, Carbon $end, int $limit): array
    {
        return $this->productEvents($store, 'product_view', $start, $end, $limit, 'goruntulenme');
    }

    /** @return list<array{urun_id: int, ad: ?string, kategori: ?string, ekleme: int, adet: int, ziyaretci: int}> */
    public function addedToCart(Store $store, Carbon $start, Carbon $end, int $limit): array
    {
        return $this->productEvents($store, 'add_to_cart', $start, $end, $limit, 'ekleme');
    }

    /** Olaylardan, ürün kataloğunda bulunamayan (product_id boş) olay sayısı — eşleşme kalitesi için. */
    public function unmatchedEvents(Store $store, string $type, Carbon $start, Carbon $end): int
    {
        return (int) DB::table('widget_events')->where('store_id', $store->id)->where('type', $type)
            ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)->whereNull('product_id')->count();
    }

    private function productEvents(Store $store, string $type, Carbon $start, Carbon $end, int $limit, string $countName): array
    {
        $rows = DB::select(<<<SQL
            SELECT e.product_id, p.name, c.name AS category, COUNT(*) AS events, COALESCE(SUM(e.quantity), COUNT(*)) AS quantity,
                   COUNT(DISTINCT e.visitor_id) AS visitors
            FROM widget_events e
            JOIN products p ON p.id = e.product_id AND p.store_id = e.store_id
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE e.store_id = ? AND e.type = ? AND e.occurred_at >= ? AND e.occurred_at < ?
            GROUP BY e.product_id, p.name, c.name
            ORDER BY events DESC, visitors DESC, e.product_id
            LIMIT ?
        SQL, [$store->id, $type, $start, $end, $limit]);

        return array_map(fn (object $row) => array_filter([
            'urun_id' => (int) $row->product_id,
            'ad' => $row->name,
            'kategori' => $row->category,
            $countName => (int) $row->events,
            'adet' => $type === 'add_to_cart' ? (int) $row->quantity : null,
            'ziyaretci' => (int) $row->visitors,
        ], fn ($value) => $value !== null), $rows);
    }

    /**
     * @return array{sohbet: list<array{soz: string, kez: int, sohbet: int}>, magaza_aramasi: list<array{soz: string, kez: int, ziyaretci: int}>}
     */
    public function searchesWithoutResults(Store $store, Carbon $start, Carbon $end, int $limit): array
    {
        $minGroup = $this->minGroup();
        $replyFilter = implode(' OR ', array_fill(0, count(self::NO_RESULT_REPLIES), 'a.content LIKE ?'));
        $replyBindings = array_map(fn (string $prefix) => $prefix.'%', self::NO_RESULT_REPLIES);

        // Sohbet: kullanıcı mesajı → hemen sonraki bot cevabı ürünsüz ve "sonuç yok" cevabı.
        $chat = DB::select(<<<SQL
            SELECT lower(u.content) AS phrase, COUNT(*) AS times, COUNT(DISTINCT u.conversation_id) AS conversations
            FROM chat_messages u
            JOIN LATERAL (
                SELECT a.content, a.product_ids FROM chat_messages a
                WHERE a.conversation_id = u.conversation_id AND a.id > u.id ORDER BY a.id LIMIT 1
            ) a ON true
            WHERE u.store_id = ? AND u.role = 'user' AND u.created_at >= ? AND u.created_at < ?
              AND a.product_ids IS NULL AND ($replyFilter)
            GROUP BY lower(u.content)
            HAVING COUNT(DISTINCT u.conversation_id) >= ?
            ORDER BY times DESC, phrase
            LIMIT ?
        SQL, [$store->id, $start, $end, ...$replyBindings, $minGroup, $limit]);

        // Mağazanın kendi arama kutusu: sonuç sayısı bilinmiyor; aynı ziyarette 30 dk içinde ürüne bakılmayan / sepete
        // eklenmeyen arama "sonuçsuz (etkileşimsiz)" sayılır.
        $site = DB::select(<<<'SQL'
            SELECT lower(s.search_query) AS phrase, COUNT(*) AS times, COUNT(DISTINCT s.visitor_id) AS visitors
            FROM widget_events s
            WHERE s.store_id = ? AND s.type = 'search' AND s.search_query IS NOT NULL AND s.occurred_at >= ? AND s.occurred_at < ?
              AND NOT EXISTS (
                SELECT 1 FROM widget_events e
                WHERE e.store_id = s.store_id AND e.session_key = s.session_key AND e.type IN ('product_view', 'add_to_cart')
                  AND e.occurred_at > s.occurred_at AND e.occurred_at <= s.occurred_at + interval '30 minutes'
              )
            GROUP BY lower(s.search_query)
            HAVING COUNT(DISTINCT s.visitor_id) >= ?
            ORDER BY times DESC, phrase
            LIMIT ?
        SQL, [$store->id, $start, $end, $minGroup, $limit]);

        return [
            'sohbet' => array_map(fn (object $row) => ['soz' => $this->safe($row->phrase), 'kez' => (int) $row->times,
                'sohbet' => (int) $row->conversations], $chat),
            'magaza_aramasi' => array_map(fn (object $row) => ['soz' => $this->safe($row->phrase), 'kez' => (int) $row->times,
                'ziyaretci' => (int) $row->visitors], $site),
        ];
    }

    /** @return array{toplam_mesaj: int, toplam_sohbet: int, konular: list<array{konu: string, tur: string, mesaj: int, sohbet: int}>} */
    public function frequentTopics(Store $store, Carbon $start, Carbon $end, int $limit): array
    {
        $topics = [];
        foreach (self::TOPICS as $label => $patterns) {
            foreach ($patterns as $pattern) {
                $topics[] = [$label, 'konu', $pattern];
            }
        }
        // Mağazanın aktif yaprak kategorileri (adın kökü: 5+ harfte son harf atılır — "gömleği", "çantası" da sayılsın).
        $categories = Category::acrossStores()->where('store_id', $store->id)->where('is_active', true)->get(['id', 'name', 'parent_id']);
        $parents = $categories->pluck('parent_id')->filter()->flip();
        foreach ($categories->reject(fn (Category $c) => $parents->has($c->id))->unique('name') as $category) {
            $normalized = TurkishText::normalize($category->name);
            $topics[] = [$category->name, 'kategori', mb_strlen($normalized) >= 5 ? mb_substr($normalized, 0, -1) : $normalized];
        }

        $values = implode(', ', array_fill(0, count($topics), '(?, ?, ?)'));
        $rows = DB::select(<<<SQL
            WITH topics(topic, kind, pattern) AS (VALUES $values)
            SELECT t.topic, t.kind, COUNT(DISTINCT m.id) AS messages, COUNT(DISTINCT m.conversation_id) AS conversations
            FROM chat_messages m
            JOIN topics t ON translate(lower(m.content), 'ığüşöçİ', 'igusoci') LIKE '%' || t.pattern || '%'
            WHERE m.store_id = ? AND m.role = 'user' AND m.created_at >= ? AND m.created_at < ?
            GROUP BY t.topic, t.kind
            ORDER BY messages DESC, t.topic
            LIMIT ?
        SQL, [...array_merge(...$topics), $store->id, $start, $end, $limit]);

        $totals = DB::selectOne(<<<'SQL'
            SELECT COUNT(*) AS messages, COUNT(DISTINCT conversation_id) AS conversations
            FROM chat_messages WHERE store_id = ? AND role = 'user' AND created_at >= ? AND created_at < ?
        SQL, [$store->id, $start, $end]);

        return [
            'toplam_mesaj' => (int) $totals->messages,
            'toplam_sohbet' => (int) $totals->conversations,
            'konular' => array_map(fn (object $row) => ['konu' => $row->topic, 'tur' => $row->kind, 'mesaj' => (int) $row->messages,
                'sohbet' => (int) $row->conversations], $rows),
        ];
    }

    private function minGroup(): int
    {
        return max(1, (int) config('services.mcp.min_group', 2));
    }

    private function safe(string $text): string
    {
        return mb_substr($this->masker->mask(trim($text)), 0, 80);
    }
}
