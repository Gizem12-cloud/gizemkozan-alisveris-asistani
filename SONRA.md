# SONRA.md

Bekleyen adımların ayrıntısı, "Sonra" notları, İleride, kapsam dışı, bilinçli ertelenenler ve kenarda
bekleyenler. **Oturum başında okunmaz** — planlama yaparken (yeni adım/dilim başlarken, tur planı
çıkarırken) okunur (bkz. CLAUDE.md → "Loop çalışma düzeni"). 2026-10-17'de STATE.md'den olduğu gibi
taşındı; içerideki "bkz. Açık riskler / Mentora sorulacaklar" atıfları STATE.md'ye, "bkz. Geçerli
kararlar" atıfları KARARLAR.md'ye gider. Yeni fikir/hata buraya, ilgili başlığın altına yazılır
(dondurulmuş aşamalar için de — CLAUDE.md).

## Yol haritası — bekleyen adımların ayrıntısı

Kısa yol haritası STATE.md'de. 06'nın ayrıntısı STATE.md → "Aktif iş"te.

```
│   ├─ Repo ayırma (06 sonrası, 2026-10-07)  aşama 1 ✅ 2026-11-24, aşama 2 ✅ 2026-12-15
│   │     (aşama 1: site bu daldan çıktı; aşama 2: site ayrı klasör / Docker / veritabanı,
│   │     ortak uçlar kalktı — KARARLAR.md → "Repo ayırma — aşama 1 / 2". Aşağıdaki not eski plan.)
│   │     Mevcut repo BOT olarak kalır; React sitesi dışarı alınır.
│   │     ChatControllerTest ve ChatHistoryProductsTest'in /api/chat
│   │     bağımlılığı bu adımda çözülür (test değişikliği, Gizem kararı).
│   │     Bağımlılık listesi: ŞİMDİLİK KAPSAM DIŞI → Kendi e-ticaret sitesi.
│   ├─ Typesense geçişi — ERTELENDİ (mimari revizyon 4, 2026-11-24): anlamsal arama
│   │     pgvector + bge-m3 ile Postgres'te kuruldu. Typesense ancak yazım hatasına
│   │     dayanıklı hızlı kelime araması gerekirse değerlendirilir (aşağıdaki eski
│   │     plan ve "Bilinçli ertelendi" → Typesense). Eski kayıt:
│   ├─ Typesense geçişi (event toplama sonrası, Gizem 2026-10-20)    ⏸
│   │     Arama T-Soft'un KENDİ Typesense'ine taşınır; kendi Typesense'imizi
│   │     kurmuyoruz. Erişim bilgileri hocadan bekleniyor (STATE.md →
│   │     Mentora sorulacaklar 15). Postgres aramasını iyileştirmek yerine
│   │     (eski Tur 6 iptal). Bu adımda ele alınacaklar: varyantlı renk
│   │     araması (eski Tur 6 / karar D), kartta indirimli fiyat (Sonra →
│   │     06 sonrası), satışa kapalı ürünlerin kartı (777/778), metin araması
│   │     (Adım 8 ile ilişkisi o zaman netleşir), eval'in yeni aramayla
│   │     ölçülmesi (sınav --sadece-skor). Hoca: prototip birkaç gün içinde.
│   ├─ Danışman katmanı (repo ayırma sonrası, öneri adımından önce)  ⏳
│   │     Sıra (Gizem, 2026-10-17): 06 → repo ayırma → Danışman katmanı →
│   │     öneri adımı. Gerekçe: danışman katmanı sohbet akışını ve cevap
│   │     yazımını değiştirecek; React sitesi ve /api/chat repodan
│   │     çıktıktan sonra, temiz bot reposunda yapılsın.
│   │     Özet (Gizem, 2026-10-17): bot filtre menüsü gibi değil satış
│   │     danışmanı gibi konuşur. Belirli istek → doğrudan ürün; belirsiz
│   │     istek (yalnız renk/fiyat/marka) → gerekirse tek soru (cinsiyet),
│   │     sonra kategorilerden karışık seçki, daraltma soru değil öneri;
│   │     klasör adları yerine ürün adları / ihtiyaç; gösterdikten sonra
│   │     aynı filtrelerle diğer kategoriler; kod karar verir, cevap
│   │     metnini model yazar (ürün/fiyat uyduramaz), kalıp cümle kalkar.
│   │     İlkeler ve etkilenen mevcut kararlar: KARARLAR.md → "Danışman
│   │     katmanı — ilkeler". Eval beklentileri (ör. yalnız renk →
│   │     "seçki göstermeli") bu adımda Gizem'le birlikte güncellenir.
│   ├─ Öneri adımı (repo ayırma sonrası, 2026-10-07)               ⏳
│   │     2026-10-17: Danışman katmanından sonra (bkz. üstteki adım).
│   │     • Widget müşteri hareketlerini (baktığı ürünler, sepet anlık
│   │       görüntüleri) visitor_id ile BİZİM DB'ye kaydeder.
│   │     • Sipariş geçmişi önce mağaza ucuyla: Siparişlerim sayfasının
│   │       get-list isteği, müşterinin kendi oturumunda (tarayıcıda).
│   │     • Tarayıcıdan gelen müşteri numarasına kimlik olarak GÜVENİLMEZ.
│   │     • Hareket kaydı çerez onayına bağlı olmalı: T-Soft _cookie-law.js
│   │       ve izleme kodunun "çerez amacı" alanı incelenecek.
│   │     • Mevcut `events` tablosu (2026-10-07, sadece okuma): sitenin
│   │       davranış kaydı — id, user_id (nullable FK), event (≤50),
│   │       metadata (json), timestamps; product_id metadata'ya taşınmış.
│   │       Yazanlar: POST /api/events (auth:sanctum, 60/dk; site sayfaları:
│   │       product_view, add_to_cart, remove_from_cart, category_view,
│   │       search) ve ChatTools (search/product_view sadece giriş
│   │       yapmışsa; add/remove_from_cart sunucu sepetinde). OKUYAN YOK.
│   │       Widget yolu hiç yazmıyor. visitor_id / store_id yok → öneri
│   │       adımında ya genişletilir ya ayrı tablo (karar o adımda).
│   │       Geliştirme DB'sinde 232 satır.
│   └─ 08 Test listesi + demo mağazaya taşı
│         (gizemstajsendh230926.tsoft.biz, caffeinate -d)          ⏳
│         Demo mağazaya taşıma A'da başladı (2026-10-07); kalan: son
│         test listesi + sunum günü düzeni (caffeinate -d). Yeri yeni
│         sırada netleşmedi. Demoda önceden söylenecek: 15 örnek ürünün
│         hepsi "Gömlek" kategorisinde (veri sorunu, Sonra → 06 sonrası).
│
│   ├─ 7B: Aşama 2 holdout kurulumu (T-Soft kataloğuna göre)
│   │   TEK MESAJLIK KISMI ÖNE ÇEKİLDİ (2026-10-17, 05 devamı): holdout =
│   │   backend/storage/app/eval/sinav-*.json (Gizem yazar, Claude
│   │   açmaz), katalog = database/catalogs/demo-giyim.json, ölçüm =
│   │   chat:catalog-eval --sadece-skor. Burada kalan: ÇOK TURLU kısım
│   │   (soru sonrası cevabın işlenmesi) — Dilim 2 ile; eval formatı o
│   │   zaman tek mesaj yerine mesaj dizisi alacak şekilde genişletilir.
│   ├─ Dilim 3: Numara/beden soruları (T-Soft varyantları)
│   ├─ Dilim 4: Cevap ayrıştırma + ürün sonrası öneriler
│   └─ Dilim 5: Soruların buton olarak gösterilmesi
│
├─ Adım 8: Metin/semantik arama katmanı                        ⏳
│          ("glutensiz", "acılı" — T-Soft ürün açıklamaları üzerinden)
│
├─ Adım 9: AŞAMA 3 — Ollama katmanı                             ⏳
│          Model seçimi için eval'e "model dahil" ölçüm modu planlandı
│          (bkz. Sonra → Adım 9 ile birlikte).
│          (model seçimi, talimat iyileştirme)
```

