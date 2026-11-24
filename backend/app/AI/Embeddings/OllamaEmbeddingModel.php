<?php

namespace App\AI\Embeddings;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Mimari revizyon 4: Ollama'nın /api/embed ucu (bge-m3). Ollama demo yığınıyla paylaşılıyor: istekler küçük partiler
// hâlinde (services.ai.embeddings.batch_size) gelir; keep_alive kısa — model bellekte gereğinden uzun kalmasın.
final class OllamaEmbeddingModel implements EmbeddingModel
{
    public function name(): string
    {
        return (string) config('services.ai.embeddings.model');
    }

    public function dimensions(): int
    {
        return (int) config('services.ai.embeddings.dimensions');
    }

    public function embed(array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        $response = Http::timeout((int) config('services.ai.embeddings.timeout_seconds', 60))
            ->post(rtrim((string) config('services.ollama.url'), '/').'/api/embed', [
                'model' => $this->name(),
                'input' => array_values($texts),
                'truncate' => true,
                'keep_alive' => '5m',
            ])
            ->throw();

        $vectors = $response->json('embeddings');

        if (! is_array($vectors) || count($vectors) !== count($texts)) {
            throw new RuntimeException('Ollama embed cevabı beklenen sayıda vektör içermiyor.');
        }

        foreach ($vectors as $vector) {
            if (! is_array($vector) || count($vector) !== $this->dimensions()) {
                throw new RuntimeException('Vektör boyutu '.$this->dimensions().' değil (model: '.$this->name().').');
            }
        }

        return array_map(fn (array $vector) => array_map('floatval', $vector), $vectors);
    }
}
