# Alışveriş asistanı

T-Soft mağazalarına gömülen, yapay zekâ destekli sohbet asistanı. Müşteri mağaza sayfasındaki balona doğal dille
yazar ("siyah erkek mont, 2000 TL altı"); asistan mağazanın kataloğunda ürün bulur, kart olarak gösterir, müşterinin
kendi oturumunda sepete ekler ve sipariş hazırlığını mağazanın ödeme sayfasına kadar götürür. Her mağaza kendine özel
bir izleme kodu alır; asistan T-Soft'un kaynak koduna ihtiyaç duymaz.

> Bu repo yalnızca asistandır. Projenin eski React e-ticaret sitesi ayrı repoda, ayrı klasörde, ayrı Docker projesinde
> ve ayrı veritabanında çalışır (repo ayırma aşama 1, 2026-11-24; aşama 2, 2026-12-15 — `KARARLAR.md` → "Repo ayırma").
> İkisini aynı anda açmak: "Site ile aynı anda çalıştırma".

## Mimari özeti

```
Mağaza sayfası (izleme kodu) ──► widget.js (Shadow DOM, React) ──► POST /api/widget/chat ──► Laravel ──► Ollama
                                      │                                                         │
                                      └─ sepet / sipariş: tarayıcıda, mağazanın kendi uçlarıyla   └─ Postgres
                                                                                                  ▲
                              T-Soft vitrin API'si ── catalog:sync (zamanlayıcıyla saatlik) ───────┘
```

- **Önce kod karar verir:** cevap kümesi bilinen işler (kategori, marka, renk, fiyat, sepete ekleme niyeti, sipariş
  adımları) deterministik PHP kodunda; Ollama yalnızca açık uçlu istekler için. Küçük yerel modelin tool-calling
  güvenilirliği düşük olduğu için ürün / fiyat / kimlik modelin serbest metnine bırakılmaz, kodda doğrulanır.
- **Backend T-Soft'a sepet ya da müşteri için hiç bağlanmaz.** Katalog herkese açık vitrin API'sinden okunur; sepet ve
  sipariş işlemleri widget içinde, müşterinin tarayıcısında ve oturumunda yapılır. Backend yalnızca `actions` önerir.
- **Çok mağaza:** her istek mağaza anahtarı + `Origin` ile doğrulanır; sohbet, ürün, kategori ve arama mağazaya bağlıdır.
- **Kişisel veri:** sohbet kayıtları maskelenir; şifre, T.C. kimlik no ve kart bilgisi sohbete girmez.

Ayrıntı (bir mesajın yolculuğu, araçlar, katalog, sepet, sipariş akışı, olaylar / profil): [docs/MIMARI.md](docs/MIMARI.md).

## Klasör yapısı

```
backend/                      Laravel 13 (Sail): widget uçları, karar kodu, katalog senkronu, eval, zamanlayıcı
  app/Catalog/                katalog kaynakları (T-Soft vitrin API'si, JSON dosyası) ve içe aktarma
  app/Chat/, app/Services/    karar kodu (ChatTools, WidgetTurn, CheckoutIntent, ProductTalk…), OllamaClient
  app/Profile/, app/Tracking/ olaylar, ziyaretçi profili, öneriler
  app/Widget/                 widget kimliği, özellik bayrakları, hız sınırları
  app/Console/Commands/       catalog:sync, tsoft:sync-catalog, chat:catalog-eval, widget:store-add, …
  database/catalogs/          yerel test mağazasının kataloğu (demo-giyim.json)
  routes/api.php              /api/widget/* (+ testlerin kullandığı ortak uçlar, bkz. KARARLAR → Repo ayırma)
  routes/console.php          zamanlayıcı
  tests/                      PHPUnit
frontend/                     widget (React + TypeScript, Vite)
  src/widget/                 widget kaynağı; platform adaptörleri platforms/tsoft ve platforms/dev
  widget-dev.html             geliştirme sayfası: sahte T-Soft sayfa değişkenleri + geliştirme sepeti
  vite.widget.config.ts       widget.js build'i → backend/storage/app/widget/widget.js
  tests/widget/               Vitest
docs/MIMARI.md                sistemin bugünkü hâli
tools/katalog_csv.py          demo kataloğunu T-Soft panelinin CSV Sihirbazı dosyalarına çevirir
GOAL.md, STATE.md, KARARLAR.md, SONRA.md, GUNLUK.md   proje belgeleri (ne zaman hangisi: CLAUDE.md)
```