### 05'ten kalan eval hata grupları (kapsam dışı)

05 sonundaki geliştirme seti hata gruplarından A, C, D Dilim 2 "alanlar" ile kapandı (GUNLUK.md). Kalanlar:

```
│   │       B. Eş anlamlılar (3, ↷): "erkek sneaker", "erkek parka", "bere"
│   │          (kapsam dışı; eş anlamlı sözlüğü yok — karar).
│   │       E. Başkası için (D ile ortak): "anne gömleği" (anne → Kadın).
│   │       F. "sen bot musun" → Bot (✗; kapsam dışı, ileride modelden
│   │          listeden seçim).
│   │       G. "ışıklı spor ayakkabı 29 numara erkek var mı" (✗; kapsam dışı,
│   │          Dilim 3 / Adım 8).
```

E grubu (anne → kadın) için: Sonra → "Dilim 2 alanlar planından sonra" → K2b.

## İleride

```
├─ İLERİDE — mağaza kaydı ve yönetim paneli (2026-10-05, mentor)
│          Mağaza kaydı başta elle yapılır (izleme kodu mağazaya elle
│          verilir); sonra yönetim paneli: mağaza ekleme, izleme kodu
│          üretme. (Kalıcı sunucu ihtiyacı: bkz. Açık riskler → Adım 7 h)
│          Kalıcı sunucuya geçişte: A'ya geçiş (src ile izleme kodu) ve
│          kurulumda mağazanın CSP listesine alan adımızın eklenmesi
│          değerlendirilecek (2026-10-05, Tur 0 kararı).
│
├─ İLERİDE — Sendheap: satın alma geçmişine göre öneri (2026-10-06, mentor;
│          "Kapsam dışı"ndan buraya taşındı). 05-06'dan önce BAŞLANMAZ.
│          Müşteri girişi / üye eşleme Sendheap tarafında (mentor yapacak);
│          müşteri verisi (satın alma geçmişi) Sendheap web servisinden
│          çekilecek.
│          Açık sorular:
│          a) Sendheap web servis dokümanı (uçlar, kimlik doğrulama, biçim)
│          b) Hangi müşteri kimliğiyle eşlenecek (T-Soft üye ID'si mi,
│             Sendheap'in kendi kimliği mi; widget bunu nereden alacak —
│             bugün MEMBER_INFO'dan sadece logged_in gönderiliyor)
│          c) KVKK / rıza: satın alma geçmişinin öneri için işlenmesine
│             müşteri rızası, saklama süresi, hangi verinin backend'e
│             geleceği
│          d) Ana kurala ek: backend T-Soft'a değil Sendheap'e bağlanır
│             (müşteri verisi için) — kural metni buna göre güncellenmeli
│          Not (2026-10-07): öneri adımında sipariş geçmişi önce mağaza
│          ucundan (Siparişlerim get-list, müşterinin oturumu) alınacak;
│          Sendheap'in buradaki yeri o adımda yeniden değerlendirilir.
│
├─ İLERİDE — tamamlayıcı öneri modülü (Gizem, 2026-10-17; Danışman
│          katmanı ilke 6): sektörden bağımsız — giyimde kombin, yemekte
│          tarif, elektronikte aksesuar. Ayrıntı: KARARLAR.md → "Danışman
│          katmanı — ilkeler".
│
├─ İLERİDE — "Gelince haber ver" (Gizem, 2026-10-19): tükenmiş ürün kartta
│          görünsün ve bu butonu olsun. T-Soft'un kendi özelliği varsa
│          müşterinin oturumuyla o tetiklenir (sepet gibi, tarayıcıda); yoksa
│          biz yaparız — o zaman iletişim bilgisi için müşteri onayı (KVKK)
│          ve bildirim gönderen bir sunucu gerekir. Karar o adımda verilecek;
│          tükenmiş ürünlerin aramada gösterilmesi de onunla birlikte (bugün
│          stoksuz ürünler aramada çıkmıyor).
│
├─ İLERİDE — T-Soft uygulaması (Gizem, 2026-10-19): T-Soft'un bir uygulama
│          mağazası (App Store) ve uygulama geliştirme altyapısı var. Chatbot
│          ileride izleme kodu yerine T-Soft uygulaması olarak yayınlanabilir;
│          kurulum, katalog erişimi (ve varsa olay aboneliği) otomatik olur.
│          Hocaya sorulacak (STATE.md → Mentora sorulacaklar).
```

### Kalıcı sunucu adımı — katalog güncelliği (2026-10-19)

