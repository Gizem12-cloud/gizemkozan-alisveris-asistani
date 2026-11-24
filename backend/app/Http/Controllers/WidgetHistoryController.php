<?php

namespace App\Http\Controllers;

use App\Chat\ConversationAccess;
use App\Http\Requests\WidgetHistoryRequest;
use App\Services\ChatTools;
use App\Widget\VisitorMemberLink;
use App\Widget\WidgetIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

// Widget'ın "Geçmiş" paneli (sprint Bölüm 2): önceki sohbetlerin listesi ve seçilen sohbetin mesajları. Kim neyi
// görür: ConversationAccess (üye → üyenin sohbetleri; ziyaretçi → kendi bağlanmamış sohbetleri).
class WidgetHistoryController extends Controller
{
    private const LIST_LIMIT = 20;

    // Widget'ın oturumda tuttuğu kadar (storage.ts → MAX_STORED_MESSAGES).
    private const MESSAGE_LIMIT = 30;

    public function index(WidgetHistoryRequest $request, VisitorMemberLink $link): JsonResponse
    {
        $identity = WidgetIdentity::from($request->attributes->get('widget_store'), $request->validated());
        $link->link($identity);

        $conversations = ConversationAccess::visible($identity)
            ->whereHas('messages', fn ($query) => $query->where('role', 'user'))
            ->withMax('messages as last_message_at', 'created_at')
            ->withCount('messages')
            ->with(['messages' => fn ($query) => $query->where('role', 'user')->oldest('id')->limit(1)])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return response()->json([
            'conversations' => $conversations->map(fn ($conversation) => [
                'id' => $conversation->id,
                'title' => Str::limit($conversation->messages->first()->content ?? 'Sohbet', 40),
                'message_count' => $conversation->messages_count,
                'last_message_at' => $conversation->last_message_at
                    ? \Illuminate\Support\Carbon::parse($conversation->last_message_at)->toIso8601String()
                    : null,
            ])->values(),
        ]);
    }

    public function show(WidgetHistoryRequest $request, int $conversation, ChatTools $tools, VisitorMemberLink $link): JsonResponse
    {
        $store = $request->attributes->get('widget_store');
        $identity = WidgetIdentity::from($store, $request->validated());
        $link->link($identity);

        $found = ConversationAccess::find($identity, $conversation);

        if (! $found) {
            return response()->json(['message' => 'Konuşma bulunamadı.'], 404);
        }

        $messages = $found->messages()->latest('id')->take(self::MESSAGE_LIMIT)->get(['id', 'role', 'content', 'product_ids'])->reverse()->values();
        $tools->forStore($store);
        // Kartlar bugünkü fiyat/stokla; pasif ürünler düşer. Renk sohbetin hafızasından hazır seçili (06 karar 2).
        $cards = $tools->productCardsByIds($messages->pluck('product_ids')->flatten()->filter()->unique()->values()->all());
        $color = $found->context['color'] ?? null;

        return response()->json([
            'conversation_id' => $found->id,
            'platform' => $store->platform,
            'messages' => $messages->map(fn ($message) => [
                'role' => $message->role,
                'content' => $message->content,
                'products' => $tools->preselectColor(collect($message->product_ids ?? [])
                    ->map(fn ($productId) => $cards[$productId] ?? null)
                    ->filter()
                    ->values()
                    ->all(), $color),
            ]),
        ]);
    }
}
