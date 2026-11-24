<?php

namespace App\Mcp\Tools;

use App\Models\Store;
use App\Services\ChatTools;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('urun_ara')]
#[Description('Mağazanın aktif ve stoktaki ürünlerinde arar (ad, kategori, marka, renk, fiyat). Kelimeyle bulunamazsa anlamsal (vektör) yedek. En çok 10 ürün.')]
#[IsReadOnly]
#[IsIdempotent]
class UrunAra extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema) + [
            'sorgu' => $schema->string()->description('Ürün adında aranacak söz, ör. "keten gömlek"'),
            'kategori_id' => $schema->integer()->description('kategori_agaci aracındaki kategori kimliği'),
            'marka' => $schema->string(),
            'renk' => $schema->string(),
            'min_fiyat' => $schema->number(),
            'max_fiyat' => $schema->number(),
        ];
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        $args = array_filter([
            'query' => $request->get('sorgu'),
            'category_id' => $request->get('kategori_id'),
            'brand' => $request->get('marka'),
            'color' => $request->get('renk'),
            'min_price' => $request->get('min_fiyat'),
            'max_price' => $request->get('max_fiyat'),
        ], fn ($value) => $value !== null && $value !== '');

        $result = app(ChatTools::class)->forStore($store)->execute('search_products', $args);

        if (! empty($result['error'])) {
            return Response::error($result['error']);
        }

        $base = $store->platform === 'tsoft' ? rtrim((string) $store->catalog_url, '/') : null;

        return Response::structured([
            'magaza' => $store->name,
            'urun_sayisi' => count($result['products']),
            'urunler' => array_map(fn (array $card) => [
                'id' => $card['id'],
                'ad' => $card['name'],
                'marka' => $card['brand'],
                'kategori' => $card['category'],
                'fiyat' => (float) $card['price'],
                'renk' => $card['color'],
                'sayfa' => $base !== null && ! empty($card['url']) ? $base.$card['url'] : null,
            ], $result['products']),
        ]);
    }
}
