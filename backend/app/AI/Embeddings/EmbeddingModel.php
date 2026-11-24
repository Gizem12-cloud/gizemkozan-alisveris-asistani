<?php

namespace App\AI\Embeddings;

// Mimari revizyon 4 (2026-11-24): metni vektöre çeviren model (bugün Ollama bge-m3, 1024 boyut). Testlerde sahte uygulama
// bağlanır (gerçek Ollama'ya gidilmez — CLAUDE.md).
interface EmbeddingModel
{
    // Satırlarda saklanan model adı, ör. "bge-m3". Model değişince bütün vektörler yeniden gömülür (hash'e dahil).
    public function name(): string;

    public function dimensions(): int;

    /**
     * @param  list<string>  $texts
     * @return list<list<float>> aynı sırada
     */
    public function embed(array $texts): array;
}
