<?php

namespace App\Search;

// pgvector metin biçimi: [0.1,0.2,…]. Bilimsel gösterim yerine sabit ondalık (pgvector ikisini de okur; okunabilirlik).
final class Vector
{
    /** @param list<float> $values */
    public static function literal(array $values): string
    {
        return '['.implode(',', array_map(fn (float $value) => rtrim(rtrim(sprintf('%.8F', $value), '0'), '.') ?: '0', $values)).']';
    }
}
