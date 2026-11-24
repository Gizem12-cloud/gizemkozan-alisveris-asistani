<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Http\Resources\CategoryResource;

// Ortak / belirsiz (repo ayırma aşama 1, 2026-11-24): sadece GET /api/categories kaldı — bekçi testleri
// (sitenin açık CORS'u, site listesinde mağaza kategorisi yok). Sitenin diğer uçları eski repoda.
// KARARLAR.md → "Repo ayırma".
class CategoryController extends Controller
{
    
    public function index()
    {
        // Site uçları sadece sitenin kategorilerini gösterir (05 karar 8).
        $categories = Category::whereNull('store_id')->where('is_active', true)->get();
        $grouped = $categories->groupBy('parent_id');
    
        foreach ($categories as $category) {
            $category->setRelation('children', $grouped->get($category->id, collect()));
        }
    
        $roots = $grouped->get(null, collect());
    
        return CategoryResource::collection($roots);
    }
}