Karar (hocanın cevaplarıyla, Gizem 2026-10-19; ayrıntı KARARLAR.md → "Adım 7 → Katalog kopyası ve güncellik"):
- **Bugün:** vitrin API'sinden düzenli **tam** senkron ("kolay yoldan gidelim"). Silinen ürün tam senkronda zaten pasifleşiyor. rest1'e geçilmiyor (en az bir yıl sonra kapanacak). Stok çok sık, fiyat kampanya dışında yavaş değişiyor → kalıcı sunucuda sıklık buna göre.
- **Filtre gelince yapılacak iş:** güncelleme tarihi filtresi vitrin API'sinde yok; hoca bunu eksiklik sayıyor ("var sayalım ki var"). Senkron, filtre eklenince imleçli senkrona (sadece değişenler) kolayca geçilebilecek şekilde düşünülür; geçince silinenler için **ayda bir tam karşılaştırma**, ve stok değişikliğinin güncelleme zamanını değiştirip değiştirmediği doğrulanır.
- **Gösterirken kontrol** (gösterilen birkaç ürünün vitrin API'sinden anlık sorgulanması): kalıcı sunucu adımında isteğe bağlı değerlendirilecek.
- Kalıcı sunucu adımındaki diğer işler: zamanlayıcının gerçekten çalışması (cron / `schedule:work`), Tur 5b'nin ürün sayfası kontrolünün artımlı hâli (Sonra → 06 sonrası), A'ya geçiş (İleride → mağaza kaydı), Ollama donanımı (risk h).

**Resmi belge (Gizem, 2026-10-19):** T-Soft Storefront API dokümanı: https://developer.tsoft.com.tr/storefront-api/genel-bakis (belge sürümü v1.9.0, 18 Eylül 2026; Ürünler, Kategoriler, Ürün filtreleri, Sepet sayfaları dahil). **Belgeye göre güncelleme tarihine göre filtre/sıralama ve `updatedAt` alanı yok** (hocanın cevabıyla kapandı: bugün tam senkron; STATE.md → Mentora sorulacaklar 13). Belgedeki filtreler: `filter[id][]`, `categoryId` (alt kategoriler dahil), `brand`, `brandId`, `priceMin`/`priceMax`, `availableForSale`, `hasDiscount`, `isOpportunity`, `modelId`, `variantType1Id`/`variantType2Id`, `isNew`, `attr`, `q`. Sıralamalar: `name`, `price`, `-newest`, `-bestseller`, `-rate`, `-viewCount`, `-recommendationCount`, `-commentCount`, `-favoriteCount`, `random`, `position`; `sort` yoksa id sırası. Belgeye göre geçersiz filtre/sıralama 400 döner.

**Vitrin API'si kontrolü (Claude, 2026-10-19, demo mağaza, sürüm 2026-01; sadece GET ile okundu, hiçbir şey yazılmadı) — belgede olmayan bir güncelleme filtresi de yok:**
- Denenen ve **400** alanlar: `filter[updatedAt]`, `filter[updated_at]`, `filter[updatedAt][gte]`, `filter[updatedAtMin]`, `filter[updatedFrom]`, `filter[updatedAfter]`, `filter[updatedSince]`, `filter[modifiedAt]`, `filter[modifiedSince]`, `filter[lastModified]`, `filter[changedSince]`, `filter[since]` ("Filter parameter … is not allowed"); `sort=updatedAt`, `sort=-updatedAt`, `sort=-updated_at`, `sort=createdAt`, `sort=-modifiedAt`, `sort=-lastUpdate`, `sort=modified`, `sort=date` ("Sort parameter … is not allowed"); `fields[products]=name,updatedAt` ("Sparse field set products.updatedAt is not allowed"). Karşılaştırma için belgedeki `filter[priceMin]=1000` → 200 (4 ürün), `sort=-newest` → 200.
- **Güncelleme zamanı alanı yok.** Ürün listesinde ve detayında `updatedAt`/`createdAt` benzeri bir alan yok (liste alanları: `availableForSale, brand, brandId, categoryId, categoryPath, commentCount, hasRelatedProducts, hasVariants, image, isBestseller, isFeatured, isNew, isOpportunity, name, price, ratingAverage, relatedProductsCount, seoDescription, seoTitle, slug, symbols, vatIncluded, vatRate`). Varyantta da yok (`barcode, inStock, options, productId, sku`).
- **"Şu tarihten sonra güncellenenler" filtresi yok.** API filtre adlarını denetliyor ve reddediyor (400 "Filter parameter … is not allowed"): `updatedAt`, `updatedAfter`, `updatedSince`, `updated_at`, `modifiedSince`. Kabul edilen filtreler (denenenler arasından): `id` (virgüllü liste de: `filter[id]=771,780`), `categoryId`, `brandId`, `isNew`, `availableForSale`, `q`.
- **Güncelleme zamanına göre sıralama yok.** Reddedilen: `updatedAt`, `updated_at`, `createdAt`, `created`, `updated`, `modified`, `lastModified`, `updateDate`, `date`. Kabul edilen: `id`, `name`, `price`, `newest`, `bestseller`, `position` (varsayılan, `links` içinde görünüyor); `-` ile ters sıra. `newest` demo mağazada `id` sırasıyla aynı (oluşturma sırası gibi; güncelleme değil).
- **Tuzak:** `filter[...]` dışındaki bilinmeyen parametreler hata vermeden **yok sayılıyor** (`?updatedAfter=…`, `?since=…` → 15 ürünün hepsi geldi). Böyle bir parametre "çalışıyor" sanılmamalı; denemede hep sayı karşılaştırılmalı.
- API kökünde belge/şema ucu yok (`/docs`, `/openapi.json`, `/schema` → 404); belge geliştirici sitesinde (yukarıda).
- **Sonuç:** bugünkü vitrin API'siyle imleçli senkron yapılamıyor → bugünkü yöntem tam senkron (yukarıda). Tam API okuması ucuz: sayfa başına 100 ürün, varyantlar ve fotoğraflar aynı istekte → 1.000 ürün ≈ 10 + 1 istek, 10.000 ürün ≈ 100 + 1 istek; saatlik bile ucuz. Pahalı olan Tur 5b'nin ürün sayfası okuması (ürün başına bir istek, Sonra → 06 sonrası).

## Şimdilik kapsam dışı

```
└─ ŞİMDİLİK KAPSAM DIŞI
    ├─ (Sendheap bağlantısı 2026-10-06'da "İLERİDE"ye taşındı)
    ├─ Sesli model (STT/TTS) — metin akışı oturmadan başlanmaz
    ├─ Mobil uygulama
    ├─ T-Soft dışındaki e-ticaret platformları (2026-10-05) — şimdilik
    │   sadece T-Soft mağazaları
    └─ Kendi e-ticaret sitesi (React) — BIRAKILDI (2026-09-28): sayfaları
       geliştirilmeyecek, sadece ChatWidget 03'te widget.js'e taşınacak.
       Site SİLİNMEYECEK, olduğu gibi kalacak: products/categories tabloları
       ve bazı testler (sepet testleri, bkz. Açık riskler → Adım 7 e) ona
       bağlı. Eski 7A.4'teki şema/seed silme İPTAL; products tablosu 05'te
       genişletilip T-Soft verisiyle dolduruluyor.
       PROJEDEN AYRILACAK (Gizem, 2026-10-06) — ŞİMDİ DOKUNULMAZ.
       Zamanı KARARLAŞTI (2026-10-07): 06'dan hemen sonra, ayrı adım
       ("Repo ayırma"). Mevcut repo bot olarak kalır, site dışarı alınır.
       O zamana kadar site, /api/chat'in canlı karşılaştırma ortamı.
       Bağımlılıklar:
       • /api/chat (auth:sanctum) + GET /api/chat/conversations[/{id}]:
         ChatControllerTest'in 21 testinin HEPSİ (Aşama 1-2 karar akışı,
         Dilim 2'nin 2 kırmızısı dahil) ve ChatHistoryProductsTest (4)
         bu uçtan, giriş yapmış kullanıcıyla koşuyor. Site ayrılırken
         bu testler ya /api/chat'te kalır (uç backend'de yaşar) ya da
         widget ucuna taşınır — test değişikliği, Gizem kararı.
       • Sunucu sepeti: ChatControllerTest'in 5 sepet testi + bekçi
         test_api_chat_still_executes_add_to_cart_on_server_without_actions
         (ChatTools::execute get_cart/add_to_cart/remove_from_cart →
         cart_items). Risk e'nin çözümü bu ayrıma dayanıyor.
       • products / categories tabloları + /api/products, /api/categories
         (site ve CreatesCatalogTrees); 05'te T-Soft verisiyle
         dolacakları için tablolar kalır, sitenin uçları gidebilir.
       • Bekçi test_site_api_cors_is_unchanged_for_any_origin
         (/api/categories, `*` CORS).
       • Sitenin diğer uçları (auth, sepet, sipariş, adres, favori,
         profil, events, admin ürün/kategori) ve tabloları — sadece site.
       • frontend/: site ve widget aynı Vite projesinde; ayrılınca
         widget kendi paketine (frontend/widget ya da ayrı klasör)
         taşınmalı.
```

## Sonra

- **Repo ayırma aşama 2'den kalan (2026-12-15):** ~~(a) `sepet-sunucu.md` ve skill'lerin `site` kanalı~~ **Kaldırıldı (Gizem kararı, 2026-12-15; `SkillRegistryTest` beklentisi onaylı — KARARLAR.md → "Repo ayırma — aşama 2").** ~~(b) Eski `tsoftproje-event` worktree'si~~ **Gizem yedekleyip kaldırdı (2026-12-15).** Yığının Docker volume'ları duruyor. (c) Depoda eski bir stash ("On main: matchCategory iki gecisli duzeltme") duruyor; dokunulmadı. (d) `product_variants.store_id` ve `chat_traces.store_id` nullable (NULL satır yok); istenirse NOT NULL.
- **Olay deposu:** olaylar şimdilik ana Postgres'te (widget_events, 90 gün). Gerçek mağaza ölçeğinde ayrı analiz deposu (ör. ClickHouse ya da T-Soft altyapısı) ve kuyruk (Redis) gerekip gerekmediği repo ayırmadan sonra konuşulacak (Gizem, 2026-11-22).

**06 (sepete ekleme) sonrası (2026-10-18, Gizem + Claude; kararlar KARARLAR.md → "Adım 7 → 06"):**
- **Danışman katmanı → karşılama baloncuğu** (Gizem, 2026-10-18): ayrıntı KARARLAR.md → "Danışman katmanı — ilkeler" madde 7.
- **Gözlem (Tur 4 denemesi):** "ilk gösterdiğin montu 2 adet sepete ekle" → "mont" kategori olarak eşleşip kod yolu ürünleri yeniden listeliyor, istek modele hiç gitmiyor; "bunu 2 adet sepete ekle"de model gösterilmemiş bir ID uydurdu ("Bu ürünü bu sohbette göstermedim"). Sohbetten ekleme isteğinin kodla tanınması (Tur 7 / Danışman katmanı) düşünülmeli. **→ Tur 7'nin kapsamına alındı (Gizem, 2026-10-18; KARARLAR.md → Adım 7 → 06 → F).**
- ~~**Tur 8 — get_cart için sepet içeriği:** get-basket ile ürün listesi~~ → **Tur 8 sepet listesi olarak karara bağlandı (Gizem, 2026-10-19):** `cart/load` ile satır satır kart, −/+/× butonları; uçlar KARARLAR.md → "Adım 7 → 06" → N. Bugün cevap sayfa değişkenlerindeki adet/tutardan + "Sepete git".
- **İstatistik/reklam takibi:** chatbot'tan yapılan eklemeler mağazanın istatistik ve reklam takibine düşmüyor. Tema başarılı eklemeden sonra `callbacks.cart.add` (mağazanın kendi entegrasyonları) ve `Cart.setStorage` çağırıyor; biz çağırmıyoruz (karar C). Cevaptaki `addedProduct` (ad, sku, fiyat, kategori, varyant) muhtemelen bunun için. Çözüm adayları: callbacks'i çağırmak (başkasının kodu, yan etki riski) ya da T-Soft'un resmi bir yolu (mentora sorulabilir).
- **Belgelenmemiş sepet ucu:** `/srv/service/cart/add-to-cart/` ve `CART_CSRF_TOKEN` T-Soft temasının belgelenmemiş parçaları. T-Soft ad ya da biçim değiştirirse sepet butonu sessizce kaybolur (adaptör "kullanılamaz" der, widget sohbete devam eder). Fark etmek için: konsola sayfa başına bir uyarı (Tur 5'te eklendi: "[tsoftchat] Sepete ekleme bu sayfada kullanılamıyor"); ileride backend'e "sepet adaptörü kullanılamıyor" sinyali ya da düzenli kontrol. ~~Mentora sorulabilir: resmi bir sepet API'si var mı?~~ **Resmi sepet API'si var ama ayrı (Gizem, 2026-10-19; KARARLAR.md → 06 → "Resmi sepet API'si"):** Storefront API'nin Sepet / Misafir Sepeti uçları bir token'a (guest token, `storefront:cart`) bağlı ayrı bir sepet; müşterinin sitede gördüğü sepetle aynı olduğu belgede yazmıyor → widget mağazanın kendi sepet uçlarıyla devam ediyor.
- ~~**Kişiselleştirme/paket ürünlerinin önceden ayırt edilmesi (karar K'nin ikinci yolu)**~~ → **Tur 5b'ye alındı** (elle kontrol 5'te 780 formsuz eklendi; K güncellendi, Gizem 2026-10-19).
- **Ürün sayfası kontrolü büyük kataloglarda (Tur 5b'den sonra):** Tur 5b'de senkron her ürünün sayfasını okur (ürün başına bir istek, gzip ile ~42 kB, 0,2-0,5 sn). Demo (15 ürün) için sorun değil (ölçüm, 2026-10-19: `catalog:sync 2` toplam ~10 sn); 1.000 ürün ≈ 4-8 dk, 10.000 ürün ≈ 40-80 dk. Kalıcı sunucu adımında artımlı yapılmalı: sadece yeni ürünler + son kontrolü belli bir süreden (ör. 24 saat) eski olanlar (+1 kolon: son kontrol zamanı); gerekirse birkaç istek paralel. T-Soft'un bot korumasına takılma riski de o zaman ölçülür.
- ~~**Kart liste fiyatı gösteriyor, sitede indirimli fiyat var (Claude, 2026-10-19) — Gizem: şimdilik dokunulmaz, Typesense geçişinde ele alınacak:** vitrin API'sinin `price`'ı liste fiyatı; indirimli fiyat (`discountPrice`) belgeye göre sadece `storefront:pricing` kapsamlı müşteri token'ıyla geliyor. Demo mağazada misafire sayfada 771 → 499 (API 699), 783 → 90 (API 100), 779 → 8.999'dan (API 9999) gösteriliyor. Bot sitedekinden yüksek fiyat söyleyebilir; fiyat filtresi de liste fiyatına bakıyor. Seçenekler: indirimli fiyatı başka bir yoldan okumak (ürün sayfası zaten okunuyor — sayfadaki fiyat; ya da `filter[hasDiscount]` ile hangi ürünlerde indirim olduğunu bilip kartta "sitede indirimli olabilir" demek), ya da hocaya sormak. Karar Gizem'de.~~ **Kapandı (gün işi G3):** ürün sayfasından indirimli fiyat; 783'ün "Sepette 90"ı ödeme yöntemine bağlı, ürün indirimi sayılmadı (KARARLAR → Gün işi → G3).
- **Misafirin satın alamadığı ürünler (Claude, 2026-10-19) — elle kontrol: T-Soft "Bu Ürün Satışa Kapalıdır" diyor, sepete girmiyor; Gizem: şimdilik böyle kalsın, kartın ne göstereceği Typesense geçişinde:** 777 "Bayi & Tanıtım Ürünü" (sayfada "Ürün fiyatını görmek için Bayi Girişi yapınız") ve 778 "Tanıtım Ürünü" sayfalarında fiyat ve "Sepete Ekle" yok; vitrin API'si ikisi için `availableForSale: true` + fiyat veriyor, kart fiyat ve "Sepete ekle" gösteriyor. Tur 5b elle kontrolü 12'nin sonucuna göre: ürün sayfası zaten okunduğu için "satın alınamaz" da sayfadan tespit edilebilir (ör. ana ürünün "Sepete Ekle"si yok) — ayrı karar.
- **Yazım hataları sohbetten sepete eklemede (Gizem, 2026-10-20) — Typesense geçişinde yazım hatası toleransıyla ele alınacak:** "ürün1" gibi bitişik sayı ("ürün 1" olarak ayrılmıyor), niyet kelimesinde hata ("istiyprum", "isityorum" — "almak" doğru yazıldığı için niyet bugün yine tanınıyor; "almk" gibi hatada tanınmaz), ad parçasında hata ("gömlke"). Bugünkü kısmi koruma (Tur 7 düzeltmesi, 2026-10-20): hiçbir ürün adında geçmeyen kelimeler ad parçası sayılmıyor (`ProductNameSearch::knownTokens`), yani yazım hatalı dolgu kelimesi eşleşmeyi bozmuyor.
- **Demo verisi (Gizem, 2026-10-19):** demo mağazanın 15 örnek ürününün hepsi panelde "Kadın > Üst Giyim > Gömlek" kategorisinde (kahve makinesi, yatak, çanta dahil). Bot doğru davranıyor; demoda önceden söylenecek (08 test listesine not). Kataloğun T-Soft'a yüklenmesi (05'in açık işi) bunu çözer.
- **Fiyat filtresi ürün fiyatına bakıyor:** 779 "10.000 TL altı"nda çıkıyor ama 512 GB seçilince 24.000 TL. Varyant fiyatlarıyla süzme düşünülebilir.
- **Kart durumu oturumda saklanmıyor:** "Sepete eklendi ✓" sayfa değişince kaybolur (bilinçli; gerekirse mesaja eklenir).

**Dilim 2 alanlar planından sonra (2026-10-17):**
- Baş isim eşleşmesi: site kataloğunda tek başına "pantolon"/"topuklu" hiçbir yaprağa gitmiyor (adlar "Kot Pantolon", "Kumaş Pantolon", "Topuklu Ayakkabı"; ifade kuralı — bugün de gitmiyor). Türkçe tamlamada baş isim sonda; tam ifade eşleşmesi yoksa son kelimeyle eşleşme düşünülebilir (madde 9 sınırları 2'deki "pantalon" da buna bağlı).
- Yaş grubu alanı (çocuk/bebek; "Kız Çocuk"/"Erkek Çocuk" düğümleri) — K2'de bilerek dışarıda.
- K2b (anne/baba) seçilmezse E grubu burada bekler.
- Genişletme: "mont" gösterildikten sonra "dış giyim" denirse kesişim kuralı mont'ta kalır; "tüm dış giyim" gibi genişletme ifadesi yok.
- Marka/renk birden fazla eşleşirse hâlâ ilk bulunan seçiliyor (`matchBrandExactWord`/`matchColor`, DB sırası) — kategoride kaldırılan "şansa bağlı seçim"in marka/renk kalıntısı.
- `ChatController`'daki Aşama 1 dalları (`count($categoryCandidates) === 1 && $hasOtherFilter` ve `list_categories`) fiilen ölü: aday varsa karar dalı her zaman döner. Temizlik ayrı tur.
- Normalizasyon: `mb_strtolower('İ')` "i̇" (birleşik nokta) üretiyor; büyük İ'li yazımlar ("İSTANBUL") eşleşmez — `normalizeTurkish`'e U+0307 atma eklenebilir.
- "farketmez/atla" hâlâ Dilim 4 (soru sayacı dolunca ürün gösteriliyor, ama atlama ifadesi tanınmıyor).

**Dilim 3'ten sonra:**
- Numara gruplama: numara/beden seçilmeyince aynı ürünün her numarası ayrı satır olarak listeleniyor (SKU yok) — isim+marka gruplaması düşünülecek.
- "Sonuç azsa soru sorma": filtrelerle eşleşen ürün sayısı zaten azsa (örn. ≤10), ön sorular sorulmadan ürünler doğrudan gösterilebilir. Şu anki karar: cinsiyet/tür söylenmediyse her zaman sorulur.

**Dilim 3 ile birlikte (yerel katalog, 2026-10-17, Gizem):**
- `demo-giyim.json`'da kadın alt giyime (Pantolon, Etek) numara bedenler (36/38/40…) eklenebilir — bugün harf beden (XS-XL). Numara/beden sorusu (Dilim 3) iki beden sistemini birlikte görsün diye. DemoCatalogFileTest'in beden kuralı da o zaman güncellenir (Gizem kararı). Şimdi değişmedi.

**Dilim 3 ile birlikte (madde 6, 2026-09-25):**
- Soru sınırı 3'ten 4'e çıkarılabilir. Dilim 3'te numara/beden eklenince normal akış 3 soruyu dolduruyor (cinsiyet, alt tür, numara); renkten başlayan akış bir seviye daha ekler. Karar Dilim 3'te, sabit bir sayı olarak; `three_question_cap` testi değişirse Gizem günceller.

**Dilim 4 ile birlikte:**
- Sadece marka içeren mesajlarda kategori sunma: renk kuralının (madde 6 v2) aynısı — hafızada kategori yoksa markanın ürün kategorileri aday olur, normal akış devam eder. **Madde 8 sonucu (2026-09-25):** Madde 8'in çözümü (`ChatController.php`'deki marka dalı artık `$state['category_candidates'] === []` şartıyla korunuyor, filtreleri `$state`'ten okuyor) bu kuralla ÇELİŞMİYOR — tamamlayıcı. Dilim 4 brand'i de category_candidates türetimine bağladığında, marka-tek-mesaj senaryolarında state'in category_candidates'i çoğunlukla boş kalmayacağı için akış `decideNextStep` (satır 70-97) üzerinden ilerleyecek — o blok zaten decision['filters']'tan brand/color/price'ı birleştirip search_products'a geçiriyor, yani marka+fiyat hafızası orada da korunur. Madde 8'in branch'i (satır ~129) o zaman sadece markanın HİÇ kategori adayı üretemediği (veya Dilim 4'ün adayı bulamadığı) uç durumlar için bir yedek olarak kalır — ölü kod değil ama devreye girme sıklığı azalır. Dilim 4 uygulanınca Madde 8 testinin (artık hangi branch'ten geçerse geçsin) yeşil kaldığı ayrıca doğrulanmalı.
- `categoryCandidatesFromProducts()` (madde 6'da eklendi) genel adlandırıldı — sadece renk değil, Dilim 4'teki marka kuralı da aynı fonksiyonu (brand/color/min_price/max_price filtreleriyle) kullanabilir. Markadan aday türetme madde 6'da EKLENMEDİ, sadece altyapı hazır.

**Dilim 5 ile birlikte (madde 6, 2026-09-25):**
- Seçenek sayısına üst sınır yok. Tüm adaylar tek bir ebeveynin altındaysa (ör. 15 alt kategori) soru çok seçenekli olur. Öneri: en çok ürünü olan ilk 5 kategori buton + "ya da aradığın kategoriyi yaz" ipucu.
- **Canlı gözlem (2026-09-25):** Gruplama hatası düzeltilmeden önce "siyah ürün var mı" 17 seçenekli düz liste üretiyordu. Gizem'in gözlemi: düz liste kullanıcıya hangi kategorilerde siyah ürün olduğunu gösterdiği için aslında bilgilendirici; seçenekler büyük ürün kartı değil, sitedeki kategori kutucukları gibi küçük, ince çerçeveli kutucuklar olabilir. Dilim 5'te ekranda görülerek karar verilecek: hep gruplu / hep düz / karma (ör. 10 seçenek ve altı düz, fazlası gruplu). Not: "ayakkabı" gibi mesajlarda gruplama "önce Kadın/Erkek" sorusunu üretiyor (GOAL.md → Hedef davranış), karar bunu da hesaba katmalı.

**Adım 7 → 05 (katalog senkronu) ile birlikte / sonrası — Düşünülecekler (2026-09-25, 7A iptalinden sonra 2026-09-28'de buraya taşındı):**
a) ~~7A.4'te şema/seed silinirse testlerin test verisini kurma kısmı çalışmaz~~ — **geçersiz (2026-09-28):** 7A.4 iptal, şema silinmiyor; `products` tablosu 05'te genişletiliyor. Testlerin hazırlık kısmı (`tests/Concerns/CreatesCatalogTrees.php`) yeni kolonlar zorunlu (nullable değil) olmadıkça etkilenmemeli — migration yazılırken kontrol edilecek.
b) T-Soft'ta renk büyük ihtimalle bir varyant özelliği. Madde 6'nın renkten aday türetmesi (`categoryCandidatesFromProducts`) T-Soft kataloğu geldikten sonra yeniden değerlendirilecek.
c) (eski 7A.5) Eval'i T-Soft kataloğuyla çalıştır, skor 34/35'ten nereye düştü → regresyonları ara tur mantığıyla kapat.
d) (eski 7A.5) Kategori yazım toleransının dur-listesi (madde 9, `CATEGORY_TYPO_STOP_WORDS`) T-Soft kategori adlarıyla yeniden değerlendirilecek.
e) (eski 7A.5) Yazım düzeltmesi mesaj bazında çalışıyor (mesajda herhangi bir kategori eşleşirse diğer kelimeler düzeltilmiyor; "kadın tişot" düzelmiyor). Mentorun 2. kuralı token bazında. T-Soft'ta Kadın/Erkek en üst kategori olduğu için bu sık yaşanacak; eşleşmeyen kelimelerin her durumda düzeltilmesi T-Soft ağacıyla ele alınacak (bkz. "Açık riskler" → Madde 9 sınırları, madde 1).
i) ~~(2026-10-12, 05 Tur 3) Site admin yazma uçları (ProductController update/destroy, CategoryController update/destroy/restore) store_id ile süzülmüyor; site admini ID bilirse bir mağazanın senkronlanmış ürününü/kategorisini düzenleyebilir. Repo ayırmada site çıkınca kendiliğinden kalkar; erken gerekirse whereNull('store_id') eklenir.~~ **Asistan reposunda kapandı (2026-11-24, repo ayırma aşama 1: admin uçları çıktı).** Site reposunda sürüyor: site ve asistan aynı veritabanını paylaştıkça sitenin admini mağaza ürünlerini düzenleyebilir — aşama 2'de site tarafında `whereNull('store_id')` ya da ayrı veritabanı. **Kapandı (2026-12-15, repo ayırma aşama 2: site ayrı veritabanında, mağaza satırlarına erişimi yok).**
g) (2026-10-07, 05 kararı) Yedek ürün feed'i (`/feed/openai.csv`, `/xml/googleshopping.com.php`) 05'te yazılmadı — demo mağazada biri 404, diğeri 0 ürün. Vitrin API'si kapalı bir mağaza çıkarsa ele alınır.
h) (2026-10-07, 05 kararı) Ürün açıklaması (sadece `/products/{id}` detayında, HTML) 05'te çekilmiyor → Adım 8 (metin/semantik arama).
j) (2026-10-17, Gizem) T-Soft panelinde stok adedi tutuluyor (ör. 10, 100000) ama vitrin API'si vermiyor (sadece availableForSale / inStock). Adet gösterimi gerekirse REST servisleri (rest1) incelenebilir — rest1 son çare kuralı geçerli (2026-10-07); bugün adet bilinmiyor, kart "Stokta var" yazıyor. **Güncelleme (Gizem + resmi belge, 2026-10-19):** ürünün `stock` alanı (ham adet) **sadece `storefront:read` kapsamlı bir token'la** geliyor; token'sız istekte alan yok (bugünkü senkron token'sız). Bu kapsamı taşıyan "client token" `POST /api/v3/storefront/token` + `client_id` ile alınıyor (belgeye göre `client_id` gizli değil, mağazanın `AuthClient` UUID'si; nasıl oluşturulduğu belgede yazmıyor — hocaya sorulabilir). Varyantlarda adet yok, sadece `inStock`. Adet gösterilecekse senkron bu token'la okur; mağaza başına `client_id` ayarı gerekir.
k) (2026-10-17, 05 devamı planı) CatalogImporter kaynakta artık görünmeyen KATEGORİLERİ pasifleştirmiyor (ürünleri pasifleştiriyor, varyantları siliyor). Elle düzenlenen JSON katalogda bir kategori silinir ya da id'si değişirse eski kategori aktif kalır ve modele giden listede görünür. T-Soft'ta da aynı. Çözüm: eksiksiz snapshot'ta görünmeyen kategoriler pasifleşir (0 kategori gelirse hiçbiri). → **05 devamı Tur 2'ye alındı (Gizem, 2026-10-17; +1 test).**
l) (2026-10-17, 05 devamı planı) catalog_url iki anlam taşıyor: T-Soft'ta mağaza adresi, json'da sunucudaki dosya yolu. Bugün sadece artisan yazıyor, sorun yok. Yönetim paneli catalog_url'i yazdırırsa json platformu sunucudaki herhangi bir dosyayı okutabilir → json platformu panelden kapatılmalı ya da yol sabit bir klasörle (database/catalogs) sınırlanmalı.
f) (2026-10-05, 02'den) Senkron komutu link üretiyorsa `APP_URL`'e bağımlı olmamalı. `APP_URL` bilinçli olarak ngrok adresi yapılmadı; artisan bağlamında `url()`/`route()`/`asset()` `APP_URL`'i kullandığı için senkron DB'ye link yazacaksa (ör. ürün linki, resim) bu linkler T-Soft'tan gelen mutlak adresler olmalı, bizim backend'in adresinden üretilmemeli.

**Dilim 2 canlı gözlemler (2026-09-25, `madde-6` dalında — artık main'de):**
a) "tişört" → "Kadın / Erkek?" → "kadın" → "Üst Giyim / Alt Giyim / Dış Giyim?" → "üst giyim" → tekrar "Kadın / Erkek?" (döngü).
b) "siyah ürün var mı" → soruya "kulaklık" cevabı → mavi kulaklıklar da geldi, renk unutuldu.
Sebep ikisinde de aynı: cevaplar yeni kategori isteği sayılıyor, state sıfırlanıyor (bkz. "Açık riskler" → Renk adaylarıyla sıfırlama çakışması). Çözüm: bekleyen soru cevabının işlenmesi (`mergeState` adım 1, Dilim 2). Ek fikir: yeni adayların bir kısmı mevcut adayların altındaysa, sıfırlamak yerine sadece onlar tutulsun (kesişim); bu iki durumu da çözer.
**Güncelleme (2026-10-06):** a)'daki döngü demo panelinde tekrar görüldü ve teşhis edildi — iki ayrı kusur (bekleyen cevap işlenmiyor + kısmi alt kategori kümesinde tam sıfırlama) ve `asked_types`'ın hiç doldurulmaması. Çözüm yönü karar bekliyor ((a)+(b) mi, cinsiyet filtresi mi), Aşama 2 devamına (Dilim 2) ertelendi (2026-10-06). Ayrıntı: "Açık riskler" → "Soru döngüsü".

