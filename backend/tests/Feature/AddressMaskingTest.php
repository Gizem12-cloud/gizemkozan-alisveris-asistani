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
use Mockery\MockInterface;
use Tests\TestCase;

// Gün işi G6 (2026-12-01): backend maskeleyicisi widget'la aynı adres işareti kuralıyla işaretli adres parçasını kayıt, model
// ve iz için "[adres bilgisi]" yapar (widget dışından gelen mesajlara karşı). "[ad]" ve "[adres bilgisi]" yer tutucuları
// kelimeye bakan adımlarda sayılmaz. Tek başına il / ilçe, "sipariş no:", "daire etek" maskelenmez.
class AddressMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-adres.test';

    public function test_address_marker_rule(): void
    {
        $masker = new PersonalDataMasker;

        $this->assertSame('[adres bilgisi]; kargo ne zaman?', $masker->mask('Moda Mah. Lale Sok. No:7 34710 Kadıköy; kargo ne zaman?'));
        $this->assertSame('[adres bilgisi]', $masker->mask('adresim Bağdat Caddesi No 12 Daire 3'));
        $this->assertSame('[adres bilgisi]', $masker->mask('LALE SOKAĞI 5'));
        foreach (['sipariş no: 12345 nerede', 'daire etek var mı', '3 kat daha ucuz mu', 'İstanbul Kadıköy', 'mahallemizde kargo şubesi var mı?'] as $text) {
            $expected = str_starts_with($text, 'mahalle') ? '[adres bilgisi]?' : $text;
            $this->assertSame($expected, $masker->mask($text), $text);
        }
        $this->assertSame('  iade  ', PersonalDataMasker::withoutPlaceholders('[ad] iade [adres bilgisi]'));
    }

    public function test_widget_message_with_address_is_masked_for_record_model_and_trace(): void
    {
        Http::preventStrayRequests();
        config(['services.chat.router' => 'intent']);
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);
        $sent = [];
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages) use (&$sent) {
                $sent[] = json_encode($messages, JSON_UNESCAPED_UNICODE);

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam.']];
            });
        });

        $this->postJson('/api/widget/chat', ['store_key' => $store->public_key, 'visitor_id' => '6f7a8b9c-0d1e-4f2a-9b3c-4d5e6f7a8b90',
            'message' => 'Bağdat Caddesi No 12 Daire 3 adresine teslim edilir mi?'], ['Origin' => self::ORIGIN])->assertOk();

        $this->assertSame('[adres bilgisi]?', ChatMessage::acrossStores()->where('role', 'user')->sole()->content);
        foreach ($sent as $payload) {
            $this->assertStringNotContainsString('Bağdat', $payload);
        }
        foreach (ChatTrace::acrossStores()->pluck('input_summary') as $summary) {
            $this->assertStringNotContainsString('Bağdat', (string) $summary);
        }
    }
}