## Kurulum (yerel)

Gerekenler: Docker (Sail için), Node 20+, [Ollama](https://ollama.com) (Mac'in kendisinde çalışır).

1. **Ollama ve model.** Varsayılan model `qwen3:1.7b` (`OLLAMA_MODEL` ile değişir):
   ```bash
   ollama pull qwen3:1.7b
   ```
   Backend Ollama'ya konteynerin içinden `http://host.docker.internal:11434` ile ulaşır (`OLLAMA_URL`).
2. **Ortam dosyası.** `backend/.env.example` → `backend/.env` olarak kopyalanır, değerler doldurulur. `.env` git'e
   girmez. Asistana özgü anahtarlar (varsayılanları `config/services.php`'de):

   | Anahtar | Varsayılan | Ne |
   |---|---|---|
   | `OLLAMA_URL` | `http://host.docker.internal:11434` | Ollama adresi |
   | `OLLAMA_MODEL` | `qwen3:1.7b` | dil modeli |
   | `WIDGET_PUBLIC_URL` | — | izleme kodundaki backend adresi (demoda ngrok adresi) |
   | `WIDGET_SCRIPT_PATH` | `storage/app/widget/widget.js` | `GET /api/widget/widget.js`'in sunduğu dosya |
   | `WIDGET_TRUST_MEMBER_ID` | `false` | tarayıcıdan gelen üye kimliğine güvenilsin mi (imza gelene kadar kapalı) |
   | `WIDGET_IN_CHAT_ORDER` | `false` | sohbet içi son onay (canlıda açmak mentor / hukuk onayı ister) |
   | `WIDGET_EVENTS_RETENTION_DAYS` | `90` | olay saklama süresi (`widget:prune`) |
   | `WIDGET_CONVERSATIONS_RETENTION_DAYS` | `180` | widget sohbeti saklama süresi |
   | `TSOFT_STOREFRONT_VERSION` | `2026-01` | vitrin API sürümü |

   Veritabanı Postgres'tir (Sail'in `pgsql` servisi; `DB_CONNECTION=pgsql`). Sail portları yalnızca `127.0.0.1`'e bağlı.
3. **Backend:**
   ```bash
   cd backend && composer install && ./vendor/bin/sail up -d
   ```
   ```bash
   cd backend && ./vendor/bin/sail artisan key:generate && ./vendor/bin/sail artisan migrate
   ```
4. **Mağaza kaydı ve katalog.** Mağazayı kaydedip izleme kodunu almak için:
   ```bash
   cd backend && ./vendor/bin/sail artisan widget:store-add "Mağaza adı" --origin=https://magaza.tsoft.biz
   ```
   T-Soft mağazasının kataloğu: `./vendor/bin/sail artisan tsoft:sync-catalog {id} https://magaza.tsoft.biz` (ilk sefer;
   sonra `catalog:sync {id}`, zamanlayıcı saatlik `catalog:sync-all`). Yerel test mağazası (geliştirme sayfası için):
   `--origin=http://localhost:5173` ile kaydedilir, platformu `json` ve `catalog_url`'i
   `database/catalogs/demo-giyim.json` yapılır, sonra `catalog:sync {id}`.
5. **Widget:**
   ```bash
   cd frontend && npm install && npm run build:widget
   ```
   Geliştirme sayfası: `npm run dev`, sonra `http://localhost:5173/widget-dev.html?store=<yerel test mağazasının anahtarı>`
   (isteğe bağlı `&api=…`, `&page=product|cart|category`, `&member=in|out`). Bu sayfa siteye ya da gerçek mağazaya
   dayanmaz: T-Soft sayfa değişkenleri sahte, sepet / hesap / sipariş `platforms/dev` adaptörleriyle sessionStorage'da.
6. **Zamanlayıcı** (katalog senkronu, profil tazeleme, eski veri temizliği): `./vendor/bin/sail artisan schedule:work`.

### Site ile aynı anda çalıştırma

E-ticaret sitesi `~/Projeler/eticaret-sitesi` klasöründedir (GitHub `Gizem12-cloud/tsoftproje`). İki projenin Sail
ayarı da `backend/compose.yaml`'dadır ve Docker Compose proje adını klasör adından alır — ikisinde de `backend`. Bu
yüzden sitenin `backend/.env`'inde `COMPOSE_PROJECT_NAME=eticaret` **şarttır**; yoksa sitenin `sail up`'ı asistanın
konteynerlerini (pgvector imajı) sitenin ayarıyla yeniden kurar. Başlatmadan önce kontrol (`proje: eticaret` yazmalı):

```bash
cd ~/Projeler/eticaret-sitesi/backend && docker compose config --format json | python3 -c 'import json,sys; print("proje:", json.load(sys.stdin)["name"])'
```

| | Asistan (bu repo) | Site |
|---|---|---|
| Docker projesi | `backend` | `eticaret` |
| Backend | http://localhost (80) | http://localhost:8090 |
| Postgres (dışarıdan) | 5432, pgvector imajı | 5434, `postgres:18-alpine` |
| Redis | 6379 | 6381 |
| Frontend | widget geliştirme sayfası 5173 | React sitesi 5174 |
| Ollama | Mac'teki Ollama (`host.docker.internal:11434`) | aynı |

```bash
cd backend && ./vendor/bin/sail up -d
```
```bash
cd ~/Projeler/eticaret-sitesi/backend && ./vendor/bin/sail up -d
```
```bash
cd ~/Projeler/eticaret-sitesi/frontend && VITE_API_URL=http://localhost:8090/api npm run dev -- --port 5174
```

## Widget mağazaya nasıl gömülür

`widget:store-add` mağazaya özel bir izleme kodu yazar; mağaza sahibi bunu T-Soft panelinde sayfanın `body`
konumuna ekler. Kod küçük bir satır içi yükleyicidir: `GET {WIDGET_PUBLIC_URL}/api/widget/widget.js`'i indirip
sayfaya `data-store` (mağaza anahtarı) ve `data-api` (backend adresi) ile ekler. Widget sayfanın T-Soft
değişkenlerinden (`PAGE_TYPE`, `PRODUCT_DATA`, `MEMBER_INFO`, sepet) bağlam okur, mesajları `/api/widget/chat`'e
gönderir. CORS yalnızca mağazanın kayıtlı adreslerine açılır. Demoda backend ngrok tüneliyle dışarı açılır; tünel
yalnızca deneme sırasında açık tutulur ve o sırada `APP_DEBUG=false` olmalıdır (STATE.md → Açık riskler).

## Test ve eval

```bash
cd backend && ./vendor/bin/sail artisan test
```
```bash
cd frontend && npm test
```
```bash
cd frontend && npx tsc -b && npm run lint
```
```bash
cd backend && ./vendor/bin/sail artisan chat:catalog-eval 1 storage/app/eval/gelistirme.json
```
```bash
cd backend && ./vendor/bin/sail artisan chat:catalog-eval 1 storage/app/eval/sinav.json --sadece-skor
```

- Testler gerçek Ollama'ya ya da gerçek T-Soft'a gitmez (`OllamaClient` mock'lanır; `Http::fake` +
  `Http::preventStrayRequests`). Test veritabanı ayrıdır (`testing`).
- Eval, botun ilk mesajdaki kararını cümle dosyasıyla ölçer (Ollama yok): doğru / YANLIŞ / ertelendi. Cümle
  dosyaları git dışındadır. Adı `sinav` ile başlayan dosya holdout'tur: yalnızca `--sadece-skor` ile çalışır, açılmaz.
- Güncel taban ve çalışma kuralları: [STATE.md](STATE.md), [CLAUDE.md](CLAUDE.md).
