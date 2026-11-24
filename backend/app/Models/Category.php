<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    // store_id boş = sitenin kataloğu.
    protected $fillable = ['store_id', 'external_id', 'name', 'slug', 'parent_id', 'is_active'];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function children()
{
    return $this->hasMany(Category::class, 'parent_id');
}


public function parent()
{
    return $this->belongsTo(Category::class, 'parent_id');
}


public function descendantIds(): array
{
    $ids = [];

    foreach ($this->children as $child) {
        $ids[] = $child->id;
        $ids = array_merge($ids, $child->descendantIds());
    }

    return $ids;
}

}
