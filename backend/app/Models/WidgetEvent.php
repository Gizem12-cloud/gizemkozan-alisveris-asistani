<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

// Sprint Bölüm 3: mağaza sayfasındaki alışveriş olayı (App\Tracking\EventIngest yazar). Sadece created_at var.
class WidgetEvent extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    public const TYPES = [
        'page_view', 'product_view', 'category_view', 'search', 'add_to_cart', 'remove_from_cart', 'order_complete',
    ];

    protected $fillable = [
        'store_id', 'visitor_id', 'member_id', 'member_claimed', 'session_key', 'type', 'page_type', 'product_external_id', 'product_code',
        'variant_external_id', 'product_id', 'category_external_id', 'category_id', 'search_query', 'quantity', 'price',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'price' => 'decimal:2',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }
}
