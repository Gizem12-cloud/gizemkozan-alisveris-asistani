<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\Product;

trait CreatesCatalogTrees
{
    // Yerel CategorySeeder ile aynı 4 seviyeli dal: Giyim > Kadın/Erkek > Üst Giyim > Tişört
    protected function createGiyimTree(): array
    {
        $giyim = Category::create(['name' => 'Giyim', 'slug' => 'giyim', 'is_active' => true]);
        $kadin = $this->childCategory($giyim, 'Kadın', 'kadin');
        $erkek = $this->childCategory($giyim, 'Erkek', 'erkek');
        $kadinUst = $this->childCategory($kadin, 'Üst Giyim', 'ust-giyim');
        $erkekUst = $this->childCategory($erkek, 'Üst Giyim', 'ust-giyim');

        return [
            'kadinTshirt' => $this->childCategory($kadinUst, 'Tişört', 'tisort'),
            'erkekTshirt' => $this->childCategory($erkekUst, 'Tişört', 'tisort'),
        ];
    }

    // Yerel CategorySeeder ile aynı 3 seviyeli dal: Ayakkabı & Çanta > Kadın/Erkek Ayakkabı > ...
    protected function createShoeTree(): array
    {
        $root = Category::create(['name' => 'Ayakkabı & Çanta', 'slug' => 'ayakkabi-canta', 'is_active' => true]);
        $kadinAyakkabi = $this->childCategory($root, 'Kadın Ayakkabı', 'kadin-ayakkabi');
        $erkekAyakkabi = $this->childCategory($root, 'Erkek Ayakkabı', 'erkek-ayakkabi');
        $canta = $this->childCategory($root, 'Çanta', 'canta');

        $kadinSpor = $this->childCategory($kadinAyakkabi, 'Spor Ayakkabı', 'spor-ayakkabi');
        $this->childCategory($kadinAyakkabi, 'Topuklu Ayakkabı', 'topuklu-ayakkabi');
        $this->childCategory($kadinAyakkabi, 'Bot & Çizme', 'bot-cizme');
        $erkekSpor = $this->childCategory($erkekAyakkabi, 'Spor Ayakkabı', 'spor-ayakkabi');
        $this->childCategory($erkekAyakkabi, 'Klasik Ayakkabı', 'klasik-ayakkabi');
        $this->childCategory($erkekAyakkabi, 'Bot & Çizme', 'bot-cizme');
        $this->childCategory($canta, 'Sırt Çantası', 'sirt-cantasi');

        return compact('kadinAyakkabi', 'erkekAyakkabi', 'kadinSpor', 'erkekSpor');
    }

        // demo-giyim.json'un küçük hali — cinsiyet en üstte (T-Soft demo yapısı, 3 seviye):
    // Kadın/Erkek > Üst Giyim / Alt Giyim / Dış Giyim > ürün türü, yanında cinsiyetsiz Aksesuar.
    // $deep: aynı dallar "Giyim" kökünün altında (site yapısı, 4 seviye) — sığ/derin ikiz testler için.
    protected function createClothingTree(bool $deep = false): array
    {
        $giyim = $deep ? Category::create(['name' => 'Giyim', 'slug' => 'kt-giyim', 'is_active' => true]) : null;
        $kadin = $giyim
            ? $this->childCategory($giyim, 'Kadın', 'kadin')
            : Category::create(['name' => 'Kadın', 'slug' => 'kt-kadin', 'is_active' => true]);
        $erkek = $giyim
            ? $this->childCategory($giyim, 'Erkek', 'erkek')
            : Category::create(['name' => 'Erkek', 'slug' => 'kt-erkek', 'is_active' => true]);
        $aksesuar = Category::create(['name' => 'Aksesuar', 'slug' => 'kt-aksesuar', 'is_active' => true]);

        $kadinUst = $this->childCategory($kadin, 'Üst Giyim', 'ust-giyim');
        $kadinAlt = $this->childCategory($kadin, 'Alt Giyim', 'alt-giyim');
        $kadinDis = $this->childCategory($kadin, 'Dış Giyim', 'dis-giyim');
        $erkekUst = $this->childCategory($erkek, 'Üst Giyim', 'ust-giyim');
        $erkekAlt = $this->childCategory($erkek, 'Alt Giyim', 'alt-giyim');
        $erkekDis = $this->childCategory($erkek, 'Dış Giyim', 'dis-giyim');

        return [
            'kadinTisort' => $this->childCategory($kadinUst, 'Tişört', 'tisort'),
            'kadinGomlek' => $this->childCategory($kadinUst, 'Gömlek', 'gomlek'),
            'kadinPantolon' => $this->childCategory($kadinAlt, 'Pantolon', 'pantolon'),
            'kadinEtek' => $this->childCategory($kadinAlt, 'Etek', 'etek'),
            'kadinMont' => $this->childCategory($kadinDis, 'Mont', 'mont'),
            'kadinCeket' => $this->childCategory($kadinDis, 'Ceket', 'ceket'),
            'erkekTisort' => $this->childCategory($erkekUst, 'Tişört', 'tisort'),
            'erkekGomlek' => $this->childCategory($erkekUst, 'Gömlek', 'gomlek'),
            'erkekPantolon' => $this->childCategory($erkekAlt, 'Pantolon', 'pantolon'),
            'erkekMont' => $this->childCategory($erkekDis, 'Mont', 'mont'),
            'canta' => $this->childCategory($aksesuar, 'Çanta', 'canta'),
            'sapka' => $this->childCategory($aksesuar, 'Şapka', 'sapka'),
        ];
    }

    protected function createColoredProduct(
        Category $category,
        string $name,
        string $color,
        int $price = 500,
        string $brand = 'Test'
    ): Product {
        return Product::create([
            'category_id' => $category->id,
            'name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'description' => $name,
            'price' => $price,
            'stock' => 5,
            'brand' => $brand,
            'color' => $color,
            'is_active' => true,
        ]);
    }

    private function childCategory(Category $parent, string $name, string $slugPart): Category
    {
        return Category::create([
            'name' => $name,
            'slug' => $parent->slug.'-'.$slugPart,
            'parent_id' => $parent->id,
            'is_active' => true,
        ]);
    }
}