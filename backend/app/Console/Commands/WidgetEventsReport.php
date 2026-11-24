<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Tenancy\StoreContext;
use App\Models\WidgetEvent;
use App\Profile\ProfileBuilder;
use App\Profile\ProfileContextText;
use App\Profile\Recommendations;
use App\Widget\WidgetIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\Console\Formatter\OutputFormatter;

// Olay doğrulaması (mentor isteği, 2026-11-23 gece): olaylar doğru kaydediliyor mu, ziyaretçi takip edilebiliyor mu,
// veriler gerçekten mağazanın ürünlerinden mi geliyor — farklı kullanıcılarda. SALT OKUNUR: hiçbir tabloya yazmaz
// (profil bellekte kurulur — ProfileBuilder::summary; öneri mevcut profil kaydından okunur, yazılmaz).
//
// Son N ziyaretçi (son olay zamanına göre) için: kısaltılmış visitor_id, üye / misafir (tarayıcının bildirdiği,
// doğrulanmamış), ziyaret (oturum) sayısı, olay türlerine göre sayılar, olaylardaki ürünlerin / kategorilerin
// katalogda bulunma oranı (bulunmayanlar listelenir), profil özeti (modele giden kısa metin) ve bu profile göre öneriler.
// Kişisel veri yazmaz: arama metinleri zaten temizlenmiş (EventIngest::cleanQuery), üye kimliği gösterilmez.
class WidgetEventsReport extends Command
{
    protected $signature = 'widget:events-report
        {--son=5 : Son kaç ziyaretçi}
        {--magaza= : Sadece bu mağaza (ID)}
        {--gun=30 : Son kaç günün olayları}';

    protected $description = 'Son ziyaretçilerin olaylarını, ürün eşleşmesini, profil özetini ve önerileri gösterir (salt okunur)';

    public function handle(ProfileBuilder $builder, Recommendations $recommendations): int
    {
        $limit = max(1, min(50, (int) $this->option('son')));
        $since = Carbon::now()->subDays(max(1, (int) $this->option('gun')));
        $storeId = $this->option('magaza');

        // Mimari revizyon 1: ziyaretçi listesi mağazalar arası (bakım raporu, salt okunur); her ziyaretçinin ayrıntısı kendi
        // mağazasının bağlamında okunur.
        $visitors = WidgetEvent::acrossStores()
            ->whereNotNull('store_id')
            ->where('occurred_at', '>=', $since)
            ->when($storeId !== null, fn ($query) => $query->where('store_id', (int) $storeId))
            ->selectRaw('store_id, visitor_id, MAX(occurred_at) AS last_at')
            ->groupBy('store_id', 'visitor_id')
            ->orderByDesc('last_at')
            ->limit($limit)
            ->get();

        if ($visitors->isEmpty()) {
            $this->warn('Bu aralıkta olay yok. Çerez izni (analytics) verilmiş bir tarayıcıda mağazada gezinince olaylar gelir.');

            return self::SUCCESS;
        }

        $this->line("Son {$visitors->count()} ziyaretçi (son {$this->option('gun')} gün). Salt okunur — hiçbir kayıt değişmedi.");

        foreach ($visitors as $index => $row) {
            $store = Store::find($row->store_id);

            if ($store !== null) {
                app(StoreContext::class)->run($store, fn () => $this->visitor($index, $row, $store, $since, $builder, $recommendations));
            }
        }

        return self::SUCCESS;
    }

