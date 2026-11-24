<?php

namespace App\Mcp\Tools;

use App\Mcp\StoreAnalytics;
use App\Models\Store;
use App\Tenancy\StoreContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

// Mimari revizyon 6 (2026-11-24): MCP araçlarının ortak tabanı — HEPSİ SALT OKUMA ve MAĞAZA BAZLI.
//   - Mağaza "magaza" parametresinden (yoksa services.mcp.default_store); aktif olmayan / olmayan mağaza → hata.
//   - Araç gövdesi o mağazanın bağlamında (StoreContext::run) çalışır: Eloquent sorguları başka mağazayı ve sitenin
//     (store_id NULL) satırlarını göremez; ham SQL'ler store_id'yi açıkça alır.
//   - Gün aralığı: "gun" (son N gün, 1-365, varsayılan 30) ya da "baslangic" / "bitis" (YYYY-AA-GG).
abstract class StoreTool extends Tool
{
    abstract protected function run(Store $store, Request $request): Response|ResponseFactory;

    final public function handle(Request $request): Response|ResponseFactory
    {
        try {
            $request->validate([
                'magaza' => 'nullable|integer|min:1',
                'gun' => 'nullable|integer|min:1|max:365',
                'baslangic' => 'nullable|date_format:Y-m-d',
                'bitis' => 'nullable|date_format:Y-m-d|after_or_equal:baslangic',
                'limit' => 'nullable|integer|min:1|max:50',
            ]);
        } catch (ValidationException $e) {
            return Response::error('Geçersiz parametre: '.implode(' ', $e->validator->errors()->all()));
        }

        $id = $request->get('magaza') ?? config('services.mcp.default_store');
        $store = $id !== null ? Store::where('is_active', true)->find((int) $id) : null;

        if ($store === null) {
            return Response::error($id === null
                ? 'magaza parametresi gerekli (mağaza kimliği).'
                : "Mağaza bulunamadı ya da aktif değil: {$id}");
        }

        return app(StoreContext::class)->run($store, fn () => $this->run($store, $request));
    }

    /** @return array<string, mixed> */
    protected function storeSchema(JsonSchema $schema): array
    {
        return ['magaza' => $schema->integer()->min(1)->description('Mağaza kimliği (store id). Verilmezse sunucunun varsayılan mağazası.')];
    }

    /** @return array<string, mixed> */
    protected function periodSchema(JsonSchema $schema): array
    {
        return [
            'gun' => $schema->integer()->min(1)->max(365)->description('Son kaç gün (varsayılan 30). baslangic verilirse yok sayılır.'),
            'baslangic' => $schema->string()->description('Aralığın ilk günü, YYYY-AA-GG (isteğe bağlı).'),
            'bitis' => $schema->string()->description('Aralığın son günü (dahil), YYYY-AA-GG (isteğe bağlı; yoksa bugün).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('En çok kaç satır (varsayılan 10).'),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function period(Request $request): array
    {
        return StoreAnalytics::period($request->get('gun') !== null ? (int) $request->get('gun') : null, $request->get('baslangic'), $request->get('bitis'));
    }

    protected function limit(Request $request, int $default = 10): int
    {
        return (int) ($request->get('limit') ?? $default);
    }

    /** @return array{baslangic: string, bitis: string} */
    protected function periodLabel(Carbon $start, Carbon $end): array
    {
        return ['baslangic' => $start->toDateTimeString(), 'bitis' => $end->toDateTimeString()];
    }
}
