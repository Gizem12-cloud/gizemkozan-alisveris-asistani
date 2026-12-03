<?php

namespace App\Search;

use App\Models\Product;
use App\Models\Store;

// Ada göre aramanın bugünkü, küçük Postgres uygulaması: her ad parçası adda geçmeli (kural: pattern()). ProductNameQuery::matches() ile aynı kural, SQL'de düzenli ifadeyle. Typesense'e geçince yerini alacak;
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

    // Parçalar sadece harf ve rakamdan oluşur (ProductNameQuery), düzenli ifadede kaçış gerekmez. ProductNameQuery::matches
    // ile aynı kural (G1): parça kendisi tam kelime ya da (≥ 4 harf) kelime başı; ekten arındırılmış kökleri tam kelime.
    private static function pattern(string $token): string
    {
        if (ctype_digit($token)) {
            return '\m'.$token.'\M';
        }

        $alternatives = [mb_strlen($token) >= ProductNameQuery::MIN_PREFIX_LENGTH ? $token : $token.'\M'];
        $stems = array_values(array_diff(ProductNameQuery::stemsOf($token), [$token]));
        if ($stems !== []) {
            $alternatives[] = '('.implode('|', $stems).')\M';
        }

        return '\m('.implode('|', $alternatives).')';
    }
}
