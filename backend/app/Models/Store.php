<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Store extends Model
{
    protected $fillable = ['name', 'public_key', 'is_active', 'catalog_url', 'platform'];

    // Veritabanı varsayılanıyla aynı; kayıttan hemen sonra da (refresh olmadan) doğru okunsun.
    protected $attributes = [
        'platform' => 'tsoft',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function origins()
    {
        return $this->hasMany(StoreOrigin::class);
    }

    public function conversations()
    {
        return $this->hasMany(ChatConversation::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public static function generatePublicKey(): string
    {
        return 'st_'.Str::lower(Str::random(24));
    }

    // Tarayıcının Origin header'ıyla aynı biçim: küçük harf şema://host[:port], yol ve sondaki "/" yok,
    // varsayılan port yok. http/https dışındaki ya da bozuk adresler için null.
    public static function normalizeOrigin(string $origin): ?string
    {
        $parts = parse_url(trim($origin));

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);

        return $scheme.'://'.strtolower($parts['host']).($port !== null && ! $isDefaultPort ? ':'.$port : '');
    }
}
