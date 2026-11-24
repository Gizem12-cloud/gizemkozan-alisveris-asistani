<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreOrigin extends Model
{
    protected $fillable = ['store_id', 'origin'];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
