<?php

namespace Tests\Feature;

use App\Chat\ModelContext;
use App\Models\Category;
use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Sprint Bölüm 2: sohbet geçmişi. "Geçmiş" listesi ve seçilen sohbetin mesajları; girişli üyede sohbetler üyeyle
// (cihazlar arası), değilse ziyaretçiyle eşleşir; giriş yapınca ziyaretçinin sohbetleri üyeye bağlanır ve çıkıştan
// sonra o tarayıcıda görünmez. Modele giden geçmiş bütçeli, sığmayan kısım kodla özetlenir.
class WidgetHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';
    private const OTHER_VISITOR = '6b1c3f0e-2d4a-4e5b-8c7d-9a0b1c2d3e4f';

    public function test_list_shows_only_this_visitors_conversations_newest_first(): void
    {
        $store = $this->createStore();
        $old = $this->conversation($store, self::VISITOR, null, ['kazak var mı', 'Hangisi?'], '-2 hours');
        $new = $this->conversation($store, self::VISITOR, null, ['çanta bakıyorum', 'Buldum.'], '-5 minutes');
        $this->conversation($store, self::OTHER_VISITOR, null, ['başkasının sohbeti']);
        $this->conversation($this->createStore('https://magaza-b.test'), self::VISITOR, null, ['başka mağaza']);
        ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]); // mesajsız: listelenmez

        $this->historyPost($store, '/api/widget/history')
            ->assertOk()
            ->assertJsonCount(2, 'conversations')
            ->assertJsonPath('conversations.0.id', $new->id)
            ->assertJsonPath('conversations.0.title', 'çanta bakıyorum')
            ->assertJsonPath('conversations.0.message_count', 2)
            ->assertJsonPath('conversations.1.id', $old->id);
    }

    public function test_show_returns_messages_with_current_product_cards(): void
    {
        $store = $this->createStore();
        $product = $this->product($store, 'Deri Çanta');
        $conversation = $this->conversation($store, self::VISITOR, null, ['çanta bakıyorum']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Buldum.', 'product_ids' => [$product->id]]);

        $this->historyPost($store, "/api/widget/history/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation_id', $conversation->id)
            ->assertJsonPath('platform', 'tsoft')
            ->assertJsonPath('messages.0.content', 'çanta bakıyorum')
            ->assertJsonPath('messages.1.products.0.id', $product->id)
            ->assertJsonPath('messages.1.products.0.name', 'Deri Çanta');
    }

    public function test_other_visitors_conversation_is_not_found(): void
    {
        $store = $this->createStore();
        $conversation = $this->conversation($store, self::OTHER_VISITOR, null, ['başkasının sohbeti']);

        $this->historyPost($store, "/api/widget/history/{$conversation->id}")->assertNotFound();
    }

    public function test_member_sees_conversations_from_another_device_and_continues_there(): void
    {
        $this->trustMemberIds(); // bayrak açıkken davranış (imzalı üye kimliği gelince)
        $store = $this->createStore();
        $onPhone = $this->conversation($store, self::OTHER_VISITOR, '1234', ['telefondan çanta bakıyorum']);
        $this->forbidOllama();

        // Dizüstünde (başka ziyaretçi kimliği) aynı üye.
        $this->historyPost($store, '/api/widget/history', memberId: '1234')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $onPhone->id);

        $this->chatPost($store, 'sepetimde ne var', $onPhone->id, memberId: '1234')
            ->assertOk()
            ->assertJsonPath('conversation_id', $onPhone->id);

        // Girişsiz aynı dizüstü: üyenin sohbeti görünmez.
        $this->historyPost($store, '/api/widget/history')->assertOk()->assertJsonCount(0, 'conversations');
        $this->chatPost($store, 'sepetimde ne var', $onPhone->id)->assertNotFound();
    }

    public function test_guest_conversations_are_linked_to_member_on_login_and_hidden_after_logout(): void
    {
        $this->trustMemberIds(); // bayrak açıkken davranış (imzalı üye kimliği gelince)
        $store = $this->createStore();
        $guest = $this->conversation($store, self::VISITOR, null, ['girişten önce']);

        $this->historyPost($store, '/api/widget/history', memberId: '1234')
            ->assertOk()
            ->assertJsonPath('conversations.0.id', $guest->id);
        $this->assertSame('1234', $guest->fresh()->member_id);

        // Ortak bilgisayar: çıkıştan sonra (ya da başka üye girince) bağlanmış sohbet bu tarayıcıda görünmez.
        $this->historyPost($store, '/api/widget/history')->assertOk()->assertJsonCount(0, 'conversations');
        $this->historyPost($store, '/api/widget/history', memberId: '9999')->assertOk()->assertJsonCount(0, 'conversations');
        $this->assertSame('1234', $guest->fresh()->member_id);
    }

    public function test_new_chat_of_logged_in_member_is_stored_with_member_id(): void
    {
        $this->trustMemberIds(); // bayrak açıkken davranış (imzalı üye kimliği gelince)
        $store = $this->createStore();
        $this->forbidOllama();

        $id = $this->chatPost($store, 'sepetimde ne var', null, memberId: '1234')->assertOk()->json('conversation_id');

        $this->assertSame('1234', ChatConversation::find($id)->member_id);
    }

    public function test_member_id_is_ignored_when_not_trusted(): void
    {
        config(['services.widget.trust_member_id' => false]);
        $store = $this->createStore();
        $onPhone = $this->conversation($store, self::OTHER_VISITOR, '1234', ['telefondan']);
        $guest = $this->conversation($store, self::VISITOR, null, ['girişsiz']);

        $this->historyPost($store, '/api/widget/history', memberId: '1234')
            ->assertOk()
            ->assertJsonCount(1, 'conversations')
            ->assertJsonPath('conversations.0.id', $guest->id);
        $this->assertNull($guest->fresh()->member_id);
        $this->assertNotNull($onPhone);
    }

    public function test_invalid_member_id_is_rejected(): void
    {
        $store = $this->createStore();

        $this->historyPost($store, '/api/widget/history', memberId: 'a@b.com')->assertStatus(422);
        $this->chatPost($store, 'merhaba', null, memberId: str_repeat('1', 65))->assertStatus(422);
    }

    public function test_history_requires_registered_origin(): void
    {
        $store = $this->createStore();

        $this->postJson('/api/widget/history', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR],
            ['Origin' => 'https://baska-site.test'])->assertForbidden();
    }

    public function test_model_gets_budgeted_history_and_a_summary_of_older_messages(): void
    {
        $store = $this->createStore();
        $conversation = $this->conversation($store, self::VISITOR, null, []);
        for ($i = 1; $i <= 15; $i++) {
            $conversation->messages()->create(['role' => 'user', 'content' => "eski soru {$i} ".str_repeat('x', 150)]);
            $conversation->messages()->create(['role' => 'assistant', 'content' => "eski cevap {$i}"]);
        }

        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent = $messages;

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam']];
            });
        });

        $this->chatPost($store, 'teşekkürler', $conversation->id)->assertOk();

        $history = array_slice($sent, 1);
        $this->assertLessThanOrEqual(ModelContext::MAX_MESSAGES, count($history));
        $this->assertLessThanOrEqual(ModelContext::MESSAGE_BUDGET + ModelContext::MAX_MESSAGE_CHARS,
            array_sum(array_map(fn (array $m) => mb_strlen($m['content']), $history)));
        $this->assertSame('teşekkürler', end($history)['content']);
        $this->assertSame('system', $sent[0]['role']);
        $this->assertStringContainsString('Konuşmanın önceki kısmının özeti', $sent[0]['content']);
        $this->assertStringContainsString('eski soru 1 ', $sent[0]['content']);
    }

    public function test_short_conversation_goes_to_model_without_summary(): void
    {
        $store = $this->createStore();
        $conversation = $this->conversation($store, self::VISITOR, null, ['merhaba', 'Merhaba!']);
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent = $messages;

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam']];
            });
        });

        $this->chatPost($store, 'teşekkürler', $conversation->id)->assertOk();

        $this->assertSame(['merhaba', 'Merhaba!', 'teşekkürler'], array_column(array_slice($sent, 1), 'content'));
        $this->assertStringNotContainsString('özeti', $sent[0]['content']);
    }

    private function trustMemberIds(): void
    {
        config(['services.widget.trust_member_id' => true]);
    }

    private function createStore(string $origin = self::ORIGIN): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }

    // Mesajlar sırayla user/assistant; son mesajın zamanı $at.
    private function conversation(Store $store, string $visitor, ?string $member, array $messages, string $at = 'now'): ChatConversation
    {
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => $visitor, 'member_id' => $member]);

        foreach ($messages as $i => $content) {
            $message = $conversation->messages()->create(['role' => $i % 2 === 0 ? 'user' : 'assistant', 'content' => $content]);
            $message->forceFill(['created_at' => now()->modify($at)])->save();
        }

        return $conversation;
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::create(['store_id' => $store->id, 'name' => 'Çanta', 'slug' => 'canta', 'is_active' => true]);

        return Product::create([
            'store_id' => $store->id, 'external_id' => '901', 'category_id' => $category->id, 'name' => $name,
            'slug' => Str::slug($name), 'description' => $name, 'price' => 1899.90, 'stock' => 1, 'brand' => 'Nehir', 'is_active' => true,
        ]);
    }

    private function historyPost(Store $store, string $path, ?string $memberId = null): TestResponse
    {
        return $this->postJson($path, array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'member_id' => $memberId,
        ]), ['Origin' => $store->origins()->value('origin')]);
    }

    private function chatPost(Store $store, string $message, ?int $conversationId, ?string $memberId = null): TestResponse
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'member_id' => $memberId,
            'conversation_id' => $conversationId,
            'message' => $message,
        ]), ['Origin' => $store->origins()->value('origin')]);
    }

    private function forbidOllama(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));
    }
}
