<?php

namespace App\AI;

// Mimari revizyon 2: sağlayıcıya gitmeden önce kaba token tahmini (bütçe ve kırpma için). Türkçede ölçülen oran ≈ 3 karakter /
// token (docs/MIMARI.md → 7: 5.100 karakter ≈ 1.740 token). Gerçek sayı cevaptan gelir (prompt_eval_count) ve ize yazılır.
final class TokenEstimator
{
    public const CHARS_PER_TOKEN = 3;

    public static function chars(array $messages, array $tools = []): int
    {
        $chars = 0;
        foreach ($messages as $message) {
            $chars += mb_strlen((string) ($message['content'] ?? '')) + 8; // rol + ayraçlar
        }

        if ($tools !== []) {
            $chars += mb_strlen((string) json_encode($tools, JSON_UNESCAPED_UNICODE));
        }

        return $chars;
    }

    public static function tokens(array $messages, array $tools = []): int
    {
        return (int) ceil(self::chars($messages, $tools) / self::CHARS_PER_TOKEN);
    }
}
