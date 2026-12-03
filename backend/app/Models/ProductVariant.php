<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariant extends Model
{
    use BelongsToStore;

    protected $fillable = ['product_id', 'external_id', 'options', 'in_stock', 'price', 'discount_price'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'in_stock' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected function storeIdFromParent(): ?int
    {
        $storeId = Product::acrossStores()->whereKey($this->product_id)->value('store_id');

        return $storeId === null ? null : (int) $storeId;
    }
}
