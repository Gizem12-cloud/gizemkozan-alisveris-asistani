<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Product;
use App\Http\Resources\ProductResource;
use App\Models\Category;

// Ortak / belirsiz (repo ayırma aşama 1, 2026-11-24): sadece GET /api/products kaldı — bekçi testi
// (StoreCatalogIsolationTest: site listesinde mağaza ürünü yok). Sitenin diğer uçları (ürün sayfası, filtreler,
// admin yazma) eski repoda. KARARLAR.md → "Repo ayırma".
class ProductController extends Controller
{
    public function index(Request $request)
    {
        // Site uçları sadece sitenin kataloğunu gösterir; mağaza katalogları widget'a ait (05 karar 8).
        $query = Product::query()->whereNull('store_id');
    
        if ($request->has('category')) {
            $category = Category::whereNull('store_id')->find($request->query('category'));
            if ($category) {
                $categoryIds = array_merge([$category->id], $category->descendantIds());
                $query->whereIn('category_id', $categoryIds);
            } else {
                $query->where('category_id', $request->query('category'));
            }
        }
    
        if ($request->has('search')) {
            $search = $this->normalizeTurkish($request->query('search'));
        
            $query->where(function ($q) use ($search) {
                $q->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') ilike ?", ['%' . $search . '%'])
                  ->orWhereRaw("translate(lower(description), 'ığüşöç', 'igusoc') ilike ?", ['%' . $search . '%'])
                  ->orWhereRaw("translate(lower(color), 'ığüşöç', 'igusoc') ilike ?", ['%' . $search . '%'])
                  ->orWhereRaw("translate(lower(features::text), 'ığüşöç', 'igusoc') ilike ?", ['%' . $search . '%'])
                  ->orWhereIn('category_id', function ($sub) use ($search) {
                      $sub->select('id')
                          ->from('categories')
                          ->whereRaw("translate(lower(name), 'ığüşöç', 'igusoc') ilike ?", ['%' . $search . '%']);
                  });
            });
        }
    
        if ($request->has('brand')) {
            $query->where('brand', 'ilike', $request->query('brand'));
        }
    
        if ($request->has('min_price')) {
            $query->where('price', '>=', $request->query('min_price'));
        }
    
        if ($request->has('max_price')) {
            $query->where('price', '<=', $request->query('max_price'));
        }

        if ($request->has('color')) {
            $query->where('color', $request->query('color'));
        }
        
        if ($request->boolean('in_stock')) {
            $query->where('stock', '>', 0);
        }

        if ($request->has('features')) {
            foreach ($request->query('features') as $key => $value) {
                if ($value !== '' && $value !== null) {
                    $query->where("features->$key", $value);
                }
            }
        }

        $query->where('is_active', true);
        switch ($request->query('sort')) {
    case 'price_asc':
        $query->orderBy('price', 'asc');
        break;
    case 'price_desc':
        $query->orderBy('price', 'desc');
        break;
    case 'newest':
        $query->orderBy('id', 'desc');
        break;
    default:
    if (!$request->has('category') && $request->has('seed')) {
                     $seed = max(-1, min(1, (float) $request->query('seed')));
                     DB::statement('select setseed(?)', [$seed]);
                     $query->orderByRaw('random()');
                 } else {
                     $query->orderBy('id');
                 }
                 break;
          }
        return ProductResource::collection($query->paginate(15));
    }

    private function normalizeTurkish(string $text): string
{
        $text = mb_strtolower($text, 'UTF-8');
        return strtr($text, [
        'ı' => 'i',
        'ğ' => 'g',
        'ü' => 'u',
        'ş' => 's',
        'ö' => 'o',
        'ç' => 'c',
    ]);
}
}
