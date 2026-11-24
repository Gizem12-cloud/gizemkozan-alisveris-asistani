<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\OllamaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

// Sprint Bölüm 1: chat:catalog-eval'de aynı sohbetin önceki mesajları ("before") ve yeni beklentiler: max_price,
// min_price, color (hafızanın son hali), follow_up (gösterilen sonuçlar üzerinde takip niyeti). Eski kayıtların
// sonucu değişmez (before yoksa her cümle yeni sohbetin ilk mesajı).
class CatalogEvalFollowUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_before_messages_build_memory_for_the_measured_sentence(): void
    {
        $store = $this->bagStore();
        $file = $this->evalFile([
            ['before' => ['çanta bakıyorum'], 'message' => 'bin lira altı olanlar',
                'expect' => ['category' => 'Aksesuar > Çanta', 'max_price' => 1000]],
            ['before' => ['çanta bakıyorum', 'bin lira altı olanlar'], 'message' => 'onlardan siyah olanı',
                'expect' => ['category' => 'Aksesuar > Çanta', 'color' => 'Siyah', 'max_price' => 1000, 'follow_up' => 'filter']],
            ['before' => ['çanta bakıyorum'], 'message' => 'bunların en ucuzu', 'expect' => ['follow_up' => 'cheapest']],
        ]);

        $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
            ->expectsOutputToContain('YANLIŞ: 0')
            ->expectsOutputToContain('Doğru: 3/3')
            ->assertSuccessful();
    }

    public function test_wrong_price_and_follow_up_expectations_are_reported(): void
    {
        $store = $this->bagStore();
        $file = $this->evalFile([
            // Önceki mesaj yok: kart gösterilmedi, takip niyeti ölçülmez (bot: yok).
            ['message' => 'bunların en ucuzu', 'expect' => ['follow_up' => 'cheapest']],
            ['message' => 'bin lira altı çanta', 'expect' => ['max_price' => 2000]],
        ]);

        $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $file])
            ->expectsOutputToContain('beklenen takip: cheapest · bot: yok')
            ->expectsOutputToContain('beklenen üst fiyat: 2000 · bot: 1000')
            ->expectsOutputToContain('YANLIŞ: 2')
            ->assertSuccessful();
    }

    public function test_invalid_before_and_new_keys_stop_before_running(): void
    {
        $store = $this->bagStore();

        foreach ([
            ['before' => 'çanta', 'message' => 'bin lira altı', 'expect' => ['max_price' => 1000]],
            ['message' => 'bin lira altı', 'expect' => ['max_price' => 'bin']],
            ['message' => 'siyah', 'expect' => ['color' => '']],
            ['message' => 'en ucuzu', 'expect' => ['follow_up' => 'ucuz']],
        ] as $case) {
            $this->artisan('chat:catalog-eval', ['store' => $store->id, 'file' => $this->evalFile([$case])])
                ->expectsOutputToContain('kayıt geçersiz')
                ->assertFailed();
        }
    }

    // Aksesuar > Çanta (3 ürün, biri siyah) ve Aksesuar > Şapka.
    private function bagStore(): Store
    {
        $store = Store::create(['name' => 'Mağaza A', 'public_key' => 'st_'.Str::lower(Str::random(24)), 'is_active' => true]);
        $aksesuar = Category::create(['store_id' => $store->id, 'name' => 'Aksesuar', 'slug' => 'aksesuar', 'is_active' => true]);
        $canta = Category::create(['store_id' => $store->id, 'name' => 'Çanta', 'slug' => 'canta', 'parent_id' => $aksesuar->id, 'is_active' => true]);
        Category::create(['store_id' => $store->id, 'name' => 'Şapka', 'slug' => 'sapka', 'parent_id' => $aksesuar->id, 'is_active' => true]);

        foreach ([['Deri Çanta', 1899.90, 'Siyah'], ['Kanvas Çanta', 899.90, 'Krem'], ['Zincir Çanta', 1299.90, 'Mor']] as [$name, $price, $color]) {
            Product::create([
                'store_id' => $store->id, 'category_id' => $canta->id, 'name' => $name, 'slug' => Str::slug($name),
                'description' => $name, 'price' => $price, 'stock' => 1, 'brand' => 'Nehir', 'color' => $color, 'is_active' => true,
            ]);
        }

        $this->mock(OllamaClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('chat'));

        return $store;
    }

    private function evalFile(array $cases): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eval').'.json';
        file_put_contents($path, json_encode($cases, JSON_UNESCAPED_UNICODE));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }
}
