<?php

namespace App\Http\Requests;

use App\Models\WidgetEvent;
use App\Widget\WidgetIdentity;
use Illuminate\Foundation\Http\FormRequest;

// POST /api/widget/events (sprint Bölüm 3): toplu olay paketi. Beklenmeyen alan → 422 (KVKK: tarayıcıdan kişisel
// veri sızarsa sessizce atılmaz, görünür hata olur — sohbet ucunun context kuralıyla aynı).
class WidgetEventsRequest extends FormRequest
{
    public const MAX_EVENTS = 50;

    private const ID = 'nullable|string|max:64|regex:/^[A-Za-z0-9_.:-]+$/';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_key' => 'required|string|max:64',
            'visitor_id' => 'required|uuid',
            'member_id' => WidgetIdentity::MEMBER_ID_RULE,
            // Tarayıcının gönderme anındaki saati (ms): olay zamanlarındaki saat farkı buna göre düzeltilir.
            'sent_at' => 'required|integer|min:0',
            'events' => 'required|array|min:1|max:'.self::MAX_EVENTS,
            'events.*' => 'array:type,at,page_type,product_id,product_code,variant_id,category_id,query,quantity,price',
            'events.*.type' => 'required|string|in:'.implode(',', WidgetEvent::TYPES),
            'events.*.at' => 'required|integer|min:0',
            'events.*.page_type' => 'nullable|string|max:50',
            'events.*.product_id' => self::ID,
            'events.*.product_code' => self::ID,
            'events.*.variant_id' => self::ID,
            'events.*.category_id' => self::ID,
            'events.*.query' => 'nullable|string|max:100',
            'events.*.quantity' => 'nullable|integer|min:1|max:999',
            'events.*.price' => 'nullable|numeric|min:0|max:100000000',
        ];
    }
}
