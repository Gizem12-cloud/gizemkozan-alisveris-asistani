<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

// Sprint Bölüm 4: ziyaretçi/üye profili (App\Profile\VisitorProfiles yazar).
class VisitorProfile extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'profile_key', 'member_id', 'visitor_id', 'summary', 'context_text', 'events_count', 'last_event_at'];

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'last_event_at' => 'datetime',
        ];
    }
}
