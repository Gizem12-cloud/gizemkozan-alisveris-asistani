<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use App\Profile\ProfileBuilder;
use App\Profile\VisitorProfiles;
use App\Tenancy\StoreContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// Sprint Bölüm 4-5: profiller olay geldikçe yenilenir; bu komut (zamanlayıcı saatlik) geride kalanları tazeler:
//   - olayı olup profili olmayan ya da profilden yeni olayı olan ziyaretçi/üyeler (olay ucunda yenileme kaçtıysa),
//   - "bu ziyaret"i bitmiş profiller (son olay 30 dk'dan eski ama özet hâlâ açık ziyaret gösteriyor),
//   - son olayı ProfileBuilder::WINDOW_DAYS günden eski profiller silinir (özetlenecek olay kalmadı).
class RefreshVisitorProfiles extends Command
{
    protected $signature = 'profiles:refresh {--all : Son 30 günde olayı olan bütün profilleri yeniden kur}';

    protected $description = 'Ziyaretçi/üye profillerini olaylardan tazeler (zamanlayıcı: saatlik)';

    public function handle(VisitorProfiles $profiles): int
    {
        $now = Carbon::now();
        $since = $now->copy()->subDays(ProfileBuilder::WINDOW_DAYS);

        // Profil anahtarı başına son olay zamanı (üye varsa üye, yoksa ziyaretçi).
        // Mimari revizyon 1: anahtar listesi bütün mağazalardan (bakım); her profil kendi mağazasının bağlamında kurulur.
        $keys = WidgetEvent::acrossStores()
            ->whereNotNull('store_id')
            ->where('occurred_at', '>=', $since)
            ->selectRaw("store_id, member_id, CASE WHEN member_id IS NULL THEN visitor_id::text ELSE NULL END AS visitor_key, MAX(occurred_at) AS last_at")
            ->groupBy('store_id', 'member_id', 'visitor_key')
            ->get();

        $existing = VisitorProfile::acrossStores()->get(['store_id', 'profile_key', 'updated_at', 'summary'])
            ->keyBy(fn (VisitorProfile $profile) => $profile->store_id.'|'.$profile->profile_key);

        $refreshed = 0;
        $stores = [];
        foreach ($keys as $row) {
            $key = $row->member_id !== null ? 'member:'.$row->member_id : 'visitor:'.strtolower((string) $row->visitor_key);
            $profile = $existing->get($row->store_id.'|'.$key);
            $lastAt = Carbon::parse($row->last_at);

            $stale = $this->option('all')
                || $profile === null
                || $profile->updated_at->lt($lastAt)
                || (($profile->summary['this_visit'] ?? null) !== null && $lastAt->diffInMinutes($now, true) >= 30);

            $store = $stores[$row->store_id] ??= Store::find($row->store_id);

            if ($stale && $store !== null) {
                app(StoreContext::class)->run($store, fn () => $profiles->refreshKey($store->id, $row->member_id, $row->member_id === null ? $row->visitor_key : null));
                $refreshed++;
            }
        }

        $deleted = VisitorProfile::acrossStores()->where('last_event_at', '<', $since)->delete();

        $this->info("Yenilenen profil: {$refreshed}, silinen eski profil: {$deleted}.");

        return self::SUCCESS;
    }
}
