<?php

namespace App\Search;

use App\Models\Product;
use App\Models\Store;

// Ada göre aramanın bugünkü, küçük Postgres uygulaması: her ad parçası adda kelime başı olarak geçmeli (sayılar tam
// kelime). ProductNameQuery::matches() ile aynı kural, SQL'de düzenli ifadeyle. Typesense'e geçince yerini alacak;
// bilerek büyütülmüyor (CLAUDE.md → arama Typesense'e taşınıyor).
class PostgresProductNameSearch implements ProductNameSearch
{
    public function find(Store $store, ProductNameQuery $query, int $limit = 5): array
    {
        if ($query->isEmpty()) {
            return [];
        }

        $builder = Product::where('store_id', $store->id)->where('is_active', true);

        foreach ($query->tokens() as $token) {
            $builder->whereRaw(self::NAME.' ~ ?', [self::pattern($token)]);
        }

        return $builder->orderBy('id')->limit($limit)->pluck('id')->all();
    }

    public function knownTokens(Store $store, ProductNameQuery $query): ProductNameQuery
    {
        $known = array_filter($query->tokens(), fn (string $token) => Product::where('store_id', $store->id)
            ->where('is_active', true)
            ->whereRaw(self::NAME.' ~ ?', [self::pattern($token)])
            ->exists());

        return $query->only($known);
    }

    private const NAME = "translate(lower(name), 'ığüşöç', 'igusoc')";

    // Parçalar sadece harf ve rakamdan oluşur (ProductNameQuery), düzenli ifadede kaçış gerekmez.
    private static function pattern(string $token): string
    {
        return ctype_digit($token)
            ? '\m'.$token.'\M'
            : '\m('.implode('|', ProductNameQuery::stemsOf($token)).')';
    }
}
