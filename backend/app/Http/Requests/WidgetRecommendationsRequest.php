<?php

namespace App\Http\Requests;

// POST /api/widget/recommendations (sprint Bölüm 4): geçmiş ucuyla aynı kimlik alanları + isteğe bağlı adet.
class WidgetRecommendationsRequest extends WidgetHistoryRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'limit' => 'nullable|integer|min:1|max:6'];
    }
}
