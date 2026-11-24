<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class OllamaClient
{
    protected string $baseUrl;
    protected string $model;

    public function __construct()
    {
        $this->baseUrl = config('services.ollama.url');
        $this->model = config('services.ollama.model');
    }

    // Mimari revizyon 2: $options = ['timeout' => sn, 'num_predict' => en çok cevap token'ı] (ModelGateway verir). Doğrudan
    // çağrılmaz — App\AI\OllamaChatModel üzerinden; testler bu sınıfı mock'lar (CLAUDE.md).
    public function chat(array $messages, array $tools = [], array $options = []): array
{
    $payload = [
        'think' => false,
        'model' => $this->model,
        'messages' => $messages,
        'stream' => false,
        'keep_alive' => '10m',
        'options' => array_filter([
            'temperature' => 0,
            'num_ctx' => 8192,
            'num_predict' => $options['num_predict'] ?? null,
        ], fn ($value) => $value !== null),
    ];

    if (!empty($tools)) {
        $payload['tools'] = $tools;
    }

    $response = Http::timeout($options['timeout'] ?? 45)->post("{$this->baseUrl}/api/chat", $payload);

    $response->throw();

    return $response->json();
}
}