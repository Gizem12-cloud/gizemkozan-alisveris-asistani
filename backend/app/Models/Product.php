<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use BelongsToStore, HasFactory;

    // store_id boş = sitenin kataloğu.
    protected $fillable = ['store_id', 'external_id', 'category_id', 'name', 'slug', 'description', 'price', 'stock', 'brand', 'is_active', 'image_url', 'color', 'features', 'page_url', 'requires_product_page', 'price_requires_login', 'discount_price', 'not_for_sale'];

    protected $casts = [
        'features' => 'array',
        'requires_product_page' => 'boolean',
        'price_requires_login' => 'boolean',
        'not_for_sale' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    // Stok adedi biliniyor mu? Site kataloğunda stok gerçek adet. Mağaza katalogları vitrin API'lerinden
    // gelir, sadece var/yok bilinir (stok 1/0, 05 Tur 5). check_stock cevabı ve ürün kartları buna bakar.
    // Adet veren bir platform gelirse bu bilgi ürün satırında tutulmalı.
    public function stockQuantityKnown(): bool
    {
        return $this->store_id === null;
    }
}
