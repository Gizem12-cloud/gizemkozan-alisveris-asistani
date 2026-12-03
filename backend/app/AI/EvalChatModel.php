<?php

namespace App\AI;

// Gün işi G8 (2026-12-01): chat:catalog-eval'in sahte sohbet modeli — gerçek modele gidilmez, araç çağırmaz. Mağaza bilgisi
// isteğinde (purpose store_info) sistem metnindeki ilk parçanın ilk cümlesini döner (parçaya dayalı, sayıları parçada olan
// bir cevap: kodun doğrulaması geçer, kaynak sayfa yazılır); diğer isteklerde boş cevap.
final class EvalChatModel implements ChatModel
{
    public function name(): string
    {
        return 'eval:sahte';
    }

    public function chat(ModelRequest $request): ModelReply
    {
        if ($request->purpose !== 'store_info') {
            return new ModelReply('');
        }

        $system = (string) ($request->messages[0]['content'] ?? '');
        if (preg_match('/Parça 1 — [^\n]*:\n(.+?)(?:\n\nParça 2 — |$)/su', $system, $match) !== 1) {
            return new ModelReply('BULAMADIM');
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\n+/u', $match[1]) ?: []), fn (string $line) => preg_match('/[.!?:)]$/u', $line) === 1 || mb_strlen($line) >= 40));
        $first = $lines[0] ?? trim($match[1]);
        $sentence = preg_split('/(?<=[.!?])\s+/u', $first)[0] ?? $first;

        return new ModelReply($sentence);
    }
}
