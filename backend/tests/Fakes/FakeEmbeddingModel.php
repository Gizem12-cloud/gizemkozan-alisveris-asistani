<?php

namespace Tests\Fakes;

use App\AI\Embeddings\EmbeddingModel;
use App\Services\TurkishText;

// Mimari revizyon 4: testlerin gömme modeli — gerçek Ollama'ya gidilmez (CLAUDE.md). Deterministik "kelime torbası":
// her kelimenin kökleri 1024 boyuta özetle dağıtılır, vektör normalize edilir. Ortak kelimesi olan metinler benzer çıkar.
// $calls: kaç kez çağrıldığı (hash'e göre atlamayı ölçmek için).
final class FakeEmbeddingModel implements EmbeddingModel
{
    public int $calls = 0;

    /** @var list<string> */
    public array $texts = [];

    public function name(): string
    {
        return 'sahte-bge';
    }

    public function dimensions(): int
    {
        return 1024;
    }

    public function embed(array $texts): array
    {
        $this->calls++;
        array_push($this->texts, ...$texts);

        return array_map(fn (string $text) => $this->vector($text), $texts);
    }

    private function vector(string $text): array
    {
        $vector = array_fill(0, 1024, 0.0);
        foreach (TurkishText::words($text) as $word) {
            $stems = TurkishText::stems($word);
            $vector[crc32(end($stems) ?: $word) % 1024] += 1.0;
        }
        $vector[1023] += 0.01; // boş metin sıfır vektör olmasın

        $norm = sqrt(array_sum(array_map(fn (float $x) => $x * $x, $vector)));

        return array_map(fn (float $x) => $x / $norm, $vector);
    }
}
