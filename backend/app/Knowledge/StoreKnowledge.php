<?php

namespace App\Knowledge;

use App\AI\Embeddings\EmbeddingService;
use App\Models\Store;
use App\Services\TurkishText;
use Illuminate\Support\Facades\DB;

// Mimari revizyon 5: soruya en ilgili bilgi sayfası parçaları (hibrit: vektör benzerliği + kelime oranı, ürün aramasıyla
// aynı ağırlıklar). Ham SQL — store_id açıkça.
class StoreKnowledge
{
    private const FILLER = ['bir', 'icin', 'olan', 've', 'ile', 'mi', 'mu', 'misiniz', 'musunuz', 'miyim', 'ne', 'nedir', 'nasil',
        'kac', 'kadar', 'zaman', 'var', 'yok', 'sizin', 'sizde', 'bana', 'ben', 'bu', 'su', 'o', 'da', 'de', 'acaba', 'lutfen'];

    public function __construct(private readonly EmbeddingService $embeddings)
    {
    }

    public function hasDocuments(Store $store): bool
    {
        return DB::table('store_documents')->where('store_id', $store->id)->where('model', $this->embeddings->modelName())->exists();
    }

    /** @return list<array{title: string, url: string, text: string, similarity: float, keyword: float, score: float}> */
    public function search(Store $store, string $question, int $limit = 4): array
    {
        $vector = \App\Search\Vector::literal($this->embeddings->embedQuery($question));
        $rows = DB::select(<<<'SQL'
            SELECT title, url, text, 1 - (embedding <=> ?::vector) AS similarity
            FROM store_documents
            WHERE store_id = ? AND model = ?
            ORDER BY embedding <=> ?::vector
            LIMIT 12
        SQL, [$vector, $store->id, $this->embeddings->modelName(), $vector]);

        $terms = array_values(array_filter(TurkishText::words($question), fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::FILLER, true)));
        $results = [];
        foreach ($rows as $row) {
            $keyword = $this->keyword($terms, $row->title.' '.$row->text);
            $results[] = ['title' => $row->title, 'url' => $row->url, 'text' => $row->text, 'similarity' => round((float) $row->similarity, 4),
                'keyword' => round($keyword, 4), 'score' => round(0.8 * (float) $row->similarity + 0.2 * $keyword, 4)];
        }

        usort($results, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($results, 0, $limit);
    }

    // Konu sözüne en uyan sayfa (bulunamadığında yönlendirme için): başlığında konu kökü geçen, yoksa iletişim / SSS.
    /** @return array{title: string, url: string}|null */
    public function pageFor(Store $store, string $question): ?array
    {
        $pages = DB::table('store_documents')->where('store_id', $store->id)->where('model', $this->embeddings->modelName())
            ->select('title', 'url')->distinct()->get();
        $words = TurkishText::words($question);

        foreach ($pages as $page) {
            $title = TurkishText::words($page->title);
            foreach ($words as $word) {
                foreach ($title as $titleWord) {
                    if (mb_strlen($word) >= 4 && mb_strlen($titleWord) >= 4 && (str_starts_with($word, mb_substr($titleWord, 0, 4)))) {
                        return ['title' => $page->title, 'url' => $page->url];
                    }
                }
            }
        }

        foreach (['sss', 'sorulan', 'iletisim', 'yardim'] as $fallback) {
            foreach ($pages as $page) {
                if (str_contains(TurkishText::normalize($page->title.' '.$page->url), $fallback)) {
                    return ['title' => $page->title, 'url' => $page->url];
                }
            }
        }

        return null;
    }

    /** @param list<string> $terms */
    private function keyword(array $terms, string $text): float
    {
        if ($terms === []) {
            return 0.0;
        }
        $stems = [];
        foreach (TurkishText::words($text) as $word) {
            foreach (TurkishText::stems($word) as $stem) {
                $stems[$stem] = true;
            }
        }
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
