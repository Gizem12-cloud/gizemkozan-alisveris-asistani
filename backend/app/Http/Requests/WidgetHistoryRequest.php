<?php

namespace App\Http\Requests;

use App\Widget\WidgetIdentity;
use Illuminate\Foundation\Http\FormRequest;

// POST /api/widget/history ve /api/widget/history/{id} (sprint Bölüm 2). Kimlikler gövdede (adreste değil:
// ziyaretçi/üye kimliği sunucu ve proxy loglarına girmesin).
class WidgetHistoryRequest extends FormRequest
{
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
        ];
    }
}
