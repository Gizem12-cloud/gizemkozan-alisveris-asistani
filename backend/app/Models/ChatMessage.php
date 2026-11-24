<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class ChatMessage extends Model
{
    use BelongsToStore;

    protected $fillable = ['conversation_id', 'role', 'content', 'product_ids'];

    protected function casts(): array
    {
        return [
            'product_ids' => 'array',
        ];
    }

    public function conversation()
    {
        return $this->belongsTo(ChatConversation::class, 'conversation_id');
    }

    protected function storeIdFromParent(): ?int
    {
        $storeId = ChatConversation::acrossStores()->whereKey($this->conversation_id)->value('store_id');

        return $storeId === null ? null : (int) $storeId;
    }
}