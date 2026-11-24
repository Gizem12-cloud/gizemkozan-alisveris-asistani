<?php

namespace Tests\Feature;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

// Kişisel veri (inceleme, 2026-10-21): müşteri sohbete e-posta, telefon, T.C. no ya da kod yazarsa mesaj maskeli
// kaydedilir, modele maskeli gider, hafızaya (last_message) maskeli yazılır.
class ChatPersonalDataMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';
    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';
    private const SECRETS = ['ayse@ornek.com', '0532 123 45 67', '10000000146', '482913'];

    public function test_message_is_stored_and_sent_to_model_masked(): void
    {
        $store = $this->createStore();
        $sentToModel = [];
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sentToModel): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$sentToModel) {
                $sentToModel[] = json_encode($messages, JSON_UNESCAPED_UNICODE);

                return ['message' => ['role' => 'assistant', 'content' => 'Bu konuda yardımcı olamıyorum.']];
            });
        });

        $message = 'e-postam ayse@ornek.com, telefonum 0532 123 45 67, tc 10000000146, kod 482913';
        $response = $this->widgetPost($store, $message)->assertOk();

        $stored = ChatMessage::where('role', 'user')->value('content');
        $this->assertSame('e-postam [e-posta gizlendi], telefonum [telefon gizlendi], tc [kimlik no gizlendi], kod [kod gizlendi]', $stored);

        $this->assertNotEmpty($sentToModel);
        $context = json_encode(ChatConversation::find($response->json('conversation_id'))->context, JSON_UNESCAPED_UNICODE);
        foreach (self::SECRETS as $secret) {
            foreach ($sentToModel as $request) {
                $this->assertStringNotContainsString($secret, $request);
            }
            $this->assertStringNotContainsString($secret, (string) $context);
            $this->assertStringNotContainsString($secret, json_encode(ChatMessage::pluck('content'), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_code_only_message_is_stored_masked(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Anlayamadım.'],
        ]));

        $this->widgetPost($store, '482913')->assertOk();

        $this->assertSame('[kod gizlendi]', ChatMessage::where('role', 'user')->value('content'));
    }

    public function test_price_search_is_stored_as_written(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['role' => 'assistant', 'content' => 'Tamam.'],
        ]));

        $this->widgetPost($store, '20000 TL altı telefon')->assertOk();

        $this->assertSame('20000 TL altı telefon', ChatMessage::where('role', 'user')->value('content'));
    }

    private function widgetPost(Store $store, string $message)
    {
        return $this->postJson('/api/widget/chat', [
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => $message,
        ], ['Origin' => self::ORIGIN]);
    }

    private function createStore(): Store
    {
        $store = Store::create([
            'name' => 'Mağaza '.Str::random(4),
            'public_key' => 'st_'.Str::lower(Str::random(24)),
            'is_active' => true,
            'platform' => 'tsoft',
        ]);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
