<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sprint Bölüm 5 — zamanlayıcı (Laravel Scheduler). Çalışması için bir süreç gerekir:
//   - Sail'de: ./vendor/bin/sail artisan schedule:work (açık kaldıkça her dakika bakar; terminal kapanınca durur).
//   - Gerçek sunucuda: crontab'a tek satır: * * * * * cd /proje/yolu && php artisan schedule:run >> /dev/null 2>&1
// withoutOverlapping: önceki çalışma bitmeden yenisi başlamaz (yavaş T-Soft okuması üst üste binmesin).

// Katalog: stok sık, fiyat yavaş değişiyor (hoca, 2026-10-19); saatlik tam senkron (KARARLAR.md → Katalog kopyası).
Schedule::command('catalog:sync-all')->hourly()->withoutOverlapping(55);

// Profiller olay geldikçe yenilenir; saatlik tazeleme biten ziyaretleri ve kaçanları toparlar.
Schedule::command('profiles:refresh')->hourlyAt(30)->withoutOverlapping(55);

// Eski olay ve widget sohbetleri (saklama süresi: services.widget.retention) — gece, trafik azken.
Schedule::command('widget:prune')->dailyAt('03:30')->withoutOverlapping();
