<?php

namespace App\AI;

// Mimari revizyon 2: modele giden tek istek. $messages Ollama / OpenAI ortak biçimi: [['role' => 'system'|'user'|'assistant',
// 'content' => '…'], …]; $tools fonksiyon tarifleri (ChatTools::definitions()). $purpose iz kaydında ayırt etmek için
// ("chat", "store_info" …). Mağaza StoreContext'ten okunur; sohbet kimliği iz kaydı için.
final class ModelRequest
{
    public function __construct(
        public readonly array $messages,
        public readonly array $tools = [],
        public readonly ?int $conversationId = null,
        public readonly string $purpose = 'chat',
        public readonly ?int $maxOutputTokens = null,
        public readonly ?int $timeoutSeconds = null,
        // Mimari revizyon 3: bu çağrı için seçilen skill'ler (iz kaydı için).
        public readonly array $skills = [],
    ) {
    }

    public function withMessages(array $messages): self
    {
        return new self($messages, $this->tools, $this->conversationId, $this->purpose, $this->maxOutputTokens, $this->timeoutSeconds, $this->skills);
    }

    public function withLimits(int $maxOutputTokens, int $timeoutSeconds): self
    {
        return new self($this->messages, $this->tools, $this->conversationId, $this->purpose, $maxOutputTokens, $timeoutSeconds, $this->skills);
    }

    // Son kullanıcı mesajı (iz kaydının girdi özeti için; maskeleme ModelGateway'de).
    public function lastUserMessage(): string
    {
        foreach (array_reverse($this->messages) as $message) {
            if (($message['role'] ?? null) === 'user') {
                return (string) ($message['content'] ?? '');
            }
        }

        return '';
    }
}