    private function visitor(int $index, object $row, Store $store, Carbon $since, ProfileBuilder $builder, Recommendations $recommendations): void
    {
        $events = WidgetEvent::query()
            ->where('store_id', $row->store_id)
            ->where('visitor_id', $row->visitor_id)
            ->where('occurred_at', '>=', $since)
            ->orderBy('occurred_at')
            ->get();

        $this->newLine();
        $this->info(($index + 1).'. ziyaretçi '.substr((string) $row->visitor_id, 0, 8).'… · mağaza '.$store->name
            .' · '.$this->memberLabel($events));
        $this->line('   Ziyaret (oturum): '.$events->pluck('session_key')->unique()->count()
            .' · olay: '.$events->count()
            .' · ilk: '.$events->first()->occurred_at->format('d.m H:i').' · son: '.$events->last()->occurred_at->format('d.m H:i'));
        $this->line('   Türler: '.$this->typeCounts($events));
        $this->productMatch($events);
        $this->categoryMatch($events);

        $summary = $builder->summary($store->id, null, (string) $row->visitor_id);
        $text = $summary !== null ? ProfileContextText::from($summary) : null;
        $this->line('   Profil: '.OutputFormatter::escape($text ?? '(özet çıkmadı — ürün / kategori olayı yok)'));

        $picked = $recommendations->forIdentity(new WidgetIdentity($store, (string) $row->visitor_id), 3);
        $products = array_map(fn (array $card) => $card['name'].' — '.($picked['reasons'][$card['id']] ?? ''), $picked['products']);
        $this->line('   Öneri ('.($picked['source'] === 'profile' ? 'profilden' : 'popüler / yeni').'): '
            .OutputFormatter::escape($products === [] ? '(yok)' : implode(' | ', $products)));
    }

    // Tarayıcının bildirdiği (doğrulanmamış): olay paketlerinden biri "üye" dediyse üye.
    private function memberLabel(Collection $events): string
    {
        $claims = $events->pluck('member_claimed')->filter(fn ($value) => $value !== null);

        if ($claims->isEmpty()) {
            return 'üye / misafir bilinmiyor (eski olaylar)';
        }

        return $claims->contains(true)
            ? ($claims->contains(false) ? 'misafir → üye (bu tarayıcıda giriş yapıldı; doğrulanmamış)' : 'üye (tarayıcının bildirdiği, doğrulanmamış)')
            : 'misafir';
    }

    private function typeCounts(Collection $events): string
    {
        $counts = $events->countBy('type');

        return collect(WidgetEvent::TYPES)
            ->filter(fn (string $type) => ($counts[$type] ?? 0) > 0)
            ->map(fn (string $type) => "{$type} {$counts[$type]}")
            ->implode(', ');
    }

    // Ürün içeren olaylarda ürün kimliği bu mağazanın kataloğunda bulundu mu (EventIngest çözer; bulunamazsa product_id boş).
    private function productMatch(Collection $events): void
    {
        $withProduct = $events->filter(fn (WidgetEvent $event) => $event->product_external_id !== null);

        if ($withProduct->isEmpty()) {
            $this->line('   Ürün: ürünlü olay yok');

            return;
        }

        $found = $withProduct->filter(fn (WidgetEvent $event) => $event->product_id !== null)->count();
        $missing = $withProduct->filter(fn (WidgetEvent $event) => $event->product_id === null)
            ->map(fn (WidgetEvent $event) => $event->product_external_id.($event->product_code ? " ({$event->product_code})" : ''))
            ->unique()
            ->values();
        $percent = (int) round($found * 100 / $withProduct->count());

        $this->line("   Ürün eşleşmesi: {$found}/{$withProduct->count()} olay katalogda (%{$percent})"
            .($missing->isEmpty() ? '' : ' · katalogda bulunmayan: '.OutputFormatter::escape($missing->implode(', '))));

        $names = $withProduct->filter(fn (WidgetEvent $event) => $event->product !== null)
            ->map(fn (WidgetEvent $event) => $event->product->name)
            ->unique()
            ->take(5);
        if ($names->isNotEmpty()) {
            $this->line('   Ürünler: '.OutputFormatter::escape($names->implode(', ')));
        }
    }

    private function categoryMatch(Collection $events): void
    {
        $withCategory = $events->filter(fn (WidgetEvent $event) => $event->category_external_id !== null);

        if ($withCategory->isEmpty()) {
            return;
        }

        $found = $withCategory->filter(fn (WidgetEvent $event) => $event->category_id !== null)->count();
        $missing = $withCategory->filter(fn (WidgetEvent $event) => $event->category_id === null)->pluck('category_external_id')->unique()->values();

        $this->line("   Kategori eşleşmesi: {$found}/{$withCategory->count()} olay katalogda"
            .($missing->isEmpty() ? '' : ' · bulunmayan: '.OutputFormatter::escape($missing->implode(', '))));
    }
}
