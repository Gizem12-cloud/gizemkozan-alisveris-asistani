<?php

namespace App\Chat;

use App\AI\ModelGateway;
use App\Models\ChatConversation;
use App\Services\ChatTools;
use App\Services\WidgetTurn;

// Gece işi 7a-1: IntentRouter adımlarının paylaştığı tur durumu (eski handleMessage'in yerel değişkenleri).
final class RouterTurn
{
    public ?ProductTalk $talk = null;

    public ?array $intent = null;

    public array $state = [];

    public array $categoryCandidates = [];

    public ?string $brand = null;

    public bool $brandIsFuzzy = false;

    public bool $hasOtherFilter = false;

    public bool $hasSignalThisTurn = false;

    /** Gece işi 8c / 8a: bu turun guard adları (chat_traces.guards; yalnız adlar). */
    public array $guards = [];

    /** Gece işi 8a: bu turdan önceki son iz kimliği (guard'lar yalnız bu turun izine yazılır). */
    public int $traceFloor = 0;

    public function __construct(
        public readonly ChatConversation $conversation,
        public readonly string $message,
        public readonly string $safeMessage,
        public readonly ModelGateway $model,
        public readonly ChatTools $tools,
        public readonly WidgetTurn $widget,
        public readonly array $filters,
    ) {
    }
}
