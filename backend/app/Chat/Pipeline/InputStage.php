<?php

namespace App\Chat\Pipeline;

use App\AI\ModelGateway;
use App\Chat\RouterTurn;
use App\Guardrails\Guardrails;
use App\Models\ChatTrace;
use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\WidgetTurn;

// Gece işi 8b (2026-12-01): hattın Girdi'si — maskele + kullanıcı mesajını kaydet; karar akışı ham mesajla (extractFilters,
// ham mesaj saklanmaz). Eski handleMessage'in ilk bloğunun taşıması (davranış aynı). 8a'nın girdi denetimi buraya takılır.
class InputStage
{
    public function run(ChatConversation $conversation, string $message, ModelGateway $model, ChatTools $tools, WidgetTurn $widget): RouterTurn
    {
        // Kişisel veri (inceleme, 2026-10-21): kayda ve modele maskeli metin gider (model geçmişi kayıttan okur);
        // koddaki karar akışı mesajın kendisiyle çalışır ama hafızaya (last_message) da maskelisi yazılır.
        // Gece işi 8a: maskeleme tek yerde (Guardrails → PersonalDataMasker); girdi denetimi yalnız kayıt (cevap değişmez).
        $guardrails = app(Guardrails::class);
        $safeMessage = $guardrails->mask($message);

        $conversation->messages()->create([
            'role' => 'user',
            'content' => $safeMessage,
        ]);

        $turn = new RouterTurn($conversation, $message, $safeMessage, $model, $tools, $widget, $tools->extractFilters($message));
        $turn->guards = $guardrails->classifyInput($safeMessage);
        $turn->traceFloor = (int) ChatTrace::acrossStores()->where('conversation_id', $conversation->id)->max('id');

        return $turn;
    }
}
