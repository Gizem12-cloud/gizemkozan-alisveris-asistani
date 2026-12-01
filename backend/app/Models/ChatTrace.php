<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

// Mimari revizyon 2: modele giden her çağrının izi (App\AI\ModelGateway yazar). Kişisel veri yok: girdi özeti maskeli ve
// kısaltılmış; sistem metni yazılmaz. Saklama: sohbetlerle aynı (widget:prune).
class ChatTrace extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id', 'conversation_id', 'model', 'purpose', 'input_summary', 'prompt_chars', 'estimated_prompt_tokens',
        'prompt_tokens', 'output_tokens', 'duration_ms', 'attempts', 'outcome', 'error', 'tool_calls', 'skills', 'guards',
    ];

    protected function casts(): array
    {
        return ['tool_calls' => 'array', 'skills' => 'array', 'guards' => 'array'];
    }

    protected function storeIdFromParent(): ?int
    {
        if ($this->conversation_id === null) {
            return null;
        }

        $storeId = ChatConversation::acrossStores()->whereKey($this->conversation_id)->value('store_id');

        return $storeId === null ? null : (int) $storeId;
    }
}