**Aşama 2 bitince:**
- Marka tarafındaki `['zarar', 'nikel']` listesi (`matchBrandFuzzyOsa()` içinde `$knownConflicts`) dokunulmadan duruyor. Kategori tarafındaki dur-listesi mantığına taşınıp taşınmayacağı (ör. tek bir ortak dur-listesi, ya da aynı kural: "sadece testte yakalanan gerçek hatalar") ayrıca karar verilecek.
- Sıfır sonuç dönen aramaların kaydedilmesi.

**Diğer notlar:**
- Ünsüz yumuşaması (kulaklık → kulaklığı, etek → eteği, kazak → kazağı) doğru yazılmış kelimelerde gereksiz "demek istedin?" notu çıkarıyor. Sonuç doğru, sadece not gereksiz. **Düzeltme (2026-09-28, canlı katalogda tinker ile denendi):** bu sadece "kulaklığı" için geçerli (7+ harf, mesafe 2 → bulunuyor, not çıkıyor). "eteği" ve "kazağı" hiç bulunmuyor: "etegi"/"etek" çiftinde kısa kelime 4 harf, sadece bitişik harf yer değiştirmesi kabul ediliyor; "kazagi"/"kazak" mesafesi 2, 5-6 harf eşiği 1. Normal eşleşme de bulmuyor ("etegi" "etek"i içermiyor) → Ollama'ya düşüyor. Yani kısa kelimelerde sorun gereksiz not değil, sonucun kaçırılması.
- Sabit/hata mesajları sayfa yenilenince kayboluyor (2026-09-25). İleride mesajlara "ekranda göster ama Ollama'ya gönderme" işareti (ör. `exclude_from_context` kolonu) düşünülebilir, diğer sabit cevaplar için de işe yarar.
- Aşama 3 gözlemi (doğrulanmadı, 2026-09-25): konu dışı mesaj ("bugun hava güneşli") "Kategori bulunamadı." cevabı aldı. Muhtemelen Ollama uydurma kategoriyle araç çağırıyor.
- Aşama 3 gözlemi (doğrulanmadı, 2026-09-25): "teşekkürler" mesajı Ollama'ya gidiyor; model sohbet geçmişinden bir ürün seçip ürün detay aracını çağırıyor ("Seçtiğin ürünün doğrulanmış bilgilerini getirdim" + tek ürün kartı). Konu dışı mesajlarda uydurma araç çağrısı, "Kategori bulunamadı" gözlemiyle aynı sınıf.
- Dilim 2 başında karar (2026-09-25): soru türü etiketi "gender" yerine genel bir ad olmalı (yemek sitesinde "cinsiyet" anlamsız).
- ~~**K1 bulgusu (madde 6, 2026-09-25):** `matchColor()` rengi kelime İÇİNDE de buluyor, sadece tam kelime olarak değil (substring eşleşme) — "el kremi arıyorum" mesajı "Krem" rengine eşleşiyor ("kremi" substring'i "krem"i içeriyor). Madde 6'nın renkten-aday-türetme adımı bu yüzden kendi tam-kelime kontrolünü (`colorAppearsAsWholeWord()`) eklemek zorunda kaldı; `matchColor()`'ın kendisi (ve onu kullanan diğer yerler — ör. tek mesajlık `extractFilters` akışı) DEĞİŞMEDİ, aynı substring davranışı sürüyor. Ayrı bir madde olarak ele alınmalı.~~ **Kapandı (gün işi G1, 2026-12-01):** matchColor tam kelime + ek atma + tamlama denetimi (KARARLAR → Gün işi → G1).
- Madde 7 (& kategori adları) Dilim 2'ye taşındı (2026-09-25). Hedef: (a) "ev yaşam" tam adla eşleşsin; (b) adın bir parçası da eşleşsin ("ev"/"yaşam" → Ev & Yaşam, "ayakkabı" → Ayakkabı & Çanta) ve oradan aşağı sadece adında veya alt ağacında o kelime geçen dallara inilsin ("ayakkabı" için Çanta dalı sorulmaz). Bu, ayakkabi_fallback'in yeniden tasarımıyla (kelime birden fazla seviyede geçince hangi seviyeden başlanacağı) aynı kural, birlikte tasarlanacak. Risk: kısa parçalar ("ev") substring eşleşmede "evet", "devam", "sevgilime" içinde de geçer; kısa parçalar için sadece tam kelime kabul edilmeli. **T-Soft kategori adlarına göre yeniden değerlendirilecek, sorun yoksa kapatılacak** (2026-09-25, mentor yol haritası — Dilim 2, T-Soft kategori ağacı üzerinden çalışacak).

**Adım 9 ile birlikte — model seçimi (2026-10-17, Gizem):**
- chat:catalog-eval'e "model dahil" ölçüm modu: bugün eval sadece kod katmanını ölçüyor (karar yok = ↷). Yeni modda kodun karar veremediği cümleler gerçekten modele gider ve modelin seçtiği kategori/araç aynı ✓/✗/↷ kurallarıyla puanlanır. Karşılaştırma: qwen3:1.7b (bugünkü) / daha büyük bir Ollama modeli / Claude API (erişim → Mentora sorulacaklar 7). Aynı sınav dosyası, aynı katalog, model başına ayrı skor satırı. Testlerde model yine mock'lanır (CLAUDE.md); gerçek modele sadece komut elle çalıştırılınca gidilir. Karar (Gizem, 2026-10-17): sınav cümlelerinin Claude API'ye gitmesi uygun — cümleler uydurma, kişisel veri yok. Claude API anahtarını Gizem `.env`'e ekler, Claude okumaz.

**Öneri adımıyla birlikte (2026-10-12, Gizem):**
- Widget'a sohbet geçmişi: sohbet listesi + her sohbete ✕ ile kalıcı silme, 90 gün saklama. Öneri adımında ele alınacak. Giriş yapmış müşteri için cihazlar arası geçmiş, kimlik doğrulama çözülünce (MEMBER_INFO hash sorusu mentora). Bugün geçmiş ucu yok, sohbet sadece sessionStorage'da (03+04 karar 5).

**Uzun vade:**
- Yazım hatası toleransı için Postgres `pg_trgm` veya bir arama motoru (Meilisearch/Typesense) — metin/semantik arama katmanıyla birlikte değerlendirilecek.
- **Sepet/ödeme akışı başlayınca (2026-09-25; sepet kısmı artık Adım 7 → 04/06):** `matchCartIntent`'in yasak kelime listesi yaklaşımı ölçeklenmez ("sepeti onayla" da "sepet" içerir). Her işlem için pozitif niyet kalıpları gerekecek. Sipariş onayı/ödeme gibi geri alınamaz adımlar LLM kararıyla değil, koddan açık kullanıcı onayıyla tetiklenmeli. Kart numarası gibi bilgiler sohbete ve Ollama'ya hiç girmemeli; sadece kayıtlı karttan seçim yapılmalı.

## Bilinçli ertelendi

- **MCP'yi internete açma + kimlik doğrulama (mimari revizyon 6, 2026-11-24):** bugün yalnız yerel stdio (`mcp:start magaza`). Satıcı asistanının (T-Soft panelindeki Nova AI gibi) bağlanması için: (1) HTTP taşıması — `routes/ai.php`'de `Mcp::web('/mcp/magaza', MagazaServer::class)`; (2) kimlik doğrulama — laravel/mcp'nin OAuth desteği (`Mcp::oauthRoutes()`, Passport) ya da mağaza başına token (Sanctum); **mağaza, araç parametresinden değil kimlikten** gelmeli (bugünkü `magaza` parametresi yerel kullanım için); (3) mağaza başına hız sınırı ve denetim kaydı (hangi araç, hangi mağaza, ne zaman — kişisel veri yok); (4) kalıcı sunucu + HTTPS (ngrok yeterli değil — STATE → Açık riskler h); (5) T-Soft ile entegrasyon biçimi (uygulama mağazası, panel içi asistan) mentorla. Analitikteki k-anonimlik eşiği (`MCP_MIN_GROUP`, 2) üretimde 5+ olmalı.

- **Widget'ta mağaza bilgisi kaynağı (mimari revizyon 5, 2026-11-24):** backend cevabında `sources: [{title, url}]` var; widget bugün sadece metindeki "Kaynak: … — bağlantı" satırını gösteriyor. Kaynağı tıklanabilir ayrı bir bağlantı olarak çizmek widget işi (Vitest'le). `store:docs-sync` zamanlayıcıda değil — sayfalar değişince elle; çok mağazada günlük çalıştırma kalıcı sunucu adımında.

