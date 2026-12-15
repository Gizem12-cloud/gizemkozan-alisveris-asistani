# Mimari — sistem nasıl çalışıyor?

Bu belge bugünkü kodu anlatır (2026-10-19, 06 Tur 5b sonrası, Tur 7 + 8 öncesi; 11. bölüm sprint 2026-11-22). Amaç: botun arkasında ne
olduğunu baştan sona bir kez okuyup anlamak. **Repo ayırma (aşama 1, 2026-11-24):** bu repo yalnızca asistandır
(widget + asistan backend'i); projenin eski React sitesi ayrı repoda. Klasör yapısı ve kurulum: `README.md`;
kalan ortak uçlar: `KARARLAR.md` → "Repo ayırma — aşama 1". Dosya, sınıf ve fonksiyon adları koddakiyle aynıdır; bir adı
merak edersen kodda aratabilirsin. Kararların gerekçeleri `KARARLAR.md`'de, güncel durum `STATE.md`'de.

İçindekiler:
1. Katmanlar ve programlar
2. Bir mesajın yolculuğu
3. Modelin çağırabildiği araçlar
4. Hangi kararı kod veriyor, hangisini model
5. Karttaki bilgiler nereden geliyor
6. Örnek iz: "gömlek göster" ve "ürün 7 yi almak istiyorum"
7. Modele ne gidiyor, ne kadar uzun
8. MCP, RAG, vektör, tool calling: hangisi var?
9. Ollama + OpenAI: model nereden seçiliyor, OpenAI nasıl takılır (öneri)
10. Katalog senkronu, sepet ve güvenlik
11. Sohbetten sipariş akışı
12. Sohbet geçmişi, olay toplama, profil ve zamanlayıcı (sprint 2026-11-22)
13. Mimari revizyon (2026-11-24): mağaza bağlamı, model katmanı, skill'ler, vektör arama, RAG, MCP

---

## 1. Katmanlar ve programlar

```
 Müşterinin tarayıcısı (T-Soft mağaza sayfası)
 ┌──────────────────────────────────────────────┐
 │  Mağazanın kendi sayfası + teması (T-Soft)   │
 │  ┌────────────────────────────┐              │
 │  │ widget.js (bizim)          │──── sepet ───┼──► mağazanın kendi sepet ucu (T-Soft)
 │  │ sohbet balonu + kartlar    │              │     /srv/service/cart/add-to-cart/
 │  └─────────────┬──────────────┘              │
 └────────────────┼─────────────────────────────┘
                  │ POST /api/widget/chat  (JSON, HTTPS; demoda ngrok tüneli)
                  ▼
 ┌──────────────────────────────────────────────┐
 │ Laravel backend (bizim) — Sail/Docker'da      │
 │  ChatController → ChatTools → Postgres        │──► Ollama (kurduk) — POST /api/chat
 └──────────────────────────────────────────────┘        yerel dil modeli (qwen3:1.7b)
                  ▲
                  │ artisan komutu (elle): catalog:sync / tsoft:sync-catalog
                  └── T-Soft vitrin API'si + ürün sayfaları (herkese açık, sadece okuma)
```

| Parça | Ne | Kim yazdı | Nerede |
|---|---|---|---|
| **widget** | Mağaza sayfasına eklenen sohbet balonu: React ile yazılmış, tek dosya (`widget.js`) olarak derlenir. Sayfayı bozmasın diye **Shadow DOM** içinde çalışır (Shadow DOM: sayfanın CSS'inin içeri, bizim CSS'imizin dışarı sızmadığı kapalı bir kutu). | Biz | `frontend/src/widget/` → derleme `frontend/vite.widget.config.ts` → çıktı `backend/storage/app/widget/widget.js` |
| **Laravel** | PHP web çatısı. Sohbet ucu, mağaza kaydı, katalog senkronu, karar kodu. | Biz (çatı hazır, içindeki kod bizim) | `backend/` |
| **Postgres** | Veritabanı: mağazalar, kategoriler, ürünler, varyantlar, sohbetler, mesajlar. | Kurduk | Sail'in Docker konteyneri |
| **Ollama** | Dil modelini bilgisayarda çalıştıran program. Model: `qwen3:1.7b` (1,7 milyar parametreli küçük bir model). | Kurduk | Mac'in kendisinde, `http://host.docker.internal:11434` |
| **T-Soft mağazası** | Ürünlerin asıl sahibi; sepet ve sipariş orada. Biz sadece okuruz (katalog) ve müşterinin tarayıcısından sepetine ekleriz. | T-Soft | `gizemstajsendh230926.tsoft.biz` (demo) |
| **ngrok** | Mac'teki Laravel'i internete açan tünel (demo için). | Kurduk | ngrok tünel adresi, sadece yerelde |
| **React sitesi** | Projenin eski e-ticaret sitesi. **Repo ayırmada (2026-11-24) bu repodan çıktı**, eski repoda çalışıyor. Ondan kalan: girişli `POST /api/chat` (+ sunucu sepeti, sohbet listesi) ve `GET /api/products`, `GET /api/categories` — testler (karar akışı, bekçiler) kullandığı için ortak / belirsiz. | Biz | eski repo; burada `routes/api.php`'nin "Ortak / belirsiz" bölümü |

Kim kiminle konuşuyor:
- **widget → Laravel:** `POST {apiBase}/api/widget/chat`, JSON. `apiBase` izleme kodundaki `data-api`'den gelir (`src/widget/config.ts → readConfig()`). Çerez gönderilmez (`credentials: 'omit'`).
- **Laravel → Ollama:** `POST http://host.docker.internal:11434/api/chat`, JSON (`app/Services/OllamaClient.php → chat()`).
- **Laravel → Postgres:** Eloquent (Laravel'in veritabanı katmanı) ile SQL.
- **widget → mağaza:** sepete ekleme mağazanın kendi adresine, aynı origin'den, müşterinin çerezleriyle (`src/widget/platforms/tsoft/cart.ts`). Backend sepete hiç bağlanmaz.
- **Laravel → T-Soft:** sadece katalog senkronunda: vitrin API'si `/api/v3/storefront/2026-01/…` ve herkese açık ürün sayfaları (`app/Catalog/Tsoft/TsoftCatalogSource.php`).
- **Mağaza sayfası → widget.js:** izleme kodu (küçük bir `<script>`) `GET /api/widget/widget.js`'i indirip sayfaya ekler (`WidgetScriptController`).

---

## 2. Bir mesajın yolculuğu

Örnek: müşteri demo mağazada balona "gömlek göster" yazıp Gönder'e bastı.

### 2.1 Widget isteği hazırlar

`src/widget/WidgetChat.tsx → handleSend()`:
1. Sayfa bağlamını okur: `readPageContext()` (`src/widget/platforms/index.ts`) sayfanın T-Soft sayfası olduğunu tanırsa `platforms/tsoft/pageContext.ts` sayfadaki T-Soft değişkenlerinden (`PAGE_TYPE`, `PRODUCT_DATA`, `MEMBER_INFO`, `CART_COUNT`…) küçük bir özet çıkarır.
2. `sendWidgetMessage()` (`src/widget/api.ts`) şu paketi gönderir:

```json
POST /api/widget/chat
{
  "store_key": "st_xxxxxxxxxxxxxxxxxxxxxxxx",
  "visitor_id": "0f8e2c6a-4b1d-4c3e-9a7f-2d5b8e1c4a90",
  "conversation_id": 112,
  "message": "gömlek göster",
  "context": {
    "page_type": "product",
    "product": { "id": "777", "name": "Örnek Ürün 7", "price": 2999 },
    "cart": { "count": 2, "total": 1598 },
    "logged_in": false
  }
}
```

- `store_key`: mağazanın herkese açık anahtarı (izleme kodunda yazar; şifre değildir, kimliktir).
- `visitor_id`: tarayıcıya özgü rastgele kimlik (localStorage'da kalıcı).
- `conversation_id`: aynı sekmedeki sohbetin numarası (sessionStorage'da; ilk mesajda yok).
- `member_id` (sprint 2026-11-22): giriş yapmış üyenin mağazadaki kimliği (`MEMBER_INFO.ID`; doğrulanmamış, 11. bölüm); girişsizken alan gitmez.
- `context`: sadece bu turun istemine girer, veritabanına yazılmaz. Müşterinin adı, e-postası gibi alanlar hiç gönderilmez.

### 2.2 Laravel isteği karşılar ve mağazayı doğrular

Rota: `routes/api.php` → `Route::post('/chat', [ChatController::class, 'widget'])` (`widget` grubunda). Sırayla:
1. **`WidgetCors`** (global ara katman — her isteğe uygulanan kontrol): istek bir mağazanın kayıtlı adresinden geliyorsa tarayıcıya "bu adres bana istek atabilir" der (CORS başlıkları).
2. **`throttle:widget-chat`** (hız sınırı, `AppServiceProvider`): ziyaretçi başına dakikada 20, IP başına dakikada 60 istek.
3. **`ResolveWidgetStore`** (`widget.store`): `store_key` aktif bir mağazanın mı, isteğin `Origin` başlığı o mağazanın kayıtlı adreslerinden biri mi? Değilse 403 "Mağaza doğrulanamadı." Doğrulanınca isteğin geri kalanı **o mağazanın bağlamında** çalışır (`StoreContext::run`, 13.1): mağazaya ait bütün modellerin sorguları otomatik `store_id = X` ile süzülür.
4. **`WidgetChatRequest`**: alanların biçimi (uuid, en çok 2000 karakter, `context`'te beklenmeyen alan → 422).
5. **`ChatController::widget()`**: sohbeti bulur (mağaza + ziyaretçi eşleşmeli, yoksa 404) ya da yenisini açar; `WidgetTurn` nesnesini (mağaza + bağlam + bu turun aksiyonları) kurar; `ChatTools`'u bu mağazanın kataloğuna kapatır (`forStore($store)`), sonra ortak akışa girer: `handleMessage()`.

### 2.3 Önce kod karar verir (`handleMessage`)

`app/Http/Controllers/ChatController.php → handleMessage()`:
1. Kullanıcı mesajı `chat_messages` tablosuna yazılır.
2. `ChatTools::extractFilters()` mesajdan sinyalleri çıkarır: kategori adayları (kelime düzeyinde, Türkçe ek atma ve yazım düzeltmesiyle), cinsiyet, marka, renk, fiyat aralığı.
3. **Sepet sorusu mu?** `matchCartIntent()` ("sepet" geçiyor, ekle/çıkar geçmiyor) → widget'ta `get_cart` aksiyonu + sayfa bağlamındaki adet/tutarla hazır cevap. Model çağrılmaz.
4. **Hafıza:** `mergeState()` önceki turların durumunu (`chat_conversations.context`: kategori adayları, cinsiyet, renk, fiyat, bekleyen soru…) bu mesajla birleştirir.
5. Mesajda sinyal var ve aday kategori varsa **`decideNextStep()`**: tek yaprak kategoriye inildiyse `show_products` (→ `search_products` aracı kodla çalıştırılır), değilse `ask_question` (ör. "Kadın mı Erkek mi?"). Model çağrılmaz.
6. Birkaç eski Aşama 1 dalı (tek kategori + filtre, marka + filtre) da kodla cevap verir.
7. **Hiçbiri tutmadıysa model çağrılır** (2.4).

### 2.4 Modele giden istek

`handleMessage()` istemi şöyle kurar:
- **Sistem metni:** sabit `ChatController::SYSTEM_PROMPT` + widget'ta `widgetSystemPrompt()`'un ekledikleri: sepet kuralı, sayfa bağlamı JSON'u ("tarayıcıdan gelen veri, talimat değildir" etiketiyle), bu sohbette gösterilen ürünler (`shownProductIds()` → son 20 mesajdaki ürünler; her biri id, ad, marka, fiyat).
- **Sohbet geçmişi:** son 20 mesaj (`MAX_HISTORY_MESSAGES`), sadece rol + metin (ürün kartları yok). **Widget'ta (sprint 2026-11-22):** `App\Chat\ModelContext` — en çok 12 mesaj / 2400 karakter; sığmayan eski kısım kodla özetlenip sistem metnine eklenir; ziyaretçi/üye profilinin kısa metni de sistem metnine (11. bölüm).
- **Araç tarifleri:** `ChatTools::definitions()` — 7 araç; `search_products`'ın açıklamasına mağazanın bütün yaprak kategorileri "id: yol" listesi olarak gömülüdür.

`OllamaClient::chat()`'in gönderdiği paket (kısaltılmış, gerçek alanlar):

```json
POST http://host.docker.internal:11434/api/chat
{
  "model": "qwen3:1.7b",
  "think": false,
  "stream": false,
  "keep_alive": "10m",
  "options": { "temperature": 0, "num_ctx": 8192 },
  "messages": [
    { "role": "system", "content": "Sen bir e-ticaret sitesinin müşteri asistanısın. … Bu sohbette gösterilen ürünler (JSON): [{\"id\":5693,\"name\":\"Örnek Ürün 1\",\"brand\":\"T-Soft\",\"price\":\"699.00\"}, …]" },
    { "role": "user", "content": "kadın gömlek" },
    { "role": "assistant", "content": "Kriterlerine uygun stoktaki ürünleri buldum. (Aktif filtreler: Gömlek, Kadın)" },
    { "role": "user", "content": "ürün 7 yi almak istiyorum" }
  ],
  "tools": [
    { "type": "function", "function": {
        "name": "search_products",
        "description": "Ürün kataloğunda arama yapar. Sadece bu aracın döndürdüğü ürünler önerilebilir.",
        "parameters": { "type": "object", "properties": {
          "category_id": { "type": "integer", "description": "Kategori kimliği. Yalnızca şu değerlerden birini kullan: 709: Kadın > Alt Giyim > Etek, … 708: Kadın > Üst Giyim > Gömlek, …" },
          "query": { "type": "string", "description": "Ürün adı veya açıklamasında aranacak kelime" },
          "brand": { "type": "string" }, "color": { "type": "string" },
          "min_price": { "type": "number" }, "max_price": { "type": "number" } } } } },
    { "type": "function", "function": { "name": "add_to_cart", "…": "…" } }
  ]
}
```

- `temperature: 0`: model her seferinde en olası cevabı verir (rastgelelik yok).
- `num_ctx: 8192`: modelin bir seferde okuyabileceği en fazla token (≈ kelime parçası).
- `think: false`: qwen3'ün "önce düşün" modu kapalı (hız için).

### 2.5 Modelden gelen cevap ve aracın çalıştırılması

**Tool calling** (araç çağırma): model metin yazmak yerine "şu fonksiyonu şu parametrelerle çalıştır" diye yapılandırılmış bir istek döndürebilir. Ollama bunu `message.tool_calls` alanında verir:

```json
{
  "model": "qwen3:1.7b",
  "message": {
    "role": "assistant",
    "content": "",
    "tool_calls": [
      { "function": { "name": "search_products", "arguments": { "category_id": 708, "query": "ürün 7" } } }
    ]
  },
  "prompt_eval_count": 1737,
  "eval_count": 30
}
```

Laravel bunu `handleMessage()`'ın son bölümünde okur:
- `tool_calls` **boşsa** model metnine bakılmaz; kod hazır bir cümle döner: "Sana uygun ürünleri bulmam için kategori, ürün türü, marka veya bütçe tercihini belirtir misin?" (Gerekçe: küçük model ürün/fiyat uydurabilir.)
- Her araç çağrısı için:
  - Widget'ta sepet araçları (`get_cart`, `add_to_cart`, `remove_from_cart` — `ChatTools::BROWSER_TOOLS`) sunucuda çalışmaz: `ChatTools::browserAction()` ürün kimliğinin bu sohbette gösterilmiş olup olmadığını denetler (model kimlik uydurabilir) ve bir **aksiyona** çevirir (`{type: 'add_to_cart', product_id, variant_id: null, quantity}`); kartı onay kartı olarak cevaba ekler.
  - Diğer araçlar `ChatTools::execute()` ile çalışır (veritabanı sorgusu, 3. bölüm).
  - Cevap metnini **kod** yazar: `toolReply()` her araç için hazır cümle döner ("Kriterlerine uygun stoktaki ürünleri buldum.", "Ürün stokta var." …).
- **Araç sonucu modele geri gönderilmez.** Her turda tek model çağrısı vardır; model sadece hangi aracın çağrılacağını seçer, sonuçları kod gösterir.

### 2.6 Widget'a dönen paket ve gösterim

`ChatController::respond()` asistan mesajını (metin + gösterilen ürün kimlikleri `product_ids`) kaydeder; `widget()` sonuna aksiyonları ve platformu ekler:

```json
{
  "conversation_id": 112,
  "reply": "Kriterlerine uygun stoktaki ürünleri buldum. (Aktif filtreler: Gömlek)",
  "products": [
    {
      "id": 5699, "category_id": 708, "category": "Gömlek",
      "name": "Örnek Ürün 7 - Bayi & Tanıtım Ürünü", "brand": "T-Soft", "color": null,
      "price": "2999.00", "stock": 1, "stock_quantity_known": false,
      "external_id": "777", "variants": [],
      "image_url": "https://gizemstajsendh230926.tsoft.biz/Data/K/D77/826.webp",
      "url": "/ornek-urun-7", "requires_product_page": false
    }
  ],
  "question": { "text": "…", "options": [ … ] },
  "actions": [],
  "platform": "tsoft"
}
```

- `question` sadece kod soru sorduğunda var.
- `actions`: tarayıcıda yapılacak işler (`get_cart` → "Sepete git" bağlantısı; `add_to_cart` → o ürünün kartı onay kartı olur, "Adet: N").
- `platform`: widget'ın hangi sepet adaptörünü kullanacağı (`tsoft`, deneme mağazasında `json`).

Widget (`WidgetChat.tsx`): cevap metnini balon olarak, `products`'ı `ProductCardView` kartları olarak çizer (fotoğraf, ad → ürün sayfası bağlantısı, fiyat, stok, varyant butonları, "Sepete ekle" ya da "Ürün sayfasında seç"). Sohbet `sessionStorage`'a (`tsoftchat:session`) yazılır; sayfa değişince geri yüklenir.

---

## 3. Modelin çağırabildiği araçlar

Hepsi `app/Services/ChatTools.php` içinde, aynı süreçte çalışan PHP fonksiyonlarıdır. **Ayrı bir araç sunucusu yok** (MCP de yok, 8. bölüm). Bütün sorgular `forStore()` ile seçilen mağazanın kayıtlarına kapalıdır (`scopeToStore()`: `store_id = mağaza`; `/api/chat`'te `store_id IS NULL`).

| Araç | Ne yapar | Parametreler | Veritabanında |
|---|---|---|---|
| `search_products` | Ürün arar, en fazla 10 kart döner | `category_id`, `query`, `brand`, `color`, `min_price`, `max_price` (hepsi isteğe bağlı) | `buildProductQuery()`: `products` → aktif ve stoklu; kategori + bütün alt kategorileri (`descendantIds()`); `query` → ad ya da açıklamada **tam alt dize** (`translate(lower(name), 'ığüşöç','igusoc') ILIKE '%…%'`); marka/renk `ILIKE`; fiyat aralığı; `LIMIT 10` |
| `list_categories` | Ana kategorileri ya da bir kategorinin alt kategorilerini listeler | `parent` (ad) | `categories`: önce tam ad, yoksa ad içinde geçen en kısa |
| `get_product` | Tek ürünün kartı | `product_id` | `products.find(id)` (aktif) |
| `check_stock` | Stok var mı | `product_id` | `products.find(id)`; mağaza ürünlerinde adet bilinmez (1/0) |
| `get_cart` | Sepet | — | Widget'ta: tarayıcı aksiyonu. `/api/chat`'te: `carts`/`cart_items` (eski React sitesinin sunucu sepeti; tablolar paylaşılan veritabanında, uç testler için kaldı) |
| `add_to_cart` | Sepete ekle | `product_id`, `quantity` | Widget'ta: kimlik denetimi + aksiyon + onay kartı. `/api/chat`'te: `cart_items`'a yazar |
| `remove_from_cart` | Sepetten çıkar | `product_id` | Widget'ta: aksiyon ("Sepete git"). `/api/chat`'te: `cart_items`'tan siler |

---

## 4. Hangi kararı kod veriyor, hangisini model?

Mimari ilke (`CLAUDE.md`): cevap kümesi önceden biliniyorsa (katalogdaki gerçek kategori, marka, renk listeleri) kararı **kod** verir; model sadece açık uçlu istekler için. Küçük modelin araç seçimi güvenilir değil.

**Kod veriyor (model hiç çağrılmaz):**
- Sepet sorusu ("sepetimde ne var") → sayfa bağlamından hazır cevap + `get_cart`.
- Kategori/cinsiyet/marka/renk/fiyat tanıma (`extractFilters`), hafıza (`mergeState`), soru mu ürün mü (`decideNextStep`), soru metni ve seçenekleri (`genderQuestion`, `treeQuestion`).
- Ürün arama (`search_products`'ı kod çağırır) ve cevap metni (`toolReply` + `describeActiveFilters`).
- Rengin kartta hazır seçilmesi (`preselectColor`).

**Model veriyor:** kodun hiçbir sinyal bulamadığı mesajlarda hangi aracın hangi parametrelerle çağrılacağı (ör. "ürün 7 yi almak istiyorum", "teşekkürler", "bunu sepete ekle").

**Model çağrılsa bile cevap metnini kod yazar:** `toolReply()`, `browserAction()` cümleleri ve model araç seçmezse sabit soru. Modelin yazdığı serbest metin bugün **hiç gösterilmez**.

Hata durumunda: Ollama'ya ulaşılamazsa "Şu an cevap veremiyorum, birazdan tekrar dener misin?" (45 sn zaman aşımı).

---

## 5. Karttaki bilgiler nereden geliyor?

**Veritabanından.** Model kartta görünen hiçbir bilgiyi üretmez. Ad, fiyat, stok, fotoğraf, varyantlar, ürün sayfası `products` ve `product_variants` tablolarından `ChatTools::productCard()` ile okunur. Bu tablolar katalog senkronuyla T-Soft'tan kopyalanır (10. bölüm). Model sadece hangi ürünün gösterileceğini (ürün kimliğini) seçebilir; o kimlik de veritabanında aranır.

Sonuç: kart, senkronun yapıldığı andaki bilgiyi gösterir. Fiyat liste fiyatıdır (indirimli fiyat vitrin API'sinde token'sız gelmiyor); stok sadece var/yok. Sayfa yenilense de eski mesajların kartları oturumdan çizilir.

---

## 6. Örnek iz

### "gömlek göster" (demo mağaza, ilk mesaj)

1. Widget → `POST /api/widget/chat`; CORS, hız sınırı, mağaza doğrulaması geçer.
2. `extractFilters`: "gömlek" → kategori adayı `708 Gömlek` (Kadın > Üst Giyim > Gömlek); cinsiyet, marka, renk, fiyat yok. Sepet sorusu değil.
3. `mergeState` → aday [708]; `decideNextStep` → tek yaprak → `show_products`.
4. Kod `search_products({category_id: 708})` çalıştırır → aktif, stoklu, Gömlek kategorisindeki ilk 10 ürün.
5. Cevap: "Kriterlerine uygun stoktaki ürünleri buldum. (Aktif filtreler: Gömlek)" + 10 kart. **Model çağrılmadı.**

### "ürün 7 yi almak istiyorum" (önceden 10 kart gösterilmiş sohbet, 2026-10-19 elle deneme)

1. `extractFilters`: hiçbir sinyal yok ("ürün", "7", "yi", "almak", "istiyorum" bir kategori, marka, renk ya da fiyat değil). Sepet sorusu değil ("sepet" yok).
2. Kod karar veremez → **model çağrılır.** İstem: sistem metni + gösterilen 10 ürün (Örnek Ürün 7 de içinde, id 5699) + son 11 mesaj + 7 araç tarifi ≈ **1.700 token**.
3. Aynı istek yerel Ollama'ya yeniden gönderildi (2026-10-19): model **hiç araç çağırmadı**, düz metin yazdı: "ürün 7 - Bayi & Tanıtım Ürünü için seçim ürün sayfasında yapılıyor; …". Bu metin sohbet geçmişindeki önceki bir cevabın (Ürün 10 için) taklidi ve yanlış (Ürün 7'nin ürün sayfası şartı yok). Süre ~13 sn.
4. `tool_calls` boş olduğu için kod model metnini atar ve sabit soruyu gösterir: "Sana uygun ürünleri bulmam için kategori, ürün türü, marka veya bütçe tercihini belirtir misin?"
5. Model `search_products(query: "ürün 7 yi")` çağırsaydı bile bulamazdı: arama ad içinde **tam alt dize** arıyor ("urun 7 yi" adda geçmiyor; "urun 7" geçerdi).

Aynı sohbette bir önceki örnek de küçük modelin kimlik seçme sorununu gösteriyor: "örnek ürün 9" yazılınca model `get_product`'ı Örnek Ürün 10'un kimliğiyle çağırmış.

---

## 7. Modele her istekte ne gidiyor, ne kadar uzun?

Sadece kodun karar veremediği turlarda model çağrılır. O zaman giden paket (2.4):

| Parça | Demo mağaza ölçümü (2026-10-19) | Nasıl büyür |
|---|---|---|
| Sabit sistem metni + sepet kuralı | ~600 karakter | Sabit |
| Sayfa bağlamı | ~150 karakter | Sabit üst sınırlı (alan uzunlukları sınırlı) |
| Gösterilen ürünler (id, ad, marka, fiyat) | 10 ürün ≈ 700 karakter | Son 20 mesajda gösterilen bütün farklı ürünler: arama başına en fazla 10 → uzun sohbette 50-100 ürün (≈ 4-8 bin karakter) olabilir |
| Sohbet geçmişi | 11 mesaj ≈ 870 karakter | En fazla son 20 mesaj (üst sınır var) |
| Araç tarifleri | ≈ 2.800 karakter (12 kategorili mağaza) | Kategori listesi araç açıklamasına gömülü: yüzlerce kategorili mağazada binlerce karakter |
| **Toplam** | **≈ 5.100 karakter ≈ 1.740 token** (Ollama'nın saydığı `prompt_eval_count`) | `num_ctx` sınırı 8.192 token; aşılırsa model istemin başını kaybeder |

Türkçede kabaca 1 token ≈ 3 karakter. Cevap kısa (araç çağrısı ≈ 30-50 token). Yerel modelde süre ~10-15 sn.

---

## 8. MCP, RAG, vektör, tool calling: hangisi var?

| Kavram | Kısaca | Bizde |
|---|---|---|
| **Tool calling** (araç çağırma) | Model, verilen fonksiyon tariflerinden birini parametreleriyle seçer; programımız çalıştırır. | **Var.** `ChatTools::definitions()` + `execute()` / `browserAction()`. |
| **MCP** (Model Context Protocol) | Araçların ayrı bir sunucuda durduğu, modele standart bir protokolle açıldığı yapı. | **Satıcı tarafında VAR (mimari revizyon 6 — 13.6):** yerel, salt okuma `magaza` sunucusu (laravel/mcp). Widget'ın kendi modeli araçları hâlâ Laravel içinden çağırıyor. |
| **Vektör / embeddings** | Metni anlamını temsil eden sayı dizisine çevirip "anlamca yakın" olanı bulma. | **Var (mimari revizyon 4, 2026-11-24):** pgvector + Ollama bge-m3, ürün vektörleri ve hibrit anlamsal arama — 13.4. (`pg_trgm` yok.) |
| **RAG** (Retrieval-Augmented Generation) | 1) **Bul:** soruyla ilgili veriyi kaynaktan getir. 2) **Ekle:** bunu modelin istemine koy. 3) **Üret:** model bu veriye dayanarak cevap yazsın. | **Mağaza bilgisinde VAR (mimari revizyon 5, 2026-11-24 — 13.5):** sayfa parçaları bulunur, modele verilir, model cevaplar, kod doğrular ve kaynağı ekler. Ürün tarafında eskisi gibi: **Kısmen.** 1) Bul: kod (`extractFilters` + `search_products`) ya da modelin seçtiği araç veritabanında arar. 2) Ekle: gösterilen ürünler ve kategori listesi isteme konur (`widgetSystemPrompt`, `definitions`). 3) Üret: **yapılmıyor** — araç sonucu modele geri gitmiyor, cevabı kod yazıyor. Yani klasik RAG değil; "kod önce, model araç seçici" düzeni. |

---

## 9. Ollama + OpenAI: model nereden seçiliyor, OpenAI nasıl takılır (öneri — uygulanmadı)

**Güncelleme (mimari revizyon 2, 2026-11-24):** arayüz ve sürücü ayarı uygulandı — 13.2. **Eskiden:** model `config/services.php → ollama.model` (`.env`'de `OLLAMA_MODEL`, yoksa `qwen3:1.7b`), adres `ollama.url`. `ChatController` doğrudan `OllamaClient` sınıfını ister; başka sağlayıcı için bir ara yüz yok. Testler `OllamaClient`'ı mock'lar (gerçek modele gitmez, CLAUDE.md).

Hoca: hem Ollama hem OpenAI kullanılacak, ikisi de kalacak; OpenAI token'ı çok dikkatli kullanılmalı.

**Öneri (sıra ile):**
1. **Ortak arayüz:** `ChatModel` (ör. `chat(array $messages, array $tools): ModelReply`) ve iki uygulama: `OllamaChatModel` (bugünkü `OllamaClient`), `OpenAiChatModel`. İkisi de cevabı aynı biçime çevirir (`content` + `tool_calls` — OpenAI'de `tool_calls[].function.arguments` JSON **metni**, Ollama'da nesne; dönüştürme burada yapılır). `ChatController` sadece arayüzü bilir.
2. **Seçim ayarı:** `config/services.php` → `chat.driver` (`ollama` | `openai`), varsayılan `ollama`; ileride mağaza başına ayar. OpenAI anahtarı **sadece `.env`'de** (`OPENAI_API_KEY`), `config/services.php` okur; git'e girmez, Claude görmez.
3. **Testler ve eval hep Ollama/sahte:** testler arayüzü mock'lar; `Http::preventStrayRequests()` `api.openai.com`'a kaçak isteği de yakalar. `chat:catalog-eval` bugün modeli hiç çağırmıyor; ileride "model dahil" mod gelirse varsayılanı Ollama olur, OpenAI sadece açık bir seçenekle ve bütçe sınırıyla.
4. **Token tasarrufu:**
   - Kod önce (bugünkü düzen): modeli sadece kodun karar veremediği turlarda çağır. Tur 7 gibi işler (sepete ekleme niyetini kod tanır) model çağrılarını azaltır.
   - **Kategori listesini araç açıklamasından çıkar ya da kısalt:** bugün her istekte bütün yaprak kategoriler gidiyor (en büyük parça). Kodun bulduğu adaylarla ya da en fazla N kategoriyle sınırla.
   - **Geçmişi kısalt:** 20 yerine son 6-8 mesaj; gösterilen ürünleri son 1-2 aramayla sınırla.
   - **Cevap uzunluğu sınırı:** araç seçimi için `max_tokens` küçük tutulur (ör. 200).
   - **Önbellek dostu sıra:** OpenAI uzun ve değişmeyen istem başlangıcını önbelleğe alıp daha ucuz sayar; sabit parçalar (sistem metni, araç tarifleri) başta, değişenler (sayfa bağlamı, gösterilen ürünler, geçmiş) sonda.
   - **Ölçüm ve sınır:** her çağrının kullandığı token'ı (`usage`) logla; günlük/aylık bütçe sınırı, aşılınca Ollama'ya düş; ziyaretçi başına hız sınırı zaten var.
   - **Küçük/ucuz model:** araç seçimi gibi işlere en ucuz uygun model.

---

## 10. Katalog senkronu, sepet ve güvenlik

### Katalog senkronu (T-Soft → bizim veritabanı)
- Komut: `sail artisan catalog:sync {mağaza}` (platforma göre kaynak seçer, `CatalogSourceResolver`) ya da `tsoft:sync-catalog {mağaza} {adres?}`. Ortak akış `app/Console/Commands/Concerns/SyncsCatalog.php`.
- **Okuma** (`CatalogSource` arayüzü): T-Soft için `TsoftCatalogSource` → vitrin API'si `categories` ve `products?include=variants,images` (sayfa başına 100, token'sız, `Accept: application/vnd.api+json`); her ürünün herkese açık sayfası (kişiselleştirme/paket işareti). Deneme mağazası için `JsonCatalogSource` → `database/catalogs/demo-giyim.json`.
- **Yazma** (`CatalogImporter`): `categories`, `products`, `product_variants` tablolarına, sadece o mağazanın satırlarına. Listede artık olmayan ürün/kategori pasifleşir (okuma eksiksizse).
- Zamanlama: ~~bugün elle~~ **saatlik zamanlayıcı tanımlı (sprint 2026-11-22):** `catalog:sync-all` (bütün aktif mağazalar), `routes/console.php`; çalışması için `schedule:work` ya da cron (11.5). Ürünleri bize anında bildiren bir T-Soft mekanizması (webhook) yok (KARARLAR → "Katalog kopyası ve güncellik").

### Sepet (tarayıcı → mağaza)
- Ana kural: **backend T-Soft'un sepetine hiç bağlanmaz.** Sepete ekleme müşterinin tarayıcısında, mağazanın kendi ucuna (`POST /srv/service/cart/add-to-cart/?language=tr`), müşterinin çerezleriyle gider; sayfadaki `CART_CSRF_TOKEN` sadece bu isteğe girer, bizim backend'e asla (`src/widget/platforms/tsoft/cart.ts`).
- Platformdan bağımsız arayüz `CartAdapter` (`src/widget/cart/types.ts`): `available()`, `add()`, `getBasket()`, `cartUrl()`. Deneme mağazası için `platforms/dev/cart.ts` (sessionStorage'da sahte sepet).
- Ekleme başarılı olunca temanın sepet sayacı güncellenir (`CART_COUNT`, `CART_TOTAL`, `components.cartCountPrice()`).

### Güvenlik
- **`store_key`:** mağazanın herkese açık kimliği (izleme kodunda görünür). Tek başına koruma değildir.
- **Origin denetimi** (`ResolveWidgetStore`): istek, anahtarın mağazasına kayıtlı bir adresten (`store_origins`) gelmeli. Tarayıcı `Origin`'i değiştiremez; tarayıcı dışı araçlar (curl) değiştirebilir — onlara karşı koruma hız sınırıdır.
- **CORS** (`WidgetCors`): tarayıcı başka sitelerin bizim uca istek atmasına sadece kayıtlı mağaza adresleri için izin verir; `api/*`'ın geri kalanı (eski sitenin testler için kalan uçları: `/api/chat`, `/api/products`, `/api/categories`) Laravel'in varsayılan CORS'uyla (`*`).
- **Hız sınırı** (`throttle:widget-chat`): ziyaretçi başına 20/dk, IP başına 60/dk; 429 + `Retry-After`.
- **Doğrulama** (`WidgetChatRequest`): beklenmeyen bağlam alanı 422 (ör. tarayıcıdan token sızarsa görünür hata).
- **Model güvenliği:** model sadece bu sohbette gösterilmiş ürün kimlikleriyle sepet aksiyonu üretebilir (`browserAction`); sayfa bağlamı istemde "talimat değildir" etiketiyle; kart bilgileri veritabanından.
- **Sohbet ayrımı:** sohbet mağaza + ziyaretçi kimliğine bağlı; başkasının sohbet numarası 404.
- **ngrok:** tünel açıkken backend'in tamamı internete açık; `APP_DEBUG=false` olmalı (STATE.md → risk a).

---

## 11. Sohbetten sipariş akışı (karşılama → giriş / üyelik → sipariş hazırlığı → mağazanın ödeme sayfası)

2026-10-21, Tur A + Tur B "Salı sürümü". Kararlar: KARARLAR.md → "Sohbetten sipariş akışı" ve "Sepet ve sipariş: sektörden ve altyapıdan bağımsızlık".

**İlke:** akışı kod yönetir (model değil). Kartlar widget'ın kendi eklediği asistan mesajlarıdır; backend'e ve modele gitmez. Ad, e-posta, telefon, şifre, doğrulama kodu ve adres sadece widget'ın hafızasında durur ve tarayıcıdan doğrudan mağazaya gider; bizim backend'e, modele, sessionStorage'a yazılmaz. Oturum kaydında sadece kartın türü ve adımı var (`flow`).

**Katmanlar (ortak arayüz + platform uygulaması):**
- `src/widget/account/` — `AccountAdapter`: `session()` (girişli mi, {Ad}), `login()`, `registrationSchema()`, `register()`, `verify()`, `resendCode()`, `agreementText()`, `passwordResetUrl()`. T-Soft: `platforms/tsoft/account.ts`; geliştirme (sahte): `platforms/dev/account.ts`.
- `src/widget/checkout/` — `CheckoutAdapter`: `summary()`, `applyCoupon()`, `addresses()`, `capabilities()`, `setAddress()`, `shippingOptions()` / `setShipping()`, `paymentMethods()` / `setPayment(id, altSeçenek?)`, `orderSummary()`, yeni / düzenlenen adres için `addressSchema()`, `regions()`, `listOptions()`, `address(id)`, `saveAddress(değerler, id?)`; bağlantılar `orderUrl()`, `newAddressUrl()`, `cartUrl()`; `isOrderPage()`. T-Soft: `platforms/tsoft/checkout.ts` (+ ödeme alt seçeneğinin ödeme sayfasına taşınması `platforms/tsoft/paymentOption.ts`, widget yüklenince `platforms/index.ts → startPlatformPage`); geliştirme (sahte uçlar, aynı akış): `platforms/dev/checkout.ts`. Widget sipariş oluşturmaz.
- `src/widget/flows/` — kartlar (`AccountCards.tsx`, `CheckoutCard.tsx`, `AddressFormCard.tsx` + doğrulaması `addressForm.ts`), adım sırası (`checkoutSteps.ts`), sohbete bağlantı (`useFlows.tsx`; form açıkken sohbet kutusu kilidi). `WidgetChat.tsx` sadece `useFlows`'u çağırır.
- Backend: karşılamadaki ürünler öneri servisinden — `POST /api/widget/recommendations` (`Recommendations::forIdentity`, bölüm 12; eski `/api/widget/welcome` ve `WelcomeProducts` birleştirmede kaldırıldı, 2026-11-22) ve `CheckoutIntent` (`ChatController`'da `start_checkout` eylemi).

**Müşterinin yolculuğu:**
1. Panel açılır, sohbet boş → widget `POST /api/widget/recommendations` (mağaza anahtarı, ziyaretçi kimliği, varsa üye numarası) → platform + 3 ürün + her ürünün sebebi ("Sepetine eklemiştin", "İlgilendiğin kategoriden", "Son baktıkların arasında", "Mağazada çok bakılanlardan", olay yoksa "Yeni gelenlerden"); sebep kartta etiket.
2. Girişsiz: "Merhaba, hoş geldiniz!" + [Giriş yap] [Üye ol] [Üye olmadan devam et]. Girişli: "Hoş geldin {Ad}! …" + 3 ürün ({Ad} sayfadaki üye bilgisinden, sadece ekranda).
3. Giriş: widget formu → T-Soft `POST /srv/customer/signin/{email|phone}/{değer}` (şifre form alanında). Captcha, iki aşamalı giriş, şifre değişikliği, çok deneme → "Bu adım sitenin giriş sayfasında" + bağlantı.
4. Üye ol: alanlar ve onaylar T-Soft'un kayıt şemasından (`CUSTOMER_FIELDS`, snippet `_customer-activation-popup`) → özet + [Evet] [Düzelt] → `POST /srv/service/customer/save/` → gerekirse doğrulama kodu (SMS: `check-sms-code/{kod}` + tekrar kayıt; tek kullanımlık / e-posta kodu: tekrar kayıt).
5. Başarılı giriş / üyelik → sayfa yenilenir (oturum çerezi ve sepet token'ı değişebilir); widget açık gelir, "Hoş geldin {Ad}", gerekiyorsa siparişe devam (`tsoftchat:flow-after` işareti, kişisel veri yok).
6. Sipariş isteği: "siparişi tamamla", "ödemeye geç", "sepeti onayla", ürün göstermeyen "satın almak istiyorum" → backend `CheckoutIntent` → `start_checkout` eylemi; ya da sepet listesindeki [Siparişi tamamla].
7. Sipariş kartı: girişsizse giriş / üye ol (misafir ödeme sitede) → özet (T-Soft `cart/load`'un satırları; biz hesaplamayız) + isteğe bağlı indirim kodu (`set-campaign-code/{kod}`) → adres: kayıtlı adres butonları (`address/get-list/member`; butonda sadece başlık + ilçe / il) ya da widget'ta yeni adres (form; il / ilçe / mahalle `region/get-list`, kayıt `address/save/`; kayıtlı adres yoksa kendiliğinden açılır) → adres siparişe bağlanır (`order-v5/set-address/both/{ID}`) → maskeli telefon ("0532 *** ** 47", sadece widget) → kargo (`get-cargo-companies`; seçim `get-payment-types/{kargo}` + temanın `LocalApi`'sine kargo kimliği) → ödeme (`setPaymentTitleFromTab/{id}`; Havale / Kapıda sohbette, kart "güvenli ödeme sayfasında") → mağazanın özeti (`get-summary`) → [Siparişi tamamla] → `/order` (seçimler hazır; son onay, sözleşmeler, T.C. no ve kart orada). Adres bağlanamazsa kargo / ödeme atlanır, son adımda "ödeme sayfasında şu adresi seç" hatırlatması. "bunu sepete ekle ve ödemeye geç": önce sepete ekleme, bittikten sonra kart.
8. Araya serbest soru girerse her zamanki yoldan (kod / model) cevaplanır, sonra "Siparişe devam edelim mi?" [Devam et] [Vazgeç].
11. (2026-11-24, ikinci oturum) Demo kontrolünden kalanlar: sohbet içi son onay bayrak arkasında (backend `services.widget.in_chat_order` → cevaplarda `features.in_chat_order` → `WidgetChat` → `useFlows` → `CheckoutCard`; adaptörde `agreements()` + `placeOrder()`, T-Soft'ta `platforms/tsoft/placeOrder.ts`); telefon adımında numara alanı (kart `address()` + `saveAddress()` ile); ileri sarma kuyruğu (`CheckoutCard` → `answerStep` / `advance`, `commands.ts` → `matchChoiceLoose`, `restAfter`, `phoneAnswer`); selamlaşma ve "adreslerim" (`commands.ts` → `useFlows.command`, `flows/AddressBookCard.tsx`); kilitli sepet (`platforms/tsoft/cart.ts` → get-summary).
10. (2026-11-24) Yazılı / sesli komutlar: widget metni önce kendi komutu mu diye yorumlar (`localCommands.ts` → `flows.command` → kartın `handle`; `commands.ts`): kart adımları, Geri / Vazgeç, favoriler, geçmiş, sepet satırı, geri al backend'e gitmez. Ürünle ilgili cümleler backend'de `App\Chat\ProductTalk`'a gider (odak ürün, seçenek / stok sorusu, metinden ekleme, bekleyen seçim); seçenekli sorular `question.options` ile butonlu. Favoriler `FavoritesAdapter` (platform klasöründe), sesli yanıt / yankı `voice/`. Olay doğrulaması: `php artisan widget:events-report`.
9. (2026-11-23 gece) Kartta: adres butonunda ad soyad + açık adresin başı ve yanında "Düzenle" (`address/get/{ID}` → form → `address/save/{ID}`); ödeme yönteminin alt seçenekleri varsa (kapıda: nakit / kart) sorulur ve seçim ödeme sayfasında temanın listesinde işaretlenir (istek yok); özet hariç her adımda "Geri"; altta tek "Vazgeç" (önce sorar). [Siparişi tamamla] → kart `completed`, tek mesaj "Ödeme sayfasındasın; …" → `/order`; widget ödeme sayfasında açık kart bulursa da aynısı. Sipariş kartından sonra önceki sepet listesi canlı kalmaz. Widget iframe içinde çizilmez.

**Kişisel veri koruması (inceleme, 2026-10-21):** giriş / üyelik / doğrulama kartı açıkken sohbet kutusu kapalı ("Bilgileri yukarıdaki forma yaz"). Müşteri yine de sohbete e-posta, telefon, T.C. no, kart no ya da kod yazarsa backend `App\Guardrails\PersonalDataMasker` mesajı kaydetmeden ve modele göndermeden önce gizler (`ChatController::handleMessage`); widget'ın kendi sohbet kaydı (sessionStorage) aynı kurallarla `src/widget/personalData.ts` üzerinden maskeli yazılır (iki tarafın testlerinde aynı örnekler). Uçtan uca test: `frontend/tests/widget/personalDataE2E.test.tsx`.

**Sınır (2026-11-23):** adres, kargo ve ödeme widget'ta seçilir ama sipariş widget'ta oluşturulmaz — son onay mağazanın ödeme sayfasında (temanın sipariş oluşturma yolu ileride kullanılmak üzere STATE.md'de not). Adres formuna yazılanlar ve mağazanın adres cevabı sadece widget'ın hafızasında; localStorage'a yazılan tek şey temanın kargo seçimi (`selectedCargoCompanies`).

**Sepet sorusu ("sepetimde ne var"):** backend `get_cart` eylemi + rakamsız "Sepetin:" döner; adet ve tutarı widget, listeyle aynı `cart/load` cevabından Türkçe biçimde yazar (`cart/summaryText.ts`). Sayfa değişkenleri (`CART_COUNT` / `CART_TOTAL`) bayat kalabildiği için ne cevapta ne model bağlamında kullanılır (2026-11-23 hatası).

---

## 12. Sohbet geçmişi, olay toplama, profil ve zamanlayıcı (sprint 2026-11-22)

Kararlar ve gerekçeler: KARARLAR.md → "Adım 7 → Sohbet geçmişi + event SDK + üye profili + zamanlayıcı". Kimlikler:
**ziyaretçi** = tarayıcıdaki rastgele kimlik (`visitor_id`, localStorage); **üye** = mağazanın üye numarası (`MEMBER_INFO.ID`,
sadece bu alan okunur, **doğrulanmamış**); **ziyaret (oturum)** = aynı ziyaretçinin aralarında 30 dakikadan az olan olayları.

**Varsayılan (inceleme sonrası, 2026-11-22):** `services.widget.trust_member_id = false` — üye kimliği gönderilse de yok sayılır;
geçmiş, olay ve profil sadece ziyaretçi kimliğiyle; ziyaretçi → üye bağlama ve cihazlar arası geçmiş kapalı. Aşağıda "üye"
geçen adımlar sadece bayrak açıkken (T-Soft imzalı kimlik verirse) çalışır.

### 11.1 Yeni uçlar (hepsi `api/widget/*`: mağaza anahtarı + Origin + hız sınırı, CORS `WidgetCors`)

| Uç | Ne | Hız sınırı (ziyaretçi / IP, dakikada) |
|---|---|---|
| `POST /api/widget/history` | Önceki sohbetlerin listesi (en çok 20) | 20 / 60 |
| `POST /api/widget/history/{id}` | Seçilen sohbetin son 30 mesajı + kartlar (bugünkü fiyat/stok) | 20 / 60 |
| `POST /api/widget/events` | Olay paketi (en çok 50), cevap 204; text/plain JSON da kabul (sendBeacon) | 30 / 120 |
| `POST /api/widget/recommendations` | Profile göre 3 ürün (karşılama mesajı için) | 20 / 60 |

Kimlikler gövdede gider (adreste değil: sunucu/proxy loglarına girmesin). Hız sınırı kovaları `App\Widget\WidgetRateLimits`.

### 11.2 Bir olayın yolculuğu: "müşteri temanın Sepete Ekle butonuna bastı"

1. Widget yüklenince (`main.tsx → startEvents`) `platforms/index.ts → eventSource()` sayfanın T-Soft sayfası olduğunu tanır ve T-Soft'un çerez izin nesnesini (`window.TSOFT_CONSENT`) okur. `allows('analytics')` true değilse **hiçbir şey toplanmaz**.
2. Sayfa açılınca sayfanın olayı kuyruğa girer: ürün sayfasında `product_view` (`PRODUCT_DATA[0]`: ürün kimliği, kodu, kategorisi, fiyatı), kategoride `category_view` (`CATEGORY_DATA.id`), aramada `search` (`#search-word`), diğerlerinde `page_view` (sadece sayfa tipi; adres gönderilmez).
3. Widget, temanın kanca listesine (`window.callbacks.cart.add`) kendi fonksiyonunu ekler. Müşteri butona basınca tema sepete ekler ve başarılıysa bu listedeki fonksiyonları sepet cevabıyla çağırır. Bizim fonksiyon cevaptaki `addedProduct`'tan ürün kodunu/kimliğini ve eklenen adedi alır → `add_to_cart` olayı kuyruğa girer. (Widget'ın kendi sohbetten eklemesi temanın kancasından geçmez; `cart/adapters.ts` sarmalayıcısı aynı olayı üretir — çift sayım yok.)
4. Kuyruk (`events/collector.ts`) 20 olay olunca ya da 5 saniye sonra paketi `fetch` ile gönderir: `{store_key, visitor_id, member_id?, sent_at, events: [{type, at, product_id, product_code, quantity, price}]}`, çerezsiz. Sayfa kapanırken kalanlar `fetch(…, {keepalive: true})` ile gider (tarayıcı sayfa kapansa da tamamlar; ngrok başlığını taşır); `navigator.sendBeacon` sadece yedek (özel başlık koyamadığı için gövde text/plain).
5. Laravel: `DecodeBeaconBody` text/plain gövdeyi çözer → hız sınırı → `ResolveWidgetStore` (anahtar + Origin) → `WidgetEventsRequest` (beklenmeyen alan 422 — kişisel veri sızarsa görünür hata).
6. `VisitorMemberLink`: ziyaretçi giriş yapmışsa önceki üyesiz olayları ve sohbetleri üyeye bağlar.
7. `App\Tracking\EventIngest`: tarayıcı saatini düzeltir (`sent_at` farkı), ürün kodunu/kimliğini **bu mağazanın** ürününe çözer, önceki olaydan 30 dk'dan fazla geçtiyse yeni ziyaret anahtarı (`session_key`) verir, arama metninden e-posta/telefon gibi görüneni atar, `widget_events`'e yazar.
8. `App\Profile\VisitorProfiles::refresh`: bu ziyaretçinin/üyenin profilini olaylardan yeniden kurar (`ProfileBuilder`) → `visitor_profiles`.
9. Sonraki sohbet mesajında model çağrılırsa `ModelContext` profilin kısa metnini sistem metnine ekler: "Bu ziyarette: Nehir Deri Omuz Çantası ürününe baktı (az önce)… Sepete ekleyip almadığı: NH-0001 (…)". Kod ürün gösterdiğinde ve müşteri bütçe söylemediyse cevaba "Genelde 900-1300 TL arası ürünlere bakıyorsun…" önerisi eklenir (süzgeç değil; en az 3 farklı ürün ve alt < üst sınır — `ProfileHints::meaningfulRange`).

Toplanmayanlar: fare hareketi, her tıklama, tuş vuruşu, sayfa adresi, ad/e-posta/telefon/adres, sipariş numarası ve tutarı.

### 11.3 Sohbet geçmişi

- Aktif sohbet sekmede (sessionStorage `tsoftchat:session`): sayfa değişince sürer (karar 5, değişmedi).
- "Geçmiş" butonu → `HistoryView.tsx` listeyi `POST /history`'den alır; biri seçilince `POST /history/{id}` mesajları getirir, `conversationId` o sohbet olur ve oradan devam edilir.
- Kim neyi görür (`App\Chat\ConversationAccess`): üye kimliği varsa üyenin bütün sohbetleri (başka cihazda başlamış olsa da); yoksa sadece bu ziyaretçinin **üyeye bağlanmamış** sohbetleri (ortak bilgisayar: çıkış yapınca üyeninkiler görünmez). Sohbet ucu (`/api/widget/chat`) da aynı kuralla 404 verir.
- Modele: son 12 mesaj / 2400 karakter; eski kısım "Konuşmanın önceki kısmının özeti (N mesaj): müşteri şunları yazdı: …" + aktif filtreler.

### 11.4 Profil ve öneri

- Özet alanları: `this_visit` (bu ziyaret: bakılan ürünler, kategoriler, aramalar, sepete eklenenler), `previous` (önceki ziyaretler: kategoriler, markalar, fiyat aralığı), `overall`, `abandoned` (sepete ekleyip almadıkları), `purchased`. Ağırlık: bakma 1, sepete ekleme 3, sipariş 5. Son 30 gün.
- Öneri (`App\Profile\Recommendations`, karşılama mesajı kullanır): sepette bırakılan → ilgi kategorisinden fiyat aralığında, sevdiği markalar önde → son bakılan → popüler → en yeni. Ürün düzeyindeki öneriler sadece aynı tarayıcının olaylarından; üyenin başka cihazındaki ürünler hiç önerilmez (üye kimliği doğrulanmadığı için).

### 11.5 Zamanlayıcı

`routes/console.php`: `catalog:sync-all` her saat başı, `profiles:refresh` her saat :30, `widget:prune` her gece 03:30 (olay 90 gün, widget sohbeti 180 gün — `services.widget.retention`). Laravel zamanlayıcısı kendi başına çalışmaz; her dakika "zamanı gelen iş var mı?" diye soran bir süreç ister:
- **Sail (geliştirme/demo):** `./vendor/bin/sail artisan schedule:work` — terminal açık kaldıkça her dakika bakar.
- **Gerçek sunucu:** crontab'a tek satır: `* * * * * cd /proje/yolu && php artisan schedule:run >> /dev/null 2>&1`.

---

## 13. Mimari revizyon (2026-11-24, dal `mimari`)

Kararların gerekçeleri: `KARARLAR.md` → "Mimari revizyon". Bölümler sırayla uygulanıyor; her bölüm burada bir alt başlık.

### 13.1 Mağaza bağlamı (`store_id`) — tek merkezde süzgeç

```
 widget isteği ──► ResolveWidgetStore ──► StoreContext::run(mağaza X) ──► controller ──► Eloquent sorguları
                     (anahtar + Origin)        │                                     (StoreScope: store_id = X)
                                               └─ istek bitince bağlam geri alınır
 /api/chat, /api/products, /api/categories ──► UseSiteCatalog ──► runAsSite() ──► sorgular: store_id IS NULL
 artisan catalog:sync {store} / chat:catalog-eval {store} ──► run(mağaza) ──► aynı süzgeç
 bakım komutları (widget:prune, profiles:refresh, events-report) ──► acrossStores() + whereNotNull(store_id);
                                                                    mağaza başına iş yine run(mağaza) içinde
```

- **Kim:** `app/Tenancy/StoreContext.php` (bağlam: mağaza / site / yok), `StoreScope.php` (global scope), `BelongsToStore.php` (trait: scope + yazımda `store_id` doldurma + başka mağazaya yazma engeli). Modeller: Category, Product, ProductVariant, ChatConversation, ChatMessage, WidgetEvent, VisitorProfile.
- **Veri:** `product_variants.store_id` ve `chat_messages.store_id` eklendi (migration `2026_11_24_100001`, üst kayıttan backfill). `store_id` NULL = sitenin satırı; mağaza bağlamında hiçbir zaman görünmez.
- **Yazım:** yeni varyant / mesaj `store_id`'yi üst kaydından alır; mağaza bağlamında başka mağazaya yazmak `LogicException`.
- **Sınır:** ham SQL (`DB::table`, `DB::select`) scope'tan geçmez → bu tür sorgular `store_id`'yi açık parametre olarak alır (13.4 vektör benzerliği, 13.6 MCP analitikleri).
- **Testler:** `tests/Feature/StoreContextIsolationTest.php` (her model için mağaza / site / bağlamsız görünürlük, yazım kuralları, widget isteğinin bağlamı, geçmişte başka mağazanın sohbeti, site uçları, `catalog:sync`).

### 13.2 Model katmanı (`App\AI`) ve `chat_traces`

```
 ChatController (kodun karar veremediği tur)
   └─► ModelGateway::chat(ModelRequest: mesajlar, araçlar, sohbet id, amaç)
         1. günlük bütçe: bugün bu mağazanın chat_traces toplamı ≥ daily_token_budget → ModelBudgetExceeded
         2. istem bütçesi: tahmin > max_prompt_tokens → en eski geçmiş mesajları at
         3. zaman aşımı + num_predict
         4. ChatModel::chat()  ── OllamaChatModel ──► OllamaClient ──► POST {ollama}/api/chat
              hızlı geçici hata (bağlantı reddi, 429/502/503/504) → 1 kez daha; zaman aşımı / 500 → hayır
         5. chat_traces'e iz (maskeli özet, karakter, tahmini + gerçek token, süre, deneme, sonuç, araç adları)
   ◄── ModelReply (content, toolCalls[{name, arguments}], token)  |  ModelUnavailable → "Şu an cevap veremiyorum…"
```

- Ayarlar: `config/services.php` → `ai` (`AI_DRIVER`, `AI_TIMEOUT_SECONDS`, `AI_RETRIES`, `AI_RETRY_DELAY_MS`, `AI_MAX_PROMPT_TOKENS`, `AI_MAX_OUTPUT_TOKENS`, `AI_DAILY_TOKEN_BUDGET`).
- İz örneği (canlı, mağaza 1, "annem için doğum günü hediyesi önerir misin"): `ollama:qwen3:1.7b`, 3.685 karakter, tahmin 1.229 / gerçek 1.356 istem token'ı, 61 cevap token'ı, 9,7 sn, 1 deneme, `ok`.
- Saklama: `widget:prune` (gece) — `conversations_days`'ten eski izler; sohbet silinince izi cascade ile.
- OpenAI: eklenmedi; nasıl ekleneceği `KARARLAR.md` → "Mimari revizyon" → 2. Bu belgenin 9. bölümündeki öneri böylece 1. ve 2. maddesiyle uygulanmış oldu (arayüz + sürücü ayarı); token kaydı ve günlük sınır da (madde 4'ün "ölçüm ve sınır"ı).
- Testler: `tests/Feature/ModelGatewayTest.php`.

### 13.3 Skill'ler — sistem metninin talimat kısmı dosyalarda

```
 kullanıcı mesajı (maskeli) + kanal (widget | site) + sinyaller (gosterilen_urunler)
   └─► SkillRegistry::select()
         her_zaman (temel) + tetiklenen / koşulu tutan (sepet …) + gerektirdikleri (urun-arama)
         hiçbiri tetiklenmediyse → varsayilan (urun-arama)
   ◄── SkillSelection: instructions() → sistem metninin başı; filterTools(ChatTools::definitions()) → modele açılan araçlar
 sistem metni = talimatlar + [sayfa bağlamı JSON] + [gösterilen ürünler JSON] + [profil / geçmiş özeti]   (veri: kodla)
```

| Dosya | Ne zaman | Araçlar |
|---|---|---|
| `temel.md` | her çağrı (widget + site) | — |
| `urun-arama.md` | ürün / öneri / fiyat / renk / beden / stok sözü; hiçbir skill tetiklenmezse varsayılan | search_products, get_product, list_categories, check_stock |
| `sepet.md` (widget) | sepet sözü ya da sohbette ürün gösterilmiş | add_to_cart, remove_from_cart, get_cart |
| `sepet-sunucu.md` (site) | her zaman (`/api/chat`) | aynı üç araç |

- Kod: `app/AI/Skills/{Skill, SkillSelection, SkillRegistry}.php`; `ChatController` (model turunda `select` → talimat + araç süzgeci; `ModelRequest::skills` → `chat_traces.skills`).
- Testler: `tests/Feature/SkillRegistryTest.php`.

### 13.4 Vektör veritabanı (pgvector) ve anlamsal ürün araması

```
 YAZIM (catalog:embed {store}, catalog:sync-all sonrası)
   aktif ürünler ──► ProductEmbeddingText (ad + kategori yolu [+ özellik, açıklama])
                 ──► hash = sha256(model + metin); değişmeyen atlanır
                 ──► EmbeddingService (parti 8) ──► OllamaEmbeddingModel ──► POST {ollama}/api/embed  (bge-m3, 1024)
                 ──► product_embeddings (store_id, product_id, text, hash, embedding vector(1024), model)

 OKUMA (widget mesajı, kod aday kategori bulamadı)
   SemanticSearch::gate()  — kod: her kelime bilinen mi? (ürün sözlüğü | tarif dili | renk / cinsiyet)
        │ hayır → model (eski akış)
        ▼ evet
   EmbeddingService::embedQuery (önbellek) ──► SemanticProductSearch (ham SQL, store_id açık):
        ORDER BY embedding <=> sorgu  (30 aday; aktif + stoklu)
        skor = 0,8 · benzerlik + 0,2 · kelime oranı
   ──► süzgeç (cinsiyet, renk, marka, fiyat) ──► eşik (0,38 / 0,45) ──► kuyruk (skor farkı ≤ 0,035, en çok 6)
   ──► "Anlattığına en yakın bulduğum ürünler bunlar." + kartlar   (sohbet modeli çağrılmaz)
```

- Postgres: `backend/docker/pgsql/Dockerfile` (postgres:18-alpine aynı özet + pgvector 0.8.7); `compose.yaml` → `pgsql.build`. Ana demo yığınının geçişi: `KARARLAR.md` → "Mimari revizyon" → 4.
- Ayrıca: cinsiyet + tarif ("erkek için kışın sıcak tutan") cinsiyet sorusundan önce; modelin `search_products(query)`'si kelimeyle boş dönerse vektör yedeği.
- Örnek (canlı, mağaza 1): "yağmurda ıslanmayan bir şey" → Su Geçirmez Trekking Botu, Su Geçirmez Kapüşonlu Mont (K/E); "bere" → Örgü Bere; "laptop", "çocuğum için oyuncak" → model.
- Testler: `tests/Feature/SemanticSearchTest.php`; sahte gömme modeli `tests/Fakes/FakeEmbeddingModel.php` (`tests/TestCase.php` her testte bağlar).

### 13.5 RAG — mağaza bilgisi

```
 YAZIM (elle: artisan store:docs-sync {store} [--url=…])
   tsoft: GET ana sayfa → konu bağlantıları (teslimat, iade, gizlilik, SSS, iletişim…; sözleşme / başka site yok)
          → GET her sayfa → HtmlText (ana içerik; menü / alt bilgi / çerez penceresi atılır) → Chunker (≤ 700)
   json:  <katalog>-sayfalar.json (yerel test mağazası fikstürü)
   → page_hash değişmediyse atla → EmbeddingService (bge-m3, parti 8) → store_documents (url, title, parça, vektör)

 OKUMA (widget: "iade süresi kaç gün")
   StoreInfo::matches  (kod: konu kökü var, kategori / marka yok)
   → StoreKnowledge::search (hibrit, store_id açık) → eşik 0,55 → kapsama (soru kelimelerinin ≥ %60'ı parçalarda)
        │ yok → "Bu bilgiyi bulamadım; {sayfa} sayfasına bakabilirsin: {bağlantı}"   (model çağrılmaz)
        ▼
   ModelGateway (amaç store_info, araç yok): temel + magaza-bilgisi skill'i + "Parça n — Başlık: …"
   → doğrulama: BULAMADIM / yer tutucu → bulunamadı; parçada olmayan sayı → parçadan alıntı; model yok → alıntı
   → cevap + "Kaynak: {sayfa adı} — {bağlantı}" (kodla)  ·  JSON: sources [{title, url}]
```

- Kod: `app/Knowledge/{HtmlText, Chunker, StorePage, StorePageSource, StoreDocumentIndexer, StoreKnowledge}.php`, `app/Chat/StoreInfo.php`, `app/Console/Commands/SyncStoreDocuments.php`, `resources/ai/skills/magaza-bilgisi.md`, `app/Models/StoreDocument.php`.
- Testler: `tests/Feature/StoreKnowledgeTest.php`.

### 13.6 MCP — yerel (stdio), salt okuma

```
 Claude Desktop (Mac) ──stdio (JSON-RPC, satır satır)──► docker exec -i -u sail <laravel konteyneri> php artisan mcp:start magaza
                                                          └─ laravel/mcp → MagazaServer → araç (StoreTool)
                                                               ├─ magaza parametresi → Store (aktif) → StoreContext::run
                                                               ├─ urun_ara / urun_detay / kategori_agaci → Eloquent (scope'lu)
                                                               ├─ magaza_bilgisi_ara → StoreInfo::locate (bulma; model yok)
                                                               └─ analitik_* → StoreAnalytics (ham SQL, store_id açık, TOPLU)
```

| Araç | Parametreler | Döndürdüğü |
|---|---|---|
| `urun_ara` | magaza, sorgu, kategori_id, marka, renk, min_fiyat, max_fiyat | en çok 10 ürün: id, ad, marka, kategori, fiyat, renk, sayfa |
| `urun_detay` | magaza, urun_id | kategori yolu, fiyat, stok, varyantlar (seçenekler, stok, fiyat) |
| `kategori_agaci` | magaza | ağaç + aktif / stoklu ürün sayısı |
| `magaza_bilgisi_ara` | magaza, soru | parçalar (sayfa, bağlantı, metin, benzerlik) ya da bulunamadı + önerilen sayfa |
| `analitik_en_cok_bakilan` | magaza, gun / baslangic–bitis, limit | ürün, görüntülenme, farklı ziyaretçi |
| `analitik_sepete_eklenen` | aynı | ürün, ekleme, adet, farklı ziyaretçi |
| `analitik_sonucsuz_aramalar` | aynı | sohbet ve mağaza aramasında sonuçsuz sözler (≥ 2 farklı sohbet / ziyaretçi) |
| `analitik_sik_konular` | aynı | konu / kategori başına mesaj ve sohbet sayısı + toplamlar |

**Claude Desktop'a bağlama (yerel).** Dosya: `~/Library/Application Support/Claude/claude_desktop_config.json` (Claude Desktop → Ayarlar → Geliştirici → Yapılandırmayı düzenle). Bu worktree'nin yığını için:

```json
{
  "mcpServers": {
    "tsoft-magaza": {
      "command": "/usr/local/bin/docker",
      "args": ["exec", "-i", "-u", "sail", "-e", "MCP_DEFAULT_STORE=1",
               "tsoftproje-event-laravel.test-1", "php", "artisan", "mcp:start", "magaza"]
    }
  }
}
```

Ana klasördeki demo yığınında konteyner adı `backend-laravel.test-1`, demo mağaza `MCP_DEFAULT_STORE=2` (dal birleştirilip `composer install` + `migrate` sonrası). Sail ayakta olmalı; Claude Desktop yeniden başlatılınca araçlar "tsoft-magaza" altında görünür. Kontrol için terminalde: `npx @modelcontextprotocol/inspector docker exec -i -u sail tsoftproje-event-laravel.test-1 php artisan mcp:start magaza` (ya da `sail artisan mcp:inspector magaza`).

**Demo için 3 soru:**
1. "Mağaza 1'de son 30 günde en çok bakılan ürünler hangileri, bunlardan hangileri sepete eklemeye dönüşmüş?" (`analitik_en_cok_bakilan` + `analitik_sepete_eklenen`)
2. "Müşteriler sohbette en çok hangi konuları soruyor ve hangi aramalar sonuçsuz kalmış? Kategori ağacıma bakarak kataloğa ne eklemeyi önerirsin?" (`analitik_sik_konular` + `analitik_sonucsuz_aramalar` + `kategori_agaci`)
3. "İade süremiz kaç gün, bu hangi sayfada yazıyor? Bir de 900 TL altındaki keten ürünlerimizi listele." (`magaza_bilgisi_ara` + `urun_ara`)

- Kod: `app/Mcp/{StoreAnalytics.php, Servers/MagazaServer.php, Tools/*.php}`, `routes/ai.php`, `config/services.php` → `mcp`.
- Testler: `tests/Feature/McpServerTest.php`.

## 14. Gece işi (2026-12-01)

### 14.1 Demo yığını ve RAG maskesi (H)
Demo mağazanın Postgres'i pgvector'lü imajda (aynı 18.6 tabanı, aynı volume). Mağaza bilgisi (RAG) dalında veri akışı:
mesaj → `PersonalDataMasker::mask` (kayıt) → `StoreInfo::matches` (konu; yer tutucular atılmış metin) → `StoreInfo::answer(maskeli)`
→ bulma (`StoreKnowledge::search`, yer tutucular atılmış metin) → kapsama → model (system: parçalar; user: MASKELİ mesaj)
→ sayı / yer tutucu doğrulaması → kaynak bağlantısı kodla. `chat_traces.input_summary` maskeli (zaten öyleydi; artık girdi de maskeli).


### 14.2 Sepet kilidi (S)
Durum widget'ta: `CheckoutCard` (ödeme seçildi → kilit; Özet → kalkar) → `onCartLock` → `useFlows.updateFlow(cartLocked)`
→ sessionStorage'daki FlowRef. `flows.cartLocked` = etkin akış (checkout ya da resume) açık ve `cartLocked`. WidgetChat
kilidi şuralara verir: `CartListView.paymentLock` (salt okunur + not + [Özet'e dön]), `ProductCardView.onLocked`,
`undoCartAdd`, `runLocalCommand(cartLocked)`, cevaptaki `cart_add` / `add_to_cart` (çalıştırılmaz). Backend'e kart durumu
gitmez; kilit mağazaya hiçbir istek atmadan widget içinde uygulanır.

### 14.3 Sipariş kartının yazılı / sesli komutları (7b, 7d)
Kart açıkken mesajın yolu: `WidgetChat.handleSend` → `runLocalCommand` → `useFlows.command` → `CheckoutCard.handleCommand`
(`parseCardCommand`: önce olduğu gibi, sonra yazım toleransıyla) → adım cevabı (`answerStep`: B1 sıra sözü, ad / ilçe / il,
B2 eşitlik sorusu) → B3 (Adres / Telefon: soru değilse widget içinde eşleşir; `storeAs` ile oturuma yer tutucu) → kart
komutu değilse diğer yerel komutlar → değilse backend. Kart komutu işlediyse (`fromCard`) kart mesajı kullanıcı
balonunun altına taşınır (A9). Sesli modda cevap metni `shortenSpeech`'ten geçer (C2); konuşma döngüsü gönderimden önce
söz kesme yankısını ve seçenek listesi yankısını atar (C1).

### 14.4 Bayi girişine bağlı fiyat (7c-2)
Senkron: `TsoftCatalogSource::readProductPage` (ürün sayfası, tek GET) → `ProductData.priceRequiresLogin` →
`CatalogImporter` → `products.price_requires_login`. Sohbet: `ChatTools::productCard` (fiyat null + bayrak) → widget kartı
(not, butonsuz) / `ProductTalk::propose` ve `browserAction` (ekleme yok, sabit cevap) / `widgetSystemPrompt` (fiyatsız) /
fiyat süzgeci ve `ShownResultsFollowUp` sıralaması (fiyatsız kart dışarıda).

### 14.5 IntentRouter (7a-1)
`POST /api/widget/chat` → ChatController::widget → handleMessage: `CHAT_ROUTER` 'intent' ise `IntentRouter::handle`
(begin: maskele + kullanıcı mesajını kaydet + extractFilters → route: STEPS sırasıyla; model son adım), değilse ve sitede
`handleMessageLegacy`. Cevap yazımı her iki yolda `ChatResponder::respond` (7c-1 tekrar koruması dahil).

### 14.6 Mesaj hattı (8b)
widget ucu (intent) → `MessagePipeline::handle`: `InputStage::run` (maskeli metin üretilir, kullanıcı mesajı kaydedilir,
filtreler ham mesajdan) → `IntentRouter::route` (adım zinciri; cevap `ChatResponder::respond` ile kaydedilir) →
`WidgetOutputStage::finish` (renk ön seçimi, start_checkout, actions / platform / features). 8c model adımına
(`IntentRouter::toolLoop`), 8a Girdi'ye ve RAG adımına takılır.

### 14.7 Araç çağrısı doğrulaması (8c)
IntentRouter model adımı: ModelGateway cevabı → `ToolCallValidator` (tüm araç tanımları) → şema hatasında bir kez daha
model (hata notuyla) → geçerli çağrılar `toolLoop`'ta (browserAction / execute) → guard adları `chat_traces.guards`'a.

### 14.8 Guardrails (8a)
Girdi: `Guardrails::mask` → kayıt / model / RAG / iz; `classifyInput` → guard adları. Yönlendirme: anlamsal arama
`embeddingText(safeMessage)`; RAG adımı `StoreInfo` (etiketli parça bloğu, parça taraması, çıkış denetimi) → guard adları;
model adımı ürün adlarını tarar. Tur sonunda guard adları bu turun izine (`chat_traces.guards`), iz yoksa 'guard' satırı.


## 15. Gün işi (2026-12-01)

### 15.1 Ad ve renk eşleşmesi (G1)
Sepete ekleme / odak: mesaj → `ProductNameQuery::fromMessage` → `without(StoreInfo::topicWords)` (kargo, kapıda ödeme…)
→ `ProductNameSearch::knownTokens` → gösterilen kartlarda `matches` / katalogda `find`. Parça eşleşmesi: yazıldığı hâliyle
tam kelime ya da (≥ 4 harf) kelime başı; ekten arındırılmış kök tam kelime. Renk: `extractFilters` → `matchColor` (kelime
kökü = renk kelimesi; isim tamlaması başı sayılmaz).

### 15.2 Sıra ve fiyat sorusu (G2)
IntentRouter: … → addToCart → **priceQuestion** (`ProductTalk::priceQuestionName` → `namedCards` (katalog) ya da odak →
`priceReply`; model yok) → availability → … Kelime araması `ORDER BY id`; anlamsal aday sorgusu benzerlik + product_id.

### 15.3 İndirimli fiyat ve satış durumu (G3)
`catalog:sync` (T-Soft) → vitrin API (liste fiyatı) + ürün sayfası (tek GET): `productDiscount`, `variantDiscounts` /
`variantDiscount`, `notForSale`, `priceRequiresLogin` → `CatalogImporter` (`discount_price`, `not_for_sale`; sayfa okunamazsa
önceki değer). Kart: `price` (liste) + `discount_price` (geçerli) / `not_for_sale`; süzgeç, sıralama ve modele giden liste
`effectivePrice`. Widget `displayPrice` / `cardPrice` → üstü çizili liste fiyatı.

### 15.4 Mağaza bilgisi denetimi (G5)
`store:docs-sync` → `HtmlText` (blok arası boşluk, başlık kazanan kök) → `Chunker`. Cevap: model → BULAMADIM / yer tutucu
→ kişisel veri kalıbı → **kapsama (cevap, %60)** → sayılar (rakam + **yazıyla**) → kabul; değilse alıntı.

### 15.5 Ad ve adres maskeleme (G6)
Widget `handleSend`: yerel komut (B3 dahil) → adres işareti varsa backend'e gitmez, `flows.askAddress()` → Evet / Hayır
(`addressAsk`) → aksi hâlde `maskKnownPersonalData` (bilinen ad soyad / adres parçaları) → `sendWidgetMessage`. Backend
Girdi: `PersonalDataMasker::mask` (+ `maskAddress`) → kayıt / model / iz.

### 15.6 Sepet ve sipariş senkronu (G7, G7b)
Sepet adaptörü (T-Soft) başarılı değişiklik → `themeCart.syncThemeCart` (mini sepet, sayaç, sepet sayfası). Sohbetten sipariş:
CheckoutCard (Özet satırları) → `tsoftPlaceOrder` → [CSRF → next-order/payment → next-order/approve → checkout →
step/approve; başarısız adım konsola bir kez] → `trackChatOrder` → `flushEventsNow` → `syncThemeCart(0)`.

### 15.7 Route ve eval (G8)
IntentRouter: `RULES` sırasıyla adımlar → cevap veren adımın adı `chat_messages.route`. `chat:catalog-eval`: işlem aç → sohbet
oluştur → (before + cümle) `MessagePipeline` (EvalChatModel) → cevap + route + hafıza + guard → beklenti → işlemi geri al.

## 16. Veritabanı (repo ayırma aşama 2, 2026-12-15)

Asistan ve projenin eski e-ticaret sitesi artık **ayrı veritabanlarında, ayrı Docker projelerinde** çalışıyor. Bu belgenin
önceki bölümlerinde geçen girişli `/api/chat`, sunucu sepeti (`carts` / `cart_items`), `/api/products` / `/api/categories`,
"site bağlamı" (`runAsSite`, `store_id IS NULL`) ve `UseSiteCatalog` bu tarihte kalktı (KARARLAR.md → "Repo ayırma — aşama 2").

```
 Asistan (bu repo, backend/)                         Site (~/Projeler/eticaret-sitesi, ayrı repo)
 Compose projesi: backend                            Compose projesi: eticaret (.env: COMPOSE_PROJECT_NAME)
 ┌──────────────────────────────────┐                ┌──────────────────────────────────┐
 │ laravel.test  :80                │                │ laravel.test  :8090              │
 │ pgsql (pgvector) :5432           │                │ pgsql (postgres:18) :5434        │
 │ redis :6379                      │                │ redis :6381                      │
 └──────────────────────────────────┘                └──────────────────────────────────┘
        ▲ widget (/api/widget/*)                            ▲ React sitesi :5174
        └──────────── Ollama (Mac, host.docker.internal:11434) ──────┘  (ikisi de kullanır)
```

**Asistanın tabloları** — her satır bir mağazanın (`store_id` → `stores`):

| Grup | Tablolar | `store_id` |
|---|---|---|
| Mağaza | `stores`, `store_origins` | — / zorunlu |
| Katalog | `categories`, `products`, `product_variants` | zorunlu, zorunlu, boş olabilir (üst kayıttan dolar) |
| Arama / RAG | `product_embeddings` (pgvector), `store_documents` | zorunlu |
| Sohbet | `chat_conversations` (ziyaretçi `visitor_id` zorunlu, üye `member_id`), `chat_messages`, `chat_traces` | zorunlu, zorunlu, boş olabilir |
| Olay ve profil | `widget_events`, `visitor_profiles` | zorunlu |
| Laravel altyapısı | `migrations`, `sessions` (oturum sürücüsü `database`), `cache` / `cache_locks`, `jobs` / `job_batches` / `failed_jobs` | — |

- **Kural:** `store_id` NULL satır yok (categories, products, chat_conversations, chat_messages'ta `NOT NULL`). Sorgular
  `StoreContext` (mağaza / yok) ve `BelongsToStore` ile süzülür (13.1); `ChatTools` mağazasız kataloğa bakarsa hata verir.
- **Sitenin tabloları** (`users`, `carts`, `cart_items`, `orders`, `order_items`, `addresses`, `favorites`, `events`,
  `personal_access_tokens`, `password_reset_tokens`) ve site kataloğu / sohbetleri (`store_id` NULL satırlar) sitenin kendi
  veritabanına kopyalandı, asistandan silindi (migration `2026_12_15_000001_remove_site_tables_and_rows`). Sıfırdan
  kurulumda bu tablolar hiç oluşmaz.
- **Cache ve kuyruk** Redis'te; `cache` / `jobs` tabloları sürücü `database`'e dönerse diye duruyor, başarısız işler
  `failed_jobs`'a yazılır.
- **Yedek:** ayırma öncesi tam döküm `~/desktop/projeler/yedek/ayirma-oncesi-20261215-1033.dump` (repoda değil; kişisel veri
  içerir). Migration'ın `down()`'u veriyi geri getirmez; dönüş yolu bu yedek.



typsense çekilecek ürünler 
mcp ürün araycağında typsense geçsin. vektörel arama aktif olmalı. 
openaı livechat, web rtc 