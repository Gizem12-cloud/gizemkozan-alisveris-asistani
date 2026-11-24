<?php

namespace App\AI;

use App\Guardrails\PersonalDataMasker;
use App\Models\ChatTrace;
use App\Tenancy\StoreContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

// Mimari revizyon 2 (2026-11-24): modele giden BÜTÜN çağrıların tek kapısı (services.ai):
//   1. Günlük token bütçesi (mağaza başına; chat_traces'ten bugün harcanan) — doluysa model çağrılmaz.
//   2. İstem bütçesi: tahmini istem max_prompt_tokens'ı aşarsa en eski geçmiş mesajları atılır (sistem metni ve son
//      kullanıcı mesajı kalır).
//   3. Zaman aşımı (timeout_seconds) + cevap sınırı (max_output_tokens).
//   4. Tekrar deneme: sadece hızlı ve geçici hatalarda (bağlantı reddi, 429 / 502 / 503 / 504). Zaman aşımında ve 500'de
//      tekrar yok: müşteri zaten bekledi / model hatası tekrarla düzelmez.
//   5. İz kaydı (chat_traces): maskelenmiş girdi özeti, istem boyutu, token, süre, deneme, sonuç / hata. Kayıt yazılamazsa
//      cevap yine döner (iz, sohbeti bozmaz).
class ModelGateway
{
    private const RETRYABLE_STATUSES = [429, 502, 503, 504];

    public function __construct(
        private readonly ChatModel $model,
        private readonly PersonalDataMasker $masker,
        private readonly StoreContext $context,
    ) {
    }

    public function chat(ModelRequest $request): ModelReply
    {
        $config = config('services.ai');
        $request = $this->fitPrompt($request, (int) $config['max_prompt_tokens'])
            ->withLimits((int) $config['max_output_tokens'], (int) $config['timeout_seconds']);

        $trace = [
            'conversation_id' => $request->conversationId,
            'model' => $this->model->name(),
            'purpose' => $request->purpose,
            'skills' => $request->skills === [] ? null : $request->skills,
            'input_summary' => $this->summary($request),
            'prompt_chars' => TokenEstimator::chars($request->messages, $request->tools),
            'estimated_prompt_tokens' => TokenEstimator::tokens($request->messages, $request->tools),
            'attempts' => 0,
        ];

        $started = microtime(true);

        try {
            $this->checkDailyBudget((int) $config['daily_token_budget']);
            $reply = $this->callWithRetry($request, (int) $config['retries'], (int) $config['retry_delay_ms'], $trace['attempts']);
        } catch (Throwable $e) {
            $outcome = $e instanceof ModelUnavailable ? $e->outcome : $this->outcomeOf($e);
            $this->record($trace + [
                'duration_ms' => $this->elapsed($started),
                'outcome' => $outcome,
                'error' => Str::limit($this->masker->mask($e->getMessage()), 300, '…'),
            ]);

            if ($e instanceof ModelUnavailable) {
                throw $e;
            }

            throw new ModelUnavailable($e->getMessage(), $outcome, $e);
        }

        $this->record($trace + [
            'duration_ms' => $this->elapsed($started),
            'prompt_tokens' => $reply->promptTokens,
            'output_tokens' => $reply->outputTokens,
            'outcome' => $reply->hasToolCalls() ? 'tool_calls' : 'ok',
            'tool_calls' => $reply->hasToolCalls() ? array_values(array_filter(array_column($reply->toolCalls, 'name'))) : null,
        ]);

        return $reply;
    }

    // Sistem metni ve son kullanıcı mesajı her zaman kalır; aradaki en eski mesajlar sığana kadar atılır.
    private function fitPrompt(ModelRequest $request, int $budget): ModelRequest
    {
        $messages = $request->messages;

        while ($budget > 0 && TokenEstimator::tokens($messages, $request->tools) > $budget) {
            $index = $this->oldestDroppable($messages);
            if ($index === null) {
                break;
            }
            array_splice($messages, $index, 1);
        }

        return $messages === $request->messages ? $request : $request->withMessages(array_values($messages));
    }

    private function oldestDroppable(array $messages): ?int
    {
        $last = array_key_last($messages);

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) !== 'system' && $index !== $last) {
                return $index;
            }
        }

        return null;
    }

    private function checkDailyBudget(int $budget): void
    {
        if ($budget <= 0) {
            return;
        }

        $used = (int) ChatTrace::acrossStores()
            ->where('store_id', $this->context->id())
            ->where('created_at', '>=', Carbon::now()->startOfDay())
            ->selectRaw('COALESCE(SUM(COALESCE(prompt_tokens, estimated_prompt_tokens) + COALESCE(output_tokens, 0)), 0) AS used')
            ->value('used');

        if ($used >= $budget) {
            throw new ModelBudgetExceeded("Günlük token bütçesi doldu ({$used}/{$budget}).");
        }
    }

    private function callWithRetry(ModelRequest $request, int $retries, int $delayMs, int &$attempts): ModelReply
    {
        while (true) {
            $attempts++;

            try {
                return $this->model->chat($request);
            } catch (ConnectionException|RequestException $e) {
                if ($attempts > $retries || ! $this->retryable($e)) {
                    throw $e;
                }

                usleep(max(0, $delayMs) * 1000);
            }
        }
    }

    private function retryable(Throwable $e): bool
    {
        if ($e instanceof RequestException) {
            return in_array($e->response->status(), self::RETRYABLE_STATUSES, true);
        }

        // ConnectionException: zaman aşımı (cURL 28) tekrar edilmez; bağlantı reddi / sıfırlanması (Ollama yeniden başlıyor) edilir.
        return ! $this->isTimeout($e);
    }

    private function outcomeOf(Throwable $e): string
    {
        return $e instanceof ConnectionException && $this->isTimeout($e) ? 'timeout' : 'error';
    }

    private function isTimeout(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'cURL error 28') || stripos($e->getMessage(), 'timed out') !== false;
    }

    // Girdi özeti: son kullanıcı mesajı (maskeli, kısaltılmış) + mesaj / araç sayısı. Sistem metni (sayfa bağlamı, profil)
    // ize yazılmaz — boyutu prompt_chars'ta.
    private function summary(ModelRequest $request): string
    {
        $last = Str::limit($this->masker->mask(trim($request->lastUserMessage())), 200, '…');

        return sprintf('%s | mesaj=%d araç=%d', $last, count($request->messages), count($request->tools));
    }

    private function record(array $attributes): void
    {
        try {
            ChatTrace::create($attributes + ['store_id' => $this->context->id()]);
        } catch (Throwable $e) {
            Log::warning('chat_traces yazılamadı: '.$e->getMessage());
        }
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
