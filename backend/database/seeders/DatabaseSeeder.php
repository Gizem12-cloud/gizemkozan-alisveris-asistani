<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

// Asistanın tohum verisi yok (repo ayırma aşama 1, 2026-11-24). Eski sitenin yerel kataloğunu kuran seeder'lar
// (CategorySeeder, ProductSeeder, ResetCatalogSeeder) sitenin reposunda kaldı. Mağaza katalogları komutla yüklenir:
// yerel test mağazası `catalog:sync 1` (database/catalogs/demo-giyim.json), T-Soft mağazası `catalog:sync 2`.
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        //
    }
}
