<?php

namespace App\AI;

// Mimari revizyon 2 (2026-11-24): dil modeli sağlayıcısının arayüzü. Bugün tek uygulama Ollama (OllamaChatModel); ileride
// OpenAI aynı arayüzle eklenir (KARARLAR.md → "Mimari revizyon" → 2). Uygulama sadece isteği sağlayıcının biçimine çevirir
// ve cevabı ModelReply'a döker; zaman aşımı, tekrar deneme, bütçe ve iz kaydı ModelGateway'in işi.
interface ChatModel
{
    // İz kaydındaki model adı, ör. "ollama:qwen3:1.7b".
    public function name(): string;

    public function chat(ModelRequest $request): ModelReply;
}
