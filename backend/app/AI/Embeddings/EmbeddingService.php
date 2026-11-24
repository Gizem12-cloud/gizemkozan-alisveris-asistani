<?php

namespace App\AI\Embeddings;

use Illuminate\Support\Facades\Cache;

// Mimari revizyon 4 (2026-11-24): gömme işlerinin tek kapısı. Toplu işler küçük partilerle (Ollama demo ile paylaşılıyor);
// sorgu vektörü önbellekte (aynı cümle tekrar gömülmez — "kışın sıcak tutan" gibi sık sorgular).
class EmbeddingService
{
    public function __construct(private readonly EmbeddingModel $model)
    {
    }

    public function modelName(): string
    {
        return $this->model->name();
    }

    public function enabled(): bool
    {
        return (bool) config('services.ai.embeddings.enabled', true);
    }

    /**
     * @param  list<string>  $texts
     * @param  (callable(int $done, int $total): void)|null  $progress
     * @return list<list<float>>
     */
    public function embedMany(array $texts, ?callable $progress = null): array
    {
        $size = max(1, (int) config('services.ai.embeddings.batch_size', 8));
        $vectors = [];

        foreach (array_chunk(array_values($texts), $size) as $batch) {
            array_push($vectors, ...$this->model->embed($batch));
            if ($progress !== null) {
                $progress(count($vectors), count($texts));
            }
        }

        return $vectors;
    }

    /** @return list<float> */
    public function embedQuery(string $text): array
    {
        $text = trim($text);
        $key = 'embedding:'.$this->model->name().':'.hash('sha256', $text);

        return Cache::remember($key, now()->addDay(), fn () => $this->model->embed([$text])[0]);
    }
}
