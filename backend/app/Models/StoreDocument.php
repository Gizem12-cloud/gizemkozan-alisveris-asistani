<?php

namespace App\Models;

use App\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

// Mimari revizyon 5: mağaza bilgi sayfasının bir parçası ve vektörü (App\Knowledge\StoreDocumentIndexer yazar,
// StoreKnowledge okur — benzerlik ham SQL'de, store_id açıkça).
class StoreDocument extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'url', 'title', 'chunk_index', 'text', 'page_hash', 'embedding', 'model'];

    protected $hidden = ['embedding'];
}
