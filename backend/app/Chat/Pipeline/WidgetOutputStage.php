<?php

namespace App\Chat\Pipeline;

use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\WidgetTurn;
use App\Widget\WidgetFeatures;
use Illuminate\Http\JsonResponse;

// Gece işi 8b: hattın Widget sonrası adımı — ChatController::widget'ın cevaptan sonraki kısmının taşıması (davranış aynı):
// renk ön seçimi, "sepete ekle ve ödemeye geç" (doğrudan ekleme çıktıysa start_checkout), actions / platform / features.
class WidgetOutputStage
{
    public function finish(JsonResponse $response, ChatConversation $conversation, ChatTools $tools, WidgetTurn $widget): JsonResponse
    {
        $data = $response->getData(true);
        // 06 karar 2: renk sohbetin state'inden kartta hazır seçili gelir.
        $data['products'] = $tools->preselectColor($data['products'] ?? [], $conversation->context['color'] ?? null);

        // "sepete ekle ve ödemeye geç": sepete doğrudan ekleme çıktıysa sipariş kartı ardından (widget eklemenin
        // bitmesini bekler). Onay kartı ya da "Hangi ürünü…?" çıktıysa sipariş başlamaz.
        if ($widget->checkoutAfterCart && in_array('cart_add', array_column($widget->actions, 'type'), true)) {
            $widget->actions[] = ['type' => 'start_checkout'];
        }

        // Widget cevabında actions her zaman var (Ollama hatasındaki yedek cevap dahil); platform widget'ın sepet
        // adaptörünü seçer (06).
        return $response->setData([...$data, 'actions' => $widget->actions, 'platform' => $widget->store->platform, 'features' => WidgetFeatures::all()]);
    }
}
