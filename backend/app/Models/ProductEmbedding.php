<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

// Mimari revizyon 4: ürünün anlamsal arama vektörü (App\Search\ProductEmbeddings yazar). embedding kolonu pgvector tipinde;
// Eloquent onu metin ("[0.1,0.2,…]") olarak okur — benzerlik sorgusu SemanticProductSearch'te ham SQL.
class ProductEmbedding extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'product_id', 'text', 'hash', 'embedding', 'model'];

    protected $hidden = ['embedding'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    protected function storeIdFromParent(): ?int
    {
        $storeId = Product::acrossStores()->whereKey($this->product_id)->value('store_id');

        return $storeId === null ? null : (int) $storeId;
    }
}
