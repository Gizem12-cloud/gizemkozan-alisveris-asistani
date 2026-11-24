<?php

namespace Tests\Feature;

use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterWidgetStoreCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_registers_store_with_normalized_origins_and_prints_tracking_code(): void
    {
        $this->artisan('widget:store-add', [
            'name' => 'Lokal T-Soft',
            '--origin' => ['https://Local.TSoft.biz/', 'http://localhost:5173'],
            '--widget-url' => 'https://ornek.ngrok-free.dev',
        ])
            ->expectsOutputToContain('https://ornek.ngrok-free.dev/api/widget/widget.js')
            ->expectsOutputToContain('ngrok-skip-browser-warning')
            ->assertSuccessful();

        $store = Store::sole();
        $this->assertSame('Lokal T-Soft', $store->name);
        $this->assertTrue($store->is_active);
        $this->assertStringStartsWith('st_', $store->public_key);
        $this->assertEqualsCanonicalizing(
            ['https://local.tsoft.biz', 'http://localhost:5173'],
            $store->origins()->pluck('origin')->all()
        );
    }

    public function test_command_refuses_origin_already_registered_to_another_store(): void
    {
        $this->artisan('widget:store-add', [
            'name' => 'Birinci',
            '--origin' => ['https://magaza.test'],
            '--widget-url' => 'https://ornek.ngrok-free.dev',
        ])->assertSuccessful();

        $this->artisan('widget:store-add', [
            'name' => 'İkinci',
            '--origin' => ['https://magaza.test'],
            '--widget-url' => 'https://ornek.ngrok-free.dev',
        ])->assertFailed();

        $this->assertSame(1, Store::count()); // yarım kayıt kalmadı
    }
}