<?php

namespace App\Knowledge;

use App\Models\Store;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// Mimari revizyon 5: mağazanın bilgi sayfaları nereden okunur?
//   - tsoft: mağazanın ana sayfasındaki bağlantılardan konuya göre bulunur (teslimat / kargo, garanti / iade / değişim,
//     gizlilik / KVKK, SSS / yardım, iletişim) + --url ile verilenler. Sadece GET, oturumsuz ve çerezsiz, sadece mağazanın
//     kendi adresi (KURALLAR: herkese açık sayfa okuma serbest; durum değiştiren istek yok).
//   - json (yerel test mağazası, sitesi yok): katalog dosyasının yanındaki "<katalog>-sayfalar.json" ([{title, url, text|html}]).
class StorePageSource
{
    // Bağlantı metni / adresinde aranır (normalize edilmeden, küçük harf).
    private const TOPICS = [
        'teslimat', 'kargo', 'gönderim', 'gonderim', 'garanti', 'iade', 'değişim', 'degisim', 'gizlilik', 'kvkk', 'kişisel veri',
        'kisisel-veri', 'sıkça sorulan', 'sikca-sorulan', 'sss', 'yardım', 'yardim', 'iletişim', 'iletisim', 'hakkımızda', 'hakkimizda',
    ];

    private const MAX_PAGES = 12;

    /**
     * @param  list<string>  $extraUrls
     * @return list<StorePage>
     */
    public function pages(Store $store, array $extraUrls = []): array
    {
        return match ($store->platform) {
            'json' => $this->jsonPages($store),
            'tsoft' => $this->tsoftPages($store, $extraUrls),
            default => throw new RuntimeException("Platform için bilgi sayfası kaynağı yok: {$store->platform}"),
        };
    }

    /** @return list<StorePage> */
    private function jsonPages(Store $store): array
    {
        $catalog = (string) $store->catalog_url;
        $path = base_path(preg_replace('/\.json$/', '', $catalog).'-sayfalar.json');

        if ($catalog === '' || ! is_file($path)) {
            throw new RuntimeException('Bilgi sayfası dosyası yok: '.$path);
        }

        $pages = [];
        foreach (json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) as $row) {
            $text = $row['text'] ?? HtmlText::extract((string) ($row['html'] ?? ''))['text'];
            $pages[] = new StorePage((string) $row['title'], (string) $row['url'], (string) $text);
        }

        return $pages;
    }

    /** @return list<StorePage> */
    private function tsoftPages(Store $store, array $extraUrls): array
    {
        $base = rtrim((string) $store->catalog_url, '/');
        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            throw new RuntimeException('Mağaza adresi yok (catalog_url).');
        }

        // [adres => bağlantı metni]; sayfada başlık (h1 / title) yoksa bağlantı metni başlık olur.
        $labels = $this->discover($base);
        foreach ($extraUrls as $extra) {
            $url = $this->absolute($base, $extra);
            if ($url !== null) {
                $labels[$url] ??= '';
            }
        }
        $labels = array_filter($labels, fn (string $label, string $url) => $this->sameHost($base, $url), ARRAY_FILTER_USE_BOTH);

        $pages = [];
        foreach (array_slice($labels, 0, self::MAX_PAGES, true) as $url => $label) {
            $response = $this->get($url);
            if ($response === null) {
                continue;
            }
            $extracted = HtmlText::extract($response);
            if (mb_strlen($extracted['text']) >= 40) {
                $title = $extracted['title'] !== '' ? $extracted['title'] : ($label !== '' ? $label : $url);
                $pages[] = new StorePage(mb_substr($title, 0, 200), $url, $extracted['text']);
            }
        }

        return $pages;
    }

    /** @return array<string, string> adres => bağlantı metni */
    private function discover(string $base): array
    {
        $html = $this->get($base.'/');
        if ($html === null) {
            throw new RuntimeException("Mağazanın ana sayfası okunamadı: {$base}");
        }

        preg_match_all('/<a\s[^>]*href\s*=\s*"([^"#]+)"[^>]*>(.*?)<\/a>/isu', $html, $matches, PREG_SET_ORDER);
        $urls = [];
        foreach ($matches as [, $href, $inner]) {
            $label = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($inner, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
            $haystack = mb_strtolower($label).' '.mb_strtolower(urldecode($href));
            $url = $this->absolute($base, $href);
            if ($url !== null && mb_strlen($label) <= 60 && $this->topical($haystack) && ! str_contains($haystack, 'sözleşme')
                && ! str_contains($haystack, 'sozlesme')) {
                $urls[$url] = ($urls[$url] ?? '') !== '' ? $urls[$url] : $label;
            }
        }

        return $urls;
    }

    private function topical(string $haystack): bool
    {
        foreach (self::TOPICS as $topic) {
            if (preg_match('/(?<!\p{L})'.preg_quote($topic, '/').'/u', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    private function get(string $url): ?string
    {
        $response = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; magaza-asistani/1.0)', 'Accept' => 'text/html'])
            ->timeout(20)
            ->get($url);

        return $response->successful() ? $response->body() : null;
    }

    private function absolute(string $base, string $href): ?string
    {
        $href = trim($href);
        if (preg_match('#^https?://#i', $href)) {
            return rtrim($href, '/');
        }
        if (str_starts_with($href, '//') || str_starts_with(strtolower($href), 'javascript:') || str_starts_with(strtolower($href), 'mailto:')
            || str_starts_with(strtolower($href), 'tel:')) {
            return null;
        }

        return rtrim($base.'/'.ltrim($href, '/'), '/');
    }

    private function sameHost(string $base, string $url): bool
    {
        return strtolower((string) parse_url($base, PHP_URL_HOST)) === strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
