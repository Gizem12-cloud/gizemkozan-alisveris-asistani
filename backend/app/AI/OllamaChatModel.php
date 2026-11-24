<?php

namespace App\AI;

use App\Services\OllamaClient;

// Mimari revizyon 2: Ollama uygulaması. HTTP taşıması OllamaClient'ta kalır (testler onu mock'lar — CLAUDE.md). Ollama'nın
// tool_calls[].function.arguments'ı nesne olarak gelir; metin gelirse (bazı modeller) burada çözülür.
final class OllamaChatModel implements ChatModel
{
    public function __construct(private readonly OllamaClient $client)
    {
    }

    public function name(): string
    {
        return 'ollama:'.config('services.ollama.model');
    }

    public function chat(ModelRequest $request): ModelReply
    {
        $options = array_filter([
            'timeout' => $request->timeoutSeconds,
            'num_predict' => $request->maxOutputTokens,
        ], fn ($value) => $value !== null);

        $response = $this->client->chat($request->messages, $request->tools, $options);
        $message = $response['message'] ?? [];

        $calls = [];
        foreach ($message['tool_calls'] ?? [] as $call) {
            $arguments = $call['function']['arguments'] ?? [];
            if (is_string($arguments)) {
                $arguments = json_decode($arguments, true) ?? [];
            }
            $calls[] = ['name' => $call['function']['name'] ?? null, 'arguments' => is_array($arguments) ? $arguments : []];
        }

        return new ModelReply(
            (string) ($message['content'] ?? ''),
            $calls,
            isset($response['prompt_eval_count']) ? (int) $response['prompt_eval_count'] : null,
            isset($response['eval_count']) ? (int) $response['eval_count'] : null,
        );
    }
}
