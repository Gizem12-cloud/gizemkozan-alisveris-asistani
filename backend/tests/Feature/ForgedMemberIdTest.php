<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Models\VisitorProfile;
use App\Models\WidgetEvent;
use App\Profile\Recommendations;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Bağımsız inceleme (2026-11-22): üye kimliği (MEMBER_INFO.ID) tarayıcıdan gelir ve doğrulanmaz. Varsayılan ayarda
// (services.widget.trust_member_id = false) uydurulmuş bir member_id ile başkasının sohbetini okumak ya da profiline
// yazmak mümkün olmamalı: erişim ve yazım sadece ziyaretçi kimliğiyle.
class ForgedMemberIdTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VICTIM = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';
    private const ATTACKER = '6b1c3f0e-2d4a-4e5b-8c7d-9a0b1c2d3e4f';
    private const VICTIM_MEMBER = '1234';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-22 12:00:00');
        $this->store = Store::create([
            'name' => 'Mağaza A', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true, 'platform' => 'tsoft',
        ]);
        $this->store->origins()->create(['origin' => self::ORIGIN]);
    }

    public function test_member_id_is_not_trusted_by_default(): void
    {
        $this->assertFalse(config('services.widget.trust_member_id'));
    }

    public function test_forged_member_id_cannot_list_or_open_victims_conversations(): void
    {
        // Kurbanın sohbetleri: biri üye kimliğiyle (bayrak açıkken yazılmış eski kayıt), biri ziyaretçi sohbeti.
        $memberChat = $this->chat(self::VICTIM, self::VICTIM_MEMBER, 'adresim Ankara, siparişim nerede');
        $guestChat = $this->chat(self::VICTIM, null, 'kırmızı elbise');

        $this->send('/api/widget/history', self::ATTACKER, self::VICTIM_MEMBER)
            ->assertOk()
            ->assertJsonCount(0, 'conversations');

        foreach ([$memberChat, $guestChat] as $chat) {
            $this->send("/api/widget/history/{$chat->id}", self::ATTACKER, self::VICTIM_MEMBER)->assertNotFound();
        }
    }

    public function test_forged_member_id_cannot_continue_victims_conversation(): void
    {
        $memberChat = $this->chat(self::VICTIM, self::VICTIM_MEMBER, 'siparişim nerede');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->send('/api/widget/chat', self::ATTACKER, self::VICTIM_MEMBER, ['conversation_id' => $memberChat->id, 'message' => 'önceki mesajlarım?'])
            ->assertNotFound();

        $this->assertSame(1, $memberChat->messages()->count());
    }

    public function test_history_matches_only_visitor_id_even_with_member_id(): void
    {
        $own = $this->chat(self::ATTACKER, null, 'kendi sohbetim');
        $this->chat(self::VICTIM, null, 'kurbanın sohbeti');

        $this->send('/api/widget/history', self::ATTACKER, self::VICTIM_MEMBER)
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $own->id);
    }

    public function test_forged_member_id_does_not_link_or_write_to_victims_profile(): void
    {
        // Kurbanın üye profili (bayrak açıkken oluşmuş) ve ziyaretçi olayları.
        WidgetEvent::create([
            'store_id' => $this->store->id, 'visitor_id' => self::VICTIM, 'session_key' => (string) Str::uuid(),
            'type' => 'page_view', 'page_type' => 'home', 'occurred_at' => now()->subMinutes(5),
        ]);
        $victimProfile = VisitorProfile::create([
            'store_id' => $this->store->id, 'profile_key' => 'member:'.self::VICTIM_MEMBER, 'member_id' => self::VICTIM_MEMBER,
            'summary' => ['events_count' => 7], 'events_count' => 7, 'last_event_at' => now()->subDay(),
        ]);

        $this->send('/api/widget/events', self::ATTACKER, self::VICTIM_MEMBER, [
            'sent_at' => now()->getTimestampMs(),
            'events' => [['type' => 'search', 'at' => now()->getTimestampMs(), 'query' => 'saldırganın araması']],
        ])->assertNoContent();

        // Olay sadece saldırganın ziyaretçi kimliğiyle, üyesiz yazıldı; profili de ziyaretçi profili.
        $this->assertSame([null], WidgetEvent::where('visitor_id', self::ATTACKER)->pluck('member_id')->all());
        $this->assertNotNull(VisitorProfile::where('profile_key', 'visitor:'.self::ATTACKER)->first());
        // Kurbanın üye profili ve olayları değişmedi.
        $this->assertSame(7, $victimProfile->fresh()->events_count);
        $this->assertSame(['events_count' => 7], $victimProfile->fresh()->summary);
        $this->assertSame([null], WidgetEvent::where('visitor_id', self::VICTIM)->pluck('member_id')->all());
    }

    public function test_forged_member_id_on_chat_does_not_link_conversations(): void
    {
        $attackerGuest = $this->chat(self::ATTACKER, null, 'merhaba');
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $id = $this->send('/api/widget/chat', self::ATTACKER, self::VICTIM_MEMBER, ['message' => 'sepetimde ne var'])
            ->assertOk()
            ->json('conversation_id');

        $this->assertNull(ChatConversation::find($id)->member_id);
        $this->assertNull($attackerGuest->fresh()->member_id);
    }

    public function test_forged_member_id_does_not_reveal_victims_products_in_recommendations(): void
    {
        $category = Category::create(['store_id' => $this->store->id, 'name' => 'Çanta', 'slug' => 'canta', 'is_active' => true]);
        $secret = Product::create([
            'store_id' => $this->store->id, 'external_id' => 'NH-0001', 'category_id' => $category->id, 'name' => 'Gizli Çanta',
            'slug' => 'gizli-canta', 'description' => 'x', 'price' => 1899.90, 'stock' => 1, 'brand' => 'Nehir', 'is_active' => true,
        ]);
        VisitorProfile::create([
            'store_id' => $this->store->id, 'profile_key' => 'member:'.self::VICTIM_MEMBER, 'member_id' => self::VICTIM_MEMBER,
            'summary' => ['abandoned' => [['id' => $secret->id, 'external_id' => 'NH-0001', 'name' => 'Gizli Çanta', 'visitor_id' => self::ATTACKER]],
                'overall' => ['categories' => [['id' => $category->id]]], 'purchased' => []],
            'events_count' => 1, 'last_event_at' => now(),
        ]);

        $response = $this->send('/api/widget/recommendations', self::ATTACKER, self::VICTIM_MEMBER)->assertOk();

        // Kurbanın profili okunmadı: kaynak popüler, "sepetine eklemiştin" yok.
        $response->assertJsonPath('source', 'popular');
        $this->assertNotContains(Recommendations::REASON_ABANDONED, (array) $response->json('reasons'));
    }

    private function chat(string $visitor, ?string $member, string $message): ChatConversation
    {
        $chat = ChatConversation::create(['store_id' => $this->store->id, 'visitor_id' => $visitor, 'member_id' => $member]);
        $chat->messages()->create(['role' => 'user', 'content' => $message]);

        return $chat;
    }

    private function send(string $path, string $visitor, ?string $member, array $extra = []): TestResponse
    {
        return $this->postJson($path, array_filter([
            'store_key' => $this->store->public_key,
            'visitor_id' => $visitor,
            'member_id' => $member,
            ...$extra,
        ], fn ($value) => $value !== null), ['Origin' => self::ORIGIN]);
    }
}
