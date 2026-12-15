<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

class ChatConversation extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'visitor_id', 'member_id', 'context'];

    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    public function messages()
    {
        return $this->hasMany(ChatMessage::class, 'conversation_id');
    }
}