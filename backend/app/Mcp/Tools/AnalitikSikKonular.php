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

#[Name('analitik_sik_konular')]
#[Description('Sohbetlerde sık geçen konular (toplu): mağazanın kategorileri ve kargo, iade, ödeme, beden, indirim gibi konular; konu başına mesaj ve sohbet sayısı, dönemdeki toplam mesaj / sohbet. Mesaj metni dönmez.')]
#[IsReadOnly]
#[IsIdempotent]
class AnalitikSikKonular extends StoreTool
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
        ] + app(StoreAnalytics::class)->frequentTopics($store, $start, $end, $this->limit($request)));
    }
}
