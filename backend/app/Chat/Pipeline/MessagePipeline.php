<?php

namespace App\Chat\Pipeline;

use App\AI\ModelGateway;
use App\Chat\IntentRouter;
use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\WidgetTurn;
use Illuminate\Http\JsonResponse;

// Gece işi 8b (2026-12-01): widget mesaj hattı (yalnız intent yolu; site ve CHAT_ROUTER=legacy eski yolda).
//   Girdi (InputStage: maskele + kullanıcı mesajını kaydet) → Yönlendirme (IntentRouter; model son işleyici)
//   → Çıkış (cevabın kaydı: ChatResponder::respond, yönlendirme adımlarının içinden) → Widget sonrası (WidgetOutputStage).
// Takılma noktaları: 8c model adımının (IntentRouter::toolLoop) içine; 8a Girdi'ye ve RAG cevabı kaydedilmeden hemen öncesine.
class MessagePipeline
{
    public function __construct(
        private readonly InputStage $input,
        private readonly IntentRouter $router,
        private readonly WidgetOutputStage $output,
    ) {
    }

    public function handle(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        $turn = $this->input->run($conversation, $message, $model, $tools, $widget);
        $response = $this->router->route($turn);

        return $this->output->finish($response, $conversation, $tools, $widget);
    }
}
