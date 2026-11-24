<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

// Sprint Bölüm 5: zamanlayıcı — katalog senkronu saatlik, profil tazeleme saatlik, eski kayıt temizliği gece.
class ScheduledTasksTest extends TestCase
{
    use RefreshDatabase;

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    public function test_periodic_jobs_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn ($event) => [trim(Str::after($event->command, 'artisan'), " '\"") => $event->expression]);

        $this->assertSame('0 * * * *', $events['catalog:sync-all']);
        $this->assertSame('30 * * * *', $events['profiles:refresh']);
        $this->assertSame('30 3 * * *', $events['widget:prune']);
    }

    public function test_sync_all_syncs_active_stores_with_catalog_and_skips_others(): void
    {
        $json = $this->store('json', 'database/catalogs/demo-giyim.json');
        $this->store('json', null);                                  // konum yok: atlanır
        $this->store('json', 'database/catalogs/demo-giyim.json', active: false); // pasif: atlanır

        $this->artisan('catalog:sync-all')
            ->expectsOutputToContain('Atlandı')
            ->expectsOutputToContain('Senkronlanan mağaza: 1, başarısız: 0.')
            ->assertSuccessful();

        $this->assertGreaterThan(0, Product::where('store_id', $json->id)->count());
        $this->assertSame(1, Product::query()->distinct()->count('store_id'));
    }

    public function test_sync_all_reports_failure_but_continues(): void
    {
        $this->store('json', 'database/catalogs/olmayan.json');
        $ok = $this->store('json', 'database/catalogs/demo-giyim.json');

        $this->artisan('catalog:sync-all')
            ->expectsOutputToContain('Senkronlanan mağaza: 1, başarısız: 1.')
            ->assertFailed();

        $this->assertGreaterThan(0, Product::where('store_id', $ok->id)->count());
    }

    public function test_profiles_refresh_builds_missing_closes_finished_visits_and_drops_old(): void
    {
        Carbon::setTestNow('2026-11-22 12:00:00');
        $store = $this->store('json', null);
        WidgetEvent::create([
            'store_id' => $store->id, 'visitor_id' => self::VISITOR, 'session_key' => (string) Str::uuid(),
            'type' => 'page_view', 'page_type' => 'home', 'occurred_at' => now()->subMinutes(5),
        ]);
        $old = VisitorProfile::create([
            'store_id' => $store->id, 'profile_key' => 'visitor:eski', 'summary' => [], 'last_event_at' => now()->subDays(40),
        ]);

        $this->artisan('profiles:refresh')->assertSuccessful();

        $profile = VisitorProfile::where('profile_key', 'visitor:'.self::VISITOR)->first();
        $this->assertNotNull($profile);
        $this->assertNotNull($profile->summary['this_visit']);
        $this->assertNull($old->fresh());

        // Bir saat sonra ziyaret bitti: özet "bu ziyaret"i kapatır.
        Carbon::setTestNow(now()->addHour());
        $this->artisan('profiles:refresh')->assertSuccessful();
        $this->assertNull($profile->fresh()->summary['this_visit']);
    }

    public function test_prune_deletes_old_widget_data_only(): void
    {
        Carbon::setTestNow('2026-11-22 12:00:00');
        $store = $this->store('json', null);
        foreach ([100, 10] as $days) {
            WidgetEvent::create([
                'store_id' => $store->id, 'visitor_id' => self::VISITOR, 'session_key' => (string) Str::uuid(),
                'type' => 'page_view', 'occurred_at' => now()->subDays($days),
            ]);
        }
        $oldChat = $this->widgetChat($store, 200);
        $recentChat = $this->widgetChat($store, 5);
        $siteChat = ChatConversation::create(['user_id' => User::factory()->create()->id]);
        $siteChat->forceFill(['updated_at' => now()->subDays(400)])->save();

        $this->artisan('widget:prune', ['--dry-run' => true])->expectsOutputToContain('Silinecek olay: 1, silinecek widget sohbeti: 1')->assertSuccessful();
        $this->assertSame(2, WidgetEvent::count());

        $this->artisan('widget:prune')->assertSuccessful();

        $this->assertSame(1, WidgetEvent::count());
        $this->assertNull($oldChat->fresh());
        $this->assertNotNull($recentChat->fresh());
        $this->assertNotNull($siteChat->fresh());
    }

    private function store(string $platform, ?string $catalog, bool $active = true): Store
    {
        return Store::create([
            'name' => 'Mağaza '.Str::random(4), 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => $active,
            'platform' => $platform, 'catalog_url' => $catalog,
        ]);
    }

    private function widgetChat(Store $store, int $daysAgo): ChatConversation
    {
        $chat = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $message = $chat->messages()->create(['role' => 'user', 'content' => 'merhaba']);
        $message->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
        $chat->forceFill(['updated_at' => now()->subDays($daysAgo)])->save();

        return $chat;
    }
}
