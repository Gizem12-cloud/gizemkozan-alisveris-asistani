<?php

namespace App\Mcp\Tools;

use App\Chat\StoreInfo;
use App\Knowledge\StoreKnowledge;
use App\Models\Store;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('magaza_bilgisi_ara')]
#[Description('Mağazanın bilgi sayfalarında (teslimat, garanti ve iade, gizlilik, SSS, iletişim) soruya en ilgili parçaları kaynak sayfa adı ve bağlantısıyla döndürür (RAG bulma adımı). Cevabı sadece bu parçalara dayandır; bulunamadıysa uydurma.')]
#[IsReadOnly]
#[IsIdempotent]
class MagazaBilgisiAra extends StoreTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->storeSchema($schema) + ['soru' => $schema->string()->description('Ör. "iade süresi kaç gün"')->required()];
    }

    protected function run(Store $store, Request $request): Response|ResponseFactory
    {
        $question = trim((string) $request->get('soru'));
        if ($question === '') {
            return Response::error('soru gerekli.');
        }

        $knowledge = app(StoreKnowledge::class);
        if (! $knowledge->hasDocuments($store)) {
            return Response::error('Bu mağazanın bilgi sayfaları henüz okunmadı (artisan store:docs-sync '.$store->id.').');
        }

        $chunks = app(StoreInfo::class)->locate($store, $question);

        if ($chunks === []) {
            $page = $knowledge->pageFor($store, $question);

            return Response::structured(['bulundu' => false, 'oneri_sayfa' => $page,
                'not' => 'Bu bilgi mağazanın sayfalarında bulunamadı; uydurma, kullanıcıyı sayfaya yönlendir.']);
        }

        return Response::structured([
            'bulundu' => true,
            'parcalar' => array_map(fn (array $chunk) => ['sayfa' => $chunk['title'], 'baglanti' => $chunk['url'], 'metin' => $chunk['text'],
                'benzerlik' => $chunk['similarity']], $chunks),
        ]);
    }
}