- **Typesense (mimari revizyon 4, 2026-11-24) — ertelendi; yazım hatasına dayanıklı hızlı kelime araması gerekirse değerlendirilir.** Anlamsal arama Postgres'te pgvector + Ollama bge-m3 ile kuruldu (KARARLAR.md → "Mimari revizyon" → 4); ayrı bir arama sunucusu (kendi Typesense'imiz ya da T-Soft'unki) bugün gerekmiyor. Typesense'i yeniden açacak durumlar: yazım hatalarına (ör. "gömlke", "isityorum") dayanıklı kelime araması, çok büyük katalogda hızlı yüzeyli (facet) arama, T-Soft'un kendi Typesense erişiminin gelmesi (indirimli fiyat, satışa kapalı ürün alanları — STATE → Mentora sorulacaklar 15). Bekleyen ve Typesense'e bağlanmış işler (indirimli fiyat, 777/778, yazım hataları) bu kararla açık kaldı. **Not (2026-12-15, tur 2 H8):** mağaza 2'de "kışlık ürün öner" boş açıklamalı T-Soft hazır ürünlerini ("Örnek Ürün 1, 7, 8…") kışlık ürünlerin üstüne koyuyor — gömme metni yalnız ad + kategori + marka, sorgudaki genel "ürün" kelimesi o ürünlerin adıyla eşleşiyor; regresyon değil (KARARLAR → "Sipariş akışı — tur 2" → H8). pgvector iyileştirilmedi; geliştirme setinde 4 kışlık tarif cümlesi var (mağaza 1'de doğru). Typesense'e geçişte bu cümleler mağaza 2'de de ölçülmeli; Örnek Ürünler'in aramadan çıkarılması ya da açıklamasız ürünlerin ağırlığı orada karara bağlanır.

