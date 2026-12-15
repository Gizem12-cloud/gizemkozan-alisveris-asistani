<?php

namespace Tests\Feature;

use App\AI\Skills\SkillRegistry;
use App\Models\Category;
use App\Models\ChatTrace;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

// Mimari revizyon 3 (2026-11-24): sistem isteminin talimatları resources/ai/skills/*.md'de; SkillRegistry mesaja, kanala ve
// kodun sinyallerine göre yalnız gerekenleri seçer; modele sadece seçilen skill'lerin araçları açılır.
class SkillRegistryTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://magaza-a.test';

    private const VISITOR = '0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90';

    private const PRODUCT_TOOLS = ['search_products', 'get_product', 'list_categories', 'check_stock'];

    private const CART_TOOLS = ['add_to_cart', 'remove_from_cart', 'get_cart'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_repository_skill_files_have_valid_front_matter(): void
    {
        $skills = app(SkillRegistry::class)->all();

        $this->assertSame(['magaza-bilgisi', 'sepet', 'temel', 'urun-arama'], collect($skills)->keys()->sort()->values()->all());
        foreach ($skills as $skill) {
            $this->assertNotSame('', $skill->when, $skill->name);
            $this->assertNotSame('', $skill->body, $skill->name);
        }
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function widgetSelections(): array
    {
        return [
            'selamlaşma → varsayılan ürün araması' => ['merhaba', ['temel', 'urun-arama'], self::PRODUCT_TOOLS],
            'açık uçlu öneri' => ['annem için doğum günü hediyesi önerir misin', ['temel', 'urun-arama'], self::PRODUCT_TOOLS],
            'sepet sözü (ekli)' => ['sepetimdekileri bir daha göster', ['temel', 'urun-arama', 'sepet'], [...self::PRODUCT_TOOLS, ...self::CART_TOOLS]],
            '"al" tam kelime' => ['bunu al', ['temel', 'urun-arama', 'sepet'], [...self::PRODUCT_TOOLS, ...self::CART_TOOLS]],
            '"alt giyim" sepet değil' => ['alt giyim', ['temel', 'urun-arama'], self::PRODUCT_TOOLS],
        ];
    }

    #[DataProvider('widgetSelections')]
    public function test_widget_selection_by_message(string $message, array $names, array $tools): void
    {
        $selection = app(SkillRegistry::class)->select($message, 'widget');

        $this->assertSame($names, $selection->names());
        $this->assertSame($tools, $selection->toolNames());
    }

    // Mimari revizyon 5: mağaza bilgisi talimatını kod seçer (StoreInfo); mesaja göre seçimde hiç çıkmaz.
    public function test_store_info_skill_is_never_selected_by_message(): void
    {
        $selection = app(SkillRegistry::class)->select('kargo ne kadar iade süresi kaç gün', 'widget', ['gosterilen_urunler']);

        $this->assertNotContains('magaza-bilgisi', $selection->names());
    }

    public function test_shown_products_signal_loads_cart_skill(): void
    {
        $selection = app(SkillRegistry::class)->select('ikincisi nasıl', 'widget', ['gosterilen_urunler']);

        $this->assertSame(['temel', 'urun-arama', 'sepet'], $selection->names());
        $this->assertStringContainsString('yalnızca bu sohbette gösterilen ürünlerin ID', $selection->instructions());
    }

    // Repo ayırma aşama 2 (2026-12-15, Gizem onaylı beklenti): site kanalı kalktı (girişli /api/chat yok); her skill
    // yalnız widget kanalında, site kanalında seçilecek skill yok.
    public function test_no_skill_belongs_to_the_removed_site_channel(): void
    {
        foreach (app(SkillRegistry::class)->all() as $skill) {
            $this->assertSame(['widget'], $skill->channels, $skill->name);
        }

        $selection = app(SkillRegistry::class)->select('merhaba', 'site');

        $this->assertSame([], $selection->names());
        $this->assertSame([], $selection->toolNames());
    }

    public function test_instructions_keep_paragraphs_in_order_and_join_wrapped_lines(): void
    {
        $instructions = app(SkillRegistry::class)->select('merhaba', 'widget')->instructions();

        $this->assertStringStartsWith('Sen bir e-ticaret sitesinin müşteri asistanısın.', $instructions);
        $this->assertStringContainsString("Kısa ve net cevap verirsin.\n\nÜrün, kategori ve stok", $instructions);
        $this->assertStringContainsString('bilgisi üretmezsin', $instructions); // dosyadaki satır kırpması boşluk oldu
    }

    public function test_invalid_skill_files_fail_loudly(): void
    {
        $directory = storage_path('framework/testing/skills-'.Str::random(6));
        File::ensureDirectoryExists($directory);
        File::put("{$directory}/yanlis-ad.md", "---\nad: baska\nne_zaman: x\n---\nmetin\n");

        try {
            $this->expectException(RuntimeException::class);
            (new SkillRegistry($directory))->all();
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_unknown_front_matter_key_is_rejected(): void
    {
        $directory = storage_path('framework/testing/skills-'.Str::random(6));
        File::ensureDirectoryExists($directory);
        File::put("{$directory}/deneme.md", "---\nad: deneme\nne_zamn: yazım hatası\n---\nmetin\n");

        try {
            $this->expectExceptionMessage('geçersiz satır');
            (new SkillRegistry($directory))->all();
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_first_widget_turn_sends_only_product_tools_and_no_cart_rule(): void
    {
        $store = $this->createStore();
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->once()->andReturnUsing(function (array $messages, array $tools) use (&$sent) {
                $sent = ['messages' => $messages, 'tools' => $tools];

                return ['message' => ['role' => 'assistant', 'content' => 'Merhaba']];
            });
        });

        $this->chat($store, 'annem için doğum günü hediyesi önerir misin')->assertOk();

        $this->assertEqualsCanonicalizing(self::PRODUCT_TOOLS, array_column(array_column($sent['tools'], 'function'), 'name'));
        $this->assertStringContainsString('search_products aracında yalnızca tanımlı category_id', $sent['messages'][0]['content']);
        $this->assertStringNotContainsString('Sepet işlemleri müşterinin tarayıcısında', $sent['messages'][0]['content']);
        $this->assertSame(['temel', 'urun-arama'], ChatTrace::acrossStores()->sole()->skills);
    }

    public function test_after_products_were_shown_cart_tools_and_rule_are_sent(): void
    {
        $store = $this->createStore();
        $category = Category::create(['store_id' => $store->id, 'name' => 'Mont', 'slug' => 'mont', 'is_active' => true]);
        Product::create(['store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Kaban Mont', 'slug' => 'kaban', 'price' => 900,
            'stock' => 1, 'is_active' => true, 'external_id' => '10']);
        $sent = null;
        $this->mock(OllamaClient::class, function (MockInterface $mock) use (&$sent): void {
            $mock->shouldReceive('chat')->andReturnUsing(function (array $messages, array $tools) use (&$sent) {
                $sent = ['messages' => $messages, 'tools' => $tools];

                return ['message' => ['role' => 'assistant', 'content' => 'Tamam']];
            });
        });

        $first = $this->chat($store, 'mont göster')->assertOk();
        $this->assertNotEmpty($first->json('products'));

        $this->chat($store, 'bu ne zaman gelir', $first->json('conversation_id'))->assertOk();

        $this->assertEqualsCanonicalizing([...self::PRODUCT_TOOLS, ...self::CART_TOOLS], array_column(array_column($sent['tools'], 'function'), 'name'));
        $this->assertStringContainsString('Sepet işlemleri müşterinin tarayıcısında', $sent['messages'][0]['content']);
    }

    private function chat(Store $store, string $message, ?int $conversationId = null)
    {
        return $this->postJson('/api/widget/chat', array_filter([
            'store_key' => $store->public_key,
            'visitor_id' => self::VISITOR,
            'message' => $message,
            'conversation_id' => $conversationId,
        ]), ['Origin' => self::ORIGIN]);
    }

    private function createStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza '.Str::random(4), 'public_key' => Store::generatePublicKey(), 'is_active' => true, 'platform' => 'tsoft']);
        $store->origins()->create(['origin' => self::ORIGIN]);

        return $store;
    }
}
