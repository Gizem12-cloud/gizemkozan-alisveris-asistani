<?php

namespace App\Mcp\Tools;

use App\Mcp\StoreAnalytics;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analitik_sepete_eklenen')]
#[Description('Seçilen gün aralığında sepete en çok eklenen ürünler (toplu: ekleme, adet, farklı ziyaretçi; kişisel veri yok).')]
#[IsReadOnly]
#[IsIdempotent]
class AnalitikSepeteEklenen extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema) + $this->periodSchema($schema);
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        [$start, $end] = $this->period($request);
        $analytics = app(StoreAnalytics::class);

        return Response::structured([
            'magaza' => $store->name,
            'aralik' => $this->periodLabel($start, $end),
            'urunler' => $analytics->addedToCart($store, $start, $end, $this->limit($request)),
            'katalogda_eslesmeyen_olay' => $analytics->unmatchedEvents($store, 'add_to_cart', $start, $end),
        ]);
    }
}
