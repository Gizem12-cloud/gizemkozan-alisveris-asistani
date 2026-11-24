<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AnalitikEnCokBakilan;
use App\Mcp\Tools\AnalitikSepeteEklenen;
use App\Mcp\Tools\AnalitikSikKonular;
use App\Mcp\Tools\AnalitikSonucsuzAramalar;
use App\Mcp\Tools\KategoriAgaci;
use App\Mcp\Tools\MagazaBilgisiAra;
use App\Mcp\Tools\UrunAra;
use App\Mcp\Tools\UrunDetay;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

// Mimari revizyon 6 (2026-11-24): yerel (stdio) MCP sunucusu — satıcı tarafı asistanlar (Claude Desktop; ileride T-Soft
// panelindeki Nova AI gibi) için SALT OKUMA. Başlatma: php artisan mcp:start magaza (routes/ai.php). İnternete açma ve
// kimlik doğrulama SONRA.md'de.
#[Name('T-Soft Mağaza Asistanı (salt okuma)')]
#[Version('1.0.0')]
#[Instructions('Bir T-Soft mağazasının ürün kataloğunu, bilgi sayfalarını ve alışveriş asistanının TOPLU analitiğini salt okunur verir. Her araçta "magaza" (mağaza kimliği) verilir. Analitik sayıları SQL ile hesaplanmıştır; kendin tahmin etme ya da yeniden sayma, olduğu gibi aktar. Kişisel veri yoktur ve istenmemelidir. magaza_bilgisi_ara bir şey bulamazsa uydurma, önerilen sayfaya yönlendir.')]
class MagazaServer extends Server
{
    protected array $tools = [
        UrunAra::class,
        UrunDetay::class,
        KategoriAgaci::class,
        MagazaBilgisiAra::class,
        AnalitikEnCokBakilan::class,
        AnalitikSepeteEklenen::class,
        AnalitikSonucsuzAramalar::class,
        AnalitikSikKonular::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