- `toolReply()`'nin `search_products` dalında `limit(10)` sınırına takılınca toplam sayı bilgisi verilmesi — düşük öncelik, "boşver" denildi.
- Uzun vadeli yol haritası: davranışsal/proaktif ürün önerisi hâlâ bilinçli ertelendi — açık arama/filtreleme sorunları bitmeden başlanmayacak. Sepete ekleme artık ertelenmiş değil — Adım 7 → 04 + 06 (tarayıcıda, müşterinin oturumuyla). Eski Aşama 4'ün (Adım 10) API'den sipariş/adres/müşteri kaydı kısmı İPTAL (2026-09-28); sipariş/ödeme yeni yol haritasında yok.

## Kenarda bekleyen

- `git stash`: "matchCategory iki gecisli duzeltme - eval ile test edilecek" — hâlâ duruyor (2026-09-25'te `git stash list` ile doğrulandı, tek kayıt). Test edilmedi. "Ayakkabı" tek kelime sorunu artık Dilim 2'nin (yedek aday kuralının yeniden tasarımı) kapsamında ele alınacak — stash'e dokunulmuyor, referans/başlangıç noktası olarak Dilim 2'de bakılacak. **2026-10-17:** stash'e bakıldı (`git stash show -p`, değiştirilmedi): kelime-içi eşleşme + kök kategori tercihi. Alanlar planı bu yaklaşımı geçersiz kılıyor (tam kelime + en özel düğüm + cinsiyet kelimesi atılmış bileşik adlar). Silinip silinmeyeceği Gizem'in kararı.

## Gece işi (2026-12-01) — bekleyenler

- ~~**778 (Örnek Ürün 8 — Tanıtım Ürünü):** satışa kapalı ama sayfada bayi uyarısı yok; ürün sayfasında gizli fiyat alanı (`#product-price`) yok. Bot kartta 999 TL ve "Sepete ekle" gösteriyor, eklemeyi T-Soft reddediyor ("Bu Ürün Satışa Kapalıdır" → karar K). Tespit için işaret seçimi (fiyat alanının yokluğu mu, vitrin API'sinde başka bir alan mı) Gizem'in kararı.~~ **Kapandı (G3):** `not_for_sale`.
- ~~**Eval'i router'a bağla:** eval'in yönlendirme kopyasını (ChatCatalogEval) IntentRouter'a bağla; sınavı bağlamadan önce ve sonra ölç (gece işi 7a-1'de bilerek bağlanmadı — ölçüm aracı aynı gece değişmesin).~~ **Kapandı (gün işi G8).**
- ~~**8c'nin kalan kuralı:** "SkillSelection'ın o turda açmadığı araç çalıştırılmaz" — `WidgetChatTest::test_add_to_cart_for_product_found_by_search_products_in_same_turn_becomes_action` beklentisi değişmeli (Gizem'in kararı) ya da sepet skill'i "evet, o olsun" gibi turlarda açılmalı.~~ **Kapandı (Gizem, 2026-12-01):** ek ret kuralı yapılmadı; sepet araçlarının yanlış kullanımı ürün kimliği, adet ve onay kartı denetimleriyle engelleniyor.
- ~~**"kapıda" ↔ "Kapüşonlu":** sepete ekleme dalında ad araması "kapıda ödeme ile bunu sepete ekle"deki "kapıda"yı ürün adına bağlıyor (ProductTalk::namedCards, katalogdan); gösterilen ürün yerine başka ürün öneriliyor.~~ **Kapandı (G1).**
- ~~**Ürün sırası:** arama sorgularında (buildProductQuery) ORDER BY yok; Postgres sırası nadiren değişebiliyor (fark testi bunu gördü). Kararlı sıra için ORDER BY eklenmeli — eval ve testler etkilenebilir, ayrı tur.~~ **Kapandı (gün işi G2).**
- ~~**Ad / adres maskelemesinin sınırı:** PersonalDataMasker ad soyad ve açık adres tanımıyor. Widget'ta B3 yalnız sipariş kartının Adres / Telefon adımlarında soru olmayan metni tutuyor; kart dışında ve diğer adımlarda yazılan ad / adres backend'e ve (model yolunda) modele gidebilir.~~ **Kısmen kapandı (gün işi G6):** işaretli adres ve widget'ın bildiği ad soyad / kayıtlı adres parçaları maskeleniyor; widget'ın bilmediği, işaretsiz ad / adres (ör. yalnız "Ayşe Yılmaz" yazan misafir) hâlâ gidebilir.
- **C1'in kalan maddeleri:** (1) söz kesmeyi cevabın tamamına karşı denetlemek ve (4) söz kesmede o ana kadar tanınanı atmak — voiceBargeIn.test.ts beklentileri değişmeli (Gizem'in kararı).
- **A10 / gömme kapalıyken:** AI_EMBEDDINGS=false ya da gömülmemiş mağazada "deri" gibi tek kelimelik ürün sözleri yine modele düşer; adla arama SemanticSearchTest'in iki beklentisini değiştirir.
- ~~**HtmlText:** demo mağazanın İletişim ve Gizlilik sayfalarında satır içi / `<br>` ile ayrılan öğeler boşluksuz birleşiyor ("İletişim BilgileriE-Posta", "[Şirket Ünvanı]Adres:"); başlıklar (h1/h2) parçalara girmiyor.~~ **Kapandı (gün işi G5).**
- **Siteden widget'a sepet senkronu (Gizem'in demo kontrolü, 2026-12-01; "şimdilik değil"):** widget'tan yapılan değişiklik
  sitenin sayacına / sepet sayfasına anında yansıyor (gün işi G7), ama sepet sayfasında yapılan değişiklik widget'taki açık sepet
  listesine ancak sayfa yenilenince / sekmeye dönünce yansıyor. Yol: widget'ın açık listesini temanın `callbacks.cart`
  kancalarına (add / update / delete; olay toplayıcı zaten bağlı) bağlamak.
- ~~**Adres bağlanamayınca ödeme adımının atlanması (demo kontrolü, 2026-12-01):** `order-v5/set-address/both/{id}`
  başarısız olursa CheckoutCard kargo ve ödeme adımlarını sessizce atlıyor, son adımda "Ödeme sayfasında şu adresi seç" + ödeme
  sayfası düğmesi kalıyor. Demo'da üst üste iki kez görüldü (sonraki denemede set-address `{"status":1,"statusText":""}` döndü → adımlar sırayla geldi, sohbetten sipariş TS011212 oluştu, sitenin sayacı 0'a indi); başarısızlık nedeni hiçbir yere yazılmıyor. G7b.4 (yeni kartın
  "Ödeme sayfasındasın" ile kapanması) ve aralıklı sipariş hatasıyla aynı kök olabilir. Önce: Network'te set-address cevabının
  `status` / `statusText`'i; sonra adımın konsola bir kez yazılması (placeOrder'daki "[tsoftchat] sipariş adımı başarısız" gibi).~~ **Düzeltildi (aynı gün, Gizem "önemli" dedi):** KARARLAR → Gün işi → "Demo kontrolü sonrası: adres bağlama"; demo'da doğrulama Gizem'de.

