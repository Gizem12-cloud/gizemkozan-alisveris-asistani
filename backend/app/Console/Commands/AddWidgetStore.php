<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\StoreOrigin;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class AddWidgetStore extends Command
{
    protected $signature = 'widget:store-add
        {name : Mağazanın adı}
        {--origin=* : Widget\'ın çalışacağı sayfa adresi (ör. https://magaza.tsoft.biz); birden fazla verilebilir}
        {--widget-url= : Widget\'ın sunulduğu adres (verilmezse services.widget.public_url)}';

    protected $description = 'Bir mağazayı kaydeder ve o mağazaya özel izleme kodunu yazar';

    public function handle(): int
    {
        $widgetUrl = Store::normalizeOrigin((string) ($this->option('widget-url') ?: config('services.widget.public_url')));

        if ($widgetUrl === null) {
            $this->error('Widget adresi yok ya da geçersiz: --widget-url verin ya da WIDGET_PUBLIC_URL ayarlayın (ör. https://<ad>.ngrok-free.dev). Kayıt yapılmadı.');

            return self::FAILURE;
        }

        $origins = [];
        foreach ($this->option('origin') as $raw) {
            $origin = Store::normalizeOrigin($raw);

            if ($origin === null) {
                $this->error("Geçersiz adres: {$raw} (http:// ya da https:// ile başlamalı). Kayıt yapılmadı.");

                return self::FAILURE;
            }

            $origins[] = $origin;
        }
        $origins = array_values(array_unique($origins));

        if ($origins === []) {
            $this->error('En az bir --origin verilmeli. Kayıt yapılmadı.');

            return self::FAILURE;
        }

        $taken = StoreOrigin::whereIn('origin', $origins)->pluck('origin')->all();

        if ($taken !== []) {
            $this->error('Bu adresler başka bir mağazaya kayıtlı: '.implode(', ', $taken).'. Kayıt yapılmadı.');

            return self::FAILURE;
        }

        try {
            $store = DB::transaction(function () use ($origins) {
                $store = Store::create([
                    'name' => $this->argument('name'),
                    'public_key' => Store::generatePublicKey(),
                    'is_active' => true,
                ]);

                foreach ($origins as $origin) {
                    $store->origins()->create(['origin' => $origin]);
                }

                return $store;
            });
        } catch (QueryException $e) {
            $this->error('Kayıt başarısız (adres aynı anda başka bir mağazaya kaydedilmiş olabilir): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Mağaza kaydedildi: {$store->name} (id {$store->id})");
        $this->line("Anahtar: {$store->public_key}");
        $this->line('İzinli adresler: '.implode(', ', $origins));
        $this->newLine();
        $this->line('İzleme kodu (panelde body konumuna eklenir):');
        foreach (explode("\n", $this->trackingCode($widgetUrl, $store->public_key)) as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    // B yöntemi (Tur 0 kararı): ngrok'un ücretsiz planı <script src> isteğine uyarı sayfası döndürdüğü için
    // widget.js, header'la fetch edilip sayfaya eklenir. Ayarlar eklenen script'in data-* özniteliklerinde.
    private function trackingCode(string $widgetUrl, string $publicKey): string
    {
        return <<<HTML
<script>
(function () {
  fetch('{$widgetUrl}/api/widget/widget.js', {
    headers: { 'ngrok-skip-browser-warning': '1' }
  })
    .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
    .then(function (code) {
      var s = document.createElement('script');
      s.setAttribute('data-api', '{$widgetUrl}');
      s.setAttribute('data-store', '{$publicKey}');
      s.textContent = code;
      document.body.appendChild(s);
    })
    .catch(function () {});
})();
</script>
HTML;
    }
}
