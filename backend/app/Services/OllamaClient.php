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

    public function chat(array $messages, array $tools = []): array
{
    $payload = [
        'think' => false,
        'model' => $this->model,
        'messages' => $messages,
        'stream' => false,
        'keep_alive' => '10m',
        'options' => [
            'temperature' => 0,
            'num_ctx' => 8192,
        ],
    ];

    if (!empty($tools)) {
        $payload['tools'] = $tools;
    }

    $response = Http::timeout(45)->post("{$this->baseUrl}/api/chat", $payload);

    $response->throw();

    return $response->json();
}
}