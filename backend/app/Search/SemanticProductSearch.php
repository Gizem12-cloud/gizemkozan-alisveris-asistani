<?php

namespace App\Search;

use App\AI\Embeddings\EmbeddingService;
use App\Models\Store;
use App\Services\TurkishText;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 4 (2026-11-24): hibrit ürün sıralaması — anlam (pgvector kosinüs benzerliği) + kelime (sorgunun içerik
// kelimelerinden kaçının kökü ürün metninde geçiyor). skor = VECTOR_WEIGHT · benzerlik + KEYWORD_WEIGHT · kelime oranı.
// Ham SQL olduğu için mağaza AÇIKÇA süzülür (global scope ham SQL'e uygulanmaz — KARARLAR → 1). Sadece aktif + stoklu.
class SemanticProductSearch
{
    public const VECTOR_WEIGHT = 0.8;

    public const KEYWORD_WEIGHT = 0.2;

    // Kelime puanında sayılmayan dolgu kelimeleri (normalize).
    private const FILLER = ['bir', 'sey', 'seyler', 'icin', 'olan', 'gibi', 've', 'ile', 'ya', 'da', 'de', 'mi', 'mu', 'bana', 'beni',
        'ben', 'bu', 'su', 'o', 'cok', 'daha', 'en', 'var', 'yok', 'lazim', 'istiyorum', 'ariyorum', 'bakiyorum', 'oner', 'onerir',
        'misin', 'musun', 'neler', 'ne', 'nasil', 'urun', 'urunler', 'tane', 'biraz'];

    public function __construct(private readonly EmbeddingService $embeddings)
    {
    }

    /**
     * @return list<array{product_id: int, similarity: float, keyword: float, score: float}> skora göre azalan
     */
    public function search(Store $store, string $query, int $candidates = 20): array
    {
        $vector = $this->embeddings->embedQuery($query);

        $rows = DB::select(<<<'SQL'
            SELECT e.product_id, e.text, 1 - (e.embedding <=> ?::vector) AS similarity
            FROM product_embeddings e
            JOIN products p ON p.id = e.product_id
            WHERE e.store_id = ? AND p.store_id = ? AND e.model = ? AND p.is_active = true AND p.stock > 0
            ORDER BY e.embedding <=> ?::vector, e.product_id
            LIMIT ?
        SQL, [Vector::literal($vector), $store->id, $store->id, $this->embeddings->modelName(), Vector::literal($vector), $candidates]);

        $terms = $this->terms($query);
        $results = [];

        foreach ($rows as $row) {
            $keyword = $this->keywordScore($terms, (string) $row->text);
            $similarity = (float) $row->similarity;
            $results[] = [
                'product_id' => (int) $row->product_id,
                'similarity' => round($similarity, 4),
                'keyword' => round($keyword, 4),
                'score' => round(self::VECTOR_WEIGHT * $similarity + self::KEYWORD_WEIGHT * $keyword, 4),
            ];
        }

        usort($results, fn (array $a, array $b) => $b['score'] <=> $a['score'] ?: $a['product_id'] <=> $b['product_id']);

        return $results;
    }

    // Sorgunun içerik kelimeleri: dolgu ve 3 harften kısa kelimeler çıkar.
    /** @return list<string> */
    public function terms(string $query): array
    {
        return array_values(array_unique(array_filter(
            TurkishText::words($query),
            fn (string $word) => mb_strlen($word) >= 3 && ! in_array($word, self::FILLER, true),
        )));
    }

    /** @param list<string> $terms */
    private function keywordScore(array $terms, string $text): float
    {
        if ($terms === []) {
            return 0.0;
        }

        $words = TurkishText::words($text);
        $stems = [];
        foreach ($words as $word) {
            foreach (TurkishText::stems($word) as $stem) {
                $stems[$stem] = true;
            }
        }

        // 3 harfli kökler sayılmaz ("kışın" → "kış" ↔ "Kısa" — ölçüm).
        $hits = 0;
        foreach ($terms as $term) {
            foreach (TurkishText::stems($term) as $stem) {
                if (mb_strlen($stem) >= 4 && isset($stems[$stem])) {
                    $hits++;
                    break;
                }
            }
        }

        return $hits / count($terms);
    }
}
