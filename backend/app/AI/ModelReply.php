<?php

namespace App\AI;

// Mimari revizyon 2: sağlayıcıdan bağımsız cevap. toolCalls: [['name' => 'search_products', 'arguments' => [...]], …]
// (OpenAI'de arguments JSON metni gelir — dönüştürme sağlayıcının uygulamasında). Token sayıları sağlayıcı verirse dolu.
final class ModelReply
{
    /** @param list<array{name: ?string, arguments: array}> $toolCalls */
    public function __construct(
        public readonly string $content,
        public readonly array $toolCalls = [],
        public readonly ?int $promptTokens = null,
        public readonly ?int $outputTokens = null,
    ) {
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }
}
