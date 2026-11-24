<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// Olay doğrulaması (mentor isteği, 2026-11-23 gece): widget:events-report son ziyaretçileri, üye / misafir ayrımını,
// olay türlerini, ürünlerin katalogda bulunma oranını (bulunmayanları), profil özetini ve önerileri gösterir; hiçbir
// kayıt değiştirmez. Olay paketi "üye" bayrağını (tarayıcının bildirdiği, doğrulanmamış) taşır; üye kimliği yazılmaz.
class WidgetEventsReportTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const MEMBER_VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    private const GUEST_VISITOR = '6b1c3f0e-2d4a-4e5b-8c7d-9a0b1c2d3e4f';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 20:00:00');
        $this->store = Store::create([
            'name' => 'Demo', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true, 'platform' => 'tsoft',
        ]);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
    }

    public function test_events_carry_an_unverified_member_flag_but_no_member_id(): void
    {
        $this->send(self::MEMBER_VISITOR, '55', [['type' => 'page_view', 'at' => now()->getTimestampMs(), 'page_type' => 'home']])->assertNoContent();
        $this->send(self::GUEST_VISITOR, null, [['type' => 'page_view', 'at' => now()->getTimestampMs(), 'page_type' => 'home']])->assertNoContent();

        $member = WidgetEvent::where('visitor_id', self::MEMBER_VISITOR)->first();
        $guest = WidgetEvent::where('visitor_id', self::GUEST_VISITOR)->first();
        $this->assertTrue($member->member_claimed);
        $this->assertNull($member->member_id); // trust_member_id kapalı: kimlik yazılmaz
        $this->assertFalse($guest->member_claimed);
    }

    public function test_report_shows_two_users_separately_with_catalog_match_and_profile(): void
    {
        $gomlek = Category::create(['store_id' => $this->store->id, 'external_id' => '346', 'name' => 'Gömlek', 'slug' => 'gomlek', 'is_active' => true]);
        $canta = Category::create(['store_id' => $this->store->id, 'external_id' => '350', 'name' => 'Çanta', 'slug' => 'canta', 'is_active' => true]);
        $this->product($gomlek, '780', 'Keten Gömlek', 799);
        $this->product($canta, '790', 'Deri Çanta', 1899);
        $this->product($canta, '791', 'Kanvas Çanta', 899);
        $now = now()->getTimestampMs();

        // Üye A gömleklere, misafir B çantalara baktı; B'nin bir olayı katalogda olmayan bir ürünle (999).
        $this->send(self::MEMBER_VISITOR, '55', [
            ['type' => 'category_view', 'at' => $now - 60_000, 'page_type' => 'category', 'category_id' => '346'],
            ['type' => 'product_view', 'at' => $now - 50_000, 'page_type' => 'product', 'product_id' => '780'],
            ['type' => 'add_to_cart', 'at' => $now - 40_000, 'product_id' => '780', 'quantity' => 1],
        ])->assertNoContent();
        $this->send(self::GUEST_VISITOR, null, [
            ['type' => 'category_view', 'at' => $now - 30_000, 'page_type' => 'category', 'category_id' => '350'],
            ['type' => 'product_view', 'at' => $now - 20_000, 'page_type' => 'product', 'product_id' => '790'],
            ['type' => 'product_view', 'at' => $now - 10_000, 'page_type' => 'product', 'product_id' => '999', 'product_code' => 'T999'],
        ])->assertNoContent();

        $eventsBefore = WidgetEvent::count();
        $profilesBefore = VisitorProfile::orderBy('id')->get(['id', 'summary', 'updated_at'])->toArray();

        $this->assertSame(0, Artisan::call('widget:events-report', ['--son' => 5]));
        $output = Artisan::output();

        // Sıra: son olayı en yeni olan önce (B).
        $this->assertMatchesRegularExpression('/1\. ziyaretçi 6b1c3f0e… .* misafir/u', $output);
        $this->assertMatchesRegularExpression('/2\. ziyaretçi 0f8e2c6a… .* üye \(tarayıcının bildirdiği, doğrulanmamış\)/u', $output);
        $this->assertStringContainsString('Türler: product_view 2, category_view 1', $output);
        $this->assertStringContainsString('Ürün eşleşmesi: 1/2 olay katalogda (%50) · katalogda bulunmayan: 999 (T999)', $output);
        $this->assertStringContainsString('Ürün eşleşmesi: 2/2 olay katalogda (%100)', $output);
        $this->assertStringContainsString('Deri Çanta', $output);
        $this->assertStringContainsString('Keten Gömlek', $output);
        $this->assertStringContainsString('Profil: Bu ziyarette:', $output);
        $this->assertStringContainsString('Öneri (', $output);
        // Tam ziyaretçi kimliği ve üye numarası yazılmaz.
        $this->assertStringNotContainsString(self::GUEST_VISITOR, $output);
        $this->assertStringNotContainsString(' 55', $output);

        // Salt okunur.
        $this->assertSame($eventsBefore, WidgetEvent::count());
        $this->assertSame($profilesBefore, VisitorProfile::orderBy('id')->get(['id', 'summary', 'updated_at'])->toArray());
    }

    public function test_report_with_no_events_says_so(): void
    {
        $this->assertSame(0, Artisan::call('widget:events-report'));
        $this->assertStringContainsString('Bu aralıkta olay yok', Artisan::output());
    }

    private function product(Category $category, string $externalId, string $name, float $price): Product
    {
        return Product::create([
            'store_id' => $this->store->id, 'external_id' => $externalId, 'category_id' => $category->id, 'name' => $name,
            'slug' => Str::slug($name), 'description' => $name, 'price' => $price, 'stock' => 1, 'brand' => 'Nehir', 'is_active' => true,
        ]);
    }

    private function send(string $visitor, ?string $memberId, array $events): TestResponse
    {
        return $this->postJson('/api/widget/events', array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => $visitor,
            'member_id' => $memberId,
            'sent_at' => now()->getTimestampMs(),
            'events' => $events,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }
}
