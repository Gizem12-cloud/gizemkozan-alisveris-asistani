<?php

namespace App\Http\Requests;

use App\Widget\WidgetIdentity;
use Illuminate\Foundation\Http\FormRequest;

class WidgetChatRequest extends FormRequest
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
            // Sprint Bölüm 2: mağazanın üye kimliği (MEMBER_INFO.ID; doğrulanmamış — WidgetIdentity).
            'member_id' => WidgetIdentity::MEMBER_ID_RULE,
            // exists kuralı yok: başka mağazanın sohbetinin varlığı 422/404 farkından sızmasın.
            'conversation_id' => 'nullable|integer|min:1',
            'message' => 'required|string|max:2000',
            // Beklenmeyen alan (e-posta, telefon…) gelirse 422 — KVKK: sessizce atılmaz, görünür olur.
            'context' => 'nullable|array:page_type,product,cart,logged_in,focus',
            'context.page_type' => 'nullable|string|max:50',
            'context.product' => 'nullable|array:id,name,price',
            'context.product.id' => 'nullable|string|max:64',
            'context.product.name' => 'nullable|string|max:200',
            'context.product.price' => 'nullable|numeric|min:0',
            'context.cart' => 'nullable|array:count,total',
            'context.cart.count' => 'nullable|integer|min:0|max:1000',
            'context.cart.total' => 'nullable|numeric|min:0',
            'context.logged_in' => 'nullable|boolean',
            // 2026-11-23 gece: müşterinin en son seçim yaptığı ürün kartı (bizim ürün kimliğimiz) ve kartta seçtikleri
            // ({"Renk": "Siyah"}). Backend sadece bu sohbette gösterilmiş bir ürünse kullanır (ProductTalk).
            'context.focus' => 'nullable|array:product_id,options',
            'context.focus.product_id' => 'required_with:context.focus|integer|min:1',
            'context.focus.options' => 'nullable|array|max:5',
            'context.focus.options.*' => 'string|max:100',
        ];
    }
}
