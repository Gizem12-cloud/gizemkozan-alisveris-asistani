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

#[Name('analitik_sonucsuz_aramalar')]
#[Description('Sonuçsuz aramalar (toplu): sohbette ürün bulunamayan istekler ve mağaza arama kutusunda aynı ziyarette 30 dk içinde hiçbir ürüne bakılmayan aramalar. Bir söz ancak en az 2 farklı sohbette / ziyaretçide geçtiyse listelenir (tek kişinin cümlesi dönmez).')]
#[IsReadOnly]
#[IsIdempotent]
class AnalitikSonucsuzAramalar extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema) + $this->periodSchema($schema);
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        [$start, $end] = $this->period($request);

        return Response::structured([
            'magaza' => $store->name,
            'aralik' => $this->periodLabel($start, $end),
            'en_az_grup' => max(1, (int) config('services.mcp.min_group', 2)),
        ] + app(StoreAnalytics::class)->searchesWithoutResults($store, $start, $end, $this->limit($request)));
    }
}
