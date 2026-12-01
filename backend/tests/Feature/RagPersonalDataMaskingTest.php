<?php

namespace Tests\Feature;

use App\Guardrails\PersonalDataMasker;
use App\Models\ChatMessage;
use App\Models\ChatTrace;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

// Gece işi H5 (2026-12-01): mağaza bilgisi (RAG) dalında modele, kayda ve chat_traces'e giden kullanıcı metni maskeli.
// Maskenin yer tutucuları konu tespitinde, bulmada ve kapsama hesabında sayılmaz: cevap ve kaynak, aynı sorunun kişisel
// verisiz hâliyle aynı sayfadan gelir. Gerçek Ollama'ya ve gerçek mağazaya gidilmez.
class RagPersonalDataMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWER = 'Ürünü teslim aldığın tarihten itibaren 14 gün içinde iade edebilirsin.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.ai.rag.min_similarity' => 0.1]);
    }

    public function test_rag_sends_masked_message_to_model_trace_and_record_and_answers_from_same_page(): void
    {
        $store = $this->syncedJsonStore();
        $sent = [];
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->twice()->andReturnUsing(function (array $messages) use (&$sent) {
                $sent[] = $messages;

                return ['message' => ['role' => 'assistant', 'content' => self::ANSWER]];
            });
        });

        $plain = $this->chat($store, 'iade süresi kaç gün', 'a1b2c3d4-0000-4000-8000-000000000001');
        $withData = $this->chat($store, 'iade süresi kaç gün, telefonum 0532 123 45 67, e-postam deneme@ornek.com', 'a1b2c3d4-0000-4000-8000-000000000002');

        $plain->assertOk();
        $withData->assertOk();
        $this->assertSame($plain->json('reply'), $withData->json('reply'));
        $this->assertSame($plain->json('sources'), $withData->json('sources'));
        $this->assertSame('Garanti ve İade Koşulları', $withData->json('sources.0.title'));

        $userToModel = collect($sent[1])->where('role', 'user')->pluck('content')->implode("\n");
        $this->assertStringNotContainsString('0532', $userToModel);
        $this->assertStringNotContainsString('deneme@ornek.com', $userToModel);
        $this->assertStringContainsString(PersonalDataMasker::PHONE, $userToModel);
        $this->assertStringContainsString(PersonalDataMasker::EMAIL, $userToModel);

        $trace = ChatTrace::acrossStores()->orderByDesc('id')->first();
        $this->assertSame('store_info', $trace->purpose);
        $this->assertStringNotContainsString('0532', $trace->input_summary);
        $this->assertStringNotContainsString('deneme@ornek.com', $trace->input_summary);
        $this->assertStringContainsString(PersonalDataMasker::PHONE, $trace->input_summary);

        $stored = ChatMessage::acrossStores()->where('role', 'user')->pluck('content')->implode("\n");
        $this->assertStringNotContainsString('0532', $stored);
        $this->assertStringNotContainsString('deneme@ornek.com', $stored);
    }

    public function test_placeholders_are_not_counted_as_topic_or_coverage_words(): void
    {
        $this->assertSame(' iade  ', PersonalDataMasker::withoutPlaceholders(' iade '.PersonalDataMasker::PHONE));
        $this->assertSame('kargo', PersonalDataMasker::withoutPlaceholders('kargo'));
    }

    private function syncedJsonStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true,
            'platform' => 'json', 'catalog_url' => 'database/catalogs/demo-giyim.json']);
        $store->origins()->create(['origin' => 'https://magaza-rag.test']);
        $this->artisan('store:docs-sync', ['store' => $store->id])->assertSuccessful();

        return $store;
    }

    private function chat(Store $store, string $message, string $visitor): TestResponse
    {
        return $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => $visitor, 'message' => $message],
            ['Origin' => 'https://magaza-rag.test']);
    }
}
