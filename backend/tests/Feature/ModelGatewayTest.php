<?php

namespace Tests\Feature;

use App\AI\ChatModel;
use App\AI\ModelBudgetExceeded;
use App\AI\ModelGateway;
use App\AI\ModelRequest;
use App\AI\ModelUnavailable;
use App\AI\OllamaChatModel;
use App\Models\ChatConversation;
use App\Models\ChatTrace;
use App\Models\Store;
use App\Services\OllamaClient;
use App\Tenancy\StoreContext;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery\MockInterface;
use Tests\TestCase;

// Mimari revizyon 2 (2026-11-24): ChatModel arayüzü + Ollama uygulaması + ModelGateway (zaman aşımı, tekrar deneme,
// istem / günlük token bütçesi) + chat_traces. Model hiçbir testte gerçek Ollama'ya gitmez (OllamaClient mock'lanır).
class ModelGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.ai.retries' => 1,
            'services.ai.retry_delay_ms' => 0,
            'services.ai.max_prompt_tokens' => 6000,
            'services.ai.max_output_tokens' => 512,
            'services.ai.timeout_seconds' => 45,
            'services.ai.daily_token_budget' => 2000000,
        ]);
    }

    public function test_success_records_trace_with_tokens_tool_names_and_store(): void
    {
        $store = $this->createStore();
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()->andReturn([
            'message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['function' => ['name' => 'search_products', 'arguments' => ['query' => 'gömlek']]],
            ]],
            'prompt_eval_count' => 812,
            'eval_count' => 21,
        ]));

        $reply = app(StoreContext::class)->run($store, fn () => app(ModelGateway::class)->chat(
            new ModelRequest([['role' => 'system', 'content' => 'Sistem'], ['role' => 'user', 'content' => 'gömlek göster']], [], $conversation->id)
        ));

        $this->assertSame([['name' => 'search_products', 'arguments' => ['query' => 'gömlek']]], $reply->toolCalls);
        $trace = ChatTrace::acrossStores()->sole();
        $this->assertSame($store->id, $trace->store_id);
        $this->assertSame($conversation->id, $trace->conversation_id);
        $this->assertSame('ollama:'.config('services.ollama.model'), $trace->model);
        $this->assertSame('tool_calls', $trace->outcome);
        $this->assertSame(['search_products'], $trace->tool_calls);
        $this->assertSame(812, $trace->prompt_tokens);
        $this->assertSame(21, $trace->output_tokens);
        $this->assertSame(1, $trace->attempts);
        $this->assertGreaterThan(0, $trace->prompt_chars);
        $this->assertStringStartsWith('gömlek göster | mesaj=2 araç=0', $trace->input_summary);
    }

    public function test_trace_summary_is_masked_and_does_not_contain_system_text(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn(['message' => ['content' => 'Tamam']]));

        app(ModelGateway::class)->chat(new ModelRequest([
            ['role' => 'system', 'content' => 'Sayfa bağlamı: gizli-sistem-metni'],
            ['role' => 'user', 'content' => 'numaram 0532 123 45 67, e-postam ali@ornek.com'],
        ]));

        $summary = ChatTrace::acrossStores()->sole()->input_summary;
        $this->assertStringNotContainsString('0532', $summary);
        $this->assertStringNotContainsString('ali@ornek.com', $summary);
        $this->assertStringContainsString('[telefon gizlendi]', $summary);
        $this->assertStringNotContainsString('gizli-sistem-metni', $summary);
        $this->assertSame('ok', ChatTrace::acrossStores()->sole()->outcome);
    }

    public function test_timeout_is_not_retried_and_recorded_as_timeout(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andThrow(new ConnectionException('cURL error 28: Operation timed out')));

        try {
            app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'merhaba']]));
            $this->fail('ModelUnavailable bekleniyordu');
        } catch (ModelUnavailable $e) {
            $this->assertSame('timeout', $e->outcome);
        }

        $trace = ChatTrace::acrossStores()->sole();
        $this->assertSame('timeout', $trace->outcome);
        $this->assertSame(1, $trace->attempts);
        $this->assertStringContainsString('timed out', $trace->error);
    }

    public function test_connection_refused_is_retried_once_then_succeeds(): void
    {
        $calls = 0;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$calls): void {
            $mock->shouldReceive('chat')->twice()->andReturnUsing(function () use (&$calls) {
                if (++$calls === 1) {
                    throw new ConnectionException('cURL error 7: Failed to connect to host.docker.internal port 11434: Connection refused');
                }

                return ['message' => ['content' => 'Merhaba']];
            });
        });

        $reply = app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'merhaba']]));

        $this->assertSame('Merhaba', $reply->content);
        $this->assertSame(2, ChatTrace::acrossStores()->sole()->attempts);
        $this->assertSame('ok', ChatTrace::acrossStores()->sole()->outcome);
    }

    public function test_503_is_retried_but_500_is_not(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->twice()
            ->andThrow(new RequestException(new Response(new Psr7Response(503, [], 'busy')))));

        $this->expectException(ModelUnavailable::class);

        try {
            app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));
        } finally {
            $this->assertSame(2, ChatTrace::acrossStores()->sole()->attempts);
        }
    }

    public function test_500_is_not_retried(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andThrow(new RequestException(new Response(new Psr7Response(500, [], 'model error')))));

        $this->expectException(ModelUnavailable::class);
        app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));
    }

    public function test_retries_can_be_turned_off(): void
    {
        config(['services.ai.retries' => 0]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andThrow(new ConnectionException('Connection refused')));

        $this->expectException(ModelUnavailable::class);
        app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));
    }

    public function test_limits_reach_ollama_as_timeout_and_num_predict(): void
    {
        config(['services.ai.timeout_seconds' => 12, 'services.ai.max_output_tokens' => 128]);
        $seen = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$seen): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages, array $tools, array $options) use (&$seen) {
                $seen = $options;

                return ['message' => ['content' => 'ok']];
            });
        });

        app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));

        $this->assertSame(['timeout' => 12, 'num_predict' => 128], $seen);
    }

    public function test_prompt_budget_drops_oldest_history_but_keeps_system_and_last_user_message(): void
    {
        config(['services.ai.max_prompt_tokens' => 120]);
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent = $messages;

                return ['message' => ['content' => 'ok']];
            });
        });

        $messages = [['role' => 'system', 'content' => 'Sistem metni']];
        foreach (range(1, 6) as $i) {
            $messages[] = ['role' => $i % 2 ? 'user' : 'assistant', 'content' => "eski mesaj {$i} ".str_repeat('x', 80)];
        }
        $messages[] = ['role' => 'user', 'content' => 'son soru'];

        app(ModelGateway::class)->chat(new ModelRequest($messages));

        $this->assertSame('system', $sent[0]['role']);
        $this->assertSame('son soru', end($sent)['content']);
        $this->assertLessThan(count($messages), count($sent));
        $this->assertLessThanOrEqual(120, \App\AI\TokenEstimator::tokens($sent));
        // Atılanlar en eskiler: kalan geçmiş, sondaki mesajlardır.
        $this->assertStringStartsWith('eski mesaj 6', $sent[count($sent) - 2]['content']);
    }

    public function test_daily_budget_of_store_blocks_the_call_and_widget_gets_friendly_reply(): void
    {
        config(['services.ai.daily_token_budget' => 1000]);
        Carbon::setTestNow('2026-11-24 10:00:00');
        $store = $this->createStore();
        ChatTrace::create(['store_id' => $store->id, 'model' => 'ollama:x', 'outcome' => 'ok', 'prompt_tokens' => 950, 'output_tokens' => 60]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $response = $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => 'bugün hava nasıl'],
            ['Origin' => self::ORIGIN]);

        $response->assertOk()->assertJsonPath('reply', 'Şu an cevap veremiyorum, birazdan tekrar dener misin?');
        $this->assertSame('budget_exceeded', ChatTrace::acrossStores()->latest('id')->first()->outcome);
    }

    public function test_yesterdays_usage_and_other_stores_usage_do_not_count(): void
    {
        config(['services.ai.daily_token_budget' => 1000]);
        Carbon::setTestNow('2026-11-24 10:00:00');
        $store = $this->createStore();
        $old = ChatTrace::create(['store_id' => $store->id, 'model' => 'ollama:x', 'outcome' => 'ok', 'prompt_tokens' => 5000]);
        $old->forceFill(['created_at' => now()->subDay()])->save();
        ChatTrace::create(['store_id' => $this->createStore('https://magaza-b.test')->id, 'model' => 'ollama:x', 'outcome' => 'ok', 'prompt_tokens' => 5000]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()->andReturn(['message' => ['content' => 'ok']]));

        app(StoreContext::class)->run($store, fn () => app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']])));

        $this->assertSame('ok', ChatTrace::acrossStores()->latest('id')->first()->outcome);
    }

    public function test_budget_exceeded_exception_type(): void
    {
        config(['services.ai.daily_token_budget' => 1]);
        ChatTrace::create(['model' => 'ollama:x', 'outcome' => 'ok', 'prompt_tokens' => 10]);
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->expectException(ModelBudgetExceeded::class);
        app(ModelGateway::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));
    }

    public function test_widget_model_turn_writes_trace_in_store_context(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->once()
            ->andReturn(['message' => ['content' => 'Merhaba'], 'prompt_eval_count' => 300, 'eval_count' => 5]));

        $response = $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => 'bugün hava nasıl'],
            ['Origin' => self::ORIGIN]);

        $response->assertOk();
        $trace = ChatTrace::acrossStores()->sole();
        $this->assertSame($store->id, $trace->store_id);
        $this->assertSame($response->json('conversation_id'), $trace->conversation_id);
        $this->assertSame('chat', $trace->purpose);
    }

    public function test_code_decided_turn_writes_no_trace(): void
    {
        $store = $this->createStore();
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => self::VISITOR, 'message' => 'sepetimde ne var'],
            ['Origin' => self::ORIGIN])->assertOk();

        $this->assertSame(0, ChatTrace::acrossStores()->count());
    }

    public function test_string_tool_arguments_are_decoded_by_ollama_model(): void
    {
        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldReceive('chat')->andReturn([
            'message' => ['content' => '', 'tool_calls' => [['function' => ['name' => 'get_product', 'arguments' => '{"product_id": 7}']]]],
        ]));

        $reply = app(OllamaChatModel::class)->chat(new ModelRequest([['role' => 'user', 'content' => 'a']]));

        $this->assertSame([['name' => 'get_product', 'arguments' => ['product_id' => 7]]], $reply->toolCalls);
    }

    public function test_unsupported_driver_is_rejected(): void
    {
        config(['services.ai.driver' => 'openai']);

        $this->expectException(InvalidArgumentException::class);
        app(ChatModel::class);
    }

    public function test_prune_removes_old_traces_and_conversation_delete_cascades(): void
    {
        Carbon::setTestNow('2026-11-24 12:00:00');
        config(['services.widget.retention.conversations_days' => 180]);
        $store = $this->createStore();
        $conversation = ChatConversation::create(['store_id' => $store->id, 'visitor_id' => self::VISITOR]);
        $old = ChatTrace::create(['store_id' => $store->id, 'model' => 'm', 'outcome' => 'ok']);
        $old->forceFill(['created_at' => now()->subDays(200)])->save();
        $recent = ChatTrace::create(['store_id' => $store->id, 'model' => 'm', 'outcome' => 'ok']);
        $ofConversation = ChatTrace::create(['conversation_id' => $conversation->id, 'model' => 'm', 'outcome' => 'ok']);

        $this->assertSame($store->id, $ofConversation->store_id); // mağaza sohbetten
        $this->artisan('widget:prune')->expectsOutputToContain('silinen model izi: 1')->assertSuccessful();

        $this->assertNull(ChatTrace::acrossStores()->find($old->id));
        $this->assertNotNull(ChatTrace::acrossStores()->find($recent->id));

        $conversation->delete();
        $this->assertNull(ChatTrace::acrossStores()->find($ofConversation->id));
    }

    private function createStore(string $origin = self::ORIGIN): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => $origin]);

        return $store;
    }
}
