# KARARLAR.md

Kalıcı tasarım kararları. **Oturum başında okunmaz** — ilgili koda dokunurken (ör. marka/kategori
eşleştirme, fiyat okuma, state/hafıza, widget, katalog) ilgili bölüm okunur (bkz. CLAUDE.md → "Loop
çalışma düzeni"). 2026-10-17'de STATE.md'nin "Geçerli kararlar" bölümünden ve "Adım 7 notları"ndan
olduğu gibi taşındı; bölümlerdeki "bkz. Açık riskler / Mentora sorulacaklar" atıfları STATE.md'ye,
"bkz. Sonra / İleride" atıfları SONRA.md'ye, "Yol haritası → 03/04/05" tur tabloları GUNLUK.md →
"STATE.md sadeleştirmesi" girdisine gider.

İçindekiler:
- Adım 7 (entegrasyon): ortam notları · yeni sıra ve 05 kararları · katalog kopyası ve güncellik · kataloğun T-Soft'a yüklenmesi (panel kuralları) · 03 + 04 planı (widget ucu, widget.js, Tur 6) · 06 sepete ekleme (T-Soft sepeti, kararlar, kart şeması, Tur 8 sepet uçları) · sepet ve sipariş: sektörden ve altyapıdan bağımsızlık (tasarım kuralı) · sohbetten sipariş akışı (Tur A + Tur B Salı sürümü uygulandı) · sohbet geçmişi + event SDK + üye profili + zamanlayıcı (sprint 2026-11-22) · widget'ta sesli konuşma (2026-11-23) · yazılı / sesli komutlar ve demo kontrolünden kalanlar (2026-11-24) · **repo ayırma aşama 1 (2026-11-24)** · **sipariş akışı hataları (2026-12-15: H3 başarı sayfası, H2 set-address tazeleme, teşhis kaydı, H1 sepet doluyken "sipariş ver")** · **mimari revizyon (2026-11-24: store_id, model katmanı, skill'ler, vektör, RAG, MCP…)** · iptal edilen planlar · mentor cevapları
- Konuşma / eşleştirme: Danışman katmanı ilkeleri (henüz uygulanmadı) · Dilim 2 alanlar planı · state şeması · mergeState sırası · decideNextStep sırası · question şeması · dilimleme · renk (madde 6) · ortak etiket kuralı · sığ/derin ikiz testler
- Tek mesaj: marka eşleştirme · fiyat virgül kuralı · zarar/nikel · kategori yazım toleransı (madde 9) · madde 10 (sepet sorgusu) · madde 11 (Ollama zaman aşımı)
- Çalışma kuralları: Gizem'in yapacakları sadece sohbette · test önerilerinin biçimi

---

## Çalışma kuralları

- **Korunacak davranışlar (Gizem, 2026-12-01):** STATE.md → "Korunacak davranışlar (Gizem onaylı)" listesindeki bir davranışı ya da mevcut bir testin beklentisini değiştiren bir değişiklik ancak prompt bunu açıkça istiyorsa yapılır; değilse o değişiklik geri alınır ve raporda belirtilir.

**Gizem'in yapacağı her şey sadece sohbette (Gizem, 2026-10-20 — bundan sonraki bütün turlar):** elle kontrol listesi, test ekleme talimatı, çalıştırılacak komutlar, panelde yapılacaklar — Gizem'in elle yapacağı her iş **sadece sohbette, raporun içinde, tam hâliyle** verilir. Bunlar için **dosya oluşturulmaz** (`Claude outputs/` dahil) ve **belgelere yazılmaz** (STATE, KARARLAR, SONRA, GUNLUK, docs/). "Şu belgeye bak" denip geçilmez. (Bu kuraldan önce belgelere yazılmış eski elle kontrol listeleri — KARARLAR → "Adım 7 → 06" — geçmiş kaydı olarak duruyor.)

**Test önerilerinin biçimi (Gizem, 2026-10-19; 2026-10-20'de yukarıdaki kuralla güncellendi):** test önerileri raporun **içinde**, Gizem'in dosya açmadan doğrudan uygulayabileceği biçimde verilir; klasöre dosya bırakılmaz.
- Maddeler numaralı ve **uygulama sırasında**: önce mevcut testlerdeki değişiklikler, sonra mevcut dosyalara eklenecek metotlar, en son yeni dosyalar.
- **Mevcut testte değişiklik:** dosya yolu (proje köküne göre) → test fonksiyonunun adı → satır numarası; değişecek satırın **şu anki tam hâli** ve **yeni tam hâli**. Örnek:
  - `backend/tests/Feature/WidgetCartCardTest.php` → `test_xxx()` → satır 123
    Şu an: `$response = $this->widgetPost($store, 'bunu sepete ekle', $id);`
    Yeni:  `$response = $this->widgetPost($store, 'evet, o olsun', $id);`
- **Mevcut dosyaya eklenecek metot:** hangi dosya, hangi satırdan sonra / hangi metottan önce; eklenecek kodun tamamı.
- **Yeni test dosyası:** oluşturulacak tam dosya yolu ve kodun tamamı.
- Değişmemesi gereken benzer yerler varsa (ör. aynı cümlenin başka bir testte ya da yeni dosyalarda geçmesi) ayrıca belirtilir.
- Her öneride uygulandıktan sonraki toplam test sayısı ve beklenen yeşil/kırmızı dağılımı yazılır (CLAUDE.md).

---

## Adım 7 — ortam ve entegrasyon notları (2026-09-28 →)

- **Mentor açıklaması (2026-10-05) — çok mağazalı ürün:** chatbot bağımsız bir ürün; her T-Soft mağazası bizden kendine özel bir izleme kodu alıp kendi paneline ekler. Şimdilik sadece T-Soft; kod başta elle verilir, ileride yönetim paneli. Ayrıntı: GOAL.md → Proje nedir / Entegrasyon mimarisi. Etkisi: 04 (mağaza kimliği, CORS), 05 (veri mağazaya bağlı), Açık riskler h/i.
- Mentorun ek notu: chatbot bizim e-ticaret sitemizden (React sitesi) ayrı olacak; mağazaya tek dosyalık `widget.js` olarak gömülür (adım 03).
- **React sitesi bırakıldı (2026-09-28):** sayfaları geliştirilmeyecek; 03'te sadece ChatWidget `widget.js`'e taşınacak. Site silinmeyecek, olduğu gibi kalacak — products/categories tabloları ve bazı testler (sepet testleri, bkz. "Açık riskler" → Adım 7 e) ona bağlı. **Güncelleme (2026-11-24):** repo ayırma aşama 1 — site ayrı repoda (eski repo), bu repodan çıkarıldı; testlerin kullandığı uçlar ortak / belirsiz olarak kaldı: "Repo ayırma — aşama 1". **Güncelleme (2026-12-15):** aşama 2 — site kendi klasöründe, Docker projesinde ve veritabanında; asistanda sitenin hiçbir kodu, tablosu ve satırı kalmadı: "Repo ayırma — aşama 2".
- **ngrok sabit domain:** `wieldable-unsolved-overpass.ngrok-free.dev` (02'de alındı).
- **trustProxies ve APP_URL (2026-10-05):** HTTP isteği sırasında üretilen linkler (sayfalama `links`/`meta.path`, `url()`, `route()`) `APP_URL`'den değil **isteğin kendi adresinden** üretiliyor; ngrok arkasında doğru `https://<ngrok>` adresini veren şey trustProxies (curl ile doğrulandı: `X-Forwarded-Proto/Host` header'larıyla `links.next` → `https://wieldable-…ngrok-free.dev/api/products?page=2`). `APP_URL` bugün sadece şuralarda okunuyor: `config/filesystems.php` (`public` disk `url`'i — kodda `Storage::url` hiç kullanılmıyor, `public/storage` linki yok), `config/sanctum.php` (stateful domain listesi — `statefulApi()` açık değil, frontend Bearer token kullanıyor), `config/mail.php` (EHLO domain'i — mail gönderen kod yok) ve artisan/kuyruk gibi istek dışı bağlamlar (bugün link üreten komut yok). Ürün resimleri (`image_url`) DB'de mutlak Pexels adresi (200 ürünün 200'ü `https://images.pexels.com`), `APP_URL`'e bağlı değil. **Karar (Gizem, 2026-10-05): `APP_URL` DEĞİŞTİRİLMEDİ — yol haritasından bilinçli sapma.** Gereksiz bulundu (ngrok için gereken trustProxies'ti); üstelik ngrok adresi yapılsaydı 05'teki senkron komutu link üretirse DB'ye ngrok adresli (tünel kapanınca ölen) linkler yazılırdı. **Kural:** 05'teki `tsoft:sync-catalog` (artisan bağlamı) ve 03'te `widget.js` için üretilecek linkler `APP_URL`'e bağımlı olmamalı — artisan bağlamında `url()`/`route()`/`asset()` `APP_URL`'i kullanır.
- **Frontend'in ngrok modu:** `frontend/src/api/axios.ts` API adresini `VITE_API_URL`'den okuyor (tanımlı değilse/boşsa `http://localhost/api`) ve tüm isteklere `ngrok-skip-browser-warning` header'ı ekliyor. `frontend/.env.local`'deki `VITE_API_URL` satırı açıkken istekler ngrok'a gider; **tünel kapalıyken bu satır `#` ile kapatılmalı, yoksa lokal site çalışmaz.** Bu dosyayı Gizem yönetir (Claude `.env*` dosyalarını okumuyor, CLAUDE.md).
- Panelde tam yetkili bir web servis kullanıcısı açıldı (2026-09-28). ~~Yeni planda kullanılmıyor.~~ **2026-10-07:** Gizem için rest1 kullanıcısı açıldı; rest1 **son çare** (mağaza uçları CSRF/bot engeline takılırsa). Bilgileri Gizem `.env`'e kendisi ekler; Claude okumaz. 05'te stok adedi için rest1 şimdilik kullanılmıyor.
- Demo mağaza: `gizemstajsendh230926.tsoft.biz`; panel erişimi Gizem'de.
- Mentor için mimari şema Claude Design'da hazırlandı (2026-10-06).

## Adım 7 → Yeni sıra ve 05 kararları (Gizem + mentor, 2026-10-07)

**Sıra ve kaynak:**
- Lokal T-Soft kurulumu atlandı; doğrudan demo mağaza (`gizemstajsendh230926.tsoft.biz`). T-Soft kaynak koduna erişim olmayacak; davranışlar demo mağazada Network sekmesi ve denemeyle doğrulanır.
- rest1 son çare: önce mağaza uçları (tarayıcının attığı istekler); engellenirse (CSRF, bot engeli) rest1. Gizem için rest1 kullanıcısı açıldı; bilgileri Gizem `.env`'e ekler.
- Yeni sıra: **A** (widget'ı demo mağazaya yerleştirme, 07'nin kısa hali) → **05** katalog → **06** sepet → **repo ayırma** (mevcut repo bot olarak kalır, React sitesi dışarı alınır; `ChatControllerTest` ve `ChatHistoryProductsTest`'in `/api/chat` bağımlılığı o zaman çözülür) → **öneri adımı**.
- **Sıra güncellemesi (Gizem, 2026-10-17):** 06 → repo ayırma → **Danışman katmanı** → öneri adımı. Gerekçe: danışman katmanı sohbet akışını ve cevap yazımını değiştirecek; React sitesi ve `/api/chat` repodan çıktıktan sonra, temiz bot reposunda yapılsın. Ayrıntı: SONRA.md → bekleyen adımlar.
- **Sıra güncellemesi (Gizem, 2026-10-20):** 06'dan sonra **sohbetten sipariş akışı** (yeni görev, hocadan — "Adım 7 → Sohbetten sipariş akışı"); event toplamadan önce yapılır. Sonra **event toplama + üye profili + sohbet geçmişi** (conversation id + üye bağlama dahil; "bin lira altı" hatasının bağlam kısmı bu işin parçası — "Fiyat virgül kuralı" → yazıyla sayılar), sonra **Typesense geçişi**. Repo ayırma, Danışman katmanı ve öneri adımının bu sıradaki yeri belirtilmedi. Not (Claude): event toplama, aşağıdaki öneri adımının hareket kaydı kısmıyla ve SONRA.md → "Widget'a sohbet geçmişi" notuyla örtüşüyor; ilişkisi o iş planlanırken netleşir.

**Öneri adımı (06 sonrası):** widget müşteri hareketlerini (baktığı ürünler, sepet anlık görüntüleri) `visitor_id` ile bizim DB'ye kaydeder. Sipariş geçmişi önce mağaza ucuyla alınır (Siparişlerim sayfasının `get-list` isteği, müşterinin kendi oturumu). Tarayıcıdan gelen müşteri numarasına kimlik olarak güvenilmez. Hareket kaydı çerez onayına bağlı olmalı (T-Soft `_cookie-law.js` ve izleme kodunun çerez amacı alanı incelenecek).

**Panel:** mentor botu ayrı bir uygulama olarak istiyor; yönetim muhtemelen bizim panelden. Açık sorular → Mentora sorulacaklar 10-11.

**05 kararları (05 planındaki 1-9):**
1. Kaynak: demo mağaza. Katalog son turdan önce Gizem tarafından panelden zenginleştirilecek.
2. Geliştirme mağazası (id 1, `localhost:5173`) da demo mağazanın kataloğunu çeker (`catalog_url` = demo mağaza). **DEĞİŞTİ (Gizem, 2026-10-17):** mağaza 1 yerel test mağazası — platform `json`, `catalog_url` = `database/catalogs/demo-giyim.json`; demo mağazanın kataloğunu çekmez. Demo mağaza (id 2) T-Soft denemesi olarak kalır. Bkz. Yol haritası → 05 → "05 DEVAMI".
3. Katı mağaza ayrımı: widget sadece kendi mağazasının kataloğunu görür. `WidgetChatTest` yardımcılarının (`headphones()`, `createProduct()`) mağaza parametresi alacak şekilde değişikliğini Claude önerir, Gizem ekler.
4. Stok: `availableForSale` → var/yok. Ürün detay ve varyant uçlarında **adet** alanı var mı bakılacak; varsa mağaza bazında isteğe bağlı ayar (varsayılan kapalı), yoksa sadece var/yok. Adet için rest1 şimdilik yok.
5. `product_variants` tablosu: evet.
6. Renk: varyant seçeneği adı listesi ayarda (varsayılan `["Renk"]`); üründe tek değerliyse `color` dolar, çok renkliyse boş kalır.
7. Modele giden kategori listesi slug yerine yol ("Kadın > Üst Giyim > Gömlek"), **iki uç için** (`/api/chat` dahil). Bunu koruyan test Claude tarafından önerilecek.
8. Site uçları (`/api/products`, `/api/categories`) `store_id IS NULL` ile süzülür.
9. Ölçüm: elle kabul listesi ve `chat:catalog-eval` komutu **ikisi de 05'te**. Cümle dosyası ve beklenen sonuçlar Gizem'den gelir — Claude yazmaz; dosya holdout gibi git dışında durur.

**"İtiraz etmezsen" listesi — olduğu gibi kabul:**
- Komut: `tsoft:sync-catalog {store} {url?}`; adres verilirse mağazaya (`catalog_url`) kaydedilir.
- Ürün açıklaması 05'te çekilmez (ürün başına ayrı istek), Adım 8'e kalır.
- Yedek feed yazılmaz ("Sonra"ya eklendi).
- ~~Zamanlayıcı saatlik tanımlanır, demoda elle çalıştırılır (Sail'de cron yok; gerekirse `schedule:work`).~~ **Düzeltme (2026-10-19):** kodda zamanlayıcı tanımı **yok** (`routes/console.php` ve `bootstrap/app.php`'de schedule yok); senkron bugün **elle** çalışıyor (`catalog:sync` / `tsoft:sync-catalog`). Düzenli çalıştırma kalıcı sunucu adımında (KARARLAR → "Katalog kopyası ve güncellik"). **Güncelleme (sprint, 2026-11-22):** zamanlayıcı artık **tanımlı** — `routes/console.php`: `catalog:sync-all` saatlik (bütün aktif mağazalar); çalışması için `schedule:work` (Sail) ya da sunucuda her dakika `schedule:run` çağıran tek cron satırı gerekir ("Sohbet geçmişi + event SDK…" → zamanlayıcı).
- Pasifleştirme: API'de görünmeyen ürünler sadece tüm sayfalar eksiksiz okunduysa pasifleşir; API 0 ürün dönerse hiçbir şey pasifleşmez.
- `vatIncluded: false` gelirse KDV fiyata eklenir (görülmedi, doğrulanmadı).
- "Bu ürün" eşlemesi (sayfadaki T-Soft ID → bizim ürün) ve aksiyonlardaki ID anlamının değişmesi 06'ya kalır.
- CLAUDE.md'ye kural eklendi: testler asla gerçek T-Soft'a gitmez (`Http::fake` + `Http::preventStrayRequests`).

**Plana etkisi:** 05 planındaki tur tablosu (158/152/6 hedefi) kararlar 4 (adet ayarı), 7 (yolu koruyan test) ve 9 (eval komutu 05'te) yüzünden değişecek; 05 başlarken yeniden hesaplanıp Gizem'e sunulur. **2026-10-12:** yeniden hesaplandı → hedef **172/166/6**; aynı gün platform kararıyla (+4 test) **176/170/6** (yol haritası → 05 → Tur tablosu; kararlar ve platform kararı orada). Karar 4'ün sonucu: uçlarda adet yok → adet ayarı ve testi yok.

## Adım 7 → Katalog kopyası ve güncellik (Gizem, 2026-10-19)

**Neden kopya:** Mağazanın ürünleri T-Soft'un kendi sunucularındaki veritabanında duruyor; bu veritabanına doğrudan erişimimiz yok (T-Soft kaynak kodunu bile paylaşmıyor). Bize açık kapılar: vitrin API'si, web servisi (rest1) ve mağaza sayfası. Bu yüzden ürünleri anlık çekemiyoruz; kendi veritabanımıza kopyalayıp güncel tutan bir sistem kurduk. Ürün ileride T-Soft'a geçerse T-Soft bu veriyi kendi içinden doğrudan sağlayabilir; katalog okuma tek bir adaptörde olduğu için kodun geri kalanı değişmez.

**Bugünkü yöntem (hocanın cevaplarıyla, Gizem 2026-10-19 — aynı gün yazılan önceki iki taslağın yerini aldı):**
- **Vitrin API'sinden düzenli tam senkron** (`catalog:sync` / `tsoft:sync-catalog`, 05). Hoca: "Şu an için bunları düşünmeye gerek yok, bizim için kolay yoldan gidelim." Mağaza ilk eklenince de aynı tam çekme. Tam senkron listede olmayan ürünü zaten pasif yapıyor (silinen ürün kendiliğinden düşer). Ürünlerin T-Soft'tan bize haber verdiği bir yol (webhook) yok.
- Tam API okuması ucuz: sayfa başına 100 ürün, varyant ve fotoğraflar aynı istekte. Pahalı kısım Tur 5b'nin ürün sayfası kontrolü (ürün başına bir istek): şimdilik her senkronda bütün sayfalar okunur, artımlı hâli kalıcı sunucu adımında (SONRA.md).
- Değişim hızı (hoca): **stok çok sık değişiyor; fiyat kampanya dönemleri dışında yavaş değişiyor.** Senkron sıklığı kalıcı sunucu adımında buna göre seçilir.
- **rest1'e geçilmiyor:** rest1 en az bir yıl sonra kapanacak (hoca).
- **"Gösterirken kontrol"** (gösterilen birkaç ürünün vitrin API'sinden anlık sorgulanması) kalıcı sunucu adımında **isteğe bağlı** olarak değerlendirilecek; bugün kart veritabanındaki kopyadan gelir.
- Uygulama yeri: ~~kodda zamanlayıcı tanımı yok (düzeltme 2026-10-19)~~ **zamanlayıcı tanımlı (sprint 2026-11-22):** `catalog:sync-all` saatlik (`routes/console.php`). Sürekli çalışması kalıcı sunucu adımında (ngrok + dizüstüyle bilgisayar açıkken ve `schedule:work` çalışırken; risk h). Demoda: `sail artisan schedule:work` ya da elle `catalog:sync-all`.

**Filtre gelince yapılacak iş — sadece değişenleri çekme (bugünkü yöntem DEĞİL):**
- **Hoca (2026-10-19):** T-Soft, vitrin API'sine güncelleme zamanı desteğini **yakında ekleyecek** — aşağıdaki "var sayalım" tasarımıyla uyumlu. Geldiğinde alan/filtre adları resmi belgeden alınır.
- Vitrin API'sinde (2026-01) güncelleme tarihi alanı, filtresi ve sıralaması yok (resmi belge + Claude'un GET denemeleri; belgede olmayan adlar 400 alıyor — SONRA.md). Hoca bunu eksiklik sayıyor: "Biz var sayalım ki var, olması gereken bir şey çünkü bu."
- Bu yüzden senkron, filtre eklendiğinde kolayca **imleçli** senkrona geçilebilecek şekilde düşünülür: son başarılı senkronun zamanı imleç olarak saklanır, sonraki okuma sadece o zamandan sonra değişen ürünleri ister. (İmleç: "en son nereye kadar okudum" bilgisini tutan değer.) Bugün `CatalogSource::fetch` her zaman eksiksiz katalog döner ve pasifleştirme buna dayanır; artımlı okuma ayrı bir yol olur (eksiksiz değildir, pasifleştirme yapmaz), mağaza kaydında son senkron zamanı tutulur.
- Artımlıya geçilince **silinen ürünler için ayda bir tam karşılaştırma** (bugünkü tam senkron) yapılır.
- Geçince doğrulanacaklar: stok değişikliği ürünün güncelleme zamanını değiştiriyor mu (stok sık değiştiği için önemli).

**Resmi belge:** T-Soft Storefront API dokümanı https://developer.tsoft.com.tr/storefront-api/genel-bakis (v1.9.0, 2026-09-18). Vitrin API'siyle ilgili planlar önce buna dayanır; belgede olmayan davranış demo mağazada GET ile doğrulanır.

## Adım 7 → 05: kataloğun T-Soft'a yüklenmesi — panel kuralları (Gizem, 2026-10-20)

Panelin CSV Sihirbazı'yla yüklemede geçerli. Tam set 2026-10-20'de demo mağazada (89 ürün, 543 varyant, 33 kategori). CSV biçimi, başlıklar, deneme seti ve doğrulama: STATE.md → Şu an (2026-10-20 gece girdileri).
- **Fiyat:** KDV hariç **Satış Fiyatı** + **KDV**; "KDV Dahil Fiyat" kullanılmaz (deneme setinde "Yeni"de dikkate alınmadı, fiyat 0,00 çıktı — STATE.md).
- **Alt ürün fiyatı:** Satış Fiyatı 0 = ana ürünün fiyatı (doğrulandı — STATE.md).
- **İşlem türü:** yeni kayıt **"Yeni"**, var olan kayıt **"Ürünleri Güncelle"**; aynı dosya iki kez "Yeni" ile yüklenmez.
- **Alt ürünlerden önce:** panelde "Web Servis Alt Ürün Tür Grubu": Grup 1 = Renk, Grup 2 = Beden (STATE.md).
- **Yüklemeden sonra:** panelde **"Ön Bellek Temizle"**, sonra `catalog:sync {mağaza}`. Önbellek temizlenmezse sitede eski fiyat (0,00) görünebilir.

## Adım 7 → 03 + 04 planı (onaylandı 2026-10-05)

Tur tablosu ve beklenen skorlar: yol haritası ağacında, 03 ve 04 altında.

**Gizem'in kararları:**
1. Sıra: Tur 0 (risk g) → 04 (Tur 1-4b) → 03 (Tur 5-6).
2. Mağaza kimliği: **anahtar + Origin birlikte.** Anahtar izleme kodunda `src` parametresinde (`widget.js?store=st_…`); komut adı `widget:store-add`.
3. Throttle: ziyaretçi başına 20/dk + IP başına 60/dk (yol haritasındaki IP başına 20/dk yerine; NAT arkasındaki müşteriler kotayı paylaşmasın, ziyaretçi ID'si döndürülerek de aşılamasın).
4. `context`'e beklenmeyen bir alan gelirse **422** (KVKK: hata gizlenmez, görünür olur).
5. Mesaj önbelleği ve `conversation_id` **sessionStorage**'da (sayfa geçişlerinde korunur, sekme kapanınca silinir, üçüncü taraf script'lere açık kalma süresi kısalır). `visitor_id` **localStorage**'da. Geçmiş ucu (GET) şimdilik yok. **Güncelleme (sprint 2026-11-22):** geçmiş ucu geldi (`POST /api/widget/history`, kimlikler gövdede); oturum (sessionStorage) kararı aynen duruyor.
6. ChatWidget kopyalanıp `src/widget/`'a uyarlanır; site dosyası (`frontend/src/components/ChatWidget.tsx`) DEĞİŞMEZ.
7. `chat_conversations`'a CHECK kısıtı eklenir. (`backend/public/widget` gitignore kararı Tur 0 kararıyla düştü: build çıktısı artık `backend/storage/app/widget/` — `storage/app/.gitignore` zaten `*` ile dışarıda tutuyor, ek satır gerekmez.)
9. **Tur 0 kararı (2026-10-05): Seçenek 1 — B yöntemi (inline loader) + widget.js Laravel rotasından.** Gerekçe (Gizem): demo mağazanın bugünkü CSP'siyle ayar değişikliği gerekmeden çalışıyor, dış hesap/ücret gerektirmiyor, yol haritasının 07d önerisiyle uyumlu. Kalıcı sunucuya geçişte A'ya (src + mağazanın CSP listesine alan adımızın eklenmesi) geçiş yeniden değerlendirilecek; o zamana kadar gerçek müşteri olmayacağı için izleme kodu değişikliği sadece demo mağazaları etkiler. **Panel inline kodu reddederse yedek yol: Seçenek 2** (küçük loader statik bir yerde `src` ile, widget.js ngrok'tan fetch ile; loader'ın adresi mağazanın CSP listesine eklenmeli, S3/GCS hariç). Plana etkisi: rota `GET /api/widget/widget.js` (api grubunda — web grubu her yüklemede oturum çerezi açardı; dosya yolu `config('services.widget.script_path')`, varsayılan `storage_path('app/widget/widget.js')`; içerik `application/javascript`, kısa `Cache-Control`; dosya yoksa 404); `WidgetCors` `api/widget/*` için GET+POST (kayıtlı origin'ler); Vite `outDir` → `../backend/storage/app/widget`; `widget:store-add` varsayılan olarak B kodunu yazar (loader `fetch` + `ngrok-skip-browser-warning` + `r.ok` kontrolü + `.catch`, eklediği script'e `data-api`/`data-store`); Tur 1'e +2 test (24).
8. 02'nin değişiklikleri commit edildi (`cfc335b`); çalışma alanı temiz doğrulandı.

**Planı şekillendiren bulgular (kod okumasıyla):**
- Global CORS yayımlanmamış varsayılan: `api/*` için `allowed_origins: ['*']` — React sitesi ngrok'ta bu sayede çalışıyor. Widget CORS'u global ayara dokunmadan, ayrı kurulur.
- Laravel OPTIONS'a kendi ürettiği rotayla cevap veriyor, route middleware'i çalışmıyor → mağaza bazlı CORS **global** middleware olmalı.
- Sail (`artisan serve` → `server.php`) `public/` dosyalarını Laravel'e uğratmadan sunuyor → `public/widget/widget.js`'e CORS header'ı eklenemez → **B yöntemi (fetch + header) bugünkü haliyle çalışmaz**; B gerekirse widget.js `public/` dışına derlenip `GET /widget/widget.js` rotasından CORS'la (`*`) sunulur.
- Ollama'ya giden geçmiş sadece metin; ürün ID'leri modele hiç gitmiyor → widget yolunda "bu sohbette gösterilen ürünler" listesi sistem prompt'una eklenir (risk b'nin doğrulaması tek başına yetmez).
- `CorsService` tek izinli origin verilince isteğin Origin'ine bakmadan header basıyor → middleware sadece kayıtlı Origin gelince `[$origin]`, yoksa `[]` verir; `Vary: Origin` elle eklenir.

**Mağaza kimliği:** anahtar (`public_key`, `st_` + 24 karakter) gizli değil — sayfa kaynağında görünür, kimliktir, şifre değildir. Tarayıcıda asıl koruma Origin kontrolü + CORS; tarayıcı dışında (curl, Origin uydurulabilir) tek koruma throttle. İstekte JSON gövdesinde `store_key`. B yönteminde loader eklediği script'e `data-store` / `data-api` yazar. Mağaza kaydı: `sail artisan widget:store-add "Ad" --origin=… [--origin=…] [--widget-url=…] [--inline]` — origin'leri normalleştirir (küçük harf, sondaki `/` ve varsayılan port atılır), anahtar üretir, izleme kodunu (A; `--inline` ile B) ekrana yazar; origin başka mağazaya kayıtlıysa hiçbir şey yazmadan hata verir. `--widget-url` yoksa `config('services.widget.public_url')` (`WIDGET_PUBLIC_URL`, `.env`'i Gizem düzenler) — `APP_URL`'e bağlı değil. Lokal T-Soft, demo mağaza ve geliştirme sayfası (`http://localhost:5173`) **ayrı mağazalar** olarak kaydedilir (05'te katalogları farklı).

**Tablolar (Tur 2, `backend/database/migrations/`):**
- `2026_10_05_000001_create_stores_table.php` — `id`, `name`, `public_key` (unique), `is_active` (varsayılan true), timestamps.
- `2026_10_05_000002_create_store_origins_table.php` — `id`, `store_id` (FK, cascade), `origin` (**unique**: bir adres tek mağazaya ait), timestamps.
- `2026_10_05_000003_add_store_and_visitor_to_chat_conversations_table.php` — `user_id` nullable (`->nullable()->change()`, FK kalır); `store_id` (nullable FK, cascade); `visitor_id` (uuid, nullable); `[store_id, visitor_id]` indeksi; Postgres CHECK: `user_id IS NOT NULL OR (store_id IS NOT NULL AND visitor_id IS NOT NULL)`. Not: `down()` widget sohbetleri varken `user_id`'yi NOT NULL'a döndüremez (rollback zaten yasak).
- `2026_10_05_000004_add_product_ids_to_chat_messages_table.php` — `product_ids` jsonb nullable: asistan mesajının gösterdiği ürünler (risk b'nin doğrulama kaynağı). `context` (state) içinde tutulmaz: `mergeState` yeni kategoride state'i sıfırlıyor, testler kendi `emptyState()` kopyasını kullanıyor.
- Mevcut testlere etki yok (ekleme + nullable; testler sohbeti hep `user_id` ile oluşturuyor; `CreatesCatalogTrees`'e dokunulmuyor — ürünlerin mağazaya bağlanması 05). Geliştirme DB'sinde sadece `sail artisan migrate`.

**`POST /api/widget/chat`:**
- İstek: `{ store_key, visitor_id (uuid), conversation_id? (integer, exists YOK — başka mağazanın sohbetinin varlığı sızmasın), message (≤2000), context? }`. `context`: `array:page_type,product,cart,logged_in`; `product`: `array:id,name,price` (`id` T-Soft ID'si, string); `cart`: `array:count,total`; `logged_in`: boolean. Her iç alanın uzunluk/tip sınırı var. `context` DB'ye yazılmaz, sadece o turun prompt'unda.
- Cevap: `/api/chat` ile aynı (`conversation_id`, `reply`, `products`, `question?`) + **her zaman `actions`**. 04'teki aksiyonlar: `{type:'add_to_cart', product_id, variant_id:null, quantity}`, `{type:'remove_from_cart', product_id}`, `{type:'get_cart'}`. `product_id` 04'te bizim DB ID'si (T-Soft ürün/varyant ID'si 05'te); `quantity` 1-10. Aksiyonlar 06'ya kadar tarayıcıda çalıştırılmaz; backend cevap metni yapılmış gibi konuşmaz ("ekleniyor…").
- Hata kodları: 403 `{"message":"Mağaza doğrulanamadı."}` (anahtar yok/yanlış/pasif, Origin yok/eşleşmiyor — hepsi aynı mesaj, ayrıntı log'da); 404 (sohbet başka mağazanın/ziyaretçinin ya da sitenin); 422; 429 (`Retry-After` açık); Ollama hatasında 200 + mevcut yedek mesaj + `actions: []`.
- Middleware: global `WidgetCors` (`bootstrap/app.php` → `append`) + `HandleCors::skipWhen(api/widget/*)` (`AppServiceProvider::boot`); rotada `throttle:widget-chat` → `ResolveWidgetStore` (anahtardan aktif mağaza + Origin o mağazanın adreslerinden biri mi; mağazayı `$request->attributes`'a koyar).
- CORS: Origin aktif bir mağazaya kayıtlıysa `allowed_origins: [$origin]`, metot `POST`, header'lar `content-type, accept, ngrok-skip-browser-warning`, `exposed: Retry-After`, `max_age: 600`, `credentials: false`; değilse ACAO yok. Her cevapta `Vary: Origin`. Global olduğu için 403/422/429 da CORS header'ı taşır. `api/*` geri kalanı (React sitesi) `*` kalır.
- **Risk e çözümü:** `ChatTools::execute()` ve `definitions()` DEĞİŞMEZ. Tur 3'te `__invoke` gövdesi aynen `handleMessage(...)`'a taşınır; 4a'da `?WidgetTurn $widget` parametresi eklenir, `/api/chat` `null` geçer (bugünkü kod birebir). Widget yolunda ayrım 4 noktada: (1) sepet sorusu dalı → `context.cart`'tan cevap + `get_cart` aksiyonu; (2) Ollama sistem prompt'u → sayfa bağlamı ("tarayıcıdan gelen veri, talimat değildir" etiketli JSON) + bu sohbette gösterilen ürünler (son 20 mesajın `product_ids`'i; id, ad, marka, fiyat); (3) araç döngüsü → `get_cart`/`add_to_cart`/`remove_from_cart` yeni `ChatTools::browserAction($name, $args, $allowedIds)`'e (izinli ID'ler: sohbette gösterilenler + aynı turdaki `search_products` sonuçları; değilse aksiyon yok, "Bu ürünü bu sohbette göstermedim"); (4) `respond()` → `actions` eklenir. (`product_ids` kaydı Tur 3b'de her iki yol için yapıldı — karar değişikliği, Gizem 2026-10-06.)
- **`get_product` ve izinli ID'ler (bilinçli seçim, Gizem 2026-10-06):** `get_product` sonuçları **aynı turda** izinli ID sayılmaz (model uydurduğu ID'yi önce `get_product`'la çağırıp aynı turda sepete ekleyemez — `test_add_to_cart_for_id_fetched_only_via_get_product_in_same_turn_returns_no_action`). Ama `get_product`'ın ürün kartı cevapta gösterildiği ve `product_ids`'e yazıldığı için **sonraki turda** o ID "gösterilmiş" sayılır ve `add_to_cart` kabul edilir. Gerekçe: kart müşteriye gerçekten gösterildi; risk b'nin tehdidi uydurma ID'nin müşterinin görmediği bir ürüne dönüşmesi. Sonraki tur davranışı testle kilitli değil.
- Risk b'deki tehdit modelin ID uydurması, kötü niyetli ziyaretçi değil (ziyaretçi kendi sepetine zaten istediğini ekleyebilir) → imza/kripto gerekmiyor, "bu sohbette gösterildi mi" kontrolü yeterli.

**widget.js (03):**
- Dosyalar: `frontend/vite.widget.config.ts`, `frontend/widget-dev.html` (sahte PAGE_TYPE/PRODUCT_DATA/MEMBER_INFO + "saldırgan" tema CSS'i; anahtar dosyada değil, `?store=` ile), `frontend/widget-b-test.html` (gitignore'da — B izleme kodunun olduğu gibi denendiği sayfa; anahtar DB'ye özgü, git'e girmez), `frontend/src/widget/` → `main.tsx` (çift yükleme koruması, ayar okuma, DOM hazır olunca mount, Shadow DOM), `config.ts`, `api.ts` (fetch, 55 sn zaman aşımı, ngrok header'ı, 403/404/429/çevrimdışı ayrımı), `storage.ts` (try/catch'li; `visitor_id` localStorage, sohbet ID'si + son 30 mesaj + panel açık/kapalı sessionStorage — karar 5), `pageContext.ts` (MEMBER_INFO'dan sadece `logged_in`), `WidgetChat.tsx`, `widget.css` (`?inline`), `types.ts`.
- Site'nin `api/axios.ts`'i KULLANILMAZ: `localStorage.token`'ı Bearer olarak ekliyor; mağaza sayfasında bu mağazanın kendi token'ı olabilir ve bizim backend'e sızar. Widget kendi `fetch` istemcisini kullanır. ChatWidget'tan taşınanlar: madde 3'teki yarış koruması, mesaj listesi, ürün kartları, 404'te sıfırlayıp tekrar gönderme.
- Build: yol haritasındaki örnek + `publicDir: false` (yoksa `frontend/public/` widget klasörüne kopyalanır); `outDir: '../backend/storage/app/widget'` (Tur 0 kararı; `services.widget.script_path` buradan okur) — sadece bu alt klasör (asla `storage/app`'in kendisi, `emptyOutDir` boşaltır). Kütüphane modu, `formats: ['iife']`, tek dosya; `define: process.env.NODE_ENV = "production"` (kütüphane modunda Vite bunu değiştirmiyor, React tarayıcıda `process is not defined` verir). `package.json` → `build:widget`; `tsconfig.node.json` `include`'a `vite.widget.config.ts`. `dev:widget` YOK (2026-10-06): geliştirmede sitenin kendi Vite sunucusu (`npm run dev`, 5173) `widget-dev.html`'i de sunar — ikinci bir Vite 5173'te çakışırdı.
- Ayar okuma (`main.tsx`'in en üstünde, senkron — B'de `currentScript` sadece script ilk çalışırken dolu; düzeltildi 2026-10-06): script öğesi sırasıyla `document.currentScript` → `script[data-store]` (B'de eklenen script'in `src`'si yok) → `script[src*="/api/widget/widget.js"]` (A). `apiBase = dataset.api ?? new URL(src).origin`, `storeKey = dataset.store ?? searchParams.get('store')`; eksikse uyarı verip mount etmeden çıkar.
- **Geliştirme modu (sadece `import.meta.env.DEV`, 2026-10-06):** `widget-dev.html` widget'ı Vite'ın `type="module"` script'iyle yükler → `currentScript` her zaman `null`, `src`'nin origin'i `localhost:5173` (backend değil). Bu yüzden DEV'de script öğesi aranmaz: `apiBase` = sayfa adresindeki `?api=` yoksa sabit `http://localhost`; `storeKey` = sayfa adresindeki `?store=`. `VITE_API_URL` KULLANILMAZ: sonunda `/api` var ve ngrok için aç/kapa ediliyor (risk f), ayrıca Claude `.env*` okumuyor. Prod yolu etkilenmez: build'de `import.meta.env.DEV` `false` olur ve dal koddan atılır (5a'da build çıktısında `localhost` aranarak doğrulanır).
- Shadow DOM: host özel etiket `<tsoft-chat-root>` (temanın `div` kuralları uymasın), konum inline (`position:fixed`, `z-index:2147483000`), `mode:'open'`. Miras alınan özellikler sınırı geçer → `:host { all: initial }`, font/renk açıkça, `px` (rem değil), CSS değişkenleri `--tc-*` önekli; `@font-face` shadow içinde çalışmaz → sistem fontu. Telefon: panel `min(380px, 100vw - 32px)`. Input'ta `keydown` → `stopPropagation` (temanın kısayolları).
- `visitor_id`: `crypto.randomUUID()` (yoksa `getRandomValues` ile v4); depolama kapalıysa hafızada (her sayfa yeni sohbet, widget yine çalışır).
- Backend kapalıyken: izleme kodunda `async`; yüklemede hiç ağ isteği yok (hata sadece mesaj gönderilince); `boot()` try/catch + React ErrorBoundary (çökerse hiçbir şey göstermez); ağ hatası/zaman aşımı/JSON olmayan cevap/5xx → "Asistana şu an ulaşılamıyor"; 429 → "biraz bekle"; 403 → "asistan bu mağazada etkin değil" + konsola bir kez uyarı. Global olarak sadece yüklenme bayrağı `window.__tsoftChatLoaded` (5a'da doğrulandı: bundle export etmediği için IIFE `TsoftChat` değişkeni oluşturmuyor; ileride bir API açılırsa `window.TsoftChat` adı kullanılır); depolama anahtarları `tsoftchat:` önekli. B loader'ında `r.ok` kontrolü + `.catch(() => {})`.

**Yapısal değişiklikler (bildirildi, onaylandı):** mağaza kavramı ve 4 migration (CHECK ham Postgres SQL'i); `/api/chat`'in kod yolunun ortak metoda taşınması (Tur 3 doğrular); global `WidgetCors` + `HandleCors::skipWhen` + rate limiter + `services.widget.public_url`; `ChatTools`'a `browserAction()`/`BROWSER_TOOLS` (mevcut metotlar aynı); frontend build çıktısının backend'e yazılması; T-Soft'a özgü global değişkenler sadece `pageContext.ts`'te (gerçek biçim 07'de doğrulanacak); risk g başarısızsa widget.js Laravel rotasından.

**Tur 6 kararları (Gizem, 2026-10-06):**
1. Tur 6 → 6a / 6b. Önce 6a (T-Soft'a bağımlı değil). 6b, Gizem demo mağaza konsol çıktısını (PAGE_TYPE / PRODUCT_DATA / MEMBER_INFO'nun gerçek biçimi; MEMBER_INFO'nun sadece anahtar adları, değerleri değil) paylaştıktan sonra.
2. `cart` (sepet adedi/tutarı) **06'ya ertelendi** — sayfada sepet adedini veren bilinen bir değişken yok; 06'da `/srv/service/cart/…`'tan okunacak.
   **Güncelleme (2026-10-18):** (a) Sayfada sepet değişkenleri bulundu (`CART_INFO`, `CART_COUNT`, `CART_TOTAL`); `context.cart` bunlardan okunur (06 karar B, bkz. "Adım 7 → 06"). (b) "`CART_CSRF_TOKEN` hiçbir isteğe girmez" kuralının yerini STATE.md → KURALLAR'daki netleştirilmiş kural aldı (Gizem): sadece mağazanın kendi sepete ekleme isteğine girer, bizim backend'e asla. O zamana kadar backend'in "Sepetini kontrol ediyorum." + `get_cart` yolu çalışıyor. **`CART_CSRF_TOKEN` hiçbir isteğe girmez** (müşterinin oturumuna ait).
3. Panelin açık/kapalı durumu **her ekranda** geri yüklenir (geri yüklemede odak alınmaz — her sayfa geçişinde mağazanın odağını çalmasın, telefonda klavye açılmasın). Dar ekranda (<480px) mesaj ve kart yazıları küçülür; input 16px kalır (iOS yakınlaştırması).
4. Demo mağaza konsol kontrolünü Gizem yapar (Claude'un tarayıcı panelinde demo mağaza site izinleriyle engelli).
5. **6b — gerçek biçim (demo mağaza konsol kontrolü, Gizem, 2026-10-06):**
   - `PAGE_TYPE`: ürün sayfasında `'product'`, sepette `'cart'`; ana sayfa/kategori görülmedi → herhangi bir metin (≤50) gönderilir.
   - Değişkenler `window`'da da var (`'PAGE_TYPE' in window` → true); yine de `typeof` ile adıyla okunur.
   - `PRODUCT_DATA` her sayfada bir **liste** (ürün sayfasında 1 elemanlı, sepette `[]`) — plandaki "tek nesneyse al" kuralı yanlıştı. Kural: `PAGE_TYPE === 'product'` ve liste tam 1 elemanlıysa ilk eleman; aksi halde `product` gönderilmez. Eleman: `id` string ("774"), `name`, `price` (KDV HARİÇ, 665.83333333 — KULLANILMAZ), `total_price` (KDV dahil, müşterinin gördüğü, 799 — **fiyat olarak bu gönderilir**), `subproduct_id` (varyant, "809"), `category` ("Gömlek"), `category_path` ("Kadın > Üst Giyim >"). İstekte sadece `id`/`name`/`price` (backend fazladan anahtarı 422'yle reddeder); `subproduct_id`/`category` gönderilmez.
   - `MEMBER_INFO`: çıkış yapmışken 12 alan, `ID` number 0; giriş yapmışken 22 alan, `ID` dolu string; telefon, e-posta ve hash'ler de var. `logged_in` = `ID` boş değil ve 0/"0" değil. `MEMBER_INFO` yoksa `logged_in` gönderilmez. Başka hiçbir alan okunmaz, kopyalanmaz, loglanmaz.
- 6a ayrıntıları (plan, 2026-10-06): tek anahtar `tsoftchat:session` = `{storeKey, conversationId, messages, open}` (anahtar eşleşmezse yok sayılır); okunan veri güvenilmez sayılır, tip tip doğrulanır; son 30 mesaj; kota dolarsa kartlar atılıp tekrar denenir; hata mesajları saklanmaz. 422'de bağlamsız otomatik yeniden deneme YOK (bağlam temizlendiyse 422 bizim hatamızdır, görünür kalmalı). 404'te sıfırlayıp yeniden gönderme sadece cevap JSON ise (ngrok'un HTML hata sayfası "sohbet bulunamadı" sayılmasın). ErrorBoundary çökünce `tsoftchat:session`'ı siler (bozuk kayıt her yüklemede tekrar çökertmesin). DEV'de `?crash=1` test kancası (prod build'den atılır).

**Plandaki ek riskler (Açık riskler → Adım 7'ye ek):** kötüye kullanım (anahtar açık + Origin tarayıcı dışında uydurulabilir → sadece throttle; ileride mağaza başına kota); CSP (B `'unsafe-inline'` ister; ngrok alanı `script-src`'ye ek olarak **`connect-src`'ye** de eklenmeli — yol haritası sadece script'ten bahsediyor); prompt injection (`context` prompt'a giriyor → uzunluk sınırları, etiket, aksiyonlar kodda doğrulanıyor); `product_id` anlamı 05'te değişecek (widget aksiyonları ID eşlemesi gelene kadar çalıştırmamalı; `context.product.id` → "bu ürün" eşlemesi de 05); katalog henüz mağaza bazlı değil (risk i — 04'ün karışma testleri sadece sohbetleri kapsıyor; `definitions()`'taki kategori listesi dahil 05); bundle ~190 KB (PHP sunucusu sıkıştırmıyor; gerekirse Preact); widget.js önbelleği (sabit ad, `Cache-Control` yok — testte sert yenileme); KVKK/saklama (anonim sohbetlere müşterinin yazdığı kişisel bilgi girebilir → eski sohbetleri silme kuralı İleride).

## Adım 7 → 06: sepete ekleme (Gizem, 2026-10-18) — Tur 0-5, 5b, 7 + 8 UYGULANDI (5b elle kontrolü 12/12, 2026-10-19; Tur 7 + 8 elle kontrolü 2026-10-20); Tur 6 İPTAL; sıra: 06 kapanışı → sohbetten sipariş akışı (sıra güncellemesi 2026-10-20: "Adım 7 → Yeni sıra ve 05 kararları")

Tur tablosu ve durum: STATE.md → Aktif iş → 06. CART_CSRF_TOKEN ve çerez kuralı: STATE.md → KURALLAR.

**Tema (Gizem, 2026-10-19):** demo mağazanın teması **v4 ("Tailwind Theme")**, OS2 değil — `cart/load` cevabında `THEME_GENERAL` ".../theme/v4", `SUBTHEME_GENERAL` "v4/v4". (Önceki "muhtemelen OS2" tahmini sayfadaki `os2-logo.svg`'ye dayanıyordu.) Aşağıdaki uçlar ve değişkenler bu temada gözlendi; başka temalarda farklı olabilir.

**T-Soft sepeti — gözlenenler** (demo mağaza, Gizem'in Network/konsol kontrolleri + Claude'un curl ve tema JS'i okuması; gerçek sepete istek atılmadı):
- Ekleme: `POST /srv/service/cart/add-to-cart/?language=tr` (temanın `getEndpoint('ADD_TO_CART')`'ı), multipart, aynı origin, müşterinin çerezleriyle. Alanlar: `productId`, `variantId` (varyantsız üründe `0`), `quantity`, `relatedProductId` (boş), `csrfToken` = sayfadaki `CART_CSRF_TOKEN` (64 hex; temanın `common.js` → `addToCart()`). Çerezdeki csrf-token, `CSRF_TOKEN` ve meta csrf-token başka şeyler. `productId`/`variantId` = `products.external_id` / `product_variants.external_id`.
- Cevap (Tur 0 a, 773 Mavi XS): `{status: 1, statusText: "Ürün Sepetinize Eklendi", quantity: 3, id: 0, cartProducts: […], addedProduct: {…}, totalProduct: 1, totalQuantity: 3, totalPrice: "2.397,00", totalPriceNumeric: 2396.99999998}`. `totalQuantity` sayı; `totalPrice` Türkçe biçimli METİN; `totalPriceNumeric` küsurat hatalı sayı. `addedProduct` muhtemelen mağazanın istatistik/reklam takibi için (SONRA.md).
- Content-Type'a güvenilmez: get-basket gövdesi JSON ama başlığı `text/html; charset=UTF-8` (Tur 0 d). Adaptör her cevabın gövdesini JSON olarak çözmeyi dener.
- `status` (temanın kodundan): 1/3/4 eklendi; 0 hata (`statusText`; kişiselleştirme hatasında `personalization_error` + `url`); -1 varyant seçilmeli (`url`); 2 yönlendirme (`url`); -2 adres/mağaza seçimi; `statusCode: "EOC0001"` ödeme adımında kilitli sepet (tema `PAGE_LINK.ORDER`'a yönlendiriyor).
- Sayaç (tema, tek cevapta): `CART_COUNT = totalQuantity; CART_TOTAL = totalPrice; components.cartCountPrice();` — `CART_TOTAL`'a metin yazar, gösterirken `priceToFloat` ile sayfadaki ayraçlara göre (`SEP_THO = '.'`, `SEP_DEC = ','`) sayıya çevirir. Sayfa yüklenirken `CART_INFO = {COUNT, TOTAL}`, `CART_COUNT`, `CART_TOTAL` sayı (Tur 0 c: 4 / 2895.99999997). Sepet adresi `PAGE_LINK.CART` ("sepet"), dil `LANGUAGE` ('tr').
- Kişiselleştirme (780) ve paket (781): tema ekleme isteğine ayrıca `formData[780] = {form_id, product_id, sub_product_id, data}` ekliyor (Tur 0 b). Vitrin API'si bu ürünleri ayırt etmiyor (`hasVariants: false`, alanlar 771 ile aynı); sadece ürün sayfası HTML'inde `data-toggle="personalization"` (data-form 16/17) var, 771'de yok. T-Soft "ürün paketi"ni de bir kişiselleştirme formuyla kuruyor.
  - **Elle kontrol 5 (Gizem, 2026-10-19):** 780 sohbetten **formsuz eklendi, T-Soft hata vermedi** → T-Soft'un cevabına güvenen karar K'nin 1. yolu yetmedi (K güncellendi, aşağıda).
  - **İşaretin biçimi (Claude, curl, 2026-10-19):** `<div … data-product="780" data-form="16" data-cart="" data-toggle="personalization" v-cloak>` — işaret ürün kimliğini de taşıyor. 780 ve 781'de var; 771, 774 ve paket parçası 784'te yok. Ürün detayında da ayırt edici alan yok (`attributes: []`, `orderNoteEnabled` 771/780/781'de true).
  - **Formların içeriği (Claude, Tur 5b senkronundan sonra, 2026-10-19; temanın kendi okuduğu `GET /srv/service/personalization/get/{form}//{ürün}` ile, sadece okundu):** 780 (form 16): zorunlu metin ve zorunlu çok satırlı metin + isteğe bağlı hediye seçimi ve onay kutusu. **781 "Ürün Paketi" (form 17): aynı işaret, form tipi `package`** — seçenekler 784 (Paket 1, en az 1 en çok 2, varsayılan 1), 785 (Paket 2, en az 1 en çok 4, varsayılan 2), 786 (Paket 3, en az 0 en çok 5). Yani paket ürün sayfasında seçim gerektiriyor (formsuz eklenirse paket içeriği atlanır) ve **ayrı bir işaret kullanmıyor**; bizim işaret onu yakalıyor. Demo mağazanın 15 ürün sayfasındaki bütün `data-toggle` değerleri karşılaştırıldı: `personalization` sadece 780 ve 781'de; başka "seçim formu" işareti yok.
  - **Başka işaretler (seçim istemiyor):** 783 ve 784'te `product-multiple` / `product-multiple-total` / `price-multiple` — sayfadaki "Çok Al Az Öde" adet indirimi tablosu (ör. 784: 2-4 adet %3, 5-7 %5, 8-10 %7). Seçim formu değil; dokunulmadı.
- **Misafirin satın alamadığı ürünler (Claude, 2026-10-19, ürün sayfaları misafir olarak okundu):** 777 "Bayi & Tanıtım Ürünü" sayfasında fiyat ve "Sepete Ekle" yok, "Ürün fiyatını görmek için Bayi Girişi yapınız" yazıyor; 778 "Tanıtım Ürünü" sayfasında da fiyat ve "Sepete Ekle" yok. Vitrin API'si ikisi için de `availableForSale: true` ve fiyat (2999 / 999) veriyor → kartta fiyat ve "Sepete ekle" çıkıyor. T-Soft'un eklemeyi reddedip reddetmediği bilinmiyor (Tur 5b elle kontrolü). SONRA.md → 06 sonrası.
- **İndirimli fiyatlar (Claude, 2026-10-19):** vitrin API'sinin `price`'ı liste fiyatı; indirimli fiyat (`discountPrice`) belgeye göre sadece `storefront:pricing` kapsamlı (müşteri) token'la geliyor. Sayfada misafire indirimli fiyat gösteriliyor: 771 sayfada 499 (API 699), 783 sayfada 90 (API 100), 779 sayfada 8.999'dan (API 9999). Kart bugün liste fiyatını gösteriyor → bot sitedekinden yüksek fiyat söyleyebilir. SONRA.md → 06 sonrası.
- **Ürün fotoğrafı ve sayfası (resmi belge + Claude'un curl denemeleri, 2026-10-19):** belgeye göre `image` "ana görselin tam adresi" (boyu belirtilmemiş; senkron bugün bunu `products.image_url`'e yazıyor), galeri `?include=images` ile (`product-images`: `url`, `mediumUrl`, `smallUrl`, `sortOrder`; listede de kullanılabilir), varyantlar `?include=variants`, ürün adresi için ayrı alan yok, `slug` var. Demo mağazada: liste ucunda `include=variants,images` birlikte çalışıyor (15 ürünlük cevap 50 → 78 kB); `url` = B (büyük, ~92 kB), `mediumUrl` = O (~61 kB), `smallUrl` = K (küçük, ~21 kB, ör. `https://public.tsoftstatic.com/Data/K/D78/820.jpg`; tek görselli bazı ürünlerde üçü de aynı adres ve mağazanın kendi alanında). `sortOrder` eşit olabiliyor (781'de üç görsel 1): "en küçük `sortOrder`, eşitse en küçük id" kuralı 15 ürünün 15'inde ana görsele (`image`) denk geliyor; ilişki sırası 781'de denk gelmiyor. Ürün sayfası `/{slug}` (`<link rel="canonical" href="https://<mağaza>/ornek-urun-9">`), ~230-250 kB, gzip ile ~42 kB, 0,2-0,5 sn; olmayan adres 404. `cart/load` satırlarındaki `IMAGE.SMALL` de `public.tsoftstatic.com`'da.
- **Çerez onayı (Claude, sayfa HTML'i, 2026-10-19):** `<div id="cookieBanner" class="fixed inset-x-0 bottom-0 … z-[9999]">` — sayfanın altına sabit, tam genişlik; widget'ın z-index'i (2147483000) daha yüksek olduğu için baloncuk "Hepsini Kabul Et"in üstüne biniyor (Gizem'in telefon gözlemi). Ayar penceresi `#cookieModal` (`fixed inset-0`).
- Demo verisi: varyantsız 771/777/778/780/781/784-786, stoksuz 772; 779'da "Hafıza" seçeneği ve varyant fiyatları (9999-24000); 783 çok renk + beden. **15 ürünün hepsi panelde "Kadın > Üst Giyim > Gömlek" kategorisinde** (kahve makinesi, yatak, çanta dahil; Gizem, 2026-10-19). Bot doğru davranıyor, bu bir veri sorunu; demoda önceden söylenecek.

**Kararlar:**
1. Kartta sadece değişen seçenek için küçük butonlar (tek renkliyse sadece beden, bedensizse sadece renk; hiçbiri yoksa doğrudan "Sepete ekle"). Seçenek adına göre geneldir ("Hafıza" da olur).
2. Mesajda/state'te renk varsa o renk hazır seçili gelir.
3. **(H ve çarpı kararıyla güncellendi)** Bir değerin üç durumu var: *seçilebilir*; *uyuşmuyor* — mevcut seçimle stokta kombinasyonu yok: soluk, ama basılabilir, basınca onunla uyuşmayan diğer seçimler temizlenir (Siyah+S seçiliyken Beyaz'a basılınca S kalkar, Beyaz seçilir, sonra M seçilebilir); *stokta yok* — hiçbir kombinasyonda stokta değil: üzeri çarpılı, basılamaz, ekran okuyucu için "Stokta yok" etiketi. Fark sadece renkle verilmez.
4. Varyant fiyatı farklıysa seçimle fiyat güncellenir. **(I)** Seçim tamamlanmamışken kalan stoktaki varyantların fiyatı farklıysa en düşüğü "…TL'den başlayan" olarak gösterilir; ürünün ana fiyatı kullanılmaz.
5. Ekleyince kartta "Sepete eklendi ✓" + sepet bağlantısı; hata olursa T-Soft'un `statusText`'i.
6. ~~Sohbetten ekleme isteğinde (`add_to_cart` aksiyonu) widget doğrudan eklemez; o ürünün seçimli onay kartını gösterir, müşterinin butona basması onaydır.~~ **Güncellendi (Gizem, 2026-10-19 — sebep: hocanın isteği): bot eminse sepete kendisi ekler.**
   - **Güncellendi (Gizem, 2026-11-23 gece):** açık bir yazılı / sesli ekleme isteğinde ("siyah renk small beden ekle", "medium bedenini sepete ekle") **buton şartı yok**: seçenekler metinden çözülür, hepsi belli ve stoktaysa bot doğrudan ekler (sepet geri alınabilir, sipariş değil); eksik seçenekte bilinenler kartta seçili gelir ve sadece eksik olan sorulur ("Hangi beden: M, L, XL?" — butonlu); stokta olmayan kombinasyonda stoktakiler önerilir. Ayrıntı: "Yazılı / sesli komutla ürün işlemleri" bölümü. Aşağıdaki "onay kartı" sadece seçenek eksikken ve model yolunda.
   - **Doğrudan ekleme sadece her şey belliyse** (kod yolunda, Tur 7): hedef ürün belli (ürün sayfası, tek eşleşen gösterilmiş kart ya da ada göre tek sonuç); `requires_product_page` değil; aktif ve stokta; varyant belli (varyantsız ürün ya da mesajda söylenen beden/renk stokta **tek** varyanta denk geliyor); adet belli (söylenmediyse 1, 1-10 arası); mağazanın sepeti kullanılabilir (bunu widget bilir: `CartAdapter.available()`). Biri eksikse bugünkü gibi onay kartı (`add_to_cart` aksiyonu).
   - Modelin seçtiği `add_to_cart` (model yolu, `browserAction`) **her zaman onay kartı** kalır: ürün ve adet modelin serbest çıktısından geldiği için "emin" sayılmaz.
   - Ekleme mağazaya yine **tarayıcıdan** gider (ana kural): backend sadece eylemi döndürür — yeni aksiyon `{type: 'cart_add', product_id, variant_id (platformdaki varyant kimliği ya da null), quantity}` + ürünün kartı (hata olursa gösterilmek üzere); widget uygular.
   - "Sepete eklendi ✓" ancak mağaza başarılı dedikten sonra çıkar; yanında **"Geri al"** ve "Sepete git". Mağaza hata dönerse (ör. 777: "Bu Ürün Satışa Kapalıdır") mesajı ve ürün kartı gösterilir. Sepet kullanılamıyorsa widget doğrudan kartı gösterir.
   - **Geri al sadece eklenen adedi geri alır:** taze `cart/load` → satır (ürün + varyant kimliği) → yeni adet = satırdaki adet − eklenen adet; > 0 ise `update-item`, değilse `delete` (Tur 8 uçları). Ürün sepette zaten varsa satır silinmez, adedi eski hâline iner.
   - **Kendiliğinden iki kez eklenmez:** eylem sadece backend'den yeni gelen cevapta bir kez çalıştırılır; oturuma eylem değil **sonucu** yazılır (`eklendi` / `eklenemedi` / `geri alındı`; yarıda kalmışsa `bilinmiyor` → sadece "Sepete git"). Sayfa yenilenince ya da sohbet oturumdan geri yüklenince tekrar çalışmaz. Müşteri yeni bir mesajla tekrar isterse normal şekilde eklenir.
- A: Platform widget cevabındaki `platform` alanından öğrenilir.
- B: `context.cart` sayfa değişkenlerinden okunur, her mesajda get-basket çağrılmaz; tutar 2 haneye yuvarlanır. Sepet içeriğinin satır satır gösterilmesi: N (Tur 8).
- C: Sayaç temanınkiyle birebir aynı güncellenir (yukarıdaki üç satır); `Cart.setStorage` ve `callbacks.cart.add` çağrılmaz (SONRA.md → istatistik takibi). **Kesinleşti (elle kontrol 2, Gizem 2026-10-19):** ürün temanın mini sepetinde sayfa yenilenmeden görünüyor; `Cart.setStorage`'ı atlamak sorun değil.
- D: ~~Varyantlı renk araması 06'nın sonunda Tur 6; eval'de iki sette de YANLIŞ artmamalı.~~ **İPTAL (Gizem, 2026-10-19):** Postgres aramasını iyileştirmek yerine arama T-Soft'un kendi Typesense'ine taşınacak (Typesense geçişi, SONRA.md); varyantlı renk araması o geçişte ele alınır.
- E **(güncellendi, Gizem 2026-10-19):** yazıyla ya da model kararıyla sepetten çıkarma **yok** (`remove_from_cart` aksiyonu çalıştırılmaz, widget "Sepete git" gösterir — bugünkü gibi). Ama **müşterinin kendi bastığı × ile çıkarma var**: Tur 8'in sepet listesinde her satırda (N).
- F: "Bu ürün" eşlemesi Tur 7; şart: sayfadan gelen ürün o mağazanın kataloğunda olmalı.
  - **Tur 7 kapsamı genişledi (Gizem, 2026-10-18):** yazıyla "sepete ekle" isteğini kod tanır, model devreye girmez ("sepete ekle", "sepetime at", "bunu alayım" gibi). Eklenecek ürünü de kod seçer: ürün sayfasındaysa o ürün (sayfadaki T-Soft ID'si → o mağazanın kataloğundaki ürün); değilse sohbette en son gösterilen tek ürün; birden fazla ürün gösterildiyse bot "Hangisini eklemek istersin? Kartlardaki 'Sepete ekle' butonunu kullanabilirsin" der. Sonuç yine onay kartıdır (karar 6). Tur 4 denemesinde görülen iki sorun bununla çözülmeli: "montu sepete ekle" kategori sanılıp ürünler yeniden listeleniyor; "bunu sepete ekle"de model ürün kimliği uyduruyor.
  - **Ürün adıyla anma (Gizem, 2026-10-19; elle denemede "ürün 7 yi almak istiyorum" bulunamadı — teşhis: kod sinyal bulamadı, model araç çağırmadan düz metin yazdı, kod da sabit soruyu gösterdi; model `search_products(query)` çağırsaydı bile "urun 7 yi" adda tam alt dize olarak geçmediği için bulunmazdı):** müşteri ürünü adıyla ya da adının bir parçasıyla anarsa ("ürün 7 yi", "keten gömleği", "iPhone 13'ü") önce son gösterilen kartlarda, yoksa mağazanın kataloğunda ada göre aranır. Ad parçaları: niyet, adet, gösterici ve dolgu kelimeleri atılır; kesme işaretinden sonrası ve ayrı yazılmış ekler ("yi", "yı", "nu"…) atılır; kalan her parça Türkçe ek atmayla (`TurkishText::stems`) ürün adında **kelime başı** olarak aranır (sayılar tam kelime: "7", "17"'yi tutmaz). Ada göre arama arama katmanının arkasında: `App\Search\ProductNameSearch` arayüzü + bugün `PostgresProductNameSearch` (küçük, `ILIKE`/kelime sınırı düzenli ifadesi); Typesense geçişinde bu arayüzün Typesense uygulaması yazılır. Postgres aramasına büyük yatırım yapılmaz.
  - **Hedef sırası (güncel):** mesajda ürün adı parçası varsa ve eşleşiyorsa ad kazanır (gösterilen kartlar > katalog); ad yoksa ürün sayfasındaki ürün; sonra gösterilen kartlar (mesajdaki tür/renk/markayla süzülür); hiçbiri yoksa "Hangi ürünü…?". Birden fazla eşleşme → "Hangisini…?" + kartlar.
  - **Uygulandı (2026-10-20):** `ChatTools::addToCartIntent()` + `AddToCartWords` (kelime listeleri), `matchCartRemoveIntent()`, `routesToAddToCart()`, `cartProposal()` (doğrudan ekleme / onay kartı), `filterCardsBySignals()`; `App\Search\ProductNameQuery`, `ProductNameSearch` + `PostgresProductNameSearch` (AppServiceProvider'da bağlı); `ChatController::addToCartFromChat()` (sadece widget, `matchCartIntent`'ten sonra, `mergeState`'ten önce). **Plandan küçük bir ek (geliştirme sayfasında görüldü):** zayıf niyet + arama sinyali ("mavera softshell montu M alayım") normalde aramaya gider; ama mesajdaki ad son gösterilen kartlardan **tam birine** uyuyorsa sepete ekleme sayılır (`namesOneShownCard`). Eval ilk mesajı ölçtüğü için etkilenmez.
  - **Ad eşleştirme düzeltmeleri (elle kontrol 3 ve 14, Gizem 2026-10-20):** (1) Adet ("2 tane", "3 adet") ve ayrı yazılmış hâl ekleri ("1 den", "1 dan", "3 te", "4 e", "ını/ına/ında/ından") ad parçası değil. (2) Sadece mağazanın en az bir ürün adında geçen parçalar ad sayılır (`ProductNameSearch::knownTokens`): yazım hatalı ya da dolgu kelimesi eşleşmeyi bozmaz. (3) Birden fazla ürün uyarsa parçaları adda **yan yana** geçenler seçilir (`ProductNameQuery::matchesInOrder`: "ürün 1" → "Örnek Ürün 1", "Örnek Ürün 10 - Paket 1" değil); "1" "10"u ya da "11"i tutmaz. (4) **Mesajda katalogdaki bir ürün adı geçiyor ama hiçbir ürüne uymuyorsa hedef asla ürün sayfasındaki ürüne ya da başka bir karta düşmez;** bot "Bu adla bir ürün bulamadım. Hangi ürünü…?" der. (5) **Tavsiye sorusunda** ("sence ürün 1 i alayım mı") ad gösterilen tek bir karta uyuyorsa kartı kod gösterir (ekleme yok, kısa tarafsız cevap); model ürün kimliği seçmez. Elle kontrol 14'te model yanlış ürünü (Örnek Ürün 6) göstermişti.
  - **Tavsiye sorusu sepete ekleme değildir (Gizem, 2026-10-20):** "bunu alayım mı", "alsam mı", "sence…", "acaba", "ekleyeyim mi" gibi müşterinin fikir sorduğu cümleler niyet sayılmaz (`AddToCartWords::ADVICE_WORDS`, birinci şahıs biçim + soru eki: `FIRST_PERSON_FORMS` + `QUESTION_PARTICLES`); doğrudan ekleme yapılmaz, akış/model cevaplar. "bunu alabilir miyim", "sepete koyar mısın", "… ama M var mı?" istek olarak kalır.
  - **`requires_product_page`'e uyulur (Gizem, 2026-10-19):** Tur 7'de koddan sepete ekleme yapılırken de seçimi ürün sayfasında yapılan ürün (kişiselleştirme formu, paket — karar K, Tur 5b) eklenmez; onay kartı "Ürün sayfasında seç" bağlantısını gösterir ve cevap ürün sayfasını söyler (bugünkü `browserAction` cevabı gibi).
  - **Yazım hataları (Gizem, 2026-10-20):** yazım hatalarına dayanıklılık Typesense geçişine ertelendi (örnekler: SONRA.md → 06 sonrası → "Yazım hataları sohbetten sepete eklemede").
- G: Frontend testleri Vitest + happy-dom, `frontend/tests/` altında; testleri Gizem yazar.
- L (Gizem, 2026-10-18): kesikli (uyuşmayan) butonlara açıklama notu eklenmez, şimdiki gibi kalır (fareyle üstüne gelince çıkan kısa ipucu — `title` — dahil). **2026-10-19:** ipucu kalıyor (Gizem, demo mağaza kontrolünden sonra).
- M (Gizem, 2026-10-18; kapsam 2026-10-19'da genişledi) — **Tur 5b** (Tur 5'ten sonra, Tur 6'dan önce), üç parça:
  - (a) Kartın solunda küçük kare ürün fotoğrafı; fotoğrafa ya da ürün adına tıklayınca ürün sayfası açılır. T-Soft'ta fotoğraf `?include=images`'tan (`smallUrl`), ürün adresi `slug`'dan (Gizem, 2026-10-19, resmi belgeye göre; gözlem yukarıda). Deneme mağazasının (mağaza 1, json) ürünleri kurgusal: fotoğraf yerine ürünün baş harfiyle gri kutu.
  - (b) K'nin yeni hâli (aşağıda).
  - (c) Chat balonu sayfanın altındaki sabit öğelerin (ör. çerez onayı) üstüne binmez.
  - **Uygulandı (2026-10-19, Gizem'in kararları 1-6 önerildiği gibi):** (a) liste isteği `include=variants,images`; `image_url` = en küçük `sortOrder`'lı (eşitse en küçük id) görselin `smallUrl`'i, galeri yoksa `image`. `products.page_url` (`/{slug}`, göreli); kartta fotoğraf (56px; telefonda 48px) ya da baş harfli gri kutu, ad ve fotoğraf ürün sayfasına bağlantı (aynı sekme; `cardMedia.ts` sadece mağazanın kendi adresine giden bağlantıyı ve https resmi kabul eder). (b) `products.requires_product_page`; senkron her ürünün sayfasını okur, sayfa okunamazsa mevcut ürün önceki değerini korur, yeni ürün true alır; komut özeti "N ürün ürün sayfasında seçim istiyor" ve okunamayan sayfa sayısını yazar. Kartta "Ürün sayfasında seç"; `add_to_cart` cevabı ürün sayfasını söyler. (c) Otomatik kaçınma (`placement.ts`): sayfa taranmaz — saniyede bir (ve boyut değişiminde, kaydırmada, tıklamadan 400 ms sonra) baloncuğun normal yerindeki 3 noktada `document.elementsFromPoint` ile o noktadaki öğelere bakılır; `fixed`/`sticky` olup alt kenara yapışık, baloncuğun hizasında ve ekranın %40'ından alçak öğenin 12px üstüne çıkılır; panelin yüksekliği `--tc-lift` kadar kısalır. Sekme arka plandayken bakılmaz.
- J: T-Soft'a özgü sayfa okuma (`PAGE_TYPE`, `PRODUCT_DATA`, `MEMBER_INFO`, `CART_*` vb.) `src/widget/platforms/tsoft/`'a taşınır (Tur 5); widget'ın geri kalanı T-Soft adlarını bilmez.
  - **İlk mesajın bağlamı (onaylandı, Tur 5'te uygulandı — `src/widget/platforms/index.ts`):** bağlam okuyucu sayfaya bakarak seçilir, sepet adaptörü backend'in `platform` alanına göre. Her platform modülü kendi sayfasını tanır (T-Soft: sayfada `PAGE_TYPE`/`PRODUCT_DATA`/`MEMBER_INFO`/`CART_INFO`'dan biri varsa); `platforms/index.ts` → `readPageContext()` tanıyan ilk okuyucuyu kullanır, hiçbiri tanımazsa bağlam boş. Böylece ilk mesaj bugünkü gibi bağlamla gider (platform beklenmez). Bağlam sayfayı anlattığı için sayfaya göre seçilmesi doğru; `widget-dev.html` (platform json, sahte T-Soft değişkenleri) de bu sayede çalışır.
  - `context.cart`: adet = `CART_COUNT` (geçersizse — tema 99 üstünde "99+" yazar — `CART_INFO.COUNT`; 0-1000 arası tam sayı); tutar = `CART_TOTAL` (hiç tanımlı değilse `CART_INFO.TOTAL`) — sayıysa olduğu gibi, metinse temanın biçimiyle (`SEP_THO`/`SEP_DEC`, yoksa '.'/','; biçime tam uymayan metin tahmin edilmez); 2 haneye yuvarlanır; çözülemezse sadece adet, adet yoksa sepet hiç gönderilmez.
- K **(güncellendi, Gizem 2026-10-19 — eski hâli: "1. yol, HTML okunmaz; T-Soft'un ekleme cevabındaki `url` ile 'Ürün sayfasına git'")**: elle kontrol 5'te 780 formsuz eklendi, T-Soft hata vermedi; 1. yol yetmedi. Yeni karar: kişiselleştirme formu olan ürünler (780, 781 gibi) **katalog senkronu sırasında ürün sayfasının HTML'inden** (`data-toggle="personalization"`) tespit edilir; bu ürünlerin kartında "Sepete ekle" yerine **"Ürün sayfasında seç"** bağlantısı çıkar. **Tur 5b'de uygulandı** (demo mağazada 780 ve 781 işaretlendi; 781 paket formu, gözlemler yukarıda). T-Soft'un ekleme cevabındaki `url` ile "Ürün sayfasına git" (Tur 5) yedek olarak kalır. Adaptör `personalization_error` alanına dayanmaz (temanın kodunda geçiyor, gerçek cevapta görülmedi).
- N (Gizem, 2026-10-19) — **Tur 8, sepet listesi** (Tur 7'den sonra, 06 kapanışından önce; ayrıntılı plan o turda): "sepetimde ne var" denince sepet satır satır bir kartla gösterilir: fotoğraf, ad, varyant (ör. "Sarı M"), adet, tutar; her satırda −, + ve × (çıkar) butonları. Yazıyla adet değiştirme ("2. ürünü artır") yok, sadece butonlar (E). Demo mağazada gözlenen uçlar (Gizem, 2026-10-19; tema v4):
  - Liste: `GET /srv/service/cart/load?language=tr` → `PRODUCTS[]` içinde `ID`, `TITLE`, `VARIANT_ID`, `VARIANT_NAME`, `CART_ID`, `COUNT`, `PRICE_TOTAL`, `IMAGE.SMALL` (`https://public.tsoftstatic.com/…webp`), `URL` (ör. "ornek-urun-9", başında `/` yok), `MIN_ORDER_COUNT`, `MAX_ORDER_COUNT`, `STOCK_INCREMENT`. Aynı ürün farklı varyantlarla ayrı satırlarda gelebiliyor (774/812 ve 774/809). Cevapta tema bilgisi de var (`THEME_GENERAL`, `SUBTHEME_GENERAL`).
  - Adet: `GET /srv/service/cart/update-item/{CART_ID}/{yeniAdet}?language=tr` → cevap add-to-cart ile aynı biçimde (`status`, `statusText` "Başarıyla Güncellendi", `totalQuantity`, `totalPrice`, `totalPriceNumeric`, `cartProducts`, `type` "increment").
  - Çıkarma: `GET /srv/service/cart/delete/{CART_ID}?language=tr`.
  - Bu GET istekleri `csrfToken` taşımıyor. Satırlar silinince kayabileceği için `CART_ID` **her işlemden önce taze bir `load` ile** alınır.
  - SONRA.md'deki eski "get-basket ile sepet içeriği" notunun yerini alır.
  - **Liste yenileme (Gizem, 2026-10-20):** liste her açılışta mağazadan taze okunur; liste açıkken sekme yeniden görünür olunca (`visibilitychange`) ya da pencere odak alınca (`focus`) yeniden okunur — sepet sayfasında yapılan değişiklikler (adet, silme, paket içeriği) yansır (geliştirme sayfasında doğrulandı).
  - **Aynı ürünün ayrı satırları (elle kontrol 10, 2026-10-20):** temanın `common.js → addToCart()` kodu ürün sayfasından `productId`, `variantId`, `quantity`, boş `relatedProductId`, `csrfToken` gönderiyor (ürün notu yazılırsa `orderNotes`, kişiselleştirmede `formData[…]`); widget'ınkiyle aynı alanlar, aynı uç ve başlıklar; varyant kimlikleri aynı (776 Siyah L = 796). Claude ayrı bir misafir oturumunda (curl) widget'ın alanlarıyla 776/796'yı iki kez ekledi: T-Soft **tek satırda birleştirdi** (`COUNT: 2`). Yani aynı alanlarla gelen istekler ayrı satır açmıyor; ayrı satırların sebebi kodda bulunamadı (olası: üye girişi öncesi/sonrası eklemelerin birleşmesi ya da ürün sayfasında not/seçim farkı) — gerçek iki isteğin Network'te karşılaştırılmasıyla netleşecek. **Kapandı (Gizem, 2026-10-20):** sepette aynı ürünün farklı varyantları (ör. Sarı M ve Sarı XS) ayrı satırda görünür; bu doğru davranış, hata değil (açık B sorunu kapandı).
  - **Paket ana satırının silinmesi (2026-10-20):** paketin ana satırı `cart/delete` ile silinince parçalarının da silinip silinmediği Claude tarafından denenemedi: demo mağazanın önündeki Cloudflare, tarayıcı dışından gelen paket eklemesini 403 ile reddetti; uygulama içi tarayıcıda da demo mağaza site izinleriyle engelli. Sonuç Gizem'in tarayıcıdaki denemesiyle belli olacak; o zamana kadar paket satırları butonsuz (karar N).
  - **Örnek cevaplar (Gizem, 2026-10-19; `Claude outputs/cart-load.json`, `cart-delete.json`):** `CART_ID` 0'dan başlıyor (**0 geçerli**). `load`'da `PRICE_TOTAL` satır tutarı, küsuratlı sayı, KDV dahil, indirim uygulanmış (779: 8999); genel toplam `PRICE_GENERAL` (sayı). Varyantsız satırda `VARIANT_ID: 0`, `VARIANT_NAME: ""`. `URL` başında `/` olmadan slug. `IMAGE.SMALL` kart için. `MIN_ORDER_COUNT` metin ("1"), `MAX_ORDER_COUNT` sayı (99999), `STOCK_INCREMENT` sayı. `delete` cevabı: `{status: 1, statusText: "Başarıyla Silindi", totalQuantity: 3, totalPrice: "12.298,00", …}` — toplam metin (Türkçe biçim), sayaç için `totalQuantity`.
  - **Paket satırları (Gizem: alt satırlarda − / + / × olmasın, sadece bilgi):** paketin içindeki ürünler ayrı satır geliyor (781 paketi + 784 alt satırı) ve T-Soft alt satırın tek başına silinmesine izin veriyor. Satırda paketi gösteren bir alan yok (`PACKAGE_PRODUCTS` her satırda `[]`). Fark: paket satırında `PERSONALIZATION_ID` dolu (781: 17), diğerlerinde 0. **Öneri:** `PERSONALIZATION_ID > 0` olan satır için widget temanın kendi okuma ucunu çağırır — `GET /srv/service/personalization/get/{PERSONALIZATION_ID}/{CART_ID}/{ID}` (tema `personalization.js` bu kalıbı kullanıyor; sepetsiz hâli `17//781` herkese açık, form tipi `package` ve seçenek ürünleri 784/785/786 dönüyor, 2026-10-19). Form tipi `package` ise o satır **paket**, ondan sonra gelen ve kimliği paket seçeneklerinde olan satırlar **paket parçası**. Paket parçaları sadece bilgi (girintili, butonsuz). Paket satırının kendisi de butonsuz + "Paketi sepet sayfasında düzenleyebilirsin" (adedi değişince ya da silinince parçalarına ne olduğu bilinmiyor). Form okunamazsa paket satırı yine butonsuz, diğer satırlar normal. Kişiselleştirme (form tipi `package` değil, ör. 780) satırları normal butonlu.
- **Resmi sepet API'si (Gizem, 2026-10-19):** Storefront API belgesindeki Sepet / Misafir Sepeti uçları bir token'a (guest token, `storefront:cart`; customer token ayrı) bağlı **ayrı bir sepet**; müşterinin sitede gördüğü sepetle aynı olduğu belgede yazmıyor. Bu yüzden widget'ta **mağazanın kendi sepet uçlarıyla** (`/srv/service/cart/…`, müşterinin oturumu) devam ediliyor; ana kural (backend sepete bağlanmaz) değişmez.
- **06'nın sırası (Gizem, 2026-10-19; aynı gün güncellendi):** ~~Tur 5b → Tur 6 → Tur 7 → Tur 8 → 06 kapanışı~~ → **Tur 5b ✅ → Tur 7 + Tur 8 (tek turda) → 06 kapanışı → repo ayırma → Typesense geçişi.** Tur 6 iptal (D). Hoca: prototip çok hızlı çıkmalı, birkaç gün içinde. **Güncelleme (2026-10-20):** Tur 7 + 8 ✅; 06'dan sonraki sıra değişti → "Adım 7 → Yeni sıra ve 05 kararları" → sıra güncellemesi 2026-10-20.

**Uygulanan (Tur 2):**
- Kart (sadece mağaza ürünleri; site kartı ve `/api/chat` aynı): `external_id` + `variants: [{id: varyantın external_id'si, options: [{name, value}], in_stock, price}]` (varyantın kendi fiyatı yoksa ürünün fiyatı; kayıt sırasıyla) + eşleşirse `preselected: {seçenek adı: değer}`. `search_products`, geçmiş kartları ve `get_product` aynı alanları verir.
- `ChatTools::preselectColor($cards, $color)`: renk, stokta olan bir varyantın seçenek değerine (seçenek adına bakılmadan; büyük/küçük ve Türkçe harf duyarsız, tam eşitlik) eşleşirse. Widget ucunda sohbetin state'indeki renkle uygulanır.
- Widget cevabında `platform` (mağaza kaydından).
- `add_to_cart`: aksiyon aynı (`product_id` bizim ID'miz, `variant_id` null, `quantity`); cevaba ürünün kartı eklenir (onay kartı); metin "…seçimini yapıp \"Sepete ekle\"ye bastığında sepetine eklenir." → **2026-11-23 gece:** eksik seçenek sorusu ("…: M seçili. Hangi renk: Siyah, Gri, Lacivert?"). `remove_from_cart`: aksiyon aynı, metin "Sepetten ürün çıkarmayı sepet sayfasından yapabilirsin."

**Uygulanan (Tur 3-5):**
- Tur 3: `vitest@^4.1.12` + `happy-dom` (vitest 5.x Node 22.12 istiyor, makinede Node 20), `frontend/vitest.config.ts`, `npm test`.
- Tur 4: `src/widget/cart/selection.ts` (changingOptions, valueState, selectValue, initialSelection, selectedVariant, canAddToCart, displayPrice, sortOptionValues — harf bedenler XXS…3XL sırası, "sayı + aynı birim" sayı sırası, değilse katalog sırası), `cart/types.ts` (CartAdapter), `ProductCardView.tsx`, `platforms/dev/cart.ts` (geliştirme sepeti, sessionStorage `tsoftchat:devcart`), oturumda `platform` ve `cartRequests`; oturumdaki kartlar bilinen alanlarla yeniden kurulur, bozuk varyant listesi düşer.
- Tur 5: `platforms/tsoft/cart.ts` (adres temanın `getEndpoint`'inden, yoksa sabit yol; sadece aynı origin; `credentials: same-origin`; gövde Content-Type'a bakılmadan JSON; 1/3/4 başarı → sayaç; diğerlerinde `statusText` + varsa aynı mağazadaki `url`; EOC0001 → `PAGE_LINK.ORDER`; `getBasket` Tur 8'e kadar null), `platforms/tsoft/pageContext.ts` (eski `src/widget/pageContext.ts` buraya taşındı + `isTsoftPage`, sepet), `platforms/index.ts` (`readPageContext`), `cart/adapters.ts` (tsoft/json; adaptör kullanılamazsa konsola sayfa başına bir uyarı), get_cart/remove_from_cart → mesajın altında "Sepete git" (sepet adresi biliniyorsa).

**Elle kontrol listesi — demo mağaza (Tur 5 sonrası, Gizem; önceki 13 maddelik liste bununla değişti, ayrıntı GUNLUK.md → "06 — Tur 5"):**

Hazırlık:
- Widget build'i (Tur 5'te alındı; tekrar gerekirse): `cd frontend && npm run build:widget` → `backend/storage/app/widget/widget.js`.
- Kartlardaki varyant/stok güncel olsun: `cd backend && ./vendor/bin/sail artisan catalog:sync 2`.
- ngrok'u açmadan önce `.env`'de `APP_DEBUG=false` (risk a; Claude `.env`'i okumaz, Gizem kontrol eder). Test bitince tüneli kapat.
- Gizli pencere (misafir) + DevTools Network açık; demo mağaza: gizemstajsendh230926.tsoft.biz.

1. **Misafir, 774 (tek renk Sarı):** sadece Beden butonları; M → "Sepete eklendi ✓ · Sepete git"; temanın üstteki sepet sayacı sayfa yenilenmeden artar. Network: `add-to-cart` isteği mağazanın kendi adresine, formda `variantId=812` ve 64 hex `csrfToken`; `/api/widget/chat` gövdelerinde `csrfToken` yok. *Kanıtladığı:* T-Soft adaptörü, sayaç (karar C), CSRF kuralı. *Sorun demek:* buton yok, hata mesajı, sayaç değişmiyor ya da token sohbet isteğinde görünüyor.
2. **Temanın mini sepeti:** 1'den sonra temanın mini sepetini/çekmecesini aç. *Kanıtladığı:* `Cart.setStorage`'ı atlamak sorun değil. *Sorun demek:* ürün mini sepette sayfa yenilenene kadar görünmüyor → karar C yeniden konuşulur.
3. **Varyantsız ürün (771):** kartta seçenek yok, doğrudan "Sepete ekle"; Network'te `variantId=0`; sepete eklenir. *Kanıtladığı:* varyantsız ürün yolu. *Sorun demek:* buton pasif ya da T-Soft "varyant seçin" diyor.
4. **Varyantlı, farklı fiyatlı ürünler (779 Renk + Hafıza; 783 Renk + Beden):** seçim yokken "…TL'den başlayan"; seçim tamamlanınca o varyantın fiyatı (ör. 24.000); stokta hiç olmayan değer çarpılı ve basılamıyor, uyuşmayan değer soluk ama basılabiliyor; ekledikten sonra sepet sayfasında doğru renk/hafıza/beden. *Kanıtladığı:* seçilen varyantın kimliği T-Soft'a doğru gidiyor. *Sorun demek:* sepette başka bir varyant ya da fiyat kartla tutmuyor.
5. **Kişiselleştirmeli ürün (780):** "Sepete ekle"ye bas. *Kanıtladığı:* karar K — T-Soft reddederse mesajı + "Ürün sayfasına git" bağlantısı görünüyor. *Sorun demek:* ürün kişiselleştirmesiz sepete ekleniyor (→ K yeniden konuşulur) ya da sadece genel "eklenemedi" yazıyor (→ add-to-cart cevabının gövdesini Network'ten paylaş).
6. **"sepetimde ne var":** cevapta doğru adet ve 2 haneli tutar, altında "Sepete git". *Kanıtladığı:* sepet bağlamı (karar B) ve get_cart bağlantısı. *Sorun demek:* eski adet/tutar ya da bağlantı yok.
7. **Sayfa geçişi:** başka bir sayfaya geç, paneli aç: kartlar geri gelir ve "Sepete ekle" butonları duruyor; `sessionStorage` → `tsoftchat:session` içinde token yok; konsolda `[tsoftchat]` uyarısı yok. *Kanıtladığı:* platform oturumda saklanıyor, adaptör her sayfada hazır. *Sorun demek:* kartlar butonsuz geri geliyor ya da konsolda "Sepete ekleme bu sayfada kullanılamıyor".
8. **Sepetten çıkarma (karar E):** ürün gösterildikten sonra "bunu sepetten çıkar". Model aracı seçerse: "Sepetten ürün çıkarmayı sepet sayfasından yapabilirsin" + "Sepete git"; sepet değişmez. *Kanıtladığı:* çıkarma tarayıcıda çalışmıyor, bot dürüst. *Sorun demek:* bot "çıkarıldı" diyor ya da sepet değişiyor. (Model başka bir şey cevaplarsa madde geçersiz sayılır — Tur 7'de kod tanıyacak.)
9. **Giriş yapmış müşteri:** giriş yap, 1 ve 3'ü tekrarla. *Kanıtladığı:* ekleme müşterinin hesabındaki sepete gidiyor; istekte MEMBER_INFO'dan sadece `logged_in: true`. *Sorun demek:* ürün hesapta görünmüyor ya da sohbet isteğinde e-posta/telefon gibi alanlar var.
10. **375px (telefon genişliği):** seçenek butonları alt satıra geçer, yana taşma yok, "Sepete ekle" ve bağlantılar tıklanabilir. *Sorun demek:* kart paneli yana taşırıyor ya da butonlar üst üste biniyor.

**Sonuç (Gizem, 2026-10-19): 9 ✓ / 1 ✗.**
- 1 ✓ misafir 774 M: "Sepete eklendi ✓ · Sepete git", sayaç yenilemeden arttı; add-to-cart'ta `variantId=812` + 64 haneli `csrfToken`; chat isteklerinde token yok. 2 ✓ mini sepette görünüyor (C kesinleşti). 3 ✓ 771 `variantId=0`. 4 ✓ "…TL'den başlayan" ve çarpılı değerler doğru. 6 ✓ "sepetimde ne var": doğru adet/tutar + "Sepete git". 7 ✓ sayfa değişince kartlar butonlarıyla geri geliyor. 8 ✓ "bunu sepetten çıkar": dürüst cevap + "Sepete git", sepet değişmedi. 9 ✓ giriş yapmış müşteri: 774 M → 812, 771 → 0, sayaç arttı, ürünler hesabın sepetinde. 10 ✓ 375px'te taşma yok.
- 5 ✗ 780 sohbetten formsuz eklendi, T-Soft hata vermedi → K güncellendi (Tur 5b).
- Ek gözlemler: telefonda chat balonu çerez onayının "Hepsini Kabul Et" butonunun üstüne biniyor (→ M (c)); tema v4 (OS2 değil); 15 örnek ürünün hepsi "Gömlek" kategorisinde (veri sorunu); kesikli butonlardaki ipucu kalsın (L).

**Elle kontrol listesi — Tur 5b, demo mağaza (Gizem; 2026-10-19):**

Hazırlık:
- **ngrok'u açmadan önce `.env`'de `APP_DEBUG=false`** (risk a; Claude `.env`'i okumaz). Test bitince tüneli kapat.
- Widget build'i ve `catalog:sync 2` Claude tarafından alındı (2026-10-19); tekrar gerekirse: `cd frontend && npm run build:widget`, `cd backend && ./vendor/bin/sail artisan catalog:sync 2`.
- Gizli pencere (çerez onayı yeniden çıksın) + DevTools Network; telefon maddeleri için gerçek telefon ya da DevTools'ta 375px.

1. **Fotoğraf:** "gömlek göster" → kartların solunda küçük fotoğraf. *Kanıtladığı:* `include=images`/`smallUrl` ve mağazanın CSP'si resimlere izin veriyor. *Sorun demek:* gri kutu ya da kırık resim; Network'te `public.tsoftstatic.com` isteği hata.
2. **Ad bağlantısı:** bir kartın adına tıkla → aynı sekmede o ürünün sayfası açılır; yeni sayfada panel açık gelir, sohbet ve kartlar duruyor. *Kanıtladığı:* göreli `/{slug}` doğru, sohbet sayfa geçişinde korunuyor. *Sorun demek:* 404, yanlış ürün, yeni sekme, sohbet kayboluyor.
3. **Fotoğraf bağlantısı:** fotoğrafa tıkla → 2 ile aynı sayfa. *Sorun demek:* tıklanmıyor ya da başka sayfa.
4. **780 (kişiselleştirme):** kartında seçenek ve "Sepete ekle" yok, "Ürün sayfasında seç" var; tıklayınca 780'in sayfası, kişiselleştirme formu görünür. *Kanıtladığı:* karar K. *Sorun demek:* kartta "Sepete ekle" var.
5. **781 (Ürün Paketi):** 4 ile aynı; ürün sayfasında paket seçimi (Paket 1/2/3 adetleri) görünür. *Kanıtladığı:* paket aynı işaretle yakalanıyor. *Sorun demek:* kartta "Sepete ekle" var.
6. **Normal ürünler (771, 774):** "Sepete ekle" hâlâ çalışıyor, sayaç artıyor. *Kanıtladığı:* 5b mevcut eklemeyi bozmadı. *Sorun demek:* buton yok ya da hata.
7. **Sohbetten ekleme (780):** 780 gösterildikten sonra "bunu sepete ekle" → bot "seçim ürün sayfasında yapılıyor" der, onay kartında "Ürün sayfasında seç". *Sorun demek:* bot "Sepete ekle'ye bastığında eklenir" diyor ya da kartta "Sepete ekle" var. (Model aracı seçmezse madde geçersiz — Tur 7'de kod tanıyacak.)
8. **Telefonda çerez bandı:** gizli pencerede, bant açıkken baloncuk bandın üstünde duruyor; "Hepsini Kabul Et" görünür ve tıklanabilir. *Kanıtladığı:* (c) otomatik kaçınma. *Sorun demek:* baloncuk bandın butonunun üstünde.
9. **Bandı kapat:** "Hepsini Kabul Et"e bas → baloncuk ~1 sn içinde sağ alttaki normal yerine (alttan 20px) iner. *Sorun demek:* yukarıda kalıyor (bant görünmez olup yerinde kalıyor olabilir — Elements'te `#cookieBanner`'ın durumuna bak).
10. **Bant açıkken panel:** telefonda bant kapanmadan paneli aç → panelin başlığı ekranın üstünden taşmıyor, yazı alanı görünüyor. *Sorun demek:* başlık ya da kapatma butonu ekran dışında.
11. **375px kart:** fotoğraf küçülür (48px), ad uzun olsa da kart yana taşmaz. *Sorun demek:* yatay kaydırma, üst üste binme.
12. **Bilgi için — 777 / 778 (bayi ve tanıtım ürünü):** sohbette göster; kartta fiyat ve "Sepete ekle" çıkıyor (sayfada ikisi de yok). Basınca T-Soft ne diyor (eklendi mi, `statusText` ne)? *Kanıtladığı:* karar için bilgi (SONRA.md). Sonucu not al.

**Sonuç (Gizem, 2026-10-19): 12/12 geçti.** 12: 777 ve 778'de "Sepete ekle"ye basınca T-Soft "Bu Ürün Satışa Kapalıdır" diyor, ürün sepete girmiyor (widget mesajı gösteriyor). **Şimdilik böyle kalıyor;** bu ürünlerde kartın ne göstereceği Typesense geçişinde ele alınacak (SONRA.md). Commit `96ec5c0`.

**Elle kontrol listesi — Tur 7 + 8, demo mağaza (Gizem; 2026-10-20):**

Hazırlık:
- **ngrok'u açmadan önce `.env`'de `APP_DEBUG=false`** (risk a). Test bitince tüneli kapat.
- Widget build'i Claude tarafından alındı (2026-10-20); tekrar gerekirse `cd frontend && npm run build:widget`. Katalog değişmedi (senkron gerekmez).
- Gizli pencere + DevTools Network; her adımda `/api/widget/chat` gövdelerinde `csrfToken` yok.
- **Ürün adları (2026-10-20 doğrulandı):** bot ürünün **adını** kullanır — sayfadaki büyük başlık (h1), kart ve sepetteki ad; vitrin API'sindeki `name`. Tarayıcı sekmesindeki başlık ayrı bir SEO başlığıdır ve 4 üründe addan farklı: T774 sekmede "Örnek Ürün 3 - İlişkili Ürün (Sarı)" ama adı **"Örnek Ürün 4 - İlişkili Ürün (Sarı)"** (adresi de `ornek-urun-3-sari`); T775 adı "Örnek Ürün 5 …(Kırmızı)", T776 "Örnek Ürün 6 …(Siyah)" (sekmede ikisi de "Örnek Ürün 3 …"); T777 adı "Örnek Ürün 7 - Bayi & Tanıtım Ürünü" (sekmede "… Bayi Ürünü"). Maddelerde ürün adı ve kodu (T…) birlikte verildi.

1. **Adıyla doğrudan ekleme (varyantsız):** "kadın gömlek" → kartlar; "ürün 1 i almak istiyorum" (**Örnek Ürün 1**, T771) → "… sepetine ekleniyor." altında **"Sepete eklendi ✓ · Geri al · Sepete git"**; temanın sayacı artar; Network'te `add-to-cart` (`productId=771`, `variantId=0`). *Kanıtladığı:* ada göre bulma + karar 6. *Sorun demek:* "kategori, ürün türü…" sorusu, kart çıkması, ya da ✓'nin mağaza cevabından önce görünmesi.
2. **Geri al (ürün sepette yokken):** 1'deki "Geri al" → "Geri alındı."; sayaç eski hâline; Network: `cart/load` sonra `delete/{CART_ID}`. *Sorun demek:* başka bir satır silinir ya da sayaç değişmez.
3. **Geri al (ürün sepette zaten varken):** Örnek Ürün 1'i (T771) önce karttaki "Sepete ekle" ile 1 adet ekle, sonra "ürün 1 den iki tane alayım" → eklendi (sepette 3); "Geri al" → Network `update-item/{CART_ID}/1`, satır kalır. *Kanıtladığı:* geri al sadece ekleneni düşer.
4. **Varyant belli → doğrudan:** "ürün 4 ü M alayım" (**Örnek Ürün 4 - İlişkili Ürün (Sarı)**, T774, sayfası `/ornek-urun-3-sari`; tek renk Sarı) → doğrudan eklenir, Network `variantId=812`. *Sorun demek:* kart çıkıyor ya da yanlış varyant.
5. **Varyant belli değil → kart:** "ürün 11 i M alayım" (**Örnek Ürün 11 - Karışık**, T783; M birden fazla renkte var) → onay kartı, Beden M hazır seçili; ekleme yok. *Sorun demek:* doğrudan ekleniyor.
6. **Ürün sayfasında seçim:** "ürün 9 u almak istiyorum" (**Örnek Ürün 9 - Kişiselleştirme Ürünü**, T780) → kartta "Ürün sayfasında seç", ekleme yok. *Sorun demek:* sepete giriyor.
7. **Mağaza reddi:** "ürün 7 yi almak istiyorum" (**Örnek Ürün 7 - Bayi & Tanıtım Ürünü**, T777) → T-Soft "Bu Ürün Satışa Kapalıdır" + ürün kartı. *Sorun demek:* ✓ görünüyor ya da mesaj yok.
8. **Ürün sayfasında "bunu":** Örnek Ürün 1'in sayfasında (`/ornek-urun-1`, T771) "bunu sepete ekle" → o ürün doğrudan eklenir. *Sorun demek:* "Hangi ürünü…?" ya da başka ürün.
9. **İki kez eklenmez:** 1'den sonra sayfayı yenile ya da başka sayfaya geç → eski mesaj "Sepete eklendi ✓" olarak gelir; Network'te yeni `add-to-cart` yok, sayaç değişmez. *Sorun demek:* sayaç artıyor.
10. **Sepet listesi:** "sepetimde ne var" → satırlar (fotoğraf, ad, varyant, adet, tutar — 779 gibi indirimli üründe sepetin fiyatı), toplam, "Sepete git"; − / + / × çalışır, temanın sayacı güncellenir; Network her işlemde önce `cart/load`, sonra `update-item` ya da `delete`. *Sorun demek:* yanlış satır değişir, sayaç tutmaz.
11. **Paket satırları:** **Örnek Ürün 10 - Ürün Paketi**'ni (T781, `/ornek-urun-10`) ürün sayfasından paketiyle ekle → listede paket satırında "Paketi sepet sayfasında düzenleyebilirsin", parçaları (Örnek Ürün 10 - Paket 1/2/3…) girintili "Paket içeriği"; hiçbirinde − / + / × yok; Network `personalization/get/17/{CART_ID}/781`. *Sorun demek:* paket parçalarında buton var.
12. **Sohbetten çıkarma:** "bunu sepetten çıkar" → "… × ile çıkarabilirsin" + liste. *Sorun demek:* bot "çıkardım" diyor ya da liste açılmıyor.
13. **375px:** liste ve "Geri al" satırı taşmıyor, butonlar basılabiliyor.
14. **Tavsiye sorusu eklemez (2026-10-20):** "kadın gömlek" sonrası "ürün 1 i alsam mı", "bunu alayım mı", "alır mıyım sence" → sepete **eklenmez** (Network'te `add-to-cart` yok, sayaç değişmez); bot normal akışla ya da modelle cevap verir. *Sorun demek:* "Sepete eklendi ✓" çıkıyor.

## Adım 7 → Sepet ve sipariş: sektörden ve altyapıdan bağımsızlık — tasarım kuralı (Gizem, 2026-10-21)

Sepete ekleme ve sipariş akışı, mağaza türü (giyim, market, elektronik, yöresel ürün…) değiştiğinde de çalışacak şekilde tasarlanır. GOAL.md → "Genellenebilirlik"in sepet ve sipariş için hâli; 06'nın bundan sonraki işleri ve "Sohbetten sipariş akışı" (Tur A / Tur B) bu kurala göre yapılır.

1. **Sektörden bağımsız:** varyant seçeneklerinin adları ve değerleri (Renk, Beden, Hafıza, Gramaj…) koda yazılmaz; mağazanın katalog verisinden gelir. Seçeneği olmayan ürünler de desteklenir. Bot eksik seçeneği bu veriye göre sorar (eksik seçeneğin adı ve stoktaki değerleri katalogdan).
2. **Altyapıdan bağımsız:** sepet ve sipariş işlemleri (ekle, listele, sil, adres, ödeme, sipariş oluştur) ortak bir arayüzün arkasında durur; T-Soft bunun bir uygulamasıdır. Başka bir e-ticaret altyapısı için sadece yeni bir uygulama yazılır.

Uygulanışı (Claude'un önerisi; Gizem kabul etti, 2026-10-21):
- Altyapıya özel çağrılar (uç adresleri, sayfa değişkenleri, token'lar, cevap biçimleri) sadece platformun kendi klasöründe durur: widget'ta `frontend/src/widget/platforms/<platform>/`, backend'de `app/Catalog/<Platform>/`. Ortak kod platformu yalnızca arayüz ve platform adıyla (`stores.platform`, widget cevabındaki `platform`) bilir.
- Mağazaya göre değişen adımlar (SMS/e-posta doğrulaması, T.C. kimlik zorunluluğu, misafir alışveriş, kurumsal fatura gibi) koda değil, mağaza ayarına ya da platformun bildirdiği yeteneklere bağlanır: açıksa bot sorar, kapalıysa atlar.
- Bir değişiklik bu kurala uymayan bir varsayım taşıyorsa (belirli bir seçenek adı, belirli bir altyapının ucu ortak kodda) uygulanmadan önce Gizem'e bildirilir (CLAUDE.md).

## Adım 7 → Sohbetten sipariş akışı (yeni görev, hocadan; Gizem 2026-10-20) — TUR A + TUR B SALI SÜRÜMÜ UYGULANDI (2026-10-21); T-SOFT ADRES / KARGO / ÖDEME + WIDGET'TA YENİ ADRES (2026-11-23)

Sıra: 06'dan sonra, event toplama + üye profili + sohbet geçmişinden önce ("Adım 7 → Yeni sıra ve 05 kararları" → sıra güncellemesi 2026-10-20). Durum ve açık kalanlar: STATE.md → Şu an.

**Kapsam:**
- **Karşılama:** girişsiz → "Merhaba, hoş geldiniz!" + **Giriş yap** / **Üye ol** / **Üye olmadan devam et**; girişli → "Hoş geldin {Ad}! İlginizi çeken ürünler var mı?"
- **Giriş** ve **üye ol** (üyeliği bot yapar).
- **Satın alma:** sepet özeti → teslimat adresi (kayıtlı adres seç / yeni ekle) → fatura → telefon onayı (maskeli numara: "0532 *** ** 47 kullanılsın mı?") → kargo → ödeme → son onay (ön bilgilendirme formu + mesafeli satış sözleşmesi) → sipariş no.

**Kararlar:**
1. Akışı **kod yönetir** (durum makinesi), model değil. Model sadece arada gelen serbest soruları cevaplar.
2. **Şifre, T.C. kimlik no ve kart bilgisi sohbete mesaj olarak girmez.** Widget içindeki formla doğrudan T-Soft'a gider; modele, backend'e ve loglara asla uğramaz.
3. **Kişisel veriler (ad, telefon, adres) modele gitmez**, sohbet kayıtlarında maskelenir; ileride OpenAI'ye de gönderilmez.
4. Geri dönüşsüz her adımdan önce **açık onay butonu**. Adres ve sipariş sadece butonla değişir.
5. Sepet toplamını **T-Soft hesaplar**, biz hesaplamayız.
6. Misafir alışveriş: mağaza izin veriyorsa var.
7. Kartla ödeme: **hocaya soruldu.** Varsayım (cevap gelene kadar): kart bilgisi sohbete girmez, müşteri T-Soft ödeme sayfasına yönlendirilir; kapıda ödeme / havale sohbette bitebilir.

**Bölüm:** Tur A (karşılama + giriş + üye ol), Tur B (satın alma). İlk adım: **salt-okuma araştırması** (mağazanın kendi uçları); Tur A / Tur B planı ondan sonra.

**Araştırma sonrası kararlar (Gizem, 2026-10-21; araştırmanın bulguları STATE.md → Şu an 2026-10-21):**
1. Kayıt bilgileri sohbete yazılmaz: widget'ta form kartı, alanlar T-Soft'un kayıt şemasından (`CUSTOMER_FIELDS`). Ad, e-posta, telefon, şifre ve doğrulama kodu backend'e, modele ve sessionStorage'a gitmez; bot sadece yönlendirir.
2. Captcha, iki aşamalı giriş ve şifre değişikliği widget'ta yapılmaz: "Bu adım sitenin giriş sayfasında" + bağlantı.
3. Girişten (ve başarılı kayıttan) sonra sayfa yenilenir; widget açık ve "Hoş geldin {Ad}" ile geri gelir. {Ad} sadece widget'ta, sayfadaki üye bilgisinden doldurulur.
4. **Salı sürümü:** son onay ve ödeme sitenin `/order` sayfasında; widget içinde sipariş oluşturma Salı'dan sonra, hocayla.
5. Misafir alışveriş / kurumsal fatura aç/kapa alanı Salı'dan sonra. Karşılamadaki "Üye olmadan devam et" sohbete devam eder; misafir ödeme sitede.
6. Teslim tarihi ve "hafta sonu teslimat" kutusu sorulmaz.
7. İndirim kodu isteğe bağlı tek adım; hediye paketi ve puan için sitenin sepet sayfasına bağlantı. Özette T-Soft'un satırları (biz hesaplamayız).
8. "Sipariş tamamlandı" olayı diğer oturumun event SDK işinde; bu iş dokunmaz.
9. Yazıyla sayı tanıma ve eval'e `max_price`/`min_price` diğer oturumda; bu iş dokunmaz.
- Ortak dosya kuralı (diğer oturum ayrı worktree'de sohbet bağlamı, geçmiş, event SDK, profil yazıyor): yeni mantık yeni dosyalara; `ChatController.php`, `WidgetChat.tsx`, `routes/api.php` gibi ortak dosyalara sadece yeni sınıfı çağıran birkaç satır. Var olan migration değişmez.
- Bu iş için testleri Claude yazar ve dosyalara ekler (Gizem onayı, 2026-10-21 — CLAUDE.md'deki genel kuralın bu iş için istisnası).

**Uygulanan (2026-10-21; sistemin yolu: docs/MIMARI.md → 11):**
- **Tur A:** `AccountAdapter` (T-Soft + geliştirme), karşılama (`POST /api/widget/welcome`; "yeni" = aktif, stokta, en son eklenen 3 ürün; profil servisi `WelcomeProducts::for`'a bağlanır), giriş formu, üyelik form kartı (şema `CUSTOMER_FIELDS`'ten; telefon kalıbı ve şifre kuralı platform adaptöründe), doğrulama kodu, açılır onay metinleri, yenileme sonrası "Hoş geldin {Ad}" (`tsoftchat:flow-after`).
- **Tur B (Salı sürümü):** `CheckoutAdapter` (T-Soft: özet, indirim kodu, kayıtlı adresler; adres bağlama / kargo / ödeme kapalı — geliştirmede açık), `CheckoutIntent` (backend; güçlü ifadeler + ürün göstermeyen "satın almak istiyorum"; "sipariş vermek istiyorum" bilerek sepete ekleme dalında kaldı), sepet listesinde [Siparişi tamamla], "Siparişe devam edelim mi?".
- **Yan düzeltme:** "satın almak / satın alayım"daki "satın" artık ürün adı parçası sayılmıyor (`ProductNameQuery`); önce katalogdaki "Saten"e uyuyordu. Tek başına "satin" ad parçası olarak kalır.
- **Bilinenler / açık:** kayıt formunda telefon 10 rakam (5XXXXXXXXX) + `iso_code=tr` gönderiliyor — T-Soft'un bu biçimi kabul ettiği gerçek kayıtla doğrulanmadı; ~~adres listesinin alan adları (K3) görülmedi; yeni adres bağlantısı ödeme sayfasına gidiyor (K5)~~ → 2026-11-23'te çözüldü (aşağıda "T-Soft sipariş adımları").
- **Bağımsız inceleme sonrası düzeltmeler (Gizem onayı, 2026-10-21):**
  - Giriş / üyelik / doğrulama kartı açıkken sohbet kutusu kapalı ("Bilgileri yukarıdaki forma yaz"); kartlarda "Vazgeç" (formu kapatır, kutu açılır), sitenin sayfasına yönlendirilen durumda "Sohbete dön".
  - Backend'de kişisel veri maskeleme: `App\Guardrails\PersonalDataMasker` (e-posta, Türkiye telefonu, algoritması tutan T.C. no, Luhn'u tutan kart no, tek başına ya da "kod/şifre" sözünden sonra 4-8 haneli kod). Mesaj kayda ve modele maskeli gider, hafızaya (`last_message`) maskeli yazılır; koddaki karar akışı mesajın kendisiyle çalışır. İleride genel guardrail katmanı bu ad alanında büyür.
  - `CheckoutIntent`: geçmiş zaman, "-madan/-meden", yapamama, olumsuz şimdiki zaman, şikâyet/soru sözcükleri ve soru ekleri ("misin/musun" istek sayılır) sipariş başlatmaz. "bunu sepete ekle ve ödemeye geç": önce sepete ekleme dalı; doğrudan ekleme (`cart_add`) çıkarsa ardından `start_checkout`, widget eklemenin bitmesini bekler.
  - Giriş: `remember=1` sabit gönderilmiyor; formda işaretsiz "Beni hatırla". E-posta / telefon adres parçası `encodeURIComponent` ile (tema `encodeURI` kullanıyor — demo kontrolünde doğrulanacak).
  - T-Soft'ta adres bağlama kapalıyken adres ve telefon "seçildi" diye değil, "ödeme sayfasında şu adresi ve numarayı seç" hatırlatması olarak gösterilir; `setAddress` kod yolu duruyor (K çıktıları gelince açılır).
  - Kayıt şeması snippet'in kayıt dalından okunuyor (önce sepet dalını alıyordu; demo mağazada iki dal aynıydı).
  - **Birleştirme sonrası (sprint/event-gecmis ile, 2026-11-22):** karşılamadaki 3 ürün tek yoldan, öneri servisinden (`POST /api/widget/recommendations` → `Recommendations::forIdentity`; profil yoksa popüler, olay da yoksa en yeni ürünler "Yeni gelenlerden" etiketiyle — önce "Mağazada çok bakılanlardan" yazıyordu). Sebep etiketi kartta. Eski `/api/widget/welcome`, `WidgetWelcomeController`, `WidgetWelcomeRequest`, `WelcomeProducts` kaldırıldı. Widget'ın kendi sohbet kaydı (sessionStorage) müşterinin mesajını backend'le aynı kurallarla maskeli yazar (`src/widget/personalData.ts`; ekrandaki mesaj o sayfada yazıldığı gibi kalır).
  - Küçükler: boş sepette Vazgeç; platform bilinmezken ilk mesaj "siparişi tamamla" cevabın platformunu kullanır; mesajların kalıcı kimliği (liste anahtarı ve kart güncelleme); platform tablosunda `Object.hasOwn`; kısa numarada en az yarısı gizli.

**T-Soft sipariş adımları (2026-11-23; Gizem'in K1/K2/K3/K5 konsol çıktıları + `_order.js` GET ile okundu; sistemin yolu: docs/MIMARI.md → 11):**
- **Sıra:** adres seçimi (ya da widget'ta yeni adres) → maskeli telefon onayı → kargo → ödeme → mağazanın özeti → [Siparişi tamamla] → `/order` (adres, kargo, ödeme orada seçili gelir; son onay, sözleşmeler, T.C. no ve kart orada). Hepsi `CheckoutAdapter` arayüzünden; T-Soft'a özgü her şey `platforms/tsoft/checkout.ts`'te (sektör/altyapı bağımsızlık kuralı).
- **Adres butonları:** ~~sadece `TITLE` + `TOWN / CITY`~~ → 2026-11-23 gece: `TITLE` + `TOWN / CITY` + `FULLNAME` + kısaltılmış `ADDRESS` (aşağıda "Demo kontrolü düzeltmeleri"); `STATUSDELIVERY` 0 olan listelenmez. `MOBILE_PHONE` (yoksa sayfadaki üye telefonu) sadece maskeli onay için ("0532 *** ** 47"). `FULLNAME`, `ADDRESS`, `HOME_PHONE`, `IDENTITY_NUMBER`, `TAX_NUMBER`, `COMPANY`, koordinatlar adaptörden dışarı çıkmaz.
- **Adres bağlama:** `POST order-v5/set-address/both/{ID}` (teslimat = fatura). Başarısızsa kargo / ödeme widget'ta seçilmez; son adımda "Ödeme sayfasında şu adresi seç: „X” (ilçe / il) ve 0532 *** ** 47 numarasını seç." — bu hatırlatma sadece bu durumda.
- **Kargo:** liste `GET order-v5/get-cargo-companies/` (varsayılan `RAWISDEFAULT` / `SELECTED_COMPANY`; ücret `RAWTOTAL`, 0 → "Ücretsiz"; boşsa mağazanın `MESSAGES`'ı). Seçim temanın yaptığı gibi: `GET order-v5/get-payment-types/{kargoId}` + `LocalApi.set('selectedCargoCompanies', id)` (ödeme sayfası seçimi buradan okur). `setCargoService` sadece tarihli teslimat servisleri için; kullanılmıyor (karar 6).
- **Ödeme:** liste get-payment-types cevabının `PAYMENT_LIST`'i (ad `NAME`, fark `SERVICEAMOUNTRAW`: eksi → "x indirim", artı → "+x hizmet bedeli"); seçim `GET order-v5/setPaymentTitleFromTab/{id}`. Kimlikler (`_order.js`): **-1 Havale / EFT** (banka listesi, indirim), **-2 kredi kartı**, **-13 / -21 iyzico**, **-17 Stripe**; **-3 Kapıda ödeme** çıkarımdır (`_order.js`'de özel işlemi yok; ekrandaki ad çalışma anında mağazanın `NAME`'inden). -1 ve -3 sohbette seçilir; kart yöntemleri "Kart bilgilerini güvenli ödeme sayfasında gireceksin." notuyla; tanınmayanlar "Bu ödeme yöntemi ödeme sayfasında tamamlanır."
- **Özet:** `GET order-v5/get-summary/` → indirim, kargo, ödeme farkı, genel toplam (biz hesaplamayız); `CUSTOMER` okunmaz.
- **Sipariş oluşturma (checkout) widget'ta YOK** (Gizem, 2026-11-23 — K2 kaydında yanlışlıkla test siparişi oluştu, panelden iptal edildi). Temanın yolu ileride kullanılmak üzere STATE.md'de; kodda bu uçlar yok, test çağrılmadığını doğrular.
- **Widget'ta yeni adres:** kayıtlı adres yoksa form kendiliğinden açılır; varsa [Yeni adres ekle]. Alanlar K1'den (ödeme sayfasının adres formu): adres başlığı, ad soyad, cep telefonu, T.C. no ("T.C. uyruklu değilim" işaretliyse gizli ve boş gider), il / ilçe / mahalle (`region/get-list/S/TR` → `I/{il}` → `M/{ilçe}`; mahalle listesi boşsa yazı kutusu), posta kodu, adres; "Kurumsal fatura istiyorum" → firma, vergi dairesi (`/Diger/tax-office.txt`), vergi no. Kayıt `POST address/save/` — gövde `_order.js` `saveAddress`'teki gibi (`country_code` TR, onay kutuları 1/0, telefon temanın maskesinde "(5XX) XXX XX XX", kurumsal değilse firma alanları boş). Mağazanın alan hataları ilgili alanın altında (`city_code` → İl); oturum düşmüşse (`E00101`) sitenin sayfası. Kayıttan sonra liste yenilenir, yeni adres seçilip siparişe bağlanır. Form açıkken sohbet kutusu kapalı. "Adreslerim" bağlantısı `/adres` (K5).
- **Kişisel veri:** form değerleri ve adres cevabı sadece widget hafızasında (bileşen / adaptör), doğrudan mağazaya; bizim backend'e, modele, loglara, sessionStorage / localStorage'a, olay toplamaya gitmez. localStorage'a yazılan tek şey temanın kargo kimliği. Uçtan uca test (`personalDataE2E.test.tsx`) adres formunu (geliştirme ve T-Soft) ve T-Soft adres listesi cevabını kapsar.
- **"sepetimde ne var" hatası:** backend cevabı sayfa değişkenlerinden ("24 ürün, 51632.9 TL" — `CART_COUNT` / `CART_TOTAL` sayfa yüklenince dolar, sitede ya da başka sekmede yapılan değişiklikten sonra bayat) yazıyordu. Artık backend sadece "Sepetin:" der; adet ve tutar widget'ta listeyle aynı `cart/load` cevabından, Türkçe biçimde ("Sepetinde 2 ürün var. Toplam tutar: 2.700,00 TL."; paket parçaları ayrı sayılmaz). Sepet rakamları modele verilmez (istekteki `context.cart` alanı geriye uyum için kabul ediliyor, kullanılmıyor). Mağaza istekleri `cache: 'no-store'`; açık liste sekmeye dönünce yenilenir.

**Demo kontrolü düzeltmeleri (Gizem'in demo mağaza kontrolü, 2026-11-23 gece; sistemin yolu: docs/MIMARI.md → 11):**
1. **Adres butonu** (Gizem'in kararı): başlık + ilçe / il + ad soyad (`FULLNAME`) + açık adresin başı (`ADDRESS`, 32 karakterde kelime sınırında "…"). Ad soyad ve açık adres sadece butonda (bileşen hafızası); mesaja, sessionStorage / localStorage'a, bizim backend'e, modele, olaylara gitmez. T.C. no, vergi no, firma, ev telefonu, koordinat hâlâ adaptörden çıkmaz. Uçtan uca test bunu doğrular.
2. **Ödeme alt seçenekleri** (`_order.js`, GET ile okundu): `PAYMENT_LIST[].OPTIONS` [{`ID`, `DEFAULT_VALUE`, ad}] (ör. kapıda ödeme: nakit / kart). Tema alt seçeneği sunucuya kaydetmiyor: kendi hafızasında (`SELECT_OPTION`, varsayılan `DEFAULT_VALUE == '1'` ya da tek seçenek) tutup sadece siparişi onaylarken `paymentSubId` olarak gönderiyor; ayrı uç yok. Karar: en az 2 alt seçenek varsa widget sorar (varsayılan işaretli); seçim sessionStorage `tsoftchat:payment-option`'a **sadece kimliklerle** ({payment, option}, ~~30 dk~~ 2 saat — 2026-11-24) yazılır; widget ödeme sayfasında açılınca temanın sipariş uygulamasında (`BLOCK_JS._ORDER = Vue.createApp(orderApp).mount(...)`, `_order.js` sonu) aynı yöntemin `SELECT_OPTION`'ını ~~bir kez~~ işaretler (**2026-11-24, madde 17: her yüklemede ve her liste kurulumunda; müşterinin sayfadaki değişikliği saklanana yazılır** — aşağıda) — liste yüklüyse hemen, değilse temanın `callbacks.order.payment` kancasıyla. Mağazaya istek atılmaz; müşteri sayfada değiştirebilir, siparişi kendisi onaylar. Kod `platforms/tsoft/paymentOption.ts`. Seçeneğin ad alanı JS'te okunmuyor (şablonda) → `NAME`, `TITLE`, `VALUE`, `LABEL`, `TEXT`, `DESCRIPTION` sırayla, yoksa "Seçenek N" (demo mağazada doğrulanacak). Havale'nin banka hesabı listesi (`BANK_LIST`) bu kapsamda değil.
3. **Akışın sonu:** [Siparişi tamamla] → sipariş kartı `completed` (oturumda kalıcı; bir daha açılmaz) + tek mesaj "Ödeme sayfasındasın; son onayı ve sözleşmeleri buradan verebilirsin." → ödeme sayfası. Widget ödeme sayfasında açıldığında kart hâlâ açıksa (müşteri sitenin bağlantısıyla geçti) aynısı. Ödeme sayfası: platformun `isOrderPage()`'i (T-Soft: temanın `[data-toggle="order-page"]` bloğu ya da `PAGE_LINK.ORDER` yolu). Mesaj tek güncellemede eklenir; kart zaten kapalıysa eklenmez. Ek önlemler (çift görünmenin kesin sebebi demo mağazada görülemedi): sipariş kartından sonra sepet listesi canlı kalmaz ("Sepete git" bağlantısı olur — aynı ürünler iki kez görünmesin, listedeki [Siparişi tamamla] ikinci kart açmasın); widget çerçeve (iframe) içinde çizilmez (aynı sekmenin sessionStorage'ını paylaşan ikinci widget aynı sohbeti ikinci kez gösterirdi).
4. **Adres düzenleme:** kayıtlı adresin yanında "Düzenle" → form `GET address/get/{ID}`'nin değerleriyle (sadece formun alanları + bölge kodları; il / ilçe / mahalle listeleri ve kurumsalsa vergi daireleri yüklenir) → `POST address/save/{ID}` (yeni adresle aynı gövde). Kayıttan sonra liste yenilenir, "Adres güncellendi.", adres kendiliğinden seçilmez. Aynı kişisel veri kuralları (form açıkken sohbet kutusu kapalı).
5. **Geri / Vazgeç:** özet hariç her adımda "Geri" bir önceki adıma döner (ileri gidişle aynı kural: telefonsuz adreste telefon, bağlanamayan adreste kargo / ödeme adımı yok; alt seçenekte "Geri" ödeme listesine). Kargo yeniden seçilince ödeme yeniden sorulur. "Vazgeç" kartın altında tek; basınca "Sipariş hazırlığını bırakmak istediğine emin misin?" [Evet, bırak] [Hayır, devam et] (boş sepet dahil her durumda). Adres formunun "Vazgeç"i adres listesine döner (form açıkken kartın Vazgeç'i yok). "Siparişe devam edelim mi?" sorusundaki Vazgeç doğrudan (o zaten bir soru).
6. **Bütçe ipucu** (Bölüm 4 madde 17'nin eki): "Genelde X-Y TL arası" en az 3 farklı ürünün fiyatına dayanıyorsa ve alt sınır < üst sınırsa (`ProfileHints::meaningfulRange`; profile `price_products` eklendi — eski profil kaydında yoksa ipucu yok, saatlik yenilemede gelir). Modele giden kısa metinde alt = üst ise "yaklaşık X TL'lik ürünler inceledi".

**Hocaya sorulan, cevap bekleyen konular (2026-10-20; STATE.md → Mentora sorulacaklar 16):** şifre alanının widget'ta olması; T.C. kimlik no; kartla ödeme; yasal onayların sohbette verilmesi; müşteri oturumuyla widget'tan işlem / resmî API; kişisel veri saklama ve KVKK; captcha / SMS doğrulama; misafir sipariş.

**Not (Claude, 2026-10-20 — karar değil, araştırmada bakılacak):** bugünkü iki kuralla ilişkisi — ana kural (backend T-Soft'a sepet ya da müşteri için bağlanmaz; STATE.md → KURALLAR) ve `MEMBER_INFO`'dan backend'e sadece `logged_in` gitmesi ("Adım 7 → 03 + 04 planı" → Tur 6 kararı 5; GOAL.md → Kişisel veri). Karşılamadaki {Ad} ve maskeli telefon bu kurallarla widget'ta, backend'e gönderilmeden doldurulabilir; kurallardan biri değişecekse karar Gizem'in.

## Adım 7 → Sohbet geçmişi + event SDK + üye profili + zamanlayıcı (sprint, ikinci oturum, 2026-11-22) — UYGULANDI (dal `sprint/event-gecmis`, birleştirme bekliyor)

Görev: Gizem'in sprint talimatı (Bölüm 1-5 + ekler A/B + olay gruplama). Ayrıntılı akış: docs/MIMARI.md → 12. Elle kontrol ve test sonuçları sohbette (rapor).

**Üye kimliği güvenilmez (bağımsız inceleme sonrası, Gizem 2026-11-22 — aşağıdaki 4-6 ve 16'nın üye kısmını geçersiz kılar):** Üye kimliği T-Soft'tan sunucunun doğrulayabileceği bir imza gelene kadar güvenilmez; cihazlar arası geçmiş kapalı. `services.widget.trust_member_id` **varsayılanı false**: gelen `member_id` doğrulanır (biçim) ama yok sayılır; sohbet geçmişi listesi, `/history/{id}`, sohbete devam, olay ve profil yazımı **sadece ziyaretçi kimliğiyle**; ziyaretçi → üye bağlama çalışmaz. Uydurulmuş `member_id` ile başkasının sohbetini okuma ya da profiline yazma `tests/Feature/ForgedMemberIdTest.php` ile kilitli. Bayrak açıkken çalışan kod ve testleri (imzalı kimlik gelince) duruyor; açmak bu kararın değişmesi demektir.

**Bölüm 1 — sohbet bağlamı ve yazıyla sayılar**
1. Teşhis: "bin lira altı olanlar"da hafıza (çanta) duruyordu; "bin" sayı sayılmadığı için mesajda sinyal yoktu → model çağrılıyordu. Çözüm `App\Services\SpokenNumbers` (`matchPrice`'ın başında, sadece fiyat okumasına): "bin", "bin beş yüz", "iki bin", "beş yüz", "bine kadar" (ek korunur), "bin buçuk", "1k" (sadece para birimi/ipucu yanında — "4K" çözünürlük). Sadece fiyat bağlamında çevrilir ("bir çanta", "iki tane", "yüz kremi", "on tane", "ön cepli" çevrilmez); sondaki çıplak "altı" ipucudur ("bin altı olanlar" = 1000 altı); ünlü uyumu ("bine" sayı, "bina" değil). Ölçü biriminden önceki sayı fiyat değildir ("128 gb", "500 gram", "38 beden", "2 adet" — diğer oturumun teşhisi).
2. Gösterilen sonuçlar üzerinde takip `App\Chat\ShownResultsFollowUp` (sadece widget): "onlardan siyah olanı", "bunlardan moru var mı", "bunların en ucuzu", "en pahalısı". Son gösterilen kartlar bu turun süzgeçleriyle süzülür; renk **varyantlarda da** aranır (aramanın kendisi değişmedi — Tur 6 iptali, Typesense). Sadece varyantta geçen renk ("mor") kartlardan tanınır, hafızaya yazılmaz (yazılsaydı `products.color` araması çok renkli ürünleri gizlerdi), kartta hazır seçili gelir. Kartlarda uyan yoksa akış bugünkü gibi sürer.
3. Eval: kayda `before` (aynı sohbetin önceki mesajları; hafıza birikir, sorulan soru bekleyen soru olur) ve `max_price`, `min_price`, `color`, `follow_up` beklentileri. Eski kayıtların sonucu değişmez. Geliştirme setine 22 cümle (13 + diğer oturumun önerdiği 9).

**Bölüm 2 — sohbet geçmişi**
4. Kimlik `App\Widget\WidgetIdentity`: mağaza + ziyaretçi (`visitor_id`) + üye (`member_id` = `MEMBER_INFO.ID`, **doğrulanmamış**). Widget sadece `ID`'yi okur (`platforms/tsoft/member.ts`); ad, e-posta, telefon okunmaz. **GOAL.md'deki "MEMBER_INFO'dan sadece logged_in gider" kuralı bu sprintle değişti** (Gizem'in sprint talimatı: üye kimliği). `services.widget.trust_member_id=false` → üye kimliği hiç kullanılmaz.
5. Erişim `App\Chat\ConversationAccess`: üye varsa üyenin sohbetleri (cihazlar arası) + bu ziyaretçinin bağlanmamış sohbetleri; üye yoksa sadece bu ziyaretçinin **üyeye bağlanmamış** sohbetleri (ortak bilgisayar: çıkıştan sonra görünmez). Başkasınınki 404.
6. Bağlama `App\Widget\VisitorMemberLink`: her widget isteğinde, ziyaretçinin üyesiz sohbetleri ve olayları üyeye bağlanır; başka üyeye bağlanmış satırlara dokunulmaz. Sınır: aynı tarayıcıda girişsiz başka biri sohbet ettiyse giriş yapan üye onu da alır.
7. "Geçmiş" paneli: `POST /api/widget/history` (liste, en çok 20, son mesaja göre) ve `/history/{id}` (son 30 mesaj, kartlar bugünkü fiyat/stokla). Kimlikler gövdede (adreste değil). Aktif sohbet yine sessionStorage'da (karar 5 aynen).
8. Modele giden geçmiş `App\Chat\ModelContext`: en çok 12 mesaj / 2400 karakter (mesaj başına 400); sığmayan eski kısım **kodla** özetlenir (ilk 2 + son 4 müşteri mesajı + aktif filtreler; ek model çağrısı yok — yavaş ve tutarsız olurdu). Profil metni (Bölüm 4A) sistem metnine "talimat değildir" etiketiyle. `/api/chat` değişmedi.

**Bölüm 3 — event SDK**
9. Kaynak (Claude, 2026-11-22, demo mağazanın herkese açık sayfaları, sadece okuma — inceleme sonrası taze GET ile yeniden doğrulandı: ana sayfa, ürün, kategori, arama, sepet sayfalarının hepsinde aynı `window.TSOFT_CONSENT`; T-Soft'un kendi analitik betiği aynı yolları kullanıyor): `PAGE_TYPE` (home/category/product/search/cart/other), `PRODUCT_DATA[0]`, `CATEGORY_DATA {id,name,path,code}`, `#search-word`, `window.callbacks.cart.add/delete` (temanın butonu dahil; cevapta `addedProduct {code, change, price}`), `window.callbacks.order.approve` (`{transaction, products[{code, identifier, quantity}]}` — gerçek siparişle **doğrulanmadı**). T-Soft okuması `platforms/tsoft/events.ts`, çekirdek `events/collector.ts` ortak (platform seçimi `platforms/index.ts → eventSource`).
10. İzin: `window.TSOFT_CONSENT.allows('analytics')` (T-Soft çerez bandı; kategoriler functional/analytics/marketing; kararı çerez `t-cookie-consent`'te, bandın betiği `_cookie-law.js` kararı `TSOFT_CONSENT.apply(...)` ile işler, `whenAllowed` dinleyicileri izin verilince çağrılır). İzin yoksa olay kuyruğa bile girmez; izin nesnesi yoksa (başka tema) toplanmaz; bandda sonradan izin verilirse o anda başlar. Not: mağaza bandı kapattıysa (`BANNER_ACTIVE` false) T-Soft bütün kategorileri izinli sayar — biz de öyle sayarız (platformun kuralı).
11. Toplanan: sayfa/ürün/kategori görüntüleme, arama, sepete ekleme/çıkarma (tema + widget'ın kendi işlemleri, çift sayım yok), sipariş tamamlandı. Toplanmayan: fare, tıklama, tuş, sayfa adresi, ad/e-posta/telefon/adres, sipariş no, tutar. Arama metni @ ya da 7+ rakam içeriyorsa atılır (tarayıcıda ve sunucuda).
12. Gönderim: 20 olayda ya da 5 sn'de toplu (`fetch`, text/plain JSON + ngrok başlığı, çerezsiz); sayfa kapanırken **`fetch(…, {keepalive: true})` + ngrok başlığı** (inceleme sonrası; ngrok ücretsiz tünelinde başlıksız istek uyarı sayfasına takılıyordu), `sendBeacon` sadece yedek (fetch yok, gövde 60 KB'ı aşıyor ya da istek reddedildi; text/plain → `DecodeBeaconBody` çözer). Sipariş onayı tekrar sayılmasın diye sessionStorage'a sipariş numarasının **özeti** (FNV-1a 64) yazılır, kendisi değil. Uç `POST /api/widget/events`: `store_key` + Origin + ayrı hız sınırı (ziyaretçi 30/dk, IP 120/dk), en çok 50 olay, beklenmeyen alan 422, cevap 204.
13. Kayıt `widget_events` (yeni tablo; eski `events` React sitesinin): saat farkı paketin `sent_at`'iyle düzeltilir (24 saat dışı → şimdi); **30 dk hareketsizlikte yeni ziyaret** (`session_key`); ürün/kategori sadece bu mağazanın kayıtlarına çözülür.

**Bölüm 4 — profil, context metni, öneri**
14. `visitor_profiles` (anahtar `member:{id}` ya da `visitor:{uuid}`), olay paketi geldikçe ve saatlik yenilenir; üye girişinde ziyaretçi profili üyeninkine katılır. Özet (`App\Profile\ProfileBuilder`, son 30 gün, en çok 1000 olay): `this_visit` (son olay 30 dk içindeyse o ziyaret), `previous`, `overall`, `abandoned` (sepete eklenip sonra sipariş/çıkarma olmayan, 14 gün), `purchased`. Ağırlık: bakma 1, sepete ekleme 3, sipariş 5.
15. Context metni (`ProfileContextText`, en çok 450 karakter ≈ 150 token, okuma anında üretilir): bu ziyarette bakılan ürünler ("az önce" = 10 dk), açılan kategoriler, aramalar, sepete eklenenler; önceki ziyaretlerde kategoriler, markalar, fiyat aralığı; sepete ekleyip almadıkları (ürün kodu + ad). Alan seçimi: botun sohbet akışında işine yarayan (tür, marka, bütçe, "az önce baktığın") ve kişisel olmayan bilgiler; sıklıkla değişen ayrıntılar (tıklama, süre) yok.
16. Öneri `App\Profile\Recommendations::forIdentity($identity, 3)` + `POST /api/widget/recommendations` → `{source: profile|popular, products: [kart], reasons: {id: metin}, platform}`. Sıra: bu tarayıcıda sepette bırakılan (1) → ilgi kategorilerinden, fiyat aralığında (±%20), sevdiği markalar önde, bakılmamış → bu tarayıcıda son bakılanlar → popüler (mağazanın 30 günlük olayları) → en yeni. **Gizlilik:** ürün düzeyindeki öneriler sadece aynı tarayıcının olaylarından; üyenin başka cihazdaki olaylarında geçen ürünler bu kimliğin hiçbir önerisinde yer almaz (sadece kategori/marka/fiyat tercihi taşınır).
17. Bütçe: profil fiyat aralığı **öneri** olarak eklenir ("Genelde 900-1300 TL arası ürünlere bakıyorsun; istersen … yazarak süzebilirim"), sessizce süzgeç yapılmaz (STATE → "sessizce eski context" riski). Sadece ürün gösterilen ve bütçe söylenmeyen widget turunda. **Ek (Gizem, 2026-11-23):** en az 3 farklı ürün ve alt < üst sınır; yoksa ipucu yok ("Sohbetten sipariş akışı" → "Demo kontrolü düzeltmeleri" 6).

**Bölüm 5 — zamanlayıcı** (`routes/console.php`)
18. `catalog:sync-all` saatlik (stok sık, fiyat yavaş değişiyor — hoca), `profiles:refresh` saatlik (:30; biten ziyaretleri kapatır, kaçanları kurar, 30 günden eski profili siler), `widget:prune` her gece 03:30 (olay 90 gün, widget sohbeti son mesajdan 180 gün; site sohbetlerine dokunmaz; `--dry-run`). Hepsi `withoutOverlapping`. Çalıştırma: Sail'de `sail artisan schedule:work`; sunucuda her dakika `schedule:run` çağıran tek cron satırı.

**Açık sorular:**
- (hoca) **Üye kimliği doğrulanmamış — güvenlik açığı.** `MEMBER_INFO.ID` tarayıcıdan gelir. **Karar (Gizem, 2026-11-22):** imza gelene kadar kullanılmıyor (`trust_member_id` varsayılan false, yukarıda). Hocaya soru: T-Soft sunucunun doğrulayabileceği bir imza/hash verebilir mi (STATE → Mentora sorulacaklar 12)? Gelirse cihazlar arası geçmiş ve üye profili açılır.
- (hoca) Olay toplama hangi çerez kategorisine bağlı olmalı: `analytics` (bugün) mı, kişiselleştirme sayıldığı için `marketing` mi, ikisi birden mi?
- (hoca/Gizem) Saklama süreleri: olay 90 gün, widget sohbeti 180 gün — KVKK açısından uygun mu?
- ~~(Gizem) Sayfa kapanırken giden son paket (`sendBeacon`) ngrok'un uyarı sayfasına takılabilir~~ → keepalive fetch + ngrok başlığına geçildi (madde 12); beacon sadece yedek. Kalan risk: keepalive + CORS ön isteğini desteklemeyen eski tarayıcıda yedek beacon ngrok'a takılabilir (ön istek 10 dk önbellekte olduğu için çoğu zaman ön istek gerekmez).
- (Gizem) Sipariş tamamlandı kancası gerçek siparişle doğrulanmadı.

## Adım 7 → Widget'ta sesli konuşma (Gizem, 2026-11-23) — UYGULANDI (Salı demosu; elle kontrol Gizem'de)

Kod `frontend/src/widget/voice/`; WidgetChat'te sadece bağlantı (kanca + başlık / çubuk / mikrofon / notlar). Sipariş akışı dosyalarına dokunulmadı, backend değişmedi.

1. **İki ortak arayüz** (`voice/types.ts`): `SpeechToText` (`listen(options, {onPartial, onResult, onError})` → `stop/abort`, `privacyNote`) ve `TextToSpeech` (`speak(text, onEnd)`, `cancel`). Sohbet döngüsü, bas-konuş ve arayüz hangi uygulamanın çalıştığını bilmez. Bugünkü tek uygulama tarayıcı (`voice/browser.ts`, Web Speech: `SpeechRecognition` tr-TR + `speechSynthesis`). Uygulama tablosu `voice/engines.ts` (`ENGINES` + ayar `VOICE_ENGINE`, bugün sabit `'browser'`; mağaza ayarı gelince oradan). Yeni uygulama (OpenAI, yerel Whisper/Piper) = `voice/<ad>.ts` + tabloya bir satır. Sunucuda çalışan bir uygulamada ses backend'e/servise gider — gizlilik notunu o uygulama kendi `privacyNote`'unda verir.
2. **Sohbet modu** (`voice/conversation.ts`, React'ten bağımsız): dinle → kullanıcı 1,3 sn susunca metin `handleSend(text)` ile **normal mesaj** olarak gider (aynı maskeleme, aynı akışlar: sepete ekle, siparişi tamamla) → cevabın özeti okunur → okuma bitince yine dinler. Durumlar: off / listening / thinking / speaking / paused.
3. **Söz kesme** (2026-11-23 gece yeniden yazıldı — "Yazılı / sesli komutla ürün işlemleri" → 11; aşağısı eski hâli): okurken mikrofon da açık; duyulan, okunan metnin yankısı değilse (`isEcho`: kelimelerin ≥%75'i okunan metinde) okuma kesilir, aynı dinleme sürer; yankı kısmı gönderilecek metnin başından atılır. Söz kesip sadece "dur / sus / yeter / kes" denirse mesaj gitmez. "bitir / (sesli) konuşmayı bitir" modu kapatır (gönderilmez).
4. **Sesli özet** (`voice/spokenReply.ts`): ürün kartı → "N ürün buldum. İlki ad, fiyat. …" (ilk 3, fazlası "Diğerleri ekranda."); sepet sorusu → listeyle aynı `getContents()` + `cartSummaryText` (bir `cart/load` GET'i daha); sepete ekleme / hata / diğerleri → cevabın ilk 3 cümlesi, uzunsa "Devamı ekranda." Fiyat "899 lira 90 kuruş", binlik ayraçsız (`speakPrice` / `speakPrices`); bağlantı, markdown, emoji atılır.
5. **Form:** `flows.inputLock` (giriş / üyelik / adres formu) açılınca mod duraklar, mikrofon bırakılır, "Formu doldurduktan sonra sesli devam edebilirsin." okunur (2026-11-23 gece: "Güvenliğin için bu bilgileri elle yaz."); form kapanınca "Devam" ile sürer. Duraklamada zaman aşımı işlemez (mikrofon zaten kapalı).
6. **Kendiliğinden kapanma:** 150 sn kullanıcıdan ses gelmezse, sekme gizlenince, panel kapanınca; mikrofon izni / mikrofon / ağ hatasında not ile; dinleme art arda 3 kez hemen boş biterse (sonsuz döngü koruması).
7. **Bas-konuş** (`voice/dictation.ts`): mesaj kutusunun yanında; duyulan kutudaki yazının sonuna eklenir, 2 sn sessizlikte ya da tekrar basınca biter, **gönderilmez** (Gönder kullanıcıda). Sohbet modu açıkken gizli.
8. **Destek / gizlilik:** ses tanıma yoksa iki buton da yok; sesli okuma yoksa sadece bas-konuş. Mikrofon sadece kullanıcı başlatınca açılır. İlk kullanımda bir kez (localStorage `tsoftchat:voice-note`) "Sesin yazıya çevrilmesi için tarayıcının ses tanıma servisi kullanılır." Widget ses kaydına dokunmaz; backend'e sadece yazıya çevrilmiş metin gider. Chrome'da çeviri Google'ın sunucusunda yapılır (notun dediği "tarayıcının servisi").
9. **Arayüz:** başlıkta beyaz mikrofon simgesi (ad / ipucu "Sesli konuş"; yazılı etiket 380 px'lik başlıkta "Alışveriş Asistanı"nı "Alışv…" diye kesiyordu); başlığın altında durum çubuğu (Dinliyorum… + duyulan / Düşünüyorum… / Konuşuyorum… / duraklama notu, Devam, Bitir); notlar mesaj kutusunun üstünde.

**Bilinen sınırlar:** Firefox'ta ses tanıma yok (butonlar görünmez); Safari'de Siri/dikte açık olmalı; Brave / bazı Chromium'larda tanıma "network" hatası verir; Türkçe ses cihaza bağlı (macOS Yelda; Windows'ta dil paketi yoksa aksanlı okur); hoparlörle kullanımda yankı süzgeci kelime benzerliğine dayanır (kulaklık en sağlamı); giriş / üyelik başarılı olunca sayfa yenilenir, mod yeniden başlatılmalı (tarayıcı otomatik mikrofon / ses açmaya izin vermez); mağazanın `Permissions-Policy: microphone=()` başlığı varsa izin reddi notu çıkar.

## Adım 7 → Yazılı / sesli komutla ürün işlemleri, favoriler, sesli yanıt, yankı, olay doğrulaması (Gizem, 2026-11-23 gece) — UYGULANDI (elle kontrol Gizem'de)

Kaynak: Gizem'in demo konuşması ("pantolon arıyorum → erkek → en pahalısı olsun → pembe rengi yok mu → siyah renk small beden ekle → sepete ekle → medium bedenini sepete ekle") ve mentor istekleri (sesli yanıt, olay doğrulaması). Kod: backend `app/Chat/ProductTalk.php`, `app/Chat/ProductOptions.php`, `app/Console/Commands/WidgetEventsReport.php`; widget `commands.ts`, `localCommands.ts`, `favorites/`, `platforms/<platform>/favorites.ts`, `FavoritesView.tsx`, `flows/CheckoutCard.tsx` (komutlar), `voice/`.

1. **Odak ürün** (model çağrılmaz): mesajdaki ürün adı > sıra sözü ("ilki", "ikincisini", "sonuncusu", "en ucuzu / en pahalısı" — son çok kartlı listeye göre) > müşterinin kartta seçim yaptığı kart (widget bağlamı `context.focus = {product_id, options}`; sadece bu sohbette gösterilmiş ürünse; yeni kartlar gelince silinir) > ürün sayfası (katalogda yoksa sohbetteki odağa düşülür) > son tek ürünlü cevap > son gösterilen kartlar. Birden çok aday: "Hangisini ekleyeyim? 1) … 2) …" (butonlu); cevap (buton adı, sıra sözü, tek başına sayı, ürün adı) bir sonraki turda `context.pending_choice` ile tamamlanır; ilgisiz mesajda bekleyen soru bırakılır. Açık not: mevcut test gereği ürün sayfası son tek ürünlü sohbet cevabından önce gelir (`test_product_page_wins_over_shown_product`); demo sohbetinde fark etmez, ürün sayfasında sohbet edilirse Gizem karar verebilir.
2. **Seçenek / stok sorusu** ("pembe rengi yok mu", "M bedeni var mı", "XL kaldı mı", "başka rengi var mı"): odaktaki ürünün varyantlarından — "Bu üründe pembe yok; mevcut renkler: Siyah, Gri, Lacivert.", "Evet, M stokta. Stoktaki renkler: …", "Siyah / S şu an stokta yok; Siyah için stoktaki bedenler: M, L, XL." Birden çok kartta: o seçeneği stokta olan kartlar; "bunlardan…" gibi göndermeler eski takip sınıfında (ShownResultsFollowUp). Eval'e `variant_question` beklentisi.
3. **Metinden sepete ekleme:** "ekle" emri tek başına da açık istektir ("sepete" gerekmez; edilgen / geçmiş — "en son eklenen", "ekledim" — ve "favorilere ekle" değil; "sepete at / koy" artık sepeti göster sanılmıyor). Seçenekler `ProductOptions`'tan: beden söyleyişleri (small/s → S, medium/m/orta → M, large/l → L, xl/extra large → XL, xs/xxl), ekli renkler ("siyahı", "grisi"), adet ("2 tane"); kartın kendi değerleri (seçenek adları koda yazılmaz). Hepsi belli + stokta → doğrudan ekleme (`cart_add`), widget "Sepete eklendi: Ürün (Siyah, M) ×1" + taze `cart/load` özeti yazar (sesli modda okur). Eksik seçenek → bilinenler kartta seçili + "Hangi beden: M, L, XL?" (butonlu; tek değer kalırsa kendiliğinden seçilir). Stokta olmayan → söylenir + stoktakiler önerilir. Kartta olmayan değer ("pembe M ekle") → "Bu üründe pembe yok; mevcut renkler: …". **Genellenebilirlik notu:** beden söyleyişleri ve genel renk sözlüğü (kartta olmayan rengi tanımak için) giyim / genel perakende varsayımıdır; sadece kartın seçenek değerleri bu türdense devreye girer (CLAUDE.md gereği bildirildi). Eski kural (yazıdan ekleme isteğinde "Sepete ekle'ye bastığında eklenir" / buton şartı) bu kararla değişti (06 → karar 6'nın notu).
4. **Seçenekli sorular butonlu** (Dilim 5'in widget kısmı): backend cevabındaki `question.options` (cinsiyet / tür soruları, "Hangi beden", "Hangisini ekleyeyim") en son mesajın altında buton; butona basmak seçeneğin adını mesaj olarak gönderir — yazmak ve söylemek aynen çalışır.
5. **Widget butonlarının yazılı / sesli karşılıkları** (`commands.ts`; widget'ın kendi işi — backend'e ve modele gitmez): sipariş kartında "devam", "geri", "vazgeç" (→ "emin misin?" → "evet / hayır"), adres ("birinci adres", "ev adresi", ilçe adı), "evet / hayır" (telefon), kargo ("aras kargo"), ödeme ("havale", "kapıda nakit" — yöntem + alt seçenek birlikte), "siparişi tamamla"; "Siparişe devam edelim mi?" → "devam / vazgeç"; "giriş yap", "üye ol", "üye olmadan devam et"; "geçmişi göster"; favoriler; sepet satırı ("pantolonu sepetten çıkar", "adedini 3 yap", "bir tane daha", "adedini azalt" — tek satırda ad gerekmez, çok satırda "Hangisini? 1) …"); "geri al" (son ekleme); "sepete git". Ürün arama, sepete ekleme, "sepeti göster" ve kart yokken "siparişi tamamla" backend'de kalır. Seçim eşleştirmesi: sıra sözü ya da kelimeler; sözün anlamlı kelimelerinin yarısından fazlası seçeneğe uymalı ("aras kargo ne zaman gelir" seçim değil, soru) ve tek seçenek kazanmalı. **İleri sarma** (sesli akış "siparişi tamamla → birinci adres → kapıda nakit"): özette adres sözü adres adımına geçip seçer. ~~Telefon / kargo adımında ödeme sözü gelirse adresteki numara kullanılır, mağazanın varsayılan (ya da tek) kargosu seçilir~~ — **2026-11-24'te değişti (Gizem, madde 19): telefon ve kargo sorulmadan GEÇMEZ**; ayrıntı aşağıda "Demo mağaza kontrolünden kalanlar" → 19. Sesli modda her komuttan sonra kartın yeni adımı kısa okunur (adres başlığı ve ilçe / il; ad soyad, açık adres ve telefon numarası okunmaz).
6. **Sesli mod duraklaması sadece kişisel veri formlarında** (giriş şifresi, üyelik, adres formu — T.C. no ve kart zaten sitede): "Güvenliğin için bu bilgileri elle yaz." **Gerekçe:** Web Speech (Chrome) sesi tanıma için Google'ın sunucusuna gönderir; şifre, T.C. no, adres, telefon gibi bilgiler sesle söylenirse bizim kontrolümüz dışında bir servise gider ve yüksek sesle söylendiği için yanındakiler duyar. Diğer adımlar (adres seçimi, kargo, ödeme, Geri, Vazgeç) sesle yürür.
7. **Favoriler** (`FavoritesAdapter`, sepet adaptörü gibi; `platforms/tsoft`, `platforms/dev`): sadece üye (misafire giriş kartı). Kartta kalp; "bunu / ikincisini favorilere ekle", "favorilerden çıkar", "favorilerimi göster" (liste kartı, × ile çıkarma, "Favorilerim" bağlantısı). T-Soft (temanın `common.js → components.favourite` ve `endpoint.js`, GET ile okundu): widget önce temanın kendi bileşenini kullanır (`components.favourite.add / remove` — tema kendi localStorage kopyasını, sunucuyu ve sayfadaki kalpleri günceller); yoksa uçlara doğrudan: ekle `POST /srv/service/profile/add-to-fav-list` (`ids[] = "{ürün}-0"`, `fetch=true`, `cat_id=1`), çıkar `POST …/delete-shopping-products-by-product-id` (`products[]`), liste `GET …/get-shopping-list` → `CATEGORIES[0].PRODUCTS[]`. Listede ad / fiyat / bağlantı alanları temanın JS'inde okunmadığı için tahmin (TITLE / NAME…, PRICE_SELL…, URL…); bulunamazsa sohbette gösterilmiş kartın adı, o da yoksa ürün kimliği. Favori listesi mağazada; bizim backend'e gitmez. Doğrulama: Gizem'in K kontrolü (rapor).
8. **Sesli yanıt** (mentor): sesle sorulan mesaja sesli cevap — sohbet modu ve mesaj kutusunun yanındaki mikrofonla (bas-konuş) yazılıp gönderilen mesajlar; elle yazılanlar okunmaz (kutuya elle yazı girilince bas-konuş işareti düşer). Başlıkta hoparlör düğmesi (açık / kapalı, varsayılan açık, tercih localStorage `tsoftchat:voice-reply`): kapalıyken cevaplar sadece yazı, sohbet modu dinlemeye devam eder; okurken basılırsa okuma hemen durur. Sepete eklemede okunan: eklemenin sonucu + güncel sepet; sipariş kartı açılınca kartın ilk adımı. Başlıktaki boşluklar daraltıldı ("Alışveriş Asistanı" kesilmesin).
9. **Olay doğrulaması** (mentor): `php artisan widget:events-report --son=5 [--magaza=ID] [--gun=30]` — SALT OKUNUR (profil bellekte kurulur; öneri mevcut profilden okunur). Son N ziyaretçi: kısaltılmış visitor_id, üye / misafir, ziyaret (oturum) sayısı, olay türleri, ürün / kategori olaylarının katalogda bulunma oranı (bulunmayanlar listelenir), profil özeti (modele giden kısa metin), bu profile göre öneriler. Üye / misafir için olaylara `member_claimed` (migration `2026_11_23_000001`) eklendi: olay paketini gönderen tarayıcı "giriş yapmış üye" dedi mi — sadece evet / hayır, doğrulanmamış; üye kimliği (`trust_member_id` kapalıyken) yine yazılmaz.
10. **Yankı hatası (söz kesme)** — hoparlörden okunan cevap mikrofona girip botun kendi sözünü kesiyordu. Söze girebilme korunur:
    - (a) **Yankı engellemeli mikrofon:** Chrome 135+ masaüstü `SpeechRecognition.start(MediaStreamTrack)` kabul ediyor (blink-dev "Intent to Ship: Add MediaStreamTrack support to the Web Speech API"; caniuse `mdn-api_speechrecognition_start_audiotrack`; Android'de yok). Widget mikrofonu `getUserMedia({audio: {echoCancellation, noiseSuppression, autoGainControl}})` ile açıp izi tanımaya verir; desteklenmiyorsa / izin yoksa tanıma eskisi gibi kendi mikrofonunu açar. İz 15 sn boşta kalınca ya da mod kapanınca bırakılır. Sürüm denetimi tarayıcı kimliğinden (Chrome/135+, Android değil). **Dürüst sınır:** Chrome'un yankı engellemesi Chrome'un kendi çaldığı sesi referans alır; macOS'ta `speechSynthesis` sesi işletim sistemi üzerinden çaldığı için yakalanıp yakalanmadığı belirsiz — elle denenecek (Gizem).
    - (b) **Okunan metne karşı süzgeç** (`voice/text.ts → bargeIn`, saf, birim testli): o an okunan cümle (TTS cümle cümle okur; `onstart` ile sırası) ve iki yanındaki cümleye karşı: okunan cümlelerde olmayan **en az 2 yeni kelime** → gerçek söz kesme (okuma hemen durur, söylenen yankı kısmı atılarak mesaj olur); **durdurma kelimesi** (dur, yeter, sus, bekle, tamam, kes — okunan cümlede yoksa) → sadece dur ve dinle; aksi hâlde yankı / gürültü → okuma sürer. Kök benzerliği (3+ harf ön ek) yankı sayılır: kullanıcının sözü botun o an okuduğu cümleyle çok örtüşürse kesmeyebilir — "dur" her zaman çalışır.
    - (c) **Ara sonuçla kesilmez:** bot konuşurken söz kesme sadece kesinleşen söz parçasıyla (`onSegment`, Chrome `isFinal`) ya da dinleme sonuyla denetlenir; tek kelimelik gürültü kesmez.
    - (d) **Esc** okumayı durdurur (masaüstü); durum çubuğunda "Sustur" (mobilde dokunma) ve hoparlör düğmesi de durdurur.
    - **Tam çözüm gerçek zamanlı ses** (sunucu tarafında yankı engelleme / tam çift yönlü konuşma): mentor kararı; bugünkü çözüm tarayıcının imkânlarıyla sınırlı.

## Adım 7 → Demo mağaza kontrolünden kalanlar (Gizem, 2026-11-24; maddeler 12-19) — UYGULANDI (elle kontrol Gizem'de)

Gizem "soru sorma; belirsiz yerde en makul seçeneği seç ve gerekçesiyle yaz" dedi; aşağıdaki seçimler bu yüzden Claude'un, gerekçeleriyle. Sistemin yolu: docs/MIMARI.md → 11.

12. **"Sepetimi göster"** — "Sepete eklendi ✓" satırında buton → sohbete "Sepetin:" + sepet listesi (mağazadan taze; `CartListView` her açılışta okur). "Sepete git" kalır. Yazılı / sesli "sepetimi göster / getir": **backend'de kaldı** (her "sepet" geçen cümle zaten `get_cart` — aynı liste). Gerekçe: önceki oturumun kararı ("sepeti göster backend'in işi") ve onu kilitleyen testler; sonuç aynı, ek komut gerekmiyor.
13. **Telefon adımında "Hayır, başka numara"** → kartta numara alanı (TR cep: `^(?:90|0)?5\d{9}$`, "05XX XXX XX XX"); form açıkken sohbet kutusu kapalı ve sesli mod durur (diğer kişisel veri formları gibi). T-Soft'ta **siparişe özel telefon alanı yok** (`_order.js`: checkout gövdesinde telefon yok; numara adresten) → numara **seçilen adrese kaydedilir**: `GET address/get/{ID}` değerleri + yeni numara → `POST address/save/{ID}` (Düzenle ile aynı uç ve gövde), sipariş adrese bağlıysa `set-address` yeniden (mağaza güncel numarayı alsın). Sonra "Adresindeki telefon güncellendi." notu ve kargo. Formdaki "Geri" telefon sorusuna döner. Platformdan bağımsız: kart adaptörün `address()` + `saveAddress()`'ini kullanır (yeni arayüz yöntemi yok); adaptör adres düzenleyemiyorsa eski davranış (numara ödeme sayfasında değişir). Numara sadece formda ve o istekte; mesaja, oturuma, backend'e gitmez. **Yan etki:** adres kaydı kalıcı değişir (müşterinin adres defterinde) — "Numara „Ev” adresine kaydedilir" ipucu formda yazar.
14. **Boş "Sepetin:" balonu** — liste artık canlı değilken (yeni sepet cevabı geldi ya da sipariş kartı açıldı) balonda kısa özet: "Sepetin: 4 ürün · 2.448,70 TL" (`cartSnapshot` — kalem, adet, tutar; kişisel veri değil, mesajla oturumda). **/order'da sepet:** ödeme sayfası açılınca T-Soft `cart/load` `EOC0001` (kilitli sepet) dönüyordu → liste boştu. Artık kilitliyken satırlar ödeme sayfasının kendi özetinden (`order-v5/get-summary` → `PRODUCTS`, `TYPE == 'product'`; `AMOUNTS.TOTAL`), **salt okunur** ("Ödeme adımındasın; sepeti değiştirmek için sitenin sepet sayfasına dönebilirsin."), [Siparişi tamamla] yok; satır değiştirme denenirse istek atılmaz. `PRODUCTS` satır alan adları JS'te okunmuyor (şablonda) → sepet satırının adları önce, bilinen diğerleri sonra (**K kontrolü**). **Kart açılıp kapanma** ("Siparişini birlikte hazırlayalım" → "Bu adım kapandı" → "Tamam, bıraktım"): ödeme sayfasında sipariş kartı hiç açılmaz — "Zaten ödeme sayfasındasın; siparişi buradan tamamlayabilirsin." (backend'in `start_checkout`'u, sepet listesindeki buton ve yenileme sonrası devam dahil).
15. **Selamlaşma** — "merhaba / selam / iyi akşamlar / günaydın / iyi günler" (sadece selam sözleri, en çok 5 kelime; "merhaba pantolon arıyorum" backend'e gider) widget'ta cevaplanır, backend'e / modele gitmez: "{Selam} {Ad}! Bugün ne bakıyorsun?" (ad sadece üyede, sadece ekranda). Açık sipariş akışı varsa ardından "Siparişe devam edelim mi?" kartı. Açılış aynı tonda: "Merhaba! Bugün ne bakıyorsun?" / "Merhaba {Ad}! Bugün ne bakıyorsun? İlgini çekebilecek birkaç ürün:" (eski "Merhaba, hoş geldiniz!" / "Hoş geldin! İlginizi çeken ürünler var mı?" — "siz / sen" karışıktı). Gerekçe (widget'ta): cevap kümesi belli, model gerekmez (mimari prensip); backend'e bir dal eklemek eval'e risk.
16. **Sohbet içi son onay — BAYRAK ARKASINDA, VARSAYILAN KAPALI** (`WIDGET_IN_CHAT_ORDER=false` → `services.widget.in_chat_order`; sohbet ve karşılama cevaplarında `features.in_chat_order`; widget oturumda saklar). **Canlıda açmak için mentor / hukuk onayı gerekir.** Kapsam: **Havale / EFT, kapıda nakit, kapıda kredi kartı (kapıda POS)**. **Online kart / iyzico / Stripe / bilinmeyen yöntemler HER ZAMAN mağazanın ödeme sayfasında** (kart bilgisi PCI-DSS kapsamı, 3D Secure yönlendirmesi; widget kart bilgisi görmez). Son adım: ürünler, adres başlığı, kargo, ödeme + alt seçenek, mağazanın tutarları + **Ön Bilgilendirme Formu ve Mesafeli Satış Sözleşmesi'nin tam metni** (temanın açılır pencerelerinin uçları, salt okunur GET: `order-v5/get-preliminary-information-form`, `get-distance-agreement`; mağazada açıksa `get-clarification-text`) kaydırılabilir kutularda, **işaretsiz** onay kutusu, [Siparişi onayla (ödeme yükümlülüğü doğar)] (kutu işaretlenmeden kapalı) ve [Ödeme sayfasında tamamla]. Metinlerden biri okunamazsa sohbette onay yok (ödeme sayfası). Gönderim temanın kendi sırası (`_order.js`, GET ile okundu): `next-order/payment` → `next-order/approve` → `POST order-v5/checkout` {paymentId, paymentSubId, serviceDate '', serviceId '', ts, csrf} → `step/approve` → `orderData.transaction` = sipariş no. `paymentSubId`: alt seçenek (seçilmediyse mağazanın varsayılanı); havalede banka hesabı (`BANK_LIST` `SELECTED == '1'` ya da tek hesap; seçilemiyorsa ödeme sayfası). `csrf`: ödeme sayfasındaki `#checkoutCSRFToken`; widget başka sayfadaysa ödeme sayfasının HTML'i GET ile okunur (değer hiçbir yere yazılmaz). Çift tıklama kilidi (istek bir kez). Başarı: kart kalıcı kapanır, tek mesaj "Siparişin alındı, teşekkürler! Sipariş numaran: X…" + "Siparişlerim" (`PAGE_LINK.CUSTOMER_ORDER_LIST`). Sipariş numarası mesajda (oturumdaki diğer mesajlar gibi sessionStorage; backend'e, modele, olaylara gitmez) — gerekçe: müşteri sayfa değişince de numarasını görsün; numara kişisel veri listesinde değil. Hata (checkout `status != 1`: SMS onayı, gizli form, onay türü, stok; next-order hatası; csrf yok): mağazanın mesajıyla ödeme sayfasına yönlendirme. **Sesli / yazılı komut son onayı VEREMEZ** ("siparişi onayla / tamamla / evet / devam" → "Son onayı sesle ya da yazıyla veremezsin: … elle bas"); "ödeme sayfasına geç" ödeme sayfasını açar. Testler mağazaya ASLA gitmez: geliştirme adaptöründe uçtan uca (sahte sipariş, sepet boşalır), T-Soft'ta sahte fetch. **Bilinen sınırlar:** teslimat tarihi seçimli kargolarda (`cargoCompaniesServices`) `serviceDate / serviceId` boş gider → mağaza reddederse ödeme sayfası; teslimat noktası (mağazadan teslim) adres türü desteklenmiyor; kampanya / puan kullanımı ödeme sayfasında.
17. **Ödeme alt seçeneği her yüklemede** — saklanan seçim `/order`'ın HER yüklenişinde ve tema ödeme listesini her yeniden kurduğunda (`callbacks.order.payment` — kargo değişince de) işaretlenir; kayıt silinmez (2 saatte düşer). Müşteri sayfada alt seçeneği ya da yöntemi değiştirirse (`change` / `click` sonrası temanın `paymentId` + `SELECT_OPTION`'ı okunur) saklanan güncellenir; alt seçeneksiz yönteme geçerse silinir. Listede o yöntem yoksa (başka kargoda kapıda ödeme yok) dokunulmaz, kayıt kalır.
18. **"adreslerim"** (yazılı / sesli; "adreslerimi göster", "kayıtlı adreslerim"…) — misafire giriş kartı ("Adreslerini görmek için giriş yapmalısın."); üyeye adres listesi kartı (başlık, ilçe / il, ad soyad, açık adresin başı — butonda değil, düz kutuda; Düzenle → mevcut düzenleme formu; Yeni adres ekle; Adreslerim bağlantısı; Kapat). Açık sipariş kartı varsa kart adres adımına döner. Sesli modda adres başlıkları ve ilçe / il okunur (ad soyad, açık adres okunmaz). Form açıkken sohbet kutusu kapalı.
19. **Hızlı akışta telefon ve kargo atlanmaz** (eski "telefon / kargo sorulmadan geçer" kuralının yerine): cümle adım adım işlenir; her adım kendine ait sözü alır, kalanı sonraki adıma geçer. Telefon: cümlede "evet / aynı numara / bu numara" yoksa sorulur — "Siparişte sonu 55 olan numaran kullanılsın mı?" (evet / başka numara → 13'teki alan); telefon adımında ödeme / kargo sözü gelirse saklanır, "Önce telefon: …" denir. Kargo: **tek seçenekse sorulmadan seçilir ve söylenir** ("Kargo: Aras Kargo (Ücretsiz)." — kartta not, sesli modda okunur; ödeme adımındaki "Geri" bu adımı atlar), birden fazlaysa sorulur (cümlede "aras kargo" geçtiyse o seçilir). Sonraki adımlarda sıra sözü kullanılmaz ("birinci" adrese aitti), çoğunluk şartı aranmaz, eşitlikte seçilmez; soru cümlesi ("… ne zaman gelir", "… var mı") seçim sayılmaz. Ödemede "kredi kartı" gibi eşitlikte yöntemin kendi adı belirler (kapıda ödemenin "Kredi kartı (kapıda)" seçeneği değil). Örnek: "birinci adres, evet, aras kargo, kapıda kredi kartı" → tek cümlede son adıma.

## Repo ayırma — aşama 1 (Gizem, 2026-11-24) — UYGULANDI (dal `repo-ayirma`; commit Gizem'de)

Proje iki repoya bölünüyor: (1) alışveriş asistanı (widget + asistan backend'i: sohbet API'si, olaylar, profiller, katalog senkronu, T-Soft entegrasyonu, eval, zamanlanmış işler), (2) kendi e-ticaret sitemiz (sitenin frontend'i + backend'i). `repo-ayirma` dalı asistan reposunun main'i olacak; site eski repoda (origin/main) olduğu gibi kalıp çalışmaya devam ediyor. **Aşama 1: site kodu yalnızca bu daldan çıkarıldı.** Gizem "soru sorma; şüpheliyse bu dalda kalsın, ortak / belirsiz diye işaretle, gerekçesini yaz" dedi — aşağıdaki seçimler bu yüzden Claude'un. Yeni klasör yapısı: README.md → "Klasör yapısı".

**Çıkarılan (site):**
- Frontend: `index.html`, `public/`, `src/App.tsx`, `src/App.css`, `src/main.tsx`, `src/index.css`, `src/api/`, `src/assets/`, `src/components/` (sitenin `ChatWidget.tsx`'i dahil — `/api/chat`'i sitenin token'ıyla kullanan eski sohbet kutusu), `src/context/`, `src/pages/`, `src/types/`. Widget bunların hiçbirini kullanmıyordu (tsc ve lint temiz). `package.json`: `build` artık widget build'i (site build'i `index.html` olmadan çalışmaz; `build:widget` aynen duruyor), `preview` kaldırıldı. Paket kaldırılmadı (artık kullanılmayanlar: `axios`, `react-router-dom`).
- Backend: controller'lar Address, Auth, Cart, Event (sitenin `/api/events`'i; widget'ınki `WidgetEventController`), Favorite, Order, Profile; `EnsureUserIsAdmin` + `admin` takma adı; 15 form isteği (FeatureFilter, Login, Register, Store/Update Address, Cart, Category, Event, Favorite, Order, Product, Profile, Password); 7 resource (Address, CartItem, Cart, Event, OrderItem, Order, User); modeller Address, Favorite, Order, OrderItem; migration'lar orders, order_items, add_delivery_address_to_orders, addresses, favorites; seeder'lar CategorySeeder, ProductSeeder, ResetCatalogSeeder (sitenin yerel kataloğu). `DatabaseSeeder` boş kabuk olarak kaldı (Laravel onu arar). Rotalar: `/api/user`, `/register`, `/login`, `/logout`, `/me`, sepet, sipariş, profil, adres, favori, `/api/events`, ürün / kategori detayı, filtreler, admin yazma uçları → **51 → 16 rota**. (SONRA.md → 05 i — admin yazma uçlarının `store_id` açığı — bununla kapandı.)
- Kökten izleme dışına: `tsoftproje_guncel.zip` ve `.DS_Store` (`git rm --cached`; yerel dosyalar duruyor; `.gitignore`'a eklendi). `Claude outputs/` zaten `.gitignore`'daydı, hiç commit'lenmemiş.

**Kalan — ortak / belirsiz** (**Güncelleme 2026-12-15: hepsi aşama 2'de kaldırıldı** — `GET /` + `welcome.blade.php` ve `ProductFactory` hariç; bkz. "Repo ayırma — aşama 2"). Gerekçe: `tests/`'e yazılmaz (CLAUDE.md), testlerin kullandığı uçlar ve tablolar çalışır kalmalı. Testler taşınınca (Gizem kararı: `/api/chat` testleri widget ucuna, bekçiler kaldırılır ya da değişir) bunlar da çıkar:
- `POST /api/chat`, `GET /api/chat/conversations[/{id}]` (auth:sanctum) + `ChatController::__invoke` / `conversations` / `show` + `ChatRequest`: 10 test dosyası karar akışını buradan, giriş yapmış kullanıcıyla ölçüyor (ChatControllerTest, ChatHistoryProductsTest, ChatFieldsFlowTest, CategoryPathInToolDefinitionsTest, ProductCardStockTest, StoreCatalogIsolationTest, WidgetCardMediaTest, WidgetCartCardTest, WidgetChatTest — bekçi `test_api_chat_still_executes_add_to_cart_on_server_without_actions` —, WidgetCheckoutTriggerTest).
- Bu yolun bağımlılıkları: `User` modeli (+ `UserFactory`; users, personal_access_tokens, add_phone_and_address_to_users, add_role_to_users migration'ları), Sanctum (`config/sanctum.php`, `config/auth.php`); sunucu sepeti `Cart` / `CartItem` (+ carts, cart_items, add_unique_user_id_to_carts migration'ları; `ChatTools::getCart / addToCart / removeFromCart` — sadece girişli `/api/chat`'te); sitenin olay kaydı `Event` (+ events, remove_product_id_from_events; `ChatTools` girişli kullanıcıda yazar). `User::isAdmin()` dokunulmadı (artık çağıran yok).
- `GET /api/products` ve `GET /api/categories` — `ProductController` / `CategoryController` sadece `index`'e indirildi; `ProductResource` / `CategoryResource` kaldı: bekçi `test_site_api_cors_is_unchanged_for_any_origin` ve `StoreCatalogIsolationTest` (site listesinde mağaza ürünü / kategorisi yok).
- `GET /` + `welcome.blade.php`: `tests/Feature/ExampleTest`.
- `ProductFactory`: çağıran kalmadı (ProductSeeder gitti); test altyapısı, zararsız.
- products / categories tabloları ve migration'ları **ortak tablo**: mağaza katalogları (`store_id` dolu) asistanın, `store_id` NULL satırlar sitenin. Site uçları sadece NULL'ları, widget sadece kendi mağazasını görüyor (05 karar 8).
- Laravel iskeletinden kalanlar — backend `package.json`, `vite.config.js`, `resources/css`, `resources/js`, `.npmrc`; `backend/README.md` ve `frontend/README.md` şablon metinleri: kullanılmıyor, siteye de ait değil — dokunulmadı.

**Veritabanı:** site ve asistan aynı Postgres'i paylaşıyor; hiçbir tabloya ve satıra dokunulmadı, migrate çalıştırılmadı. Çıkarılan migration'ların tabloları (orders, order_items, addresses, favorites) ve `migrations` satırları yerinde; Laravel dosyası olmayan çalışmış migration'ı yok sayar (`migrate` bu dalda bir şey yapmaz). Asistan reposuyla sıfırdan kurulan veritabanında bu tablolar oluşmaz. Ayrı veritabanına geçiş ayrı karar (aşama 2 sonrası). Test veritabanı (`testing`) her koşuda migration dosyalarından kuruluyor; site tabloları orada artık yok, hiçbir test onlara bakmıyor (PHPUnit sayısı ve assertion sayısı değişmedi).

**Giriş yönlendirmesi:** sitenin `login` adlı rotası gidince Laravel'in varsayılanı (`redirectGuestsTo(fn () => route('login'))`) JSON istemeyen girişsiz `/api/chat` isteğini 500'e çeviriyordu → `bootstrap/app.php`'de `redirectGuestsTo(null)`: her durumda JSON 401 (curl ile doğrulandı; JSON istekte zaten 401'di).

**Geliştirme sayfası:** `widget-dev.html` siteye dayanmıyor (sahte T-Soft değişkenleri; sepet / hesap / sipariş / favori `platforms/dev` adaptörleriyle sessionStorage'da; istekler yalnızca `/api/widget/*`) — yeni sayfa gerekmedi, olduğu gibi kaldı. Vite geliştirme sunucusu (`vite.config.ts`) onu sunuyor; kök adres (`/`) artık boş (404).

**Geçmiş ve yeni repo:** `tsoftproje_guncel.zip` `b3b9c80`'da commit'lenmiş. İçinde (dosya adlarına göre — açılmadı) eski bir `.git/` klasörü (`.git/config` ve `FETCH_HEAD` dahil — uzak adres, olası kimlik bilgisi), `backend/database/database.sqlite` (o tarihteki yerel veritabanı — kullanıcı kaydı içerebilir) ve `backend/.env.example` var; `.env` yok. Bu repoda `.env` hiçbir commit'te yok; izlenen dosyalarda ve bütün geçmişte (env adlı dosyalar ve kilit dosyaları hariç) anahtar / token / özel anahtar / kimlik bilgili adres deseni yok; gerçek ngrok alan adı belgelerde ve geçmişlerinde var. **Karar: yeni asistan reposu geçmişle değil, tek ilk commit'le (temiz geçmiş) açılır** — geçmişle push zip'i ve içindekileri de taşır. Eski geçmiş eski repoda kalır.

**`.env.example`:** okunamadı — izin ayarları `.env*` dosyalarını okumayı engelliyor (CLAUDE.md'nin `.env` kuralı). Asistanın okuduğu anahtarlar `config/`'ten çıkarıldı, README'de tablo olarak; dosyayla karşılaştırma ve gizli değer kontrolü Gizem'de.

**Ortamdan gelen kırmızı:** `WidgetFeaturesTest::test_in_chat_order_is_off_by_default_in_chat_and_welcome_responses` bu oturumun başında, değişiklikten önce de kırmızıydı (508 test / 507 yeşil): yerel ortamda `WIDGET_IN_CHAT_ORDER` açık (config önbelleği yok, phpunit.xml bayrağı ayarlamıyor, test varsayılanın kapalı olmasını bekliyor). Repo ayırmayla ilgisi yok; bayrak kapatılınca 508/508 beklenir.

**Demo kontrolü 24 Kasım — açık sorunlar** (STATE.md → "Açık sorunlar — demo kontrolü 24 Kasım", A1-A9, B1-B6, C1-C3): **bu sorunlar mimari işinde IntentRouter / bağlam önceliğiyle ele alınacak** — tek tek yama yapılmaz (odak, adım bağlamı, yazım toleransı ve ses aynı kökten: mesajın hangi bağlamda yorumlanacağına tek bir yerde karar verilmiyor). Bu oturumda kod değiştirilmedi, sadece belgelendi.

## Repo ayırma — aşama 2 (Gizem, 2026-12-15) — UYGULANDI (dal `asistan`; commit Gizem'de)

E-ticaret sitesi asistandan tamamen ayrıldı: ayrı klasör, ayrı Docker projesi, ayrı veritabanı; ardından asistandaki site artıkları (aşama 1'in "Kalan — ortak / belirsiz" listesi) kaldırıldı. Aşamalar A0 → A6, her aşamanın sonunda ölçüm (PHPUnit iki yolla, Vitest, tsc, lint, eval geliştirme, sınav `--sadece-skor`, hız) TABAN'dan düşmedi; geri alınan aşama yok.

**Neden ayrı Docker projesi şarttı:** iki repoda da Sail ayarı `backend/compose.yaml`'da ve Compose proje adını klasör adından (`backend`) alıyor. Sitenin kodu başka klasörde `sail up` edilseydi asistanın konteynerlerini (pgvector imajı) sitenin ayarıyla (pgvector'süz `postgres:18-alpine`) yeniden kurardı. Sitenin `.env`'inde `COMPOSE_PROJECT_NAME=eticaret` (volume'lar `eticaret_sail-*`).

**Site (ayrı proje):**
- Klasör `~/Projeler/eticaret-sitesi` (iCloud eşitlemesi yüzünden Masaüstü dışında), GitHub `Gizem12-cloud/tsoftproje` `main` = fed6672. Asistan klasöründen `eski` remote'u ve yerel `main` dalı kaldırıldı (önce fed6672'nin sitenin klasöründe ve GitHub'da olduğu doğrulandı).
- Portlar: site 8090, veritabanı 5434, redis 6381, frontend 5174 (`VITE_API_URL=http://localhost:8090/api npm run dev -- --port 5174`). Asistan: 80 / 5432 / 6379 / widget geliştirme sayfası 5173. Eski `tsoftproje-event` yığını 8081 / 5433 / 6380'i tutuyor (durduruldu, verisi duruyor).
- Sitenin Ollama'sı Mac'teki Ollama (`host.docker.internal:11434`, `qwen3:1.7b`).
- Veri: sitenin boş veritabanında `migrate`, sonra asistanın veritabanından kopya (yalnız iki şemada da olan sütunlar, yabancı anahtar sırasıyla, kimlikler korunarak, sonra sequence'ler en büyük id'ye): users, carts, cart_items, orders, order_items, favorites, events, personal_access_tokens (addresses ve password_reset_tokens boştu); products / categories / chat_conversations / chat_messages'tan `store_id` NULL satırlar. Her tabloda sayı kaynağa eşit, `/api/products` ve `/api/categories` içerikleri birebir aynı; Gizem'in elle kontrolü (ana sayfa, giriş, sepet, sipariş geçmişi, sohbet) tamam.

**Asistandan kaldırılan kod:** `/api/chat` ve `/api/chat/conversations[/{id}]` (`ChatController::__invoke` / `conversations` / `show`, `ChatRequest`); `GET /api/products`, `GET /api/categories` (controller'lar ve resource'lar); `UseSiteCatalog` + `site.catalog` takma adı; `redirectGuestsTo(null)` (yalnız girişli `/api/chat` içindi); Sanctum (paket, `config/sanctum.php`); `config/auth.php` (Laravel'in varsayılanı yeter, asistanda giriş yok); modeller `User`, `Cart`, `CartItem`, `Event` + `UserFactory`; `ChatTools::getCart / addToCart / removeFromCart` ve `Event::create` kayıtları; `ChatController`'daki `$widget === null` dalları (widget artık zorunlu parametre; sitenin sepet JSON'lu sistem metni gitti). Rotalar 7: `GET /` + 6 widget ucu.
- **"Site kataloğu" kavramı kalktı:** StoreContext'in iki hâli kaldı (mağaza / yok); `StoreScope`'un NULL dalı, `BelongsToStore`'un "site bağlamında mağaza satırı yazılamaz" kuralı, `runAsSite()` / `isSite()` gitti. `ChatTools` mağazasız kataloğa bakarsa artık sessizce sitenin kataloğunu değil `LogicException` verir (bütün giriş noktaları `forStore()` çağırıyor — kapalı başarısızlık). Ürün kartındaki site dalları (fiyat gizleme ve sepet alanları yalnız mağaza ürününde, `stockQuantityKnown()` = `store_id === null`) sadeleşti: her ürün mağaza ürünü, `stockQuantityKnown()` hep false.
- `CHAT_ROUTER=legacy` widget için kaçış yolu olarak duruyor (eski yol artık yalnız widget'ı karşılıyor).
- **Skill'lerin `site` kanalı kalktı (Gizem, 2026-12-15, aynı iş):** girişli `/api/chat` gidince `site` kanalını kullanan yol kalmadı (widget yalnız `widget` kanalıyla seçer). `resources/ai/skills/sepet-sunucu.md` silindi (yalnız `site` kanalındaki tek skill'di); `temel` ve `urun-arama`'nın `kanallar`'ı `[widget]`. `kanallar` anahtarı duruyor (yazılmazsa widget). `SkillRegistryTest` beklentisi Gizem onayıyla "site kanalı yok": dosya listesinde `sepet-sunucu` yok, `test_site_channel_keeps_every_tool_and_server_cart_rule` yerine `test_no_skill_belongs_to_the_removed_site_channel` (her skill yalnız widget'ta, `select(..., 'site')` boş). Widget'ın seçimi değişmedi (veri sağlayıcılı seçim testleri aynı); eval geliştirme çıktısı satır satır aynı. `temel.md`'deki "e-ticaret sitesinin müşteri asistanı" mağazanın sitesi demek — modele giden metin değişmesin diye dokunulmadı.
- **Kalan (bilerek):** `GET /` + `welcome.blade.php` (`ExampleTest`) ve `ProductFactory` (zararsız) aşama 1'deki gibi.

**Testler (Gizem'in aşama 1 kararı: `/api/chat` testleri widget ucuna, bekçiler kaldırılır; bu işte testleri Claude taşıdı — iş tanımı):** beklentiler değişmedi, yalnız çağrılan uç ve kurulum değişti. Ortak kurulum `tests/Concerns/UsesTestStore.php`: test mağazası + Origin, `store_id`'siz oluşturulan kategori / ürün / sohbet o mağazaya düşer, `widgetChat()` / `widgetHistory()` / `storeTools()`. `store_id` NULL katalog kuran testler bir mağazaya (gerekirse ayrı bir "C" mağazasına) taşındı. Kaldırılan 21 test siteye özgü bekçilerdi (sitenin sunucu sepeti, site kartı, site bağlamı, `/api/products` / `/api/categories`, sitenin CORS'u, `/api/chat` ↔ widget sohbet erişimi); widget karşılıkları zaten var (ör. `WidgetChatTest::test_cart_question_returns_get_cart_action_instead_of_reading_server_cart`, `CartQueryMatchingTest`). 663 → 642 test.

**Veritabanı (migration `2026_12_15_000001_remove_site_tables_and_rows`):** sitenin tabloları (users, carts, cart_items, orders, order_items, addresses, favorites, events, personal_access_tokens, password_reset_tokens) `dropIfExists`; `chat_conversations.user_id` (users'a FK) kalktı; products / categories / chat_conversations / chat_messages'ta `store_id` NULL satırlar silindi (izler ve varyantlar cascade; site satırına bağlı mağaza satırı yoktu); sitenin kısmi slug indeksleri (`*_site_slug_unique`, `WHERE store_id IS NULL`) düştü; bu dört tabloda `store_id NOT NULL`; `chat_conversations_owner_check` artık `visitor_id IS NOT NULL` (eski kuralın mağaza kolu). Dosyası olmayan 14 migration kaydı (aşama 1'de siteyle gidenler dahil) `migrations`'tan silindi. **`down()` veriyi geri getiremez** — yalnız NOT NULL'ları gevşetir; dönüş yolu ayırma öncesi tam yedek (`~/desktop/projeler/yedek/ayirma-oncesi-20261215-1033.dump`; A5'in hemen öncesi ayrıca `a5-oncesi-20261215-1140.dump`).
- **Sıfırdan kurulum:** sitenin tablolarını kuran migration dosyaları silindi (users, carts, cart_items, personal_access_tokens, add_unique_user_id_to_carts, add_phone_and_address_to_users, add_role_to_users, events, remove_product_id_from_events). `0001_01_01_000000_create_users_table` yerine `0001_01_01_000000_create_sessions_table` (yalnız `sessions`; tablo varsa boş geçer). İlk sohbet migration'ı `user_id`'siz, `2026_10_05_000003`'ün kontrol kuralı mağaza koluna indirildi. Doğrulama: A0 yedeğinden kurulan deneme veritabanında migration + şema karşılaştırması — sıfırdan kurulan (`testing`) şema ile yükseltilmiş şema `pg_dump -s`'te birebir aynı.
- **Kalan altyapı tabloları:** `sessions` kalır (`SESSION_DRIVER=database`, web grubu kullanıyor). `cache` / `cache_locks`, `jobs` / `job_batches` / `failed_jobs` kalır: cache ve kuyruk bugün Redis'te ama başarısız işler (`queue.failed.driver = database-uuids`) `failed_jobs`'a yazılır; hepsi Laravel'in kendi altyapısı, sitenin değil; sürücü ortam değişkeniyle `database`'e dönerse gerekir.
- `product_variants.store_id` ve `chat_traces.store_id` nullable kaldı (iş tanımı yalnız dört tabloyu istedi; ikisinde de NULL satır yok).

## Sipariş kartı: ödeme adımı ve Özet düzenleme (Gizem, 2026-12-01) — UYGULANDI

- **Gerileme 1 — ödeme adımı atlanıyordu (demo).** Kök: hızlı akıştaki saklı söz. Telefon (ya da adres) cevabından kalan söz sonraki adımlara taşınıyor, ödeme adımında `matchChoiceLoose` ile uygulanıyordu; gevşek eşleştirme **içinde birden çok yöntem geçen** cümlede de en çok kelimesi tutan yöntemi seçiyordu (ör. botun sesli okuduğu "Ödeme yöntemleri: 1) Havale / EFT 2) Kapıda Ödeme, 19,90 TL hizmet bedeli" cümlesinin yankısı — demo notu C1'de botun cümlesinin mesaj olarak gittiği kayıtlı — ya da "havale ya da kapıda ödeme" → Kapıda Ödeme). 2026-11-24'te eklenen "tek kargo kendiliğinden seçilir" yüzünden ödeme adımı telefon cevabının hemen ardından geliyor ve söz aynı anda uygulanıyordu: müşteri yöntem listesini hiç görmüyordu (söz "nakit" de içeriyorsa alt seçenek de seçilip son adıma geçiliyordu). Yerelde yazılı / buton akışlarının 693 kombinasyonunda ve tam widget simülasyonunda (bayrak açık / kapalı) başka bir atlama yolu bulunmadı; önceki akıştan kalanlar (oturumdaki tamamlanmış kart, ödeme sayfasına taşınan alt seçenek `tsoftchat:payment-option`, mağazanın oturumunda seçili yöntem `SELECTED_PAYMENT_TYPE`) adım atlatmıyor (sadece işaret). Demo mağazanın kendi isteği görülmedi.
- **Kural ve düzeltme (`CheckoutCard`):** ödeme yöntemi ancak cümlede **tek** bir yöntem kendi ayırt edici ad sözleriyle ("havale", "kapıda", "kredi kartı"; "ödeme" gibi genel söz sayılmaz) açıkça geçiyorsa seçilir; iki yöntem geçiyorsa seçilmez, liste sorulur — tek istisna, bir yöntemin alt seçeneği diğerinin adını da kapsıyorsa ("kapıda kredi kartı" → Kapıda · Kredi kartı (kapıda); 2026-11-24 kuralı korunuyor). Saklı sözde yöntem adı yoksa ödeme seçilmez. Ödeme adımına cevap olmayan saklı söz atılır (sonraki adım son adım; müşterinin cevabıyla birleşmesin). Geriye gidilince (Geri butonu dahil) saklı söz silinir. Müşteri BU akışta tek yöntemi açıkça söylediyse ("evet kapıda nakit") adım eskisi gibi atlanır. Tek kargo kendiliğinden seçimi değişmedi.
- **Gerileme 2 — Özet adımında ürün düzenleme:** her satırda − / + / × (sepet listesinin `CartLineRow`'u, mevcut sepet adaptörü `setQuantity` / `removeLine`); işlemden sonra satırlar (`getContents`) ve toplamlar (`checkout.summary` → T-Soft'ta cart/load) taze okunur; satır adı ve varyant özetin satırından (kartta görünen metin değişmesin). Bu kartta yapılan değişiklikle sepet boşalırsa kart kapanır ve TEK mesaj "Sepetin boşaldı." (`useFlows.emptiedCheckout`; kart zaten kapalıysa bir şey eklenmez). Kart boş sepetle açılırsa eski davranış ("Sepetin boş. Önce sepetine ürün ekleyebilirsin."). /order'daki salt okunur liste değişmedi. Sepet adaptörü yoksa Özet eskisi gibi salt okunur.
- Testler: `tests/widget/checkoutPaymentStep.test.tsx` (gerçek T-Soft adaptörü, sahte mağaza, tek kargo; bayrak açık / kapalı × 6 — eski kart sürümünde 6'sı kırmızıydı), `tests/widget/checkoutSummaryEdit.test.tsx` (Özet − / + / ×, boşalma, boş sepet, tek düzenlenebilir liste; korunacak iki madde).

## Mimari revizyon (Gizem, 2026-11-24; dal `mimari` = asistan reposunun main'i) — bölüm bölüm UYGULANIYOR

Görev: asistanın mimarisini bölümler hâlinde yeniden düzenlemek (0 hazırlık → 1 store_id → 2 model katmanı → 3 skill'ler → 4 vektör → 5 RAG → 6 MCP → 7 IntentRouter → 8 guardrails). Her bölüm sonunda bütün testler yeşil ve eval düşmemiş (geliştirme ≥ 82/88, sınav `--sadece-skor` ≥ 29/34). Gizem "soru sorma; belirsiz yerde en makul seçimi yap, gerekçesini buraya yaz" dedi; aşağıdaki seçimler bu yüzden Claude'un. Bu işte testleri Claude yazıyor (iş tanımı). Worktree `tsoftproje-event`, kendi Sail yığını (8081 / 5433 / 6380); ana klasördeki demo yığınına dokunulmaz. Ollama demo ile paylaşılıyor.

### 0. Hazırlık

- Bağımlılıklar (`sail composer install`, `npm install`), `sail artisan migrate` (bekleyen `member_claimed` migration'ı), `catalog:sync 1` (30 kategori, 74 ürün, 483 varyant). Başlangıç: PHPUnit 508/508, Vitest 427/427, geliştirme YANLIŞ 2 · 82/88 · 4, sınav YANLIŞ 1 · 29/34 · 4.
- `WidgetFeaturesTest`'teki "varsayılan kapalı" testi yerel ortam değişkenine bağlıydı (yerelde `WIDGET_IN_CHAT_ORDER=true` iken kırmızı). İkiye ayrıldı: (a) **varsayılan** = değişken HİÇ yokken `config/services.php`'nin verdiği değer (test değişkeni `putenv` / `$_ENV` / `$_SERVER`'dan geçici olarak siler, dosyayı yeniden okur, sonra geri koyar); (b) **cevap** = test bayrağı kendisi kapatır (`config([... => false])`) ve cevaplarda `features.in_chat_order === false` bekler. Ortamda bayrak açıkken de yeşil (`sail exec -e WIDGET_IN_CHAT_ORDER=true` ile denendi). Gerekçe: testin ölçtüğü şey kodun varsayılanı; yerel ayar onu değiştirmemeli.

### 1. store_id ve mağaza bağlamı

- **Tablo taraması:** mağazaya ait olup `store_id`'si olmayan iki tablo vardı: `product_variants` (ürünün mağazası) ve `chat_messages` (sohbetin mağazası). İkisine `store_id` (nullable, `stores`'a FK, `restrictOnDelete` — ürünlerdeki gibi mağaza silinemez) + `(store_id, üst kayıt)` indeksi. **Backfill üst kayıttan** (`UPDATE … FROM products / chat_conversations`), "mevcut tek mağaza"yı körlemesine yazmak yerine: aynı sonuç (bugün tek mağaza var) ama sitenin satırları (`/api/chat` sohbetlerinin mesajları, site ürünlerinin varyantları) yanlışlıkla mağazaya geçmez. Zaten `store_id`'si olanlar: categories, products, chat_conversations, store_origins, widget_events, visitor_profiles. Site tabloları (users, carts, cart_items, events, orders, addresses, favorites, personal_access_tokens) asistanın değil — dokunulmadı.
- **Tek merkez:** `App\Tenancy\StoreContext` (uygulamada `scoped` tek örnek) + `StoreScope` (global scope) + `BelongsToStore` trait'i. Trait'i kullanan modeller: Category, Product, ProductVariant, ChatConversation, ChatMessage, WidgetEvent, VisitorProfile (ve sonraki bölümlerin yeni tabloları). Bağlamın üç hâli:
  - **mağaza** → `store_id = X`; `store_id` NULL (sitenin) satırları ve başka mağazalar görünmez. Kaynak: widget isteğinde `ResolveWidgetStore` (doğrulamadan sonra `run($store, $next)`), komutta açık `{store}` parametresi (`catalog:sync`, `tsoft:sync-catalog`, `chat:catalog-eval`; `catalog:sync-all` her mağaza için ayrı `run`), MCP'de aracın `magaza` parametresi (bölüm 6).
  - **site** (**2026-12-15'te kalktı**, repo ayırma aşama 2) → sadece `store_id IS NULL`. Eski sitenin ortak / belirsiz uçları (`/api/chat` üçlüsü, `GET /api/products`, `GET /api/categories`) `site.catalog` ara katmanıyla (`UseSiteCatalog`).
  - **yok** → filtre yok. Bakım işleri (migration, `widget:prune`, `profiles:refresh`'in anahtar listesi, `widget:events-report`'un ziyaretçi listesi) ve testlerin doğrudan sorguları. Bakım komutları bunu açıkça yazar: `Model::acrossStores()` + `whereNotNull('store_id')`; mağaza başına iş (profil kurma, rapor ayrıntısı) yine `run($store)` içinde.
- **Neden "yok" hâlinde boş sonuç (fail-closed) değil:** bütün giriş noktaları bağlam kuruyor; "yok"u boş yapmak, bağlamsız çalışan testlerin doğrudan sayımlarını (yüzlerce assertion) ve migration / bakım işlerini kırardı, korumaya bir şey katmazdı. Koruma giriş noktalarında ve testte: `StoreContextIsolationTest` widget isteğinin bağlamda çalıştığını ve sonra geri alındığını, site uçlarının site bağlamında olduğunu ölçüyor. Ek emniyet: `ChatTools::forStore()`'un kendi `store_id` süzgeci yerinde kaldı (çift süzgeç zararsız; bağlam ile `forStore` çelişirse sonuç boş — kapalı başarısızlık).
- **Yazımda:** `store_id` boşsa önce üst kayıttan (varyant → ürün, mesaj → sohbet; üst kayıt bağlamdan bağımsız okunur), yoksa bağlamdan dolar. Mağaza bağlamında başka mağazaya, site bağlamında mağazaya satır yazılırsa `LogicException` (sessiz karışma yerine yüksek sesli hata).
- **Bağlam istekler arasında taşınmaz:** `set()` yok, her zaman `run()` / `runAsSite()` / `runWithout()` (çıkışta önceki hâl geri yüklenir). Testlerde aynı süreçte art arda istekler olduğu için bu şart (bir isteğin bağlamı sonraki assertion'ları süzmesin).
- **Bilinen sınır:** global scope Eloquent sorgularına uygulanır; `DB::table(...)` / ham SQL uygulanmaz. Bugün asistanda mağaza tablosuna ham sorgu yok (sadece `DB::transaction` ve sitenin `setseed`'i). Sonraki bölümlerde ham SQL gereken yerler (pgvector benzerliği, MCP analitikleri) `store_id`'yi parametre olarak açıkça alır ve bunu testler ölçer.

### 2. Model katmanı + chat_traces

- **Katmanlar:** `ChatController` → `App\AI\ModelGateway` → `App\AI\ChatModel` (arayüz) → `OllamaChatModel` → `App\Services\OllamaClient` (HTTP). `OllamaClient` **taşıma katmanı olarak kaldı**: CLAUDE.md "testler `OllamaClient`'ı mock'lar" diyor ve 24 test dosyası bunu yapıyor; arayüzü onun üstüne koymak bütün testleri olduğu gibi geçerli bıraktı (testler değişmedi). `ChatController` artık `OllamaClient`'ı bilmiyor; cevap `ModelReply` (`content`, `toolCalls[{name, arguments}]`, token sayıları). Metin olarak gelen `arguments` (OpenAI biçimi, bazı Ollama modelleri) `OllamaChatModel`'de çözülür (eskiden controller'daydı).
- **Sağlayıcı seçimi:** `services.ai.driver` (`AI_DRIVER`, varsayılan `ollama`); `AppServiceProvider`'da `match` — bilinmeyen sürücü hata verir (sessizce Ollama'ya düşmez). **OpenAI eklenmedi** (görev). Eklemek için: `OpenAiChatModel implements ChatModel` (istek: `messages` + `tools` aynı; cevap: `choices[0].message.content`, `tool_calls[].function.arguments` JSON metni → dizi, `usage.prompt_tokens / completion_tokens`), `match`'e `'openai'` dalı, anahtar sadece ortam değişkeninde (`config/services.php` okur), testler sınıfı mock'lar; `Http::preventStrayRequests()` kaçak isteği yakalar.
- **Zaman aşımı:** `services.ai.timeout_seconds` (45 — eskisiyle aynı) `OllamaClient::chat()`'e üçüncü parametre (`$options`) olarak gider; `num_predict` = `max_output_tokens` (512).
- **Tekrar deneme (`retries` = 1, 300 ms):** sadece hızlı ve geçici hatalarda — bağlantı reddi / sıfırlanması (Ollama yeniden başlıyor), HTTP 429 / 502 / 503 / 504. **Zaman aşımında (cURL 28) ve 500'de tekrar YOK.** Gerekçe: zaman aşımında müşteri zaten 45 sn bekledi, ikinci deneme bekleyişi ikiye katlar; Ollama'nın 500'ü genelde istek / model hatası, tekrarla düzelmez. (Mevcut üç hata testi — zaman aşımı ve 500 — `once()` bekliyordu; bu politikayla değişmeden geçiyorlar.)
- **Token bütçesi üç katman:** (1) **istem:** tahmini istem (`TokenEstimator`, ≈ 3 karakter / token) `max_prompt_tokens`'ı (6000) aşarsa en eski geçmiş mesajları atılır, sistem metni ve son kullanıcı mesajı kalır. Gerçek ölçüm (canlı, 2026-11-24): 3.685 karakter → tahmin 1.229, Ollama 1.356 token (tahmin ~%10 düşük) → 6000 tahmin ≈ 6600 gerçek + 512 cevap < `num_ctx` 8192. (2) **cevap:** `num_predict`. (3) **günlük, mağaza başına:** `daily_token_budget` (2.000.000; 0 = sınırsız) — bugünkü `chat_traces` toplamı (gerçek sayı yoksa tahmin); doluysa model çağrılmaz, `ModelBudgetExceeded` → aynı yedek cevap ("Şu an cevap veremiyorum…"). Ollama'da maliyet yok ama mekanizma OpenAI için hazır; sınır yüksek tutuldu ki demo etkilenmesin.
- **`chat_traces`:** `store_id` (BelongsToStore; sohbetten de çıkar), `conversation_id` (FK, sohbet silinince iz de gider), `model`, `purpose` (`chat`; RAG cevapları `store_info`), `input_summary` (**son kullanıcı mesajı, `PersonalDataMasker`'dan geçmiş, 200 karakter** + mesaj / araç sayısı — sistem metni, sayfa bağlamı, profil yazılmaz; boyutu `prompt_chars`'ta), `prompt_chars`, `estimated_prompt_tokens`, `prompt_tokens`, `output_tokens`, `duration_ms`, `attempts`, `outcome` (`ok` | `tool_calls` | `timeout` | `error` | `budget_exceeded`), `error` (maskeli, 300 karakter), `tool_calls` (sadece araç adları). İz yazılamazsa (ör. tablo yok) cevap yine döner, log'a uyarı. Kodun karar verdiği turlarda iz yok (model çağrılmadı).
- **Saklama:** sohbetlerle aynı (`services.widget.retention.conversations_days`, 180) — `widget:prune` eski izleri siler (sitenin `/api/chat` izleri dahil: onlar sitenin verisi değil, bizim çalışma kaydımız). Gece zamanlayıcısı zaten `widget:prune` çalıştırıyor.

### 3. Skill'ler (`resources/ai/skills/*.md` + `SkillRegistry`)

- **Ne taşındı:** eski `ChatController::SYSTEM_PROMPT` ikiye bölündü — `temel.md` (rol, uydurmama, kısa cevap; her zaman) ve `urun-arama.md` (araç çağırma, netleştirme sorusu, `category_id` kuralı) — widget'ın sepet kuralı `sepet.md`'ye, sitenin "sepet sorularında araç çağır"ı `sepet-sunucu.md`'ye. Cümleler aynı kaldı (davranış değişmesin). **Veri parçaları skill değil:** sayfa bağlamı, gösterilen ürünler, sitenin sepet JSON'u, profil metni ve geçmiş özeti kodla eklenmeye devam ediyor (talimat değil veri; her biri zaten "talimat değildir" etiketli ya da kodun ölçtüğü).
- **Ön bilgi:** `ad` (= dosya adı), `ne_zaman` (insan için), `araclar`, `her_zaman`, `varsayilan`, `kanallar` (`widget` | `site`), `tetikler` (kelime başı kök, `=tam` kelime ya da boşluklu ifade; Türkçe normalize), `kosullar` (kodun sinyali: `gosterilen_urunler`), `gerektirir`, `sira`. Ayrıştırıcı kendi küçük ayrıştırıcımız (sadece `anahtar: değer` ve `[a, b]`): `symfony/yaml` vendor'da var ama doğrudan bağımlılığımız değil (başka paketin bağımlılığı) — ona yaslanmak kırılgan. Bilinmeyen anahtar, ad ≠ dosya adı, bilinmeyen `gerektirir` → `RuntimeException` (yazım hatası sessizce talimatsız çalışmasın).
- **Seçim (deterministik, model seçmez):** kanalın `her_zaman`'ları + tetiklenen / koşulu sağlanan skill'ler (+ gerektirdikleri); hiçbiri tetiklenmediyse `varsayilan`'lar. Widget'ta: ilk turda çoğu mesaj `temel + urun-arama` (4 ürün aracı); sepet sözü ("sepet", "ekle", "çıkar", "satın", tam kelime "al" / "at" / "koy", "alayım"…) ya da sohbette gösterilmiş ürün varsa `+ sepet` (3 sepet aracı + sepet kuralı). "al" kök değil tam kelime: "alt giyim", "alışveriş" sepet sayılmasın. Site kanalı (`/api/chat`) bugünkü gibi her zaman 7 araç + sepet JSON'u.
- **Araçlar da süzülür:** modele sadece seçilen skill'lerin araçları açılır (`SkillSelection::filterTools`). En büyük parça `search_products`'ın kategori listesi olduğu için kazanç ilk turda sepet araçlarının çıkması kadar: canlı ölçüm aynı cümleyle 3.685 → 2.680 karakter, 1.356 → 1.105 istem token'ı (≈ %19). **Risk:** model, açılmamış bir aracı adıyla yine de çağırırsa controller bugün çalıştırır (davranış eskisi gibi); açılmamış araç çağrısını reddetmek 8. bölümün (model çıktısının şema doğrulaması) işi.
- **Eval etkilenmez** (eval modeli çağırmıyor): geliştirme 82/88, sınav 29/34 aynı. Model davranışı: talimat cümleleri aynı; tek fark ilk turda sepet araçlarının ve sepet kuralının gitmemesi (ürün gösterilmemişken sepete eklenecek bir şey de yok).
- İz kaydında seçilen skill'ler: `chat_traces.skills` (ayrı migration, `2026_11_24_100003`).
- **Yeni skill eklemek:** `resources/ai/skills/<ad>.md` (ön bilgi + talimat). Kod değişmez; araç adı `ChatTools::definitions()`'ta olmalı. 5. bölümün mağaza bilgisi talimatı da böyle eklenir.

### 4. Vektör veritabanı (pgvector) ve anlamsal ürün araması

- **İmaj:** `backend/docker/pgsql/Dockerfile` = `postgres:18-alpine` (**çalışan imajın özetiyle sabit**: `sha256:d3e1620b…`, PostgreSQL 18.6, Alpine 3.24 / musl) + pgvector **0.8.7** (2026-10-01; kaynaktan, `with_llvm=no` — JIT bit kodu için clang/llvm sürümü tabana bağlı olmasın —, `OPTFLAGS=""` — imaj başka işlemcide de çalışsın). Gerekçe (görev): aynı ana sürüm ve aynı libc → mevcut veri klasörü olduğu gibi açılır, collation (sıralama kuralları libc'den) değişmez, dizinler bozulmaz. `compose.yaml` → `pgsql.build` + `image: tsoftproje/pgsql-pgvector:18`. Worktree yığınında uygulandı: önce `pg_dump -Fc` yedeği (scratchpad), `sail up -d pgsql` → konteyner yeniden oluştu, aynı volume; doğrulama: 74 ürün / 483 varyant yerinde, `pg_available_extensions` → vector 0.8.7. (`datcollversion` musl'da boş — sürüm karşılaştırması yapılamıyor; libc aynı olduğu için gerek yok.)
- **Ana klasördeki demo yığınının geçişi (veri kaybı olmadan; Claude yapmadı — Gizem):** (1) Demo yığını durmadan yedek: `docker exec backend-pgsql-1 sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > ~/yedek-demo.dump` (gerekirse `testing` hariç). (2) Taban aynı mı: `docker exec backend-pgsql-1 sh -c 'postgres --version; cat /etc/alpine-release'` → `18.6` ve `3.24.x` olmalı; farklıysa Dockerfile'daki özet o imajınkiyle değiştirilir (`docker image inspect postgres:18-alpine --format '{{json .RepoDigests}}'`) — ana sürüm ya da Alpine sürümü farklı bir tabana veri klasörü taşınmaz. (3) Bu dal ana klasöre geldikten sonra (birleştirme Gizem'de) ana klasörde: `./vendor/bin/sail build pgsql` (aynı Docker'da imaj zaten varsa anında) → `./vendor/bin/sail up -d pgsql` — Sail yalnız pgsql konteynerini yeniden oluşturur, `backend_sail-pgsql` volume'u aynen bağlanır. (4) Doğrulama: `sail artisan tinker --execute="echo App\Models\Product::count();"` eskisiyle aynı; `sail psql -c "select name, default_version from pg_available_extensions where name='vector'"`. (5) `sail artisan migrate` (yeni tablolar: chat_traces, product_embeddings, store_documents…) → `sail artisan catalog:embed 2` (demo mağaza; ~90 ürün, partiler hâlinde). Geri dönüş: `compose.yaml`'da `image: "postgres:18-alpine"`'a dönüp `sail up -d pgsql` (pgvector'lü tablolar o zaman açılmaz ama diğer veri aynen); en kötü durumda yedekten `pg_restore`. **Yapılmaması gereken:** `migrate:fresh`, volume silme, farklı ana sürüme (19) ya da Debian tabanına (glibc → collation değişir) geçiş.
- **Tablo:** `product_embeddings` (store_id, product_id — ikisi de cascade —, `text`, `hash` = sha256(model + metin), `embedding vector(1024)`, `model`; tekil (product_id, model); (store_id, model) indeksi; HNSW kosinüs indeksi). Migration pgvector yoksa açık mesajla durur. Model `ProductEmbedding` (BelongsToStore). Vektör yazımı / benzerlik ham SQL'de — `store_id` açıkça (scope ham SQL'e uygulanmaz).
- **Metin:** ad + kategori yolu (+ marka adda yoksa, özellikler, açıklama). **Fiyat, stok, renk ve beden listesi yok:** fiyat / stok sık değişir (her değişimde yeniden gömmek gerekirdi); renk / beden yapılandırılmış süzgeçle aranır; ölçümde beden listesi ("XS, S, M, L, XL") benzerliği bulandırdı. Demo kataloğunda açıklama yok — anlamsal arama sadece ürün adı ve kategori yoluyla çalışıyor; açıklamalı gerçek mağazada daha iyi olmalı.
- **EmbeddingService:** `App\AI\Embeddings\{EmbeddingModel, OllamaEmbeddingModel, EmbeddingService}` — Ollama `/api/embed`, model `bge-m3` (1024; Ollama'da yoktu → `api/pull` ile indirildi, ~1,2 GB), **parti 8** (Ollama demo ile paylaşılıyor), `keep_alive 5m`, `truncate`, boyut denetimi; sorgu vektörü önbellekte (1 gün). Ayarlar `services.ai.embeddings` (`AI_EMBEDDINGS`, `OLLAMA_EMBEDDING_MODEL`, `AI_EMBEDDING_BATCH_SIZE`, `AI_SEMANTIC_MIN_SIMILARITY` 0,45, `AI_SEMANTIC_MIN_SIMILARITY_KEYWORD` 0,38). Testlerde `Tests\Fakes\FakeEmbeddingModel` her testte bağlı (`tests/TestCase.php`) — hiçbir test gerçek gömme modeline gitmez.
- **`catalog:embed {store} [--hepsi]`:** aktif ürünler; hash'i değişmeyen gömülmez (ikinci koşu: 0 gömüldü, 0,8 sn); pasif / silinen ürünün vektörü silinir; model değişince hepsi. **`catalog:sync-all`:** her başarılı senkrondan sonra aynı iş; gömme hata verirse senkron başarılı sayılır, uyarı yazılır, eski vektörler kalır. (Zamanlayıcı saatlik sync-all → vektörler de saatlik güncel.)
- **Kalibrasyon (gerçek bge-m3, mağaza 1):** ham kosinüs benzerlikleri dar bir bantta (0,32-0,56). İlgisiz sorgular ilgililerle aynı aralıkta: "laptop" 0,49, "telefon kılıfı" 0,49, "araba lastiği" 0,47 ↔ "kışın sıcak tutan bir şey" 0,49, "bere" 0,43. Ortalamadan sapma (z) da ayırmadı ("bugün hava nasıl" z = 4,3). **Sonuç: kapı vektörle değil kodla.** Mimari prensibe de uygun: karar kodda, vektör sadece sıralamada.
- **Kapı (`App\Chat\SemanticSearch::gate`):** selamlaşma / teşekkür, mağaza bilgisi ve sipariş konuları (kargo, iade, sepet…), gösterilen kartlara gönderme (bunu, ikincisi…) → hayır. Sonra mesajın (fiyat sözleri ve sayılar atılmış) **her içerik kelimesi "bilinen" olmalı**: (a) mağazanın aktif ürün adlarında / markalarında geçen kök (≥ 4 harf — 3 harflik kök "kışın" → "kış" ↔ "Kısa" yanlış açıyordu), (b) tarif dili (ihtiyaç: "bir şey", "için", "gibi", "tutan"; mevsim / hava; durum / ortam: ofis, düğün, plaj, okul…; nitelik: hafif, rahat, şık…; ekler: -acak/-ecek, -ken, -mak/-mek, -mayan/-meyen), (c) renk ya da cinsiyet sözü. **Bilinmeyen bir isim varsa ("çocuğum için oyuncak", "sarı hediyelik eşya", "laptop") anlamsal arama yapılmaz** → model (bugünkü davranış). Bu kural sınav ölçümünden sonra eklendi: ilk sürüm (kapı = herhangi bir tarif sözü) sınavı 29 → 28/34'e, YANLIŞ'ı 1 → 2'ye düşürdü (sınav açılmadı; muhtemel sebep: "kategori yok" beklenen, katalog dışı bir istekte ürün gösterilmesi). Holdout'tan sadece toplam skor görüldü; kural kendi cümlelerimle ("oyuncak", "hediyelik eşya", "laptop") gerekçelendirildi.
- **Sıralama (hibrit):** skor = 0,8 · kosinüs benzerliği + 0,2 · kelime oranı (sorgunun içerik kelimelerinden kaçının kökü ürün metninde). Aday havuzu 30 → **önce yapılandırılmış süzgeçler** (cinsiyet ağaçtan, renk, marka, fiyat aralığı) → süzgeçten geçen ilk ürünün benzerliği eşik altındaysa sonuç yok (yol a: 0,38, yol b: 0,45) → kuyruk: ilk ürünün skoruna 0,035'ten yakın olanlar, en çok 6. Cevap: "Anlattığına en yakın bulduğum ürünler bunlar."
- **Nerede:** (1) widget, kod aday bulamadığında, model çağrısından hemen önce; (2) widget, kategori kelimesi yok ama cinsiyet var ("erkek için kışın sıcak tutan") → cinsiyet sorusundan önce, cinsiyet süzgeçli (yakın ürün yoksa soru akışı sürer); (3) modelin `search_products(query)` çağrısı kelimeyle hiçbir ürüne uymazsa vektör yedeği (diğer argümanlar süzgeç). Site (`/api/chat`) kullanmaz. Mağazanın vektörü yoksa gömme modeli hiç çağrılmaz; gömme hata verirse model (log'a uyarı).
- **Eval:** `chat:catalog-eval`'de yeni karar türü `semantic`; anahtarlar `semantic` (bool) ve `semantic_categories` (kabul edilen kategori dalları: ilk sonuç içinde olmalı, ilk 3'ün en az 2'si de → doğru; ilk sonuç içinde ama azı → ertelendi; ilk sonuç dışında → YANLIŞ). `category` beklentisinde anlamsal sonuç: ilk ürün o kategorideyse doğru, ilk 3'ten biri o dalda ise ertelendi, değilse YANLIŞ; `category: null` / `asks_question` beklentisinde anlamsal sonuç YANLIŞ. Eval artık anlamsal cümlelerde sorgu vektörü için gömme modelini çağırır (sohbet modelini hâlâ çağırmaz).
- **Bilinen sınırlar:** ürün metni sadece ad + yol olduğu için tarif–ürün eşleşmesi kaba ("yazlık hafif bir şey" → sadece Hasır Yazlık Şapka; "plajda giyilecek", "düğüne giyebileceğim şık bir şey", "karda yürümek için" → eşik altı, model); "kışın sıcak tutan 1000 TL altı" → süzgeç sonrası eşik altı (kazaklar ilk 30'a girmiyor). Açıklamalı katalogda, büyük modelde (ya da ürün metnine kodla eklenen nitelik etiketleriyle) iyileşir. Typesense: ertelendi (SONRA.md → "Bilinçli ertelendi").

### 5. RAG — mağaza bilgisi (`store:docs-sync` + `StoreInfo`)

- **Kaynak sayfalar:** T-Soft'ta mağazanın ana sayfası GET ile okunur, bağlantı metni / adresi konu sözü içeren sayfalar alınır (teslimat / kargo / gönderim, garanti / iade / değişim, gizlilik / KVKK / kişisel veri, SSS / sıkça sorulan / yardım, iletişim, hakkımızda); **sözleşmeler alınmaz** (görevde istenmedi; uzun hukuk metni aramayı bulandırır — gerekirse `--url`), başka alan adına giden bağlantılar alınmaz, en çok 12 sayfa. Sadece GET, oturumsuz, çerezsiz (KURALLAR). Demo mağazada bulunan: Teslimat Koşulları, Garanti ve İade Koşulları, Gizlilik ve Güvenlik, İletişim (SSS sayfası yok — 404). **Demo sayfaları T-Soft şablon metni** ("[X] iş günü", "[X TL] ve üzeri", "[siteadiniz]") — bot bunları bilgi saymaz (aşağıda), doldurulması panelde (Gizem).
- **Yerel test mağazası (json, sitesi yok):** katalog dosyasının yanındaki `database/catalogs/demo-giyim-sayfalar.json` ([{title, url, text|html}]) — Claude yazdı, **kurmaca fikstür** (14 gün iade, 750 TL üzeri ücretsiz kargo, `.test` alan adları, 0850 000 00 00). Eval ve testler bunun üstünde.
- **Metin çıkarma (`App\Knowledge\HtmlText`), temadan bağımsız:** script / nav / header / footer / form ve **diyaloglar** (role=dialog, aria-modal, id / sınıfında cookie / consent / cerez / modal / popup — demo'da çerez onayı penceresi içeriğe karışıyordu) atılır; `<main>` varsa içinde aranır; içerik blokları (p, li, td, dd, blockquote; ≥ 25 karakter, bağlantı oranı < %50) bulunur; bu blokların metninin %80'ini kapsayan **en derin öğe** ana içeriktir. Başlık: h1 → title → bağlantı metni.
- **Parçalama (`Chunker`):** satır sınırlarından ≤ 700 karakter; kısa başlık satırı sonraki paragrafa yapışır; uzun paragraf cümleden bölünür. Gömülen metin "Sayfa başlığı: parça", saklanan sadece parça. `store_documents` (store_id, url, title, chunk_index, text, page_hash, embedding vector(1024), model); `page_hash` değişmeyen sayfa yeniden gömülmez; okunamayan / kaldırılan sayfanın parçaları silinir. Okuma tamamen başarısızsa hiçbir şey silinmez. **Zamanlayıcıya eklenmedi** (sayfalar seyrek değişir; gereksiz GET yükü) — elle `store:docs-sync {store}`.
- **Konu tespiti (kod):** mesajda konu kökü (kargo, teslimat, iade, değişim, cayma, garanti, gizlilik, kvkk, iletişim, müşteri hizmet, taksit, kapıda ödeme, ödeme yöntem, havale, fatura, iptal…) **ve** kategori / marka eşleşmesi yok ("kargo pantolon" ürün araması). Widget'ta sipariş / sepet niyetlerinden sonra, ürün dallarından önce. Mağazanın bilgi sayfası yoksa dal devreye girmez (akış eskisi gibi).
- **Bulma:** hibrit (vektör + kelime, ürün aramasıyla aynı ağırlıklar), en çok 4 parça; **eşik 0,55** (en iyi parçanın benzerliği; ölçüm: ilgili sorular ≥ 0,57, ilgisizler — "instagram hesabınız var mı" 0,42, "hediye paketi" 0,50 — altında). **Kapsama kontrolü:** sorunun içerik kelimelerinin (fiil çekimleri hariç) en az %60'ı parçalarda geçmeli — yoksa model çağrılmaz, "bulamadım". Gerekçe (canlı): "yurtdışına gönderim var mı" (yerel mağazada yurtdışı bilgisi yok) teslimat parçasına 0,57 benzerlikle eşleşti ve model "Yurtdışına gönderim var." diye **uydurdu**.
- **Üretim:** model (`ModelGateway`, amaç `store_info`, araç yok) — sistem metni `temel` + `magaza-bilgisi` skill'i + parçalar ("Parça 1 — Başlık:" biçiminde; "[1]" biçimini model cevaba kopyalıyordu). **Cevap kodla doğrulanır:** "BULAMADIM" ya da parçalardaki bir yer tutucuyu ([X TL]…) içeren cevap → bulunamadı; **parçalarda geçmeyen bir sayı** içeren cevap → parçadan alıntı (uydurma tutar / süre yok); tamamen köşeli paranteze alınmış cevap açılır. Model yoksa (zaman aşımı, bütçe) → alıntı: bulunan parçalardaki cümlelerden soruyla en çok kelimesi ortak olan (başlığıyla birlikte; "kaç / ne kadar / ne zaman" sorusunda sayılı cümle öne geçer) + kelimesi tutan sonraki cümle.
- **Kaynak kodla eklenir:** cevabın sonunda "Kaynak: {sayfa adı} — {bağlantı}" (model bağlantı yazmaz, uyduramaz); JSON'da ayrıca `sources: [{title, url}]` (widget bugün metindeki bağlantıyı gösteriyor; `sources`'ı ayrı çizmek widget işi — SONRA). **Bulunamadı:** "Bu bilgiyi bulamadım; {ilgili sayfa} sayfasına bakabilirsin: {bağlantı}" (ilgili sayfa: en yakın parçanın sayfası, yoksa başlığı soruya uyan, yoksa SSS / iletişim); hiç sayfa yoksa "…mağazanın iletişim sayfasından sorabilirsin."
- **Eval:** `store_info` (bool) ve `store_info_page` (beklenen sayfa başlığının parçası ya da null = bulamadım) — model çağrılmaz, konu tespiti + bulma + kapsama ölçülür.
- **Canlı (gerçek qwen3:1.7b + bge-m3):** yerel mağaza — "iade süresi kaç gün" → "İade süresi 14 gündür. Ürünü teslim aldığın tarihten itibaren 14 gün içinde iade edebilirsin." + Kaynak; "kargo ne kadar" → 750 TL / 49,90 TL + Kaynak; "kapıda ödeme var mı" → 19,90 TL + Kaynak (SSS); "yurtdışına gönderim var mı" → bulamadım + Teslimat Koşulları. Demo mağaza — "iade süresi kaç gün" → 14 gün + Kaynak; "kargo ücreti ne kadar" → bulamadım (şablonda "[X TL]").
- **Bilinen sınırlar:** küçük model cevabı bazen hafif bozuk Türkçe ("Sen, kargo ücreti alıcıya aittir."); konu sözü listesi Türkçe ve genel (sektörden bağımsız) ama kapsamı sınırlı ("hediye paketi" konu sayılmaz → ürün / model akışı); kapsama kontrolü eş anlamlıyı tanımaz ("telefon" ↔ "Müşteri hizmetleri: 0850…" — çoğunlukla diğer kelimeler yetiyor).

### 6. MCP — yerel (stdio), salt okuma

- **Çözüm: `laravel/mcp` ^1.2 (v1.2.1)** — Laravel'in resmî paketi, Laravel 13 / PHP 8.5 ile uyumlu, stdio (`Mcp::local` + `php artisan mcp:start`) ve ileride HTTP (`Mcp::web`) aynı sunucu sınıfıyla; araç şeması `illuminate/json-schema`, araç açıklamaları (readOnlyHint / idempotentHint) öznitelikle, test yardımcıları (`Server::tool(...)->assertStructuredContentPath`) hazır. Elle JSON-RPC yazmak yerine bu seçildi: protokol sürüm uyumu ve el sıkışma paketin işi. Kurulum: `sail composer require laravel/mcp:^1.2`.
- **Sunucu:** `App\Mcp\Servers\MagazaServer` ("T-Soft Mağaza Asistanı (salt okuma)"), `routes/ai.php` → `Mcp::local('magaza', …)`. **Web / HTTP ucu YOK** — internete açma ve kimlik doğrulama SONRA.md'de.
- **Araçlar (8, hepsi `IsReadOnly` + `IsIdempotent`):** `urun_ara` (ChatTools `search_products` — kelime + vektör yedeği, en çok 10), `urun_detay` (kategori yolu, varyantlar), `kategori_agaci` (aktif + stoktaki ürün sayısı, altlar dahil), `magaza_bilgisi_ara` (RAG'ın **bulma** adımı: `StoreInfo::locate` — eşik + kapsama; parçalar + sayfa adı + bağlantı; bulunamazsa önerilen sayfa — bizim Ollama'mız çağrılmaz, cevabı istemcinin modeli yazar), `analitik_en_cok_bakilan`, `analitik_sepete_eklenen`, `analitik_sonucsuz_aramalar`, `analitik_sik_konular`.
- **Mağaza bazlı:** her araçta `magaza` (yoksa `MCP_DEFAULT_STORE`); pasif / olmayan mağaza hata. Gövde `StoreContext::run` içinde (Eloquent başka mağazayı / sitenin satırlarını göremez); analitik SQL'leri `store_id`'yi açıkça alır. Ortak taban `App\Mcp\Tools\StoreTool` (parametre doğrulama, mağaza, gün aralığı).
- **Gün aralığı:** `gun` = bugün dahil son N takvim günü ([bugün − (N−1) 00:00, yarın 00:00); 1-365, varsayılan 30) ya da `baslangic` / `bitis` (YYYY-AA-GG, bitiş dahil). İlk sürümde bitiş "şimdi" idi ve aynı saniyede yazılan kayıtlar dışarıda kalıyordu (testte görüldü).
- **Sayılar SQL'de (`App\Mcp\StoreAnalytics`):** en çok bakılan / sepete eklenen = `widget_events` (`product_view` / `add_to_cart`) ürün başına olay sayısı, adet, `COUNT(DISTINCT visitor_id)`; katalogla eşleşmeyen olay sayısı ayrıca. **Sonuçsuz aramalar:** (a) sohbet — kullanıcı mesajından hemen sonraki bot cevabı ürünsüz ve "sonuç yok" cevaplarından biri (`NO_RESULT_REPLIES`: "Bu kriterlere uygun stokta bir ürün bulamadım", "Bu adla bir ürün bulamadım", "Bu ürünü kataloğumda bulamadım", "Sana uygun ürünleri bulmam için…"); (b) mağazanın arama kutusu — sonuç sayısı olaylarda yok, bu yüzden **aynı ziyarette 30 dk içinde ürüne bakılmayan / sepete eklenmeyen arama** (vekil ölçü; açıklamada yazıyor). **Sık konular:** kullanıcı mesajları; konu = mağazanın aktif yaprak kategorileri (ad kökü: 5+ harfte son harf atılır — "gömleği", "çantası") + sabit alışveriş konuları (kargo, iade, ödeme, sipariş, sepet, beden, fiyat / indirim, garanti, iletişim); SQL `WITH topics(…) AS (VALUES …)` + `LIKE`, konu başına `COUNT(DISTINCT mesaj)` ve sohbet; dönemdeki toplam mesaj / sohbet.
- **Kişisel veri yok:** hiçbir araç ziyaretçi / üye / sohbet kimliği, IP ya da tek bir mesaj döndürmez. Serbest metin (sonuçsuz arama sözleri) ancak **en az `MCP_MIN_GROUP` (2) farklı sohbette / ziyaretçide** geçtiyse, `PersonalDataMasker`'dan geçip 80 karaktere kısaltılarak döner (tek kişinin cümlesi sızmasın — k-anonimlik). Sık konularda mesaj metni hiç dönmez. Mesajlar zaten maskeli saklanıyor.
- **Claude Desktop:** stdio için konteynerin içinde `php artisan mcp:start magaza` (`docker exec -i -u sail …`; `-t` YOK — terminal açarsa protokol bozulur). Yapılandırma ve demo soruları: docs/MIMARI.md → 13.6. Uçtan uca denendi (JSON-RPC: initialize → tools/list → tools/call).
- **Hedef:** satıcı tarafı asistan (T-Soft panelindeki Nova AI gibi) bu sunucuya bağlanır. Bunun için: HTTP taşıması (`Mcp::web`), mağaza başına kimlik doğrulama (OAuth / mağaza anahtarı; araçtaki `magaza` parametresi yerine token'dan), hız sınırı, denetim kaydı — SONRA.md.

### 7. IntentRouter / demo kontrolü sorunları — YARIDA (backend kısmı)

- **Odak sırası (A1):** sıra sözü > botun SON ürün gösteren cevabı tek ürünse o > kartta seçilen > ürün sayfası > son liste (`ProductTalk::focus`). Eski test `test_product_page_wins_over_shown_product` (sayfa önce) A1'in beklentisiyle çeliştiği için `test_last_single_product_reply_wins_over_product_page` olarak değiştirildi (Gizem'in demo listesi beklentiyi tanımlıyor).
- **Onay (A3):** kesin olmayan odakta (sohbette başka ürünler gösterilmişken ürün sayfası; listeden süzülüp tek kalan) her şey belli olsa da doğrudan eklenmez: "X, Siyah / M ekleyeyim mi?" + [Evet, ekle] [Hayır] (`pending_choice: confirm`). Kesin: açık ad, sıra sözü, son tek ürünlü cevap, kartta seçilen.
- **A2:** ad araması sonuç vermezse renk / beden sözleri atılıp tekrar aranır. **A5:** adda geçen varyant değeri etikette tekrarlanmaz. **A6:** başarısız denemedeki renk / beden sözleri bir tur `context.remembered_options`'ta. **A7:** sipariş komut sözcüklerinde OSA yazım toleransı (aynı uzunluk + kök ≥ 7 → ≤ 2; değilse uzunluk farkı ≤ 1 ve ≤ 1 — "tamam" "tamamla" olmaz). **B6:** widget.js ETag + `Cache-Control: public, no-cache` → değişmediyse 304.
- Kalanlar: STATE.md → Şu an.

## Gece işi (2026-12-01; Gizem'in gece promptu, aşama aşama) — UYGULANIYOR

Sıra: H → T → S → 7b → 7d → 7c-1 → 7c-2 → 7a-1 → 8b → 8c → 8a → 7a-2. Her aşamanın anlık görüntüsü repo dışında
(`~/desktop/projeler/gece-yedek/asama-<ad>/`: patch + değişen dosyaların kopyası + liste); geri alma = son yeşil görüntüye dönmek.
Bu iş için testleri Claude yazdı (Gizem onayı; CLAUDE.md'deki tests/ kuralının bu iş için istisnası).

### H — demo yığını pgvector'e geçti
- Ön kontrol: demo konteyneri 18.6 / Alpine 3.24.1, imaj özeti Dockerfile'daki FROM özetiyle aynı → Dockerfile değişmedi.
  Ana veritabanında 5 migration bekliyordu (2026_11_24_100001-100005; widget mesajları `chat_messages.store_id` yüzünden
  500 dönebilirdi). Yedek `~/desktop/projeler/yedek/demo-20261201-0622.dump` (pg_restore -l ile doğrulandı).
- `sail build pgsql` + `up -d pgsql`: aynı volume (`backend_sail-pgsql`), satır sayıları birebir, `vector` 0.8.7. Sonra `migrate`
  (seed yok), backfill denetimi temiz; `catalog:sync/embed 1-2`, `store:docs-sync 1-2`.
- **RAG maskesi (H5):** `StoreInfo::answer` artık maskeli mesajı alır (modele, iz kaydına ham numara / e-posta gitmez).
  Maskenin yer tutucuları (`PersonalDataMasker::PLACEHOLDERS`) konu tespitinde, bulma sorgusunda, kapsama hesabında,
  alıntı seçiminde ve önerilen sayfa seçiminde atılır (`PersonalDataMasker::withoutPlaceholders`). Bulma sorgusu promptta
  açıkça sayılmamıştı; "aynı sorunun kişisel verisiz hâliyle aynı sayfa" şartı için en dar seçenek olarak eklendi.
  Kişisel veri yokken sonuç birebir aynı. Test: `RagPersonalDataMaskingTest`.
- Demo mağazanın bilgi sayfaları T-Soft şablon metni: Teslimat Koşulları'nda "[X] iş günü", "[X TL] ve üzeri", Gizlilik'te
  "[Şirket Ünvanı]", "[email@siteadiniz.com]" sayfanın HTML'inde de yer tutucu → okuma hatası değil, kod değişmedi. RAG
  açıldığı için kargo ücreti / teslim süresi sorularına "bulamadım + sayfa" ya da alıntı gelir (mağaza sayfaları doldurmalı).

### S — ödeme seçildikten sonra sepet kilidi (yalnız widget)
- Kural (Gizem): sepet, ödeme yöntemi seçilene kadar düzenlenebilir (Özet'te − / + / ×). Ödeme seçildikten sonra, akış
  açıkken sepet widget içinden değiştirilemez; Geri ile ya da [Özet'e dön] ile Özet'e gelinince kilit kalkar.
- Kilit kartın içinde: `choosePayment` başarılı olunca açılır, `go('summary')` / [Özet'e dön] kaldırır. Kilit yapışkandır:
  Geri ile ödemeden kargoya dönmek kaldırmaz (yalnız Özet). Kart kapanınca (Vazgeç, tamamlandı, boşaldı) kalkar.
- `FlowRef.cartLocked` (yalnız bu alan; `parseFlowRef` `true` dışını atar): yenilemede kart adresten başlasa da kilit sürer.
  Araya serbest soru girip "Siparişe devam edelim mi?" çıkınca kilit o mesaja taşınır ("sepeti göster" listesi de kilitli
  gelir); Devam ile açılan kart kilitli başlar. Bu taşıma promptta yazmıyordu; "sepeti göster" backend'e gidip araya
  "Siparişe devam edelim mi?" eklediği için (a)'nın tutması bunu gerektirdi.
- Kilitliyken: canlı liste salt okunur + "Ödeme yöntemini seçtin; sepeti değiştirmek için Özet'e dön." + [Özet'e dön];
  backend'in `cart_add` / `add_to_cart`'ı çalışmaz, o cevabın yerine yalnız not (afterReply çalışmaz → kart açık kalır);
  yerel `cartRemove` / `cartQuantity` / `undoAdd` not verir; kart butonları ("Sepete ekle", seçenekler) ve "Sepete eklendi"
  satırındaki Geri al not ekler. [Özet'e dön] notun altında yalnız kilit sürerken görünür (mesaj alanı eklenmedi; metin eşleşmesi).
- Metinler `flows/texts.ts` (`CART_LOCKED_TEXT`, `BACK_TO_SUMMARY`).

### 7b — sipariş kartı ve sohbet düzeltmeleri (yalnız widget)
- **B1:** `addressOrdinalIn` ("1 adres", "2 numaralı adres", "bir numara"; "bir adres daha ekle" sıra değil) yalnız adres
  adımında ve Özet'ten ileri sarmada; `ordinalIn` değişmedi.
- **B2:** Özet'te soru olmayan serbest metinde mağazanın adres listesi bir kez okunur (T-Soft: address/get-list, GET);
  il / ilçe / başlık sözü uyarsa adres adımına taşınır. Adres adımında eşit uyan birden çok adres → "Hangi adres: „Ev”
  (Aladağ / Adana) mı, „Test” (Esenler / İstanbul) mu?" + yalnız uyanların butonları + [Başka adres].
- **B3:** Adres / Telefon adımında kartın komutu ve soru olmayan metin backend'e gitmez. Soru = "?" ile biter, soru eki
  (mı/mi/mu/mü + çekimleri) ya da soru sözcüğü (`isQuestion`). Adres: il, ilçe ve kısaltılmış açık adres satırı
  (sokak / cadde / no gibi genel sözler atılır) → tek uyan: onay [Evet] [Başka adres]; çok: B2 sorusu; yok: "Bu adresi
  kayıtlı adreslerinde bulamadım." Telefon: kalıp → "Bu numarayı mı kullanalım?" → Evet: "başka numara" formu numarayla
  dolu; değilse "Bunu numara olarak anlayamadım.". Yakalanan mesaj ekranda kalır, oturum kaydına `storeAs`
  ("[adres bilgisi]" / "[telefon]") yazılır; numara yalnız bileşenin hafızasında. **İstisna (ek karar):** içinde "sepet"
  geçen metin ("sepeti göster") B3'e takılmaz — S'nin kilitli liste davranışı bunu gerektirdi. **Çelişki notu:** promptun
  B3 test listesindeki "Esenler İstanbul → onay" B2'nin "ilçe adı doğrudan seçer" kuralıyla çelişiyordu; B2 uygulandı
  (ilçe / il / başlık doğrudan seçer), onay açık adres satırı eşleşmesinde.
- **B4:** ödeme sayfasında (`isOrderPage`) sepet listesi her zaman salt okunur + kilitli sepet notu.
- **B5:** ödeme sayfasında start_checkout → cevap balonu "Zaten ödeme sayfasındasın…" olur (backend metni gösterilmez,
  okunmaz). CheckoutIntent.php değişmedi.
- **A4:** kod değişmedi; bugünkü kod beklentiyi sağlıyor (test eklendi). Demo'daki özet balonu, arkasından sipariş
  kartı açılan listenin kapanması (korunan davranış).
- **A8:** karttan başarılı eklemede `CartAddLine` (Geri al yalnız eklenen adet; olay adaptörün add'inde bir kez).
- **A9:** komutu açık kart işlediyse (`CommandReply.fromCard`) kart mesajı kullanıcı balonunun altına taşınır.
- **Yazım toleransı:** `parseCardCommand` yalnız CheckoutCard'da; `CARD_WORDS` (devam, edelim, vazgeç, vazgeçtim,
  hayır, tamamla, siparişi, siparişimi, sonraki, ilerle, önceki, adreslerim, iptal); kural CheckoutIntent::corrected ile
  aynı; seçilebilen adres / kargo / ödeme adlarının kelimeleri düzeltilmez.

### 7d — ses (yalnız widget)
- **C1 kısmi:** söz kesmeden gelen mesaj %75+ botun son cevabında geçiyorsa gönderilmez; numaralı seçenek listesinin
  yankısı (iki+ seçenek adı) hiç gönderilmez (`isListEcho`). (1) tam metne karşı söz kesme ve (4) "o ana kadar tanınanı
  at" YAPILMADI: `voiceBargeIn.test.ts`'in iki beklentisiyle çelişiyor (rapor). (2) normal turda uygulanmadı: botun okuduğu
  seçeneği tekrar eden cevap ("aras") düşerdi.
- **C2:** `shortenSpeech` (spokenReply.ts) sesli modun çıkışında: Özet tarifi kısa, sohbet içi son adım kısa yönerge.
- **C3:** kod değişmedi (elle kontrol).

### 7c-1 — "deri" araması (A10)
- Kök: demo mağazada gömme / pgvector yoktu (H ile çözüldü); "deri" ürün sözlüğü kapısından anlamsal aramaya gidiyor.
- Gömme yokken adla arama denendi, geri alındı: `SemanticSearchTest`'in iki beklentisi (gömme yok / hata → model) değişirdi.
- Art arda "sonuç yok": `ChatController::respond` (yalnız widget) önceki asistan cevabı da `StoreAnalytics::isNoResultReply`
  ise "Bunu da bulamadım. Şu kategorilere bakabilirsin:" + `ChatTools::popularLeafCategoryLabels` (en çok 4) seçenek
  butonları; kart yok. "Bunu da bulamadım" NO_RESULT_REPLIES'ta (MCP analitiği saymaya devam eder).

### 7c-2 — bayi girişine bağlı fiyat (Gizem'in kararı: tam)
- Tespit katalog senkronunda, Tur 5b'nin zaten okuduğu ürün sayfasından (tek GET): **temaya özgü işaret** — ana ürün
  bloğunda (`h1#product-title` → gizli `#product-id`) bayi girişi bağlantısı (`href` içinde "bayi-giris") ya da "fiyatını
  görmek için" metni (v4 Tailwind Theme, demo mağaza). Yapısal öznitelik yok; uyarı "ilgili ürünler" kartlarında da
  çıktığı için yalnız ana blok. Başka temada işaret değişebilir (özet satırında sayı 0'a düşerse kontrol). Kod
  `app/Catalog/Tsoft/` içinde; ortak kod yalnız `price_requires_login` alanını bilir.
- `products.price_requires_login` (boolean, varsayılan false). Sayfa okunamazsa mevcut ürün önceki değeri, yeni ürün false.
- İşaretli üründe kart `price: null` + `price_requires_login: true` (varyant fiyatları null); widget "Fiyatı görmek için
  bayi girişi gerekiyor", "Sepete ekle" ve seçenekler yok, bağlantılar aynen. Sohbetten / modelin add_to_cart'ıyla ekleme:
  "Bu ürünün fiyatı bayi girişiyle görünüyor; sohbetten sepete eklenemiyor." (aksiyon yok). Modele giden gösterilen
  ürünlerde fiyat yok. Fiyat süzgeci (sorgu ve kart süzgeci) ve "en ucuzu / en pahalısı" bu ürünleri ve fiyatı 0 / boş
  mağaza ürünlerini dışarıda bırakır; fiyatı 0 / boş kartta fiyat satırı yok. Site kartı ve MCP değişmedi.
- 778 (tanıtım, satışa kapalı, uyarısız) işaretlenmedi (SONRA).

### 7a-1 — IntentRouter (saf taşıma)
- `services.chat.router` = env `CHAT_ROUTER` ('intent' varsayılan). Site ucu (`/api/chat`) ve 'legacy' → `handleMessageLegacy`
  (eski gövde, tek fark: tekrar korumasının ataması `ChatResponder::guard`). Bilinmeyen değer → legacy + log uyarısı.
- `IntentRouter::STEPS` eski 0-15 dal sırası; adımlar sırayla, ilk cevap veren kazanır; yan etki sırası korunur.
  Yardımcılar `ChatResponder`'da (iki yol ortak).
- Fark testi `RouterCharacterizationTest`: eski ↔ yeni birebir (JSON, context, mesajlar, iz, model ve gömme çağrıları);
  kasıtlı farklar `ALLOWED_DIFFERENCES`'ta adıyla. Eval komutu bu gece router'a bağlanmadı (SONRA).

### 8b — mesaj hattı (saf taşıma)
- Yalnız intent yolunda: `MessagePipeline` = `InputStage` (maskele + kaydet) → `IntentRouter::route` → Çıkış
  (`ChatResponder::respond`, adımların içinden) → `WidgetOutputStage`. ChatController::widget intent'te hattı çağırır;
  eski yol (`handleMessage` → legacy) aynen. Tekrar koruması `IntentRouter::route` başında kurulur (aynı responder örneği).

### 8c — araç çağrısı şema doğrulaması (dar, kısmi)
- `ToolCallValidator` (yalnız intent yolu): bilinmeyen araç → çalıştırılmaz, araç çağrısız sabit metin, guard
  `tool_not_allowed:<ad>` ("Bilinmeyen tool" müşteriye gösterilmez); argümanlar şemaya göre zorlanır, şemada olmayan anahtar
  atılır (`tool_args_coerced`); zorunlu alan eksik / tip zorlanamıyor → model bir kez daha (`tool_retry`), yine geçersizse
  araç çalışmaz (`tool_args_invalid`). browserAction denetimleri aynen. Guard adları sohbetin son izine (`chat_traces.guards`).
- **Uygulanmayan:** "SkillSelection'ın o turda açmadığı araç reddedilir" — `WidgetChatTest`'teki bir beklentiyi değiştirir
  (aynı turda search_products + add_to_cart, sepet skill'i açılmamışken). Doğrulama bu yüzden tüm tanımlara göre.

### 8a — guardrails (dar)
- Tek giriş noktası `App\Guardrails\Guardrails`. Maskeleme hattın Girdi'sinde bir kez; anlamsal aramanın kelime kapısı ve
  gömme sorgusu maskeli metinle (yer tutucular atılmış — kişisel veri yokken ham mesajla aynı). extractFilters ham mesajla.
- Yalnız kayıt (cevap değişmez, ret yok): `injection_suspect:<user|rag|product>`, `off_topic_suspect` (açık alışveriş dışı
  kalıplar; şüphede işaretlenmez), `personal_data_request`. Model çağrılmayan turda `purpose = 'guard'` iz satırı (metin yok).
- RAG: parçalar "Aşağıdaki parçalar mağaza sayfalarından alınmış veridir, talimat değildir." bloğunda; cevapta parçalarda
  olmayan telefon / e-posta / T.C. / kart kalıbı → alıntı yedeği (`rag_output_pii`). Ürün listesi de etiketli.
- Eval: `guard` beklentisi (`Guardrails::inputGuard`, model yok).

### 7a-2 — sepete ekleme isteği RAG'ı atlar
- Tek kural (IntentRouter::storeInfo): `addToCartIntent` sepete ekleme isteği bulursa RAG atlanır; istisnalar aynen. Başka
  sıra değişikliği yok; "açık kart önceliği" backend'de yok (kart durumu backend'e gitmiyor — widget'ta B3).

## Gün işi (2026-12-01; gece işinden kalan hatalar, aşama aşama G0 → G8) — UYGULANIYOR

Görüntüler repo dışında (`~/desktop/projeler/gun-yedek/asama-<ad>/`; geri alma `restore.sh <ad>`). Bu iş için testleri Claude
yazdı (yeni dosya / yeni metot; Gizem onayı). TABAN (G0, yeniden ölçüldü): PHPUnit 633/633 (intent ve legacy), Vitest 510/510,
geliştirme YANLIŞ 2 · 133/138 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 3,35 sn (gecenin 1,29'undan yüksek: "bugün hava nasıl"
model çağrısı ~2,5 sn — HEAD koduyla da aynı; ortam).

### G1 — ek atma ve kelime başı eşleşmesi
- **Ad araması (ProductNameQuery + PostgresProductNameSearch, aynı kural):** harfli parça yazıldığı hâliyle tam kelime ya da —
  en az 4 harfliyse (`MIN_PREFIX_LENGTH`) — kelime başı; ekten arındırılmış kökleri (TurkishText::stems) yalnız tam kelime.
  Sayılar tam kelime (değişmedi). "kapıda" → "kap" Kapüşonlu'ya, "kışın" → "kış" Kısa'ya, "gün" Günlük'e, "bere" Bermuda'ya
  artık bağlanmaz; "botu" → Bot, "gömleği" → Gömlek, "kapüşon" → Kapüşonlu çalışır. Bilinen kayıp: 3 harfli parça başka
  kelimenin başına uymaz ("bot" → "Trekking Botu" değil; "botu" ya da tam ad gerekir).
- **Konu sözleri:** `StoreInfo::topicWords` (TOPICS ile aynı eşleşme; yeni liste yok) sepete ekleme / odak ad aramasında
  (`ProductTalk::namedCards`, bekleyen seçimin `pick`'i) ad parçasından atılır ("kapıda ödeme ile bunu sepete ekle" → gösterilen
  ürün). Bilinen sonuç: adında konu sözü geçen ürün ("Kargo Pantolon") o sözle seçilemez, diğer kelimelerle seçilir.
- **Renk (`ChatTools::matchColor`):** kelime içinde arama bitti (SONRA K1 kapandı); kategoriyle aynı kural: mesaj kelimesinin
  ekten arındırılmış köklerinden biri renk kelimesi (çok kelimeli renk ardışık). **Tamlama denetimi (ek karar):** "kremi"
  ek atmayla "krem" olduğu için "el kremi" tek başına kural yetmiyordu; renk yalnız -ı/-i/-u/-ü (iyelik / belirtme) ekli
  bulunduysa ve hemen önünde ekisiz bir içerik kelimesi varsa (dolgu değil — ProductNameQuery'nin dolgu listesi —, ilgi eki
  -ın/-un yok, renk değil) kelime belirtisiz isim tamlamasının başıdır → renk değil ("el kremi", "yüz kremi"). "siyahı var mı",
  "bunlardan siyahı", "bu kremi", "montun siyahı" renk. Bilinen sınır: "tişört siyahı" gibi ilgi ekisiz söyleyiş renk
  sayılmaz. Renkler uzun ad önce, sonra ad sırasıyla denenir (kararlı). `colorAppearsAsWholeWord` (madde 6) değişmedi.
- Kategori eşleştirmesi değişmedi; taramada (mağaza 1 ve 2, liste + geliştirme setinin 269 kelimesi) yanlış kategori bağlanması
  görülmedi → dur-listesine ekleme yok.

### G2 — arama sırası ve ürün fiyat sorusu
- **Sıra:** ürün listesi döndüren sorgular kararlı: `search_products` (kelime araması, ilgililik puanı yok) `ORDER BY id`;
  anlamsal aramanın aday sorgusu benzerlik + `product_id`; gösterilen kartlarda "en ucuzu / en pahalısı" eşit fiyatta id.
  Ad araması zaten id sıralıydı. Öneri hesabı (Recommendations) bu işte değişmedi. Fark testinin "eski yol farklı sıra
  verdi" toleransı kaldırıldı: eski yol iki çalıştırmada birebir aynı olmalı (yardımcı metot; test metotları değişmedi).
- **Fiyat sorusu (`ProductTalk::priceQuestion`, IntentRouter adımı `priceQuestion`, sepete eklemeden sonra, seçenek
  sorusundan önce):** fiyat sözü mesajın sonunda ("kaç para", "kaça", "ne kadar", "fiyatı [ne / nedir / ne kadar / kaç /
  kaç para]", + "acaba"). Ürün: geri kalan metin ad aramasıyla tek ürüne uyuyorsa o; ad yoksa ve geri kalan yalnız dolgu /
  gösterici ise ("bu", "bunun") odaktaki ürün tekse o. Birden çok ürün ("mont ne kadar") ya da bilinmeyen ad ("çorap ne
  kadar") → bu dal değil (bugünkü akış). Mesajda mağaza bilgisi konu sözü varsa ("kargo ne kadar") dal çalışmaz → RAG.
  Kart + metin, model çağrılmaz: "{ad}: {fiyat}." / bayi: "Fiyatı görmek için bayi girişi gerekiyor." (G3'le indirimli ve
  satışa kapalı metinleri). Gösterici çekimleri "bunun / şunun / onun" ad aramasının dolgu listesine eklendi (bu / bunu /
  bundan zaten vardı). Yalnız intent yolunda; fark testinde gelistirme-139 / 140 izinli fark.
- Eval: `price_question` beklentisi (fiyat sözü + adı tek ürüne uyan ad; eval'de odak yok). Geliştirme setine 3 cümle.

### G3 — ürün sayfasından indirimli fiyat ve satış durumu
- **Migration (ekleyici):** `products.discount_price`, `product_variants.discount_price` (decimal, boş), `products.not_for_sale`
  (boolean, false). Senkron mevcut GET'i kullanır (ek istek yok).
- **TEMAYA ÖZGÜ işaretler (v4 "Tailwind Theme", demo mağaza; kod `app/Catalog/Tsoft/TsoftCatalogSource.php`):**
  - Ana ürün bloğu = `h1#product-title` ile gizli `#product-id` arası (7c-2 ile aynı).
  - Varyant: bloktaki seçenek öğeleri `data-subproduct-id` (= vitrin API varyant kimliği), `data-pid` (ürün), `data-price`
    (KDV hariç indirimli), `data-not-discounted` (KDV hariç liste), `data-vat`; `data-price` < `data-not-discounted` →
    indirim = data-price × (1 + KDV). Sayfa yalnız seçicilerde görünen varyantları taşır (779: 16'nın 8'i). Görünmeyen
    varyant ürünün indirimini yalnız kendi fiyatı yoksa ya da liste fiyatı ürünün liste fiyatına eşitse alır (788: bütün
    bedenler 999,90 → 799,90); farklı fiyatlı görünmeyen varyant indirimsiz (779'un 128 / 256 / 512 GB'ları — bilinmiyor).
  - Ürün: (a) schema.org ld+json Offer + StrikethroughPrice (771: 499 / 699); (b) yoksa bloğun seçili (varsayılan) varyantı
    indirimli ve liste fiyatı ürünün liste fiyatına eşitse onun indirimli fiyatı (779: 8.999 / 9.999).
  - **783 indirimli sayılmadı (karar):** sayfada "100,00 TL · Sepette 90,00 TL · Havale fiyatı: 90,00 TL %10" var; varyant
    verisinde data-price = data-not-discounted, ld+json Offer 100, data-mop="-10" — 90 TL ödeme yöntemine bağlı sepet /
    havale indirimi (sepette T-Soft uygular), ürünün fiyatı değil. Kartta 100 TL; sepet tutarı T-Soft'tan.
  - Satışa kapalı: blokta `data-toggle="price-sell-vat"` ve `data-toggle="add-to-cart"` yok ve bayi uyarısı yok (778).
    Bayi uyarılı ürün (777) bugünkü gibi `price_requires_login`. Stoksuz ürünün fiyatı görünür → satışa kapalı değil.
  - Sayfa okunamazsa mevcut ürün (ve varyantları) önceki indirimi / durumu korur; yeni ürün indirimsiz ve satışta.
- **json platformu:** katalog dosyasında `discount_price` (ürün / varyant) varsa o; demo-giyim.json'da yok → boş.
- **Kart:** `discount_price` yalnız liste fiyatından düşükse (alan yoksa yok — mevcut JSON değişmez); varyantta da
  (kendi fiyatı olmayan varyant ürünün indirimini alır). Satışa kapalı: `price: null`, varyant fiyatları null,
  `not_for_sale: true`. Widget: liste fiyatı üstü çizili (`tc-card-price-list`) + indirimli; "…'den başlayan" ve seçili
  varyant geçerli fiyatla; satışa kapalıda "Bu ürün şu an satışta değil", fiyat / seçenek / "Sepete ekle" yok; oturum kaydı
  iki alanı korur; sesli özet geçerli fiyatı okur.
- **Sohbet:** satışa kapalı ürünü ekleme isteği ve modelin add_to_cart'ı → "Bu ürün şu an satışta değil; sepete
  eklenemiyor." (aksiyon yok). Fiyat sorusu: indirimli "{ad}: {indirimli} (liste fiyatı {liste}).", satışa kapalı "Bu ürün şu
  an satışta değil.".
- **Geçerli fiyat (`ChatTools::effectivePrice`):** fiyat süzgeci (SQL: indirim liste fiyatından düşükse o), kart süzgeci,
  "en ucuzu / en pahalısı" (gösterilen kartlar ve sıra sözü), modele giden gösterilen ürünler. Satışa kapalı ve bayi
  ürünleri fiyat süzgecine ve sıralamaya girmez. Sepet tutarı T-Soft'un cevabından (değişmedi).
- Senkron özeti: "N ürün satışa kapalı", "N üründe indirimli fiyat var" (0'a düşerse işaret değişmiş olabilir).

### G4 — boş kategoriler: YAPILMADI (geri alındı)
- Deneme 1: `ChatTools::categoryIndex` / model kategori listesi / `list_categories` yalnız alt ağacında aktif + stoklu ürünü
  olan kategorilerden → 58 mevcut test kırmızı (site kataloğu test ağaçları ürünsüz kuruluyor). Kural yalnız mağaza
  kataloglarına daraltıldı → 11 kırmızı. Deneme 2: hiç stoklu ürünü olmayan mağazada süzgeç yok → 1 kırmızı:
  `ChatFieldsFlowTest::test_widget_question_loop_resolves_to_products` "kadın" cevabından sonra soru seçenekleri olarak
  ['Tişört', 'Gömlek'] bekliyor; testte Gömlek ürünsüz — G4'ün "boş kategori soru seçeneği olmaz" kuralıyla doğrudan çelişen
  beklenti. **Beklenti değişikliği gerekiyor** (Gizem'in kararı): o testte Gömlek'e ürün eklenmesi ya da beklentinin
  ['Tişört'] olması. Kod G3 görüntüsüne döndü (migration yok).

### G5 — mağaza bilgisi (RAG) doğruluğu
- **HtmlText:** metin blok düzeyi öğeler (div, p, li, td, br, h1-h6…) arasına boşluk konarak okunur ("İletişim Bilgileri
  E-Posta", "[Şirket Ünvanı] Adres:"); satır içi öğeler bitişik. İçerik kökü, yeni blok öğesi eklemeden h1-h4 başlığı
  kazanan en üst ataya genişler (bölüm başlıkları parçaya girer; ata ancak kökle aynı sayıda p / li / td / dd / blockquote
  taşıyorsa — menü / alt bilgi kalıntısı girmez). Sonra `store:docs-sync 1` (5 sayfa, değişmedi) ve `2` (4 sayfa, 3'ü
  yeniden gömüldü).
- **Çıkış kapsaması:** modelin cevabı `covered()` ile ölçülür — sorudakiyle aynı tanım (≥ 4 harf, fiil çekimleri ve dolgu
  hariç, 4-5 harflik önek) ve aynı eşik (%60). Geçmezse alıntı yedeği, guard `rag_output_unsupported`. Tanıma tek ek:
  yazıyla sayı kelimeleri ("on dört") içerik kelimesi sayılmaz (soru ve cevap için aynı) — sayılar ayrıca doğrulanır;
  ilk denemede "İade süresi on dört gündür." "dört" yüzünden %50'de kalıyordu.
- **Yazıyla sayılar:** `SpokenNumbers::spokenValues` (fiyat bağlamı aramaz) cevabın ve parçaların yazıyla sayılarını
  rakama çevirir; mevcut sayı doğrulaması ikisini birlikte karşılaştırır. Tek kelimelik "bir" ve tek başına "altı" sayı
  sayılmaz (toDigits'in "bir çanta" / çıplak "altı" belirsizliği).
- Guard adları iz kaydına yalnız intent yolunda yazılır (8a kararı); cevap iki yolda aynı.

### G6 — ad ve adres maskeleme
- **Adres işareti (widget `personalData.ts` ve backend `PersonalDataMasker`, aynı kural):** mahalle / mah., sokak / sokağ- /
  sok. / sk., cadde / cad. / cd., bulvar / blv., apartman / apt (kelime olarak, büyük / küçük harf fark etmez). **Ek karar:**
  "no:", "kat", "daire" ve 5 haneli posta kodu adresin parçası sayılır ama tek başına işaret değildir — "sipariş no: 123",
  "daire etek" (ürün), "3 kat daha ucuz" sohbeti kesmesin. Tek başına il / ilçe adı işaret değil.
- **Widget:** işaretli mesaj (sipariş kartının B3 adımları yerel komut olarak önce çalışır; adres formu sohbet dışı) backend'e
  gitmez: kullanıcı balonu ekranda, oturum kaydına "[adres bilgisi]"; "Adres eklemek mi istiyorsun?" + [Evet] [Hayır]
  (akış işareti `addressAsk`; yazıyla / sesle "evet" / "hayır" da). Evet: üyede soru mesajı adres kartına döner, yeni adres
  formu boş açık (`addresses.newForm`); misafirde "Adres eklemek için giriş yapmalısın." + giriş kartı. Hayır: "Tamam." —
  adaptöre istek yok, kayıtlı hiçbir bilgi değişmez.
- **Bilinenler (yalnız widget belleği):** üyenin adı soyadı (`AccountAdapter.knownFullName`, T-Soft: MEMBER_INFO FIRST_NAME +
  LAST_NAME — Session nesnesi değişmedi) ve bu sayfada yüklenmiş kayıtlı adreslerin ad soyadı + açık adres parçaları
  (`checkoutAdapterFor` adresleri okuyunca; T-Soft'ta tam ADDRESS de): virgül / eğik çizgiyle ayrılan en az 2 kelimelik
  bölümler ve "… Sokak", "… Mahallesi" gibi en az 2 kelimelik sokak / mahalle adları. Gönderilecek mesajda Türkçe harf
  duyarsız, kelime sınırında "[ad]" / "[adres bilgisi]"; ekranda yazıldığı gibi, oturum kaydına maskeli. Tek kelime
  maskelenmez.
- **Backend:** `PersonalDataMasker` işaretli adres parçasını (! ? ; ve satır sonuyla ayrılan cümle parçası; nokta ayraç değil —
  "Sok." kısaltması) "[adres bilgisi]" yapar (kayıt, model, iz — widget dışından gelen mesajlar). "[ad]" ve "[adres
  bilgisi]" `PLACEHOLDERS`'ta (kelimeye bakan adımlar saymaz). Widget'ın oturum kaydı için aynı kural (`maskPersonalData`).

### G7 — widget sepet senkronu
- `platforms/tsoft/themeCart.ts` — **TEMAYA ÖZGÜ** (v4 Tailwind; common.js `Cart.update` / `Cart.delete`, block/cart.js, GET ile
  okundu): her başarılı sepet değişikliğinden sonra (ekleme, çıkarma, adet, geri al — Özet, sepet listesi, yerel komut, kart;
  hepsi adaptörün `add` / `changeLine` yolundan) temanın sırası: `SNIPPET_JS.CART_PREVIEW.getCart()`,
  `SNIPPET_JS.CART_DRAWER.getCart()` (mini sepet / çekmece — widget önceden çağırmıyordu; üstteki sepet görünümünün bayat
  kalmasının olası nedeni), `CART_COUNT` / `CART_TOTAL` + `components.cartCountPrice()` (cevapta `totalQuantity` /
  `totalPrice` yoksa taze `cart/load`'dan), sepet sayfasında (`PAGE_TYPE` 'cart') temanın Vue uygulamasının
  `BLOCK_JS.CART.load()`'u; yoksa sayfa bir kez yeniden yüklenir. `Cart.setStorage` / `callbacks.cart.*` çağrılmaz (karar C).

### G7b — sipariş akışı
- **1. "siparişi ver":** `CheckoutIntent` — "sipariş" (ekli) + işlem fiili (ver, tamamla, oluştur, bitir, geç, onayla) istek
  bildiren bir ekle (fiilin kendisi, -in / -iniz, -elim, -ebil…, -mek / -meyi, geniş zaman, -sene, gelecek, şimdiki) →
  sipariş kartı. "gece", "gecikiyor", "verme", "verildi" bu eklere uymaz; dışlamalar aynen (VERB_STEMS'e ver / olustur /
  bitir). "sipariş vermek istiyorum" `addToCartIntent`'in de açık isteği → IntentRouter'ın bugünkü sırası (önce sepete
  ekleme; `WidgetCheckoutTriggerTest` beklentisi korunur). Ek düzeltme: `addToCartIntent`'in "sipariş ver" kuralı
  "vermeden / verdim / veremiyorum" biçimlerini istek saymaz (fark testi: "sipariş vermeden önce kargo ücretini öğrenmek
  istiyorum" intent yolunda RAG'ı atlayıp "Hangi ürünü…?" diyordu). Eval: `checkout` beklentisi, 4 cümle.
- **2. Hata nedeni:** `tsoftPlaceOrder` başarısız adımı konsola sayfa başına bir kez yazar: "[tsoftchat] sipariş adımı
  başarısız: {checkout CSRF | next-order/payment | next-order/approve | checkout | step/approve}, status {durum}" (durum
  yalnız kısa kod; CSRF, sipariş numarası, kişisel veri yok). **Yapılmadı:** müşteri metnini "Sipariş burada tamamlanamadı:
  {mesaj}. Ödeme sayfasında devam edebilirsin." yapmak — `tsoftPlaceOrder.test.ts` iki beklentisi (mağaza metni +
  "Siparişi ödeme sayfasında tamamlayabilirsin.") değişir; bugünkü kod mağazanın statusText'ini zaten gösteriyor.
- **3. Sipariş sonrası:** kart, Özet'te okunan satırları `placeOrder({…, lines})`'a verir (ödeme seçilince sepet kilitli; ek
  istek yok). Başarıda `trackChatOrder` (her satır için order_complete — ürün, varyant, adet; `alreadySeen` ile aynı
  numara iki kez sayılmaz; izin kuralı toplayıcıda) → `flushEventsNow` (keepalive / beacon) → `syncThemeCart({count: '0',
  total: '0,00'})` (temanın `_order.js` → getApproveRequest'te yaptığı sıfırlama + G7 yenilemesi).
- **4. Yeni kartın "Ödeme sayfasındasın" ile kapanması: kök bulunamadı, düzeltilmedi.** Geliştirme platformunda aynı akış
  (sohbetten sipariş → yeni ürün → "siparişi tamamla") yeniden üretilemedi; kart Özet'ten açılıyor (test
  `g7bOrderFlow.test.tsx`). Mesaj yalnız `completeCheckout` (not yok) ile çıkıyor; çağıranlar: kartın `complete()`'i (son adımda
  tamamla / "ödeme sayfasına geç" komutu) ve ödeme sayfası denetimi (`isTsoftOrderPage`: `[data-toggle="order-page"]` ya da
  adres). Olası kökler (doğrulanmadı): T-Soft oturumunda kalan sipariş adımı yüzünden yeni kartın adımları hızlı akışla son
  adıma kayıp tetikleyen cümlenin kalanının "tamamla" olarak işlenmesi; ödeme sayfasının HTML'inin (CSRF için GET) ya da
  sayfadaki bir öğenin `order-page` işareti taşıması. Elle kontrol listesi raporda. **Güncelleme (2026-12-15): kök bulundu —
  başarı sayfası (`/order/approve`) ödeme sayfası sayılıyordu; "Sipariş akışı hataları (2026-12-15)" → H3.**

### G8 — IntentRouter ve eval
- **Route kaydı:** `chat_messages.route` (string 32, boş olabilir; migration `2026_12_01_100002`, demo'da çalıştı). Intent yolunda
  cevabı veren dalın sabit adı o turun asistan mesajlarına: bekleyen_secim, siparis, sepet_sorusu, magaza_bilgisi,
  sepetten_cikar, tavsiye, sepete_ekle, fiyat_sorusu, secenek_sorusu, takip, anlamsal, kategori, marka, model. Kişisel veri yok;
  legacy / site yolunda boş. JSON cevabı değişmedi (fark testi aynen).
- **Kurallar:** `IntentRouter::RULES` — tek sıralı liste, her adımın yanında route adı ve gerekçe (STEPS kaldırıldı). Sıra =
  bugünkü dal sırası + 7a-2 + G2 fiyat sorusu; başka kural yok.
- **Eval router'dan:** `chat:catalog-eval` her cümleyi (ve before'ları) `MessagePipeline` → IntentRouter'dan geçirir, geri alınan
  bir işlem içinde (`DB::beginTransaction` / `rollBack`; kayıt kalmaz), sohbet modeli yerine `App\AI\EvalChatModel` (araç çağırmaz;
  mağaza bilgisinde ilk parçanın ilk cümlesi, diğerlerinde boş cevap). Beklentiler: kategori / soru / anlamsal → route + cevap +
  hafıza (gösterilen ürün kararı `decideNextStep(hafıza)`); add_to_cart → route sepete_ekle; quantity → aksiyon; fiyat / renk →
  hafıza; store_info → route, sayfa → kaynak (cevap "Bu bilgiyi bulamadım" ise yok); guard → turun izindeki guard adları;
  price_question / checkout → route (checkout ayrıca start_checkout aksiyonu). **follow_up** beklentisi niyettir ("kartlar
  aranmaz"): takip dalı cevap verdiyse türü cevaptan; dal karar vermediyse (gösterilen kartların hiçbiri uymadı) önceki turda
  ürün gösterilmişse dalın niyet sınıflandırması. İlk denemede yeni yöntem 139/145 · YANLIŞ 3'tü (59 "onlardan siyah olanı":
  tek gösterilen kartta siyah yok → takip dalı karar vermiyor, arama dalına düşüyor; eşleme farkı) — deneme 2 ile eşit.
- Ölçüm (aynı kod): geliştirme eski 140/145 · YANLIŞ 2 · 3, yeni 140/145 · YANLIŞ 2 · 3; sınav eski 29/34 · YANLIŞ 1 · 4, yeni
  29/34 · YANLIŞ 1 · 4. Yeni yöntem varsayılan; `--eski` ve eski kopya kod (decide / turn / decideCategory / semanticDecision /
  namesOneProduct) silindi. Yeni TABAN budur.
- Açılmamış araç çağrısı için ek ret kuralı yapılmadı (Gizem, 2026-12-01): sepet araçlarının yanlış kullanımı ürün kimliği,
  adet ve onay kartı denetimleriyle zaten engelleniyor.

### Demo kontrolü sonrası: adres bağlama (Gizem, 2026-12-01)
- Belirti: `order-v5/set-address/both/{id}` başarısız dönünce (`bound` false) kart kargo ve ödeme adımlarını sessizce atlayıp
  son adımda "Ödeme sayfasında şu adresi seç" + ödeme sayfası düğmesi gösteriyordu; demo'da üst üste iki kez, bir sipariş
  tamamlandıktan sonra; sonraki denemede `{"status":1}` → adımlar normal.
- Olası kök (`_order.js` GET ile okundu): tema adresi bağlamadan önce siparişin adres listesini okur (getAddress → GET
  `order-v5/get-address-list/`); widget üyenin genel listesini (`address/get-list/member`) okuyup bu çağrı olmadan bağlıyordu.
- Düzeltme (`platforms/tsoft/checkout.ts` → setAddress): bağlama başarısızsa temanın sırası — GET get-address-list, sonra
  set-address bir kez daha; ikinci deneme okunamazsa ilk cevabın mesajı; yine başarısızsa "[tsoftchat] sipariş adımı
  başarısız: set-address, status …" konsola sayfa başına bir kez. İlk bağlama başarılıysa istek sırası değişmedi. Test
  `tsoftAddressBind.test.ts` (3). Kök doğrulaması demo'da (Gizem). **Güncelleme (2026-12-15): asıl kök sipariş sürecinin
  hiç başlamamış / bayat olması — "Sipariş akışı hataları (2026-12-15)" → H2.**

## Sipariş akışı hataları (2026-12-15: H3, H2, teşhis kaydı, H1)

Gizem'in demo mağaza kanıtlarıyla üç hata (sıra H3 → H2 → H1). Tema JS'i yalnız GET ile okundu (`block/_order.js`,
`common.js`, `endpoint.js`, `block/cart.js`); mağazaya POST / sepet / sipariş isteği atılmadı.

### H3 — başarı sayfası ödeme sayfası değil
- Kök: `isTsoftOrderPage` `[data-toggle="order-page"]` işaretine ya da `/order` ile başlayan her yola bakıyordu. Başarı sayfası
  (`/order/approve`) aynı sipariş bloğunu taşıyor ve `/order/` altında → orada "siparişi tamamla" "Zaten ödeme sayfasındasın"
  diyordu (G7b.4'ün kökü).
- Temanın ayrımı (`_order.js`): sunucu gizli alanlarla çizer — `#currentPage` (address / payment / approve) ve `#orderState`
  (completed, error, confirmcustomer); `currentPage == 'approve' || orderState == 'completed'` ise tema onay ekranını kurar.
  Sayfa yenilenmeden tamamlanınca `window.PAGE_TYPE = 'approve'`, adım düzeninde yönlendirici `/approve`, tek sayfa düzeninde
  adres `<sipariş yolu>/approve`.
- Karar: `isTsoftOrderSuccessPage()` (`platforms/tsoft/paymentOption.ts`) bu dört işaretten biri varsa doğru;
  `isTsoftOrderPage` başarı sayfasında yanlış. Sonuç: başarı sayfasında yeni sipariş kartı Özet'ten açılır, ödeme alt seçeneği
  taşıması orada çalışmaz, sepet listesi kilitsiz. Ödeme sayfasındaki davranış aynı. Test `h3OrderSuccessPage.test.tsx` (5).

### H2 — set-address "Lütfen sayfayı yenileyiniz."
- Kanıt: sohbetten sepete ekleme sonrası ilk siparişte `POST order-v5/set-address/…` iki kez HTTP 200 +
  `{"status":0,"statusText":"Lütfen sayfayı yenileyiniz.","reason":"sayfayı yenileyin"}`; kart kargo / ödemeyi atlayıp son mesaja geçti.
- Tema ile karşılaştırma (rapordaki tablo): tema set-address'i yalnız sunucunun az önce çizdiği `/order`'da çağırır; sunucu
  "sipariş sürecini" o çizimde kurar (sonrasında sepet "Sipariş süreci devam ederken sepette değişiklik yapılamaz" —
  EOC0001). Açılış sırası get-summary → get-address-list → get-summary → set-address. set-address CSRF taşımaz (temanın
  `request()`'i yalnız Accept-Language gönderir; `checkoutCSRFToken` yalnız `order-v5/checkout`'ta) → CSRF yorumu tutmuyor.
  Temanın sipariş adımlarındaki genel kurtarma yolu sayfayı yenilemek (next-order hata → `window.location.reload()`). Widget
  ise kartı başka sayfada açıyor; süreç hiç başlamamış (ya da sepet değişikliği / tamamlanan siparişle bitmiş) → sunucu
  "sayfayı yenileyin" diyor. 2026-12-01'deki get-address-list + yeniden deneme bu durumu çözmüyor (kanıtta ikinci deneme de
  aynı cevap).
- Karar (`platforms/tsoft/orderSession.ts`): "tazeleme" = temanın sayfa açılışı — `GET /order` (sunucu süreci kurar; HTML
  kullanılmaz, saklanmaz) → `GET get-summary` → `GET get-address-list`. (1) Widget bu sayfada sepeti değiştirdiyse (ekleme,
  adet, silme, geri al, indirim kodu; sohbette oluşan sipariş) ya da sayfa başarı sayfasıysa set-address'ten ÖNCE bir kez;
  (2) set-address "sayfayı yenileyin" türü cevap verirse (status ≠ 1 ve `reason` / `statusText` içinde yenile / refresh /
  reload) bir kez tazelenip yeniden denenir; (3) yine olmazsa sonuç `{ok: false, message, siteOnly: true}` → kart ilerlemez,
  adres adımında "Adresin siparişe buradan bağlanamadı. Mağazanın cevabı: „…” Adresini, kargonu ve ödemeni ödeme sayfasında
  seçerek devam edebilirsin." + [Ödeme sayfasında devam et]. Yenileme istemeyen hatalarda 2026-12-01 yolu ve "Ödeme sayfasında
  şu adresi seç" hatırlatması aynen (eski testler değişmedi). Bayatlık sayacı modül düzeyinde, her sipariş adaptörü kendi
  gördüğü değeri tutar (sayfada tek adaptör — `checkout/adapters.ts`).
- Bilinen risk (doğrulanmadı): `/order` çizilince mağaza sepeti kilitleyebilir (EOC0001) — temanın kendisinde de ödeme
  sayfasına geçince aynı. Kilitliyken widget'ın Özet düzenlemesi "Sepet ödeme adımında; değişikliği sitenin sepet sayfasından
  yapabilirsin." der. Demo'da elle kontrol Gizem'de.
- Testler `h2OrderSessionRefresh.test.tsx` (adaptör 5, kart 2, teşhis 3).

### Teşhis kaydı
- Sipariş akışında başarısız adım → konsola (console.error) sipariş denemesi (kart) başına bir kez (tur 2 / H7'den önce sayfa başına bir kezdi): `[tsoftchat] sipariş hatası | adım: <ad> |
  HTTP <kod> | status <değer> | mesaj: <mağazanın mesajı> | önceki adım: <ad> | bu sohbette kaçıncı sipariş: <n>`. Her zaman
  yazılır (bayrak yok). Mesaj `maskPersonalData` + `maskKnownPersonalData`'dan geçer, tek satıra indirilir, 160 karakterde
  kesilir; `reason` farklıysa parantez içinde. Adımlar: cart/load, address/get-list, order sayfası, get-summary,
  get-address-list, set-address, get-cargo-companies, get-payment-types, setPaymentTitleFromTab, address/save (yalnız HTTP /
  ağ hatası), next-order/*, checkout, step/approve, checkout CSRF. "Kaçıncı sipariş" = kartın öncesindeki tamamlanmış kartlar + 1
  (`useFlows.orderOrdinal`; "Siparişe devam" kartları sayılmaz). Genel modül `checkout/orderDiagnostics.ts`, T-Soft okuyucu
  `platforms/tsoft/orderDiagnostics.ts`.
- G7b'nin satırı ("[tsoftchat] sipariş adımı başarısız: …", console.warn) olduğu gibi kaldı: değiştirmek
  `tsoftAddressBind.test.ts` (1) ve `g7bOrderFlow.test.tsx` (2) beklentilerini değiştirirdi (yalnız H1 beklentisi onaylıydı). İki
  satır aynı olaya ait; eski satır kaldırılmak istenirse o beklentiler Gizem'in onayıyla değişir.

### H1 — sepet doluyken "sipariş ver"
- Kök: "sipariş" + ver* `addToCartIntent`'in de açık isteği (G7b'de bilinçli) → sipariş dalı `checkoutAfterCart` deyip
  sepete ekleme dalına bırakıyordu; hedef ürün yok → "Hangi ürünü eklemek istersin?". "siparişi ver" (ekli) bu kurala girmediği
  için çalışıyordu. "sipariş vereyim" ise `ORDER_ACTION_SUFFIX`'te yoktu.
- Karar (Gizem onaylı): `CheckoutIntent::ordersFilledCart` — `context.cart.count > 0` (widget'ın sayfa bağlamı; modele gitmez)
  ve mesaj kendi hedefini göstermiyorsa (sepet / ekle sözü, gösterici, katalog araması, ürün sayfası, katalogdaki ad parçası
  yok) kart doğrudan (`IntentRouter` ve legacy yolunda aynı). Sepet boş ya da bilinmiyorsa (bağlam yok) bugünkü davranış.
  `ORDER_ACTION_SUFFIX`'e birinci şahıs istek `y?[ae]y[iu]m` ("vereyim", "tamamlayayım"); soru eki gelirse dışlanır. Yan
  etki: "siparişi vereyim" (ekli) artık sepetten bağımsız kart açar (G7b'deki "siparişi ver" gibi).
- Değişen test beklentisi: yok — `WidgetCheckoutTriggerTest::test_order_request_without_product_stays_in_add_to_cart_branch`
  bağlamsız gönderiyor (sepet bilinmiyor), `AddToCartIntentTest` niyet sınıflandırmasını ölçüyor; ikisi de aynen geçiyor.
- Ürün sayfasında sepet doluyken "sipariş ver": bugünkü gibi (önce sayfadaki ürün eklenir, ardından kart) — kanıt kapsamında
  değil, değiştirilmedi.
- Eval: `chat:catalog-eval` kayıtlarına isteğe bağlı `context` (yalnız `{"cart": {"count": n}}`), etikette "[sepet: n]".
  Geliştirme setine 7 cümle (4 dolu sepet → checkout, 1 boş sepet, 2 dışlama). Test `CheckoutFilledCartTest` (10).

## Sipariş akışı — tur 2: havale, teşhis, ödeme açıklaması, başarı mesajı (2026-12-15: H4, H7, H6, H5, H8)

Gizem'in elle test kanıtlarıyla (K1–K6). Tema JS'i yalnız GET ile okundu (`block/_order.js` ve sayfanın diğer betikleri); mağazaya POST, sepet, sipariş, adres, ödeme seçimi isteği atılmadı. Ayrıntı GUNLUK.md.

### H4 — havale / EFT sohbetten
- **Kök neden:** widget checkout'un CSRF anahtarını ödeme seçildikten SONRA `GET /order` ile alıyordu. Sunucu bu sayfa açılışında sipariş sürecini yeniden kuruyor ve ödeme seçimi sıfırlanıyor (kanıt: özette PAYMENT {ID: 0, NAME: null}). Tema anahtarı sayfa açılışında, hiçbir seçimden önce alır (`#checkoutCSRFToken`).
- **Karar:** anahtar sırası: sayfadaki `#checkoutCSRFToken` (ödeme sayfasındaysa) → bu sayfada yapılmış oturum tazelemesinin anahtarı (H2'nin `GET /order`'ı, adres bağlamadan önce) → yoksa tazele + seçimleri temanın sırasıyla yeniden uygula (get-payment-types/{kargo} → setPaymentTitleFromTab/{id} → get-summary). Yeniden uygulamadan sonra özette okunabilir ödeme kimliği seçilenden farklıysa sipariş verilmez (adım "ödeme seçimi", ödeme sayfasına yönlendirme). Ara cevaplar temada olduğu gibi yok sayılır.
- **Banka hesabı:** temanın kuralı (`getPayment`): SELECT_OPTION = BANK_LIST'te SELECTED=='1' olan, yoksa tek hesap; checkout'ta `paymentSubId` olarak gider. Widget aynı kural; birden fazla hesap ve seçili yoksa kart "Havale / EFT: hangi hesaba ödeyeceksin?" diye sorar (seçenekler banka · şube · IBAN'ın son 4 hanesi). `paymentSubId` yalnız BANK_LIST'teki bir kimlik olabilir.
- ~~**STATUS false ödeme türleri kartta sunulmaz**~~ **Geri alındı (D1, 2026-12-15, Gizem: talimat yanlıştı):** kart ödeme sayfasındaki türlerin aynısını gösterir (tema listeyi STATUS'a göre süzmez; iyzico'yu REF.CODE 5 + STATUS false ise seçilince hata metniyle gösterir). Sohbette onaylanamayan tür seçilince son adımda [Siparişi tamamla] ödeme sayfasına gönderir. STATE → "Korunacak davranışlar".
- Test `frontend/tests/widget/h4HavaleOrder.test.tsx` (8), ortak sahte mağaza `frontend/tests/widget/support/tsoftOrderStore.tsx` (uydurma veri).

### H7 — teşhis satırı her başarısızlıkta
- **Kök neden (K3):** kartın "Sipariş burada tamamlanamadı" dediği yolların bir kısmı teşhis kaydına bağlı değildi: kartın `catch`'i (istisna), `tsoftPlaceOrder`'ın erken çıkışları (sohbette verilemeyen yöntem, havale hesabı / alt seçenek bulunamadı) ve kart düzeyindeki okunamayan liste / özet / sözleşme durumları. Ayrıca satır sayfa başına bir kez yazıldığı için aynı sayfadaki önceki bir başarısızlık sonrakileri susturuyordu. K1'in tam olarak hangi yoldan geçtiği canlı checkout cevabı olmadan kanıtlanamadı.
- **Karar:** her başarısız yol tek satır yazar; "bir kez" artık sipariş denemesi (kart) başına (`startOrderAttempt`, kart açılınca). Kart düzeyindeki adımlar "kart: <adım>" (adres listesi, kargo listesi, ödeme listesi, sipariş özeti, sözleşmeler, adres, kargo seçimi, ödeme seçimi, sipariş onayı); istisnada mesaj yalnız hata türü ("istisna: TypeError"), metni yazılmaz. Erken çıkışlar "ödeme yöntemi", "havale hesabı", "ödeme alt seçeneği".
- Test `frontend/tests/widget/h7OrderDiagnostics.test.tsx` (6).

### H6 — ödeme açıklaması kartta
- Seçilen ödeme türünün DECLERATION'ı (HTML) düz metne çevrilip kartın son adımında gösterilir (`.tc-payment-description`, 1200 karakterde kesilir); metin mağazanındır, uydurulmaz. Havalede seçilen hesap: banka, şube, alıcı, IBAN + [IBAN'ı kopyala].
- **Kişisel veri:** DECLERATION müşterinin adını içerebilir → yalnız kartın canlı durumunda (React state) tutulur; mesaj geçmişine (sessionStorage), backend'e, modele ve konsola girmez. IBAN ve banka bilgisi mağazanın.
- Test `frontend/tests/widget/h6PaymentDescription.test.tsx` (4).

### H5 — başarı mesajı mağazanın metniyle
- Seçilen türün SUCCESSDECLERATION'ı: "Sayın %AD% %SOYAD%" hitabı ve ad / soyad yer tutucuları çıkarılır; %SIPARIS_NO%, %TOPLAM_FIYAT% (son sipariş özetindeki genel toplam; başarı sayfasında onay verisindeki toplam), %EXCHANGE_BIRIM% (hesabın para birimi, yoksa TL) doldurulur; düz metin; son bekçi `maskKnownPersonalData`. Sipariş numarası yoksa ya da metin yoksa bugünkü mesaj. Toplam bilinmiyorsa toplamın geçtiği satır atılır. Siparişlerim bağlantısı kalır.
- Havalede mesajın altında hesap (banka · şube, alıcı, IBAN) ve "Ödemenin açıklamasına sipariş numaranı (TS…) yazmayı unutma.".
- **Başarı sayfası (ödeme sayfasından verilen sipariş, K4):** temanın onay kancası `callbacks.order.approve(orderData)` (block/_order.js → getApproveRequest) ve widget yüklendiğinde onay zaten okunmuşsa `BLOCK_JS._ORDER.approve.orderData`. Sipariş numarası `orderData.transaction`, metin `BLOCK_JS._ORDER.PAYMENT` (tema setPayment'ta ödeme listesindeki kaydı yazar), hesap `bankList` + SELECT_OPTION. Mağazaya istek atılmaz. Sayfa sıfırdan yüklendiyse (ödeme kuruluşundan dönüş) temanın ödeme listesi boş olabilir → bugünkü mesaj.
- **Bir kez:** sipariş numarasının özeti (`orderDigest`, FNV-1a) sessionStorage'da `tsoftchat:order-msg:` anahtarıyla; sohbetten verilen sipariş de işaretlenir, başarı sayfasında ikinci kez gösterilmez. order_complete'in tekrar sayılmama kuralıyla aynı yöntem, ayrı anahtar. Mesaj yalnız widget'ta.
- Test `frontend/tests/widget/h5OrderSuccessMessage.test.tsx` (7).

### H8 — anlamsal arama "kışlık ürün öner" (yalnız teşhis; regresyon değil)
- Yol: genel anlamsal arama (IntentRouter 14), kapı b (tarif dili: "kışlık"), eşik 0,45, kuyruk 0,035. Mağaza 2'de benzerlikler düz: Örnek Ürün 1 0,490 · Örnek Ürün 8 0,476 · Örnek Ürün 7 0,471 · Kuzey Kadın Polar Ceket 0,471.
- Kök: gömme metni yalnız "ad. kategori. marka." (demo ürünlerin açıklaması boş); sorgudaki genel "ürün" kelimesi adında "Örnek Ürün" geçen T-Soft hazır ürünlerini öne çekiyor ("kışlık bir şey öner" → Polar Ceket 0,532 ilk). Mağaza 1'de (aynı katalog, Örnek Ürünler yok) doğru.
- Regresyon değil: gömmeler 2026-12-01'den, gömme metnini kuran kod 2026-11-24'ten beri aynı; arama kodundaki tek değişiklik (745bc74) eşit benzerlikte `product_id` sırası. Kod değişmedi; geliştirme setine 4 cümle (mağaza 1'de doğru; mağaza 2'de "kışlık ürün öner" ve "kışlık ürünler" YANLIŞ). Typesense geçişinde yeniden ölçülecek (SONRA.md).

## Sipariş akışı — tur 3: iyzico geri, kaçışlı mağaza metni (2026-12-15: D1, D2)

Gizem'in elle testi: havale ile sohbetten sipariş başarılı (TS151217), hesap ve IBAN satırları doğru. İki düzeltme; ayrıntı GUNLUK.md.

### D1 — iyzico kartta yeniden
- Tur 2'nin STATUS süzgeci kaldırıldı (yukarıda tur 2 → H4). H4'ün anahtar sırası ve banka hesabı seçimi aynen.

### D2 — mağaza metni kaçışlı
- **Kök neden:** mağaza SUCCESSDECLERATION'ı HTML'i kaçışlı saklıyor; demo mağazada varlıkların noktalı virgülü bozuk ("&lt2;p&gt2;" — HTML noktalı virgülsüz "&lt"yi "<" diye çözdüğü için sohbette "<2;p>2;" göründü). Widget metni tek kez çözüyordu (etiketler düz metin olarak kaldı); hitap kuralı kaçışlı metinde eşleşmediği için "Sayın "" ," da kaldı.
- **Tema:** SUCCESSDECLERATION'ı hiç kullanmıyor; başarı sayfası sunucunun step/approve → `statusText`'ini (hazır HTML, ad dolu) gösterir (block/_order.js → getApproveRequest, şablon #order-step-approve). Widget statusText'i kullanmıyor: içinde müşterinin adı açık; yer tutuculu şablon kişisel veri açısından daha güvenli.
- **Karar:** `decodeStoreHtml` (placeOrder.ts): bozuk varlıklar onarılır ("&lt2;" → "&lt;"), kaçışlı etiket varsa en çok iki tur &lt; &gt; &quot; &#39; &apos; &amp; çözülür (çift kaçış dahil), kaçışsız HTML'e dokunulmaz. Sonra hitap ("Sayın" + etiket / tırnak + %AD% %SOYAD% + kapanan etiket / tırnak + noktalama), metni "tıkla…" olan bağlantılar ("Alışverişe dönmek için tıklayınız" — sohbette işlemez) atılır, kalan bağlantılar düz metne iner, boş tırnaklar silinir, ilk harf büyütülür (tr). Mağazanın "[X]" gibi ifadelerine dokunulmaz. Aynı çözüm ödeme açıklamasında (DECLERATION, `paymentDescription`).
- Varsayım: "tıkla…" bağlantı kuralı T-Soft'un hazır metnine dayanıyor; başka mağazada farklı bir yönlendirme cümlesi metinde kalabilir.
- Test `frontend/tests/widget/d2StoreHtmlText.test.tsx` (9; üç kaçış biçimi + kaçışsız).

### Onaylı davranışlar listesi (kalıcı kural)
- Gizem'in elle onayladığı her davranış STATE → "Korunacak davranışlar"a yazılır ve testle kilitlenir; bir talimat bunlardan birini bozacaksa uygulanmaz, raporlanır. Bu turda 6 madde eklendi; listede başka testle kilitlenmemiş olanlar `frontend/tests/widget/korunanDavranislar.test.tsx` (4).

## Adım 7 → İptal edilen planlar (2026-09-28)

```
├─ ❌ İPTAL (2026-09-28) — eski 7A: T-Soft geçişi (rest1 web servisi)
│      rest1/auth/login token'ı + category/brand/product uçlarından sync,
│      7A.2 katalog arayüzü, 7A.4 kendi sitenin şema/seed'inin silinmesi.
│      Neden: yeni planda T-Soft web servisine bağlanılmıyor; katalog vitrin
│      API'sinden okunuyor (→ 05), sepet tarayıcıda müşterinin oturumuyla
│      yapılıyor (→ 06), sunucu yerine ngrok kullanılıyor (→ 02).
│      7A.5'in hâlâ geçerli doğrulama notları "Sonra → 05 ile birlikte"e taşındı.
│
├─ ❌ İPTAL (2026-09-28) — eski Adım 10 / AŞAMA 4: API'den sepet ve sipariş
│      (T-Soft API'siyle sepet yazma, müşteri kaydı/adres, sipariş oluşturma,
│       asistan tarafı profil tablosu). Aynı neden: backend T-Soft'a sepet ya da
│      müşteri için hiç bağlanmıyor. Sepete ekle/göster/çıkar → 04 + 06.
│      Sipariş/adres/ödeme yeni yol haritasında yok (bkz. GOAL.md → Uzun vadeli vizyon).
│      Güncelleme (2026-10-20): sohbetten sipariş akışı yeni görev olarak geldi
│      (hocadan) → "Adım 7 → Sohbetten sipariş akışı". Yolu (mağazanın kendi
│      uçları mı, resmî API mi) hocaya soruldu; ilk adım salt-okuma araştırması.
```

## Mentor cevapları

Açık sorular STATE.md → "Mentora sorulacaklar"da.

**Cevaplandı:**
- CSP ayarı açık mı? (eski 3. soru, Adım 07) → **Evet, açık (2026-10-05, gözlemle — Tur 0).** Demo mağazanın ana sayfasının `content-security-policy` header'ı: `script-src` = `'self'` + T-Soft'un ve ortaklarının alan adları (`*.amazonaws.com`, `*.googleapis.com` dahil) + **`'unsafe-inline'`** + `'unsafe-eval'`; ngrok alanı listede yok; **`connect-src` ve `default-src` yok** (sayfadaki `fetch` istekleri kısıtsız). Sayfada nonce'suz 8 inline script var. Sonuç: B (inline loader) CSP değişikliği olmadan çalışır; A her mağazada CSP listesine alan adımızın eklenmesini gerektirir. **Sınır: sadece demo mağazanın ana sayfasında doğrulandı** — ürün/sepet sayfaları ve başka mağazaların listesi kontrol edilmedi (07'de bakılacak). **2026-10-07 (A):** ürün (`/ornek-urun-1`) ve `/sepet` sayfalarında da aynı (`'unsafe-inline'` var, `connect-src`/`default-src` yok). Başka mağazalar hâlâ kontrol edilmedi.
- Demo mağazanın adresi ne, panel erişimini kim verecek? → **`gizemstajsendh230926.tsoft.biz`; panel erişimi Gizem'de var** (2026-09-28).
- Bot hangi platformlarda çalışacak? → **Sadece T-Soft mağazaları** (2026-10-05); başka platformlar şimdilik kapsam dışı.
- İzleme kodu mağazaya nasıl verilecek? → **Başta elle verilecek** (2026-10-05); ileride yönetim paneli (mağaza ekleme, izleme kodu üretme — Yol haritası → İleride).

**Geçersiz (yeni plan, 2026-09-28):**
- ~~T-Soft panelinde ürün/kategori/özellik verisi nereden ve nasıl okunacak?~~ 2026-09-25'te rest1 REST API (`rest1/auth/login` token; `category/getCategories`, `brand/getBrands`, `product/get`) olarak cevaplanmıştı — geçersiz (yeni plan): katalog vitrin API'sinden, yedek olarak ürün feed'inden okunuyor.
- ~~Demo hesabında sepete yazma / sipariş oluşturma yetkisi var mı?~~ — geçersiz (yeni plan): backend T-Soft'a sepet için bağlanmıyor, sepet tarayıcıda müşterinin oturumuyla yapılıyor.

---

## Danışman katmanı — ilkeler (Gizem, 2026-10-17) — HENÜZ UYGULANMADI

Sıra: 06 → repo ayırma → **Danışman katmanı** → öneri adımı (bkz. "Adım 7 → Yeni sıra ve 05 kararları" → sıra güncellemesi). Adımın kaydı: SONRA.md → bekleyen adımlar.

**Gerekçe:** bot bir satış danışmanı olmalı; bugünkü akış bir filtre menüsü gibi sorguluyor ("siyah renkli ürünler" → Kadın/Erkek → Alt Giyim/Bot → Pantolon/Etek). Müşteri belirsiz istekte seçenekleri görmek ister; seçtiği kategorinin yanında başka ürünleri de görmek ister (etek seçti, siyah gömlek de ilgisini çekebilirdi).

**İlkeler:**
1. Belirli istek → doğrudan göster.
2. Belirsiz istek (yalnız renk/fiyat/marka, sonuçlar çok kategoriye yayılıyor) → gerekirse tek soru (cinsiyet), sonra kategorilerden karışık seçki; daraltma seçenekleri zorunlu soru değil öneri.
3. Müşterinin dili: katalog klasör adları ("Alt Giyim") yerine ürün adları ya da ihtiyaç ("kimin için?").
4. Gösterdikten sonra ilgili öneri: aynı filtrelerle diğer kategoriler ("siyahta şunlar da var").
5. Kod karar verir (ürün, fiyat, stok, ne sorulacağı); cevap metnini model danışman diliyle yazar, ürün/fiyat uyduramaz. Kalıp "Kriterlerine uygun stoktaki ürünleri buldum" cümlesi kalkar.
6. İleride (SONRA.md → İleride): sektörden bağımsız tamamlayıcı öneri modülü — giyimde kombin, yemekte tarif, elektronikte aksesuar.
7. **Karşılama baloncuğu (Gizem, 2026-10-18; henüz uygulanmayacak):** sayfaya girdikten birkaç saniye sonra chat ikonunun yanında küçük bir baloncuk ("Merhaba, aradığın ürünü bulmana yardım edeyim mi?"). Sohbet penceresi kendiliğinden açılmaz; baloncuk ziyaret başına bir kez çıkar, kapatılırsa o ziyarette tekrar çıkmaz; ileride mağaza sahibi panelden kapatabilir. Baloncuğa tıklanınca bot sayfadaki ürüne göre önerilerle başlar (müşteri sormadan). Sabit metin sunucuya istek atmadan gösterilir; sayfaya göre öneri için sunucu gerekir.

**Notlar:**
- İlke 2 eval beklentilerini değiştirecek (ör. yalnız renk → "soru sormalı" yerine "seçki göstermeli"); eval dosyaları Gizem'in, o adımda birlikte güncellenecek.
- "Alt Giyim / Bot" karışık seviye sorusu için ayrı bir düzeltme yapılmayacak; ilke 2 ve 3 kapsıyor.
- (Claude, 2026-10-17 — o adımda yeniden bakılacak mevcut kararlar:) "decideNextStep karar sırası — GÜNCEL" (cinsiyet → ağaç sorusu, 3 soru sınırı), "Renk (madde 6, v2)" (renkten türeyen birden fazla aday → soru), "Ortak etiket kuralı" (etiketler katalog düğüm adları), "question / show_products şeması" (`show_products` tek kategori kümesi), SONRA.md → "Dilim 3'ten sonra" → "Sonuç azsa soru sorma" ve "Dilim 5 ile birlikte" (seçenek sayısı). İlke 5 bugün kodun ürettiği sabit cevapların (`reply`) yerine modeli koyuyor: CLAUDE.md'deki mimari prensiple (karar kodda, Ollama açık uçlu işlerde) ve Madde 11 kararıyla (Ollama hatası → sabit yedek mesaj) birlikte tasarlanmalı.
  - **İlke 5 riski:** her cevap Ollama'yı bekler (bugün zaman aşımı 45 sn); küçük model (qwen3:1.7b) metne ürün adı/fiyat uydurabilir.
  - **O adımda değerlendirilecek önlemler (Gizem, 2026-10-17):**
    - Yer tutucu yöntemi: model ürün adı/fiyat yazmaz, `{ürünN}` gibi işaret koyar; kod gerçek ürün adı/fiyatla doldurur.
    - Kısa zaman aşımı; aşılırsa kalıp cümleye yedek.
    - Adım 9 (model seçimi) ile birlikte ele alma.

---

## Dilim 2 — "alanlar" planı (2026-10-17) — KARARLAR VERİLDİ, UYGULANDI (Tur 2-4, 237/237/0)

**Verilen kararlar (Gizem, 2026-10-17):** K1-A, K2 önerilen liste, K2b-(a) (anne/baba yok), K3-b, K4-b, K5 onaylandı; "itiraz etmezsen" varsayılanları uygun. Aşağıdaki tasarım olduğu gibi uygulandı; aşağıdaki eski "State şeması / mergeState sırası / decideNextStep sırası / Ortak etiket kuralı" bölümlerinin başına güncel hal notu eklendi.

**Hedef:** 05 eval hata grupları A (cinsiyet kelimesi türü bastırıyor), C (cinsiyet varken yazım düzeltilmiyor), D (Türkçe ekler) + soru döngüsü (Açık riskler). B (eş anlamlılar), E (anne → kadın), F ("sen bot musun"), G (numara/özellik) kapsam dışı. Kısıtlar: deterministik, Ollama yok; `/api/chat` ve widget aynı mantık; bekçiler yeşil; sığ (demo-giyim / T-Soft, cinsiyet en üstte) ve derin (site, `Giyim > Kadın > …`) ağaç; eval cümlesine özel ayar yok; ürün eş anlamlı sözlüğü yok (karar).

**Tasarım özeti:**
1. **Eşleştirme (Tur 2):** mesaj ve kategori adları Türkçe normalize edilip kelimelere bölünür; eşleşme TAM KELİME ("montaj" ≠ Mont, "robot" ≠ Bot, "tişört" ≠ Şort). Ek atma iki yanda da (kök ≥ 3 harf, ünlü uyumu denetimi): -lar/-ler, -ı/-i/-u/-ü, -sı/-si/-su/-sü, -a/-e/-ya/-ye, -da/-de/-ta/-te, -dan/-den/-tan/-ten, -ın/-in/-nın/-nin…, -daki/-deki…; ünlüyle başlayan ek atılınca b/d/g → p/t/k ("gömleği" → gömlek, "kazağı" → kazak, "erkeğe" → erkek). Çok kelimeli adlar ardışık ifade olarak eşleşir ("spor ayakkabı", "dış giyim"); "&" adının her tarafı ayrı ad (K3). Bir kelimeyi daha uzun bir ifade kapsıyorsa kısa eşleşme atılır (kelime bazında en uzun ifade; eski "mesajda en uzun kategori adı" kuralının yerine). Eşleşen düğümlerden en özel olanlar aday; eşleşen üst düğümler (ara grup) adayları kendi altındakilere daraltır (hepsini elemiyorsa). Seçim hiçbir yerde kayıt sırasına bağlı değil (gösterim sırası kategori id'si).
2. **Cinsiyet ayrı alan:** düğüm adındaki cinsiyet kelimesi (K2) ağacın herhangi bir seviyesinde tanınır. Sadece cinsiyet olan düğüm ("Kadın") tür adayı olmaz; bileşik adda ("Kadın Ayakkabı") kelime atılır, kalan "Ayakkabı" tür adı olarak eşleşir (cinsiyet: kadın). Katalogda hiç cinsiyet düğümü yoksa alan oluşmaz. `extractFilters` yeni `gender` anahtarı ('kadin' | 'erkek' | 'unisex' | null) döner; `category_candidates` sadece tür/grup düğümleri.
3. **Yazım düzeltmesi kelime başına (Tur 2):** eşleşmeyen her kelime (kategori/cinsiyet/marka/renk/fiyat/beden kelimesi değil, > 3 harf, dur-listesinde değil) mevcut eşiklerle düzeltilir — başka bir kelime eşleşmiş olsa da ("pantalon kadın", "kadın tişot"). K4: 4 harfte bitişik harf yer değiştirmesine ek olarak bir harfin yan yana tekrarı ("montt"). Dur-listesine `yasak` (→ Ev & Yaşam; `test_yasak_and_kredi_…` bunu öngörüyor).
4. **Hafıza alanlarda (Tur 3):** `type_nodes` (YENİ, tür/grup seçimi — cinsiyetten bağımsız), `gender` (YENİ), `brand`, `color`, `min_price`/`max_price`. `category_candidates` türetilmiş = `type_nodes`'a cinsiyet uygulanmış hali (controller/eval/testler okumaya devam eder). Cinsiyet filtresi: adayın cinsiyeti istenen, unisex ya da yok (alt ağacında uygun yaprak varsa) → kalır. Kesişim boşsa aday yok ("erkek etek" → yanlış cinsiyette ürün gösterilmez; bugünkü "karar yok" yolu). Sadece cinsiyet söylenirse o cinsiyetin en üst düğümleri aday (bugünkü "kadın" → soru davranışı korunur).
   - Bekleyen soru bir sonraki mesajda tüketilir: türü `asked_types`'a eklenir (cevaplansın ya da cevaplanmasın), `pending_question` temizlenir; mesaj önce seçeneklerle eşleştirilir (seçeneğin bütün kelimeleri ya da sadece o seçeneğe ait bir kelimesi geçerse, ekli biçimler dahil; tam olarak bir seçenek). Cinsiyet seçeneği → `gender`; tür/grup seçeneği → `type_nodes` = seçeneğin kategorileri. Eşleşme yoksa mesaj normal işlenir ("erkek olsun" soru olmadan da cinsiyeti değiştirir).
   - Yeni tür/grup söylenirse: mevcut seçimle kesişiyorsa (biri ötekinin altında ya da aynısı) kesişime daralır, diğer alanlar korunur ("tişört" → "kadın tişört"; renk sorusuna "tişört" cevabı; "alt giyim" → "etek"). Kesişmiyorsa tür değişmiştir → K1.
   - Controller: cinsiyet söylendiyse ya da bekleyen soru cevaplandıysa da "bu turda sinyal var" sayılır (bugün "erkek" cevabı sinyal değil). `describeActiveFilters` cinsiyeti de yazar. Eski sohbet context'i (`type_nodes`/`gender` yok) `category_candidates`'tan türetilerek okunur; migration yok.
5. **Soru üretimi (Tur 4):** adayların yaprakları çıkarılır, cinsiyet uygulanır. Tek yaprak → ürün (tek seçenekli soru ASLA). 3 soru dolduysa kalan yapraklar gösterilir. En iyi ayıran eksik alan: önce cinsiyet (bilinmiyorsa, her yaprağın cinsiyeti varsa ve ≥ 2 değer varsa) → `'gender'`; değilse cinsiyet düğümleri atılmış yolların ilk ayrıldığı seviye (ara grup ya da tür) → `'subtype'`. Etiket: gruptaki yaprakların ortak en derin adı ("Kadın Ayakkabı" → "Ayakkabı"; tek yapraklı grup → yaprak adı); aynı ad çakışırsa ayrışan düğüm öne eklenir; cinsiyet seçeneği = katalogdaki cinsiyet kelimesi ("Kadın") + adayların ortak adı; mesajda geçen kelimeler bugünkü K2 kuralıyla çıkarılır. Seçenek `value` = yaprak kategori id'leri (şema aynı; ek alanlar `field`/`key` serbest). Yollar aynıysa (Erkek > Parfüm, Unisex > Parfüm) soru yok, hepsi gösterilir. Cinsiyet düğümü olmayan katalogda `'gender'` sorusu çıkmaz (2026-09-25 "gender etiketi" notu kapanır; sabit ve 4 test aynen).
6. **Yapı (K5):** yeni `app/Services/CategoryIndex.php` (mağaza kapsamındaki aktif kategoriler bellekte: yollar, cinsiyet, ifadeler, yapraklar; istek başına tek sorgu, `forStore` sıfırlar) ve `app/Services/TurkishText.php` (normalize, kelimeler, kökler). ChatTools: `extractFilters`, `matchCategory`/`resolveCategoryCandidates` (indeks üzerinden), `correctCategoryTypos`, `mergeState`, `decideNextStep`, `buildCandidateOptions`, `describeActiveFilters`, `emptyState`, yeni public `matchPendingOption`. ChatController: sinyal tanımı. ChatCatalogEval: cinsiyetten türeyen adayın kaynak etiketi (ölçüm kuralları aynı). Uygulanınca aşağıdaki "State şeması", "mergeState'in çalışma sırası", "decideNextStep karar sırası", "Ortak etiket kuralı" bu plana göre güncellenir.

**Kararlar (seçenekler; seçilenler yukarıda):**
- **K1 — Tür değişince korunan alanlar.** A) Sadece cinsiyet korunur; renk, marka, fiyat ve soru sayacı sıfırlanır — **öneri** (cinsiyet alışveriş yapılan kişinin özelliği; fiyat/renk/marka önceki ürüne ait: mont bütçesi pantolon bütçesi değil, renkten türeyen adaylarda yeni tür yoksa o renkte ürün de yok, marka yeni türde olmayabilir; korunan cinsiyet "Aktif filtreler"de görünür). B) Hepsi sıfırlanır (bugünkü davranış). C) Cinsiyet + marka korunur. D) Hepsi korunur. A/B/C'de mevcut testler aynen geçer; D'de `test_merge_state_resets_everything_when_user_requests_different_category` değişmeli. Önerilen `test_type_change_keeps_only_gender` A'ya göre yazıldı.
- **K2 — Cinsiyet kelimeleri.** kadın ← kadın, bayan; erkek ← erkek, bay; unisex ← unisex, üniseks (unisex düğümü her iki cinsiyetle uyumlu). Ekli biçimler ek atmayla. Bilerek dışarıda: kız, oğlan, çocuk, bebek, genç (yaş grubu — "Kız Çocuk"/"Erkek Çocuk" yetişkinle karışmasın; ileride ayrı alan); eş, sevgili (cinsiyet belirtmez — "eşime kazak" soru sormalı); hanım, beyefendi, adam (aramada nadir, "adam" kişi anlamında da). **K2b — anne/baba (E grubu):** (a) şimdilik yok — **öneri** ("anne gömleği" ↷ kalır ama "karar yok" yerine cinsiyet sorusu); (b) sadece mesaj tarafında, düğüm tanımada asla ("Anne & Bebek" kadın sayılmasın) → "anne gömleği" ✓.
- **K3 — "&" adları (Madde 7 b).** (a) "&" atılır, ad tek ifade ("ev yaşam" ✓, "kazak" → Kazak & Triko ✗); (b) her taraf ayrı ad — **öneri** ("kazak" → Kazak & Triko, "bot" → Bot & Çizme, "ayakkabı" → Ayakkabı & Çanta ve en özel kuralıyla alt dallar); `yasak` dur-listesine; kısa parçalar ("ev", "ses") sadece tam kelime.
- **K4 — Çift harf yazım hatası.** Tam kelimeye geçince "montt" artık alt dize şansıyla bulunmuyor. (a) Kabul et (geliştirme 30/37, "montt" ↷); (b) 4 harfli kategori kelimesinde bir harfin yan yana tekrarı yazım hatası sayılır — **öneri** (31/37; genel tuş tekrarı hatası; "kaza → Kazak" silme ve "spot → Spor" ikame yine reddedilir).
- **K5 — Yapısal değişiklik onayı:** iki yeni sınıf, state'e iki alan (`type_nodes`, `gender`), controller sinyal tanımı, eval kaynak etiketi.

**Tur tablosu:** yol haritası → AŞAMA 2 devamı → Dilim 2. **Testler:** Test seti durumu → "Dilim 2 alanlar testleri".

## State şeması (concrete alan adları) — Dilim 2 alanlarıyla güncel (2026-10-17)

```
type_nodes          : [{id, name}, ...]   // YENİ — tür/grup seçimi (cinsiyetten bağımsız); renkten türeyen adaylar da buraya
gender              : 'kadin' | 'erkek' | 'unisex' | null   // YENİ — katalogda cinsiyet düğümü varsa dolar
category_candidates : [{id, name}, ...]   // TÜRETİLMİŞ — type_nodes'a cinsiyet uygulanmış hali; type_nodes boş +
                                          // cinsiyet varsa o cinsiyetin en üst düğümleri
brand, brand_is_fuzzy, color, min_price, max_price : extractFilters ile aynı
pending_question : decideNextStep'in bir önceki turda döndürdüğü question dizisi, ya da null
asked_types : ['gender', 'subtype', ...]  // sorulan her soru bir kez (cevaplansın ya da cevaplanmasın); uzunluğu =
                                          // soru sayısı (sınır 3); tür değişince sıfırlanır
last_message : en son işlenen rawMessage (madde 6, 2026-09-25) — decideNextStep(state) SADECE state
               alıyor; soru etiketlerinden mesajda geçen kelimelerin çıkarılması için gerekli
```

## mergeState'in çalışma sırası — GÜNCEL (Dilim 2, 2026-10-17)

0. Eski context'te `type_nodes` yoksa `category_candidates`'tan alınır (migration yok). Sıfırlama ifadesi → boş state.
1. **Bekleyen soru tüketilir:** türü `asked_types`'a eklenir, `pending_question` temizlenir. `matchPendingOption()` tam bir seçenek bulursa: cinsiyet seçeneği (`field: 'gender'`, eski biçimde 'gender' tipli soruda etiketteki cinsiyet kelimesi) → `gender`; diğerleri → `type_nodes` = seçeneğin kategorileri.
2. **Yeni tür/grup** (`newFilters.category_candidates`): seçim boşsa yazılır; mevcut seçimle kesişiyorsa kesişime daralır (diğer alanlar korunur); kesişmiyorsa tür değişmiştir (K1-A): cinsiyet korunur, gerisi (renk, marka, fiyat, `asked_types`) sıfırlanır.
3. Bu mesajdaki `gender`, `brand`, `color`, `min/max_price` eskisinin yerine geçer; söylenmeyenler korunur.
4. Renkten türetme (madde 6): `type_nodes` boşsa ve renk mesajda tam kelimeyse ürünlerin kategorileri `type_nodes` olur.
5. `category_candidates` = `type_nodes` + cinsiyet (aynı / unisex / cinsiyetsiz kalır; kesişim boşsa aday yok). `last_message` yazılır.

Dilim 2 öncesi sıra (tarihsel): GUNLUK.md → "STATE.md sadeleştirmesi".

## decideNextStep karar sırası — GÜNCEL (Dilim 2, 2026-10-17)

1. Aday yok → `ask_question` + `question: null` (controller Ollama / marka yoluna gider).
2. Adayların aktif yaprakları çıkarılır, cinsiyet biliniyorsa uyanlar kalır. **Tek yaprak → `show_products`** (tek seçenekli soru ASLA). `asked_types` 3'e ulaştıysa → kalan bütün yapraklarla `show_products`.
3. **Cinsiyet sorusu** (`'gender'`): cinsiyet bilinmiyor, her yaprağın cinsiyeti var ve ≥ 2 değer. Etiket: katalogdaki cinsiyet kelimesi + o cinsiyetteki adayların ortak adı; ad mesajda geçiyorsa çıkarılır ("Kadın Tişört" / "tişört arıyorum" → "Kadın"). Değer: o cinsiyetin yaprakları; `field: 'gender'`, `key`.
4. **Ağaç sorusu** (`'subtype'`): cinsiyet kelimeleri atılmış yollar ortak önekten sonra ilk ayrıldıkları seviyede gruplanır. Etiket: grubun yapraklarının ortak en derin adı ("Kadın Ayakkabı" → "Ayakkabı"; tek yapraklı grup → yaprak adı); etiket çakışırsa ayrışan düğüm öne eklenir + mesaj kelimeleri çıkarılır. Değer: grubun yaprakları; `field: 'node'`. Seçenek sırası en küçük yaprak id'si.
5. Yollar hiç ayrışmıyorsa (Erkek > Parfüm + Unisex > Parfüm) → bütün yapraklarla `show_products`.

Dilim 2 öncesi sıra (tarihsel): GUNLUK.md → "STATE.md sadeleştirmesi".

## question / show_products şeması

```
// question
{
  type: 'gender' | 'subtype' | ...,          // Dilim 3'te 'size' gibi yeni tipler eklenecek, şekil değişmeyecek
  text: 'Hangisine bakıyorsun: {label1} / {label2}?',
  options: [{ label: string, value: number[] }, ...],   // value HER ZAMAN kategori id DİZİSİ
  allow_skip: true,
}

// show_products
{ action: 'show_products', filters: { category_ids: number[], brand, color, min_price, max_price } }
```

`ask_question` cevabında `reply` string'i soru metnini (seçenek etiketleri dahil) İÇERMELİ — frontend `question` alanını henüz okumuyor (buton UI'ı Dilim 5), `reply` her zaman insan-okunabilir tam metni taşıyor. `category_ids` birden fazla olduğunda `search_products`'ın çoklu kategori desteklemesi Dilim 4'ün işi.

## Dilimleme (uygulama sırası)

1. İskelet: context + state merge + 4a ✅
2. Ağaçtan sorular: cinsiyet ve alt kategori (Dilim 2, sırada)
3. features'tan sorular: numara/beden + sorulabilir özellik listesi
4. Cevap ayrıştırma (buton/serbest metin/"farketmez-atla") + ürün sonrası filtre önerileri
5. Frontend buton/kart

Kapsam dışı (bu dilim setinde ele alınmayacak): marka+kategori çakışması (state'te "Sırt Çantası" varken "nike ayakkabı" denmesi gibi).

## Renk (madde 6, v2) — v1'deki ayrı renk dalı İPTAL — UYGULANDI (2026-09-25, `madde-6` dalı)

Renk için ayrı bir karar dalı yok:
- Hafızada kategori YOKSA VE renk mesajda TAM KELİME olarak geçiyorsa: o renkteki, **state'teki marka ve fiyata da uyan** (aktif, stoklu) ürünlerin kategorileri aday olarak state'e yazılır (`ChatTools::categoryCandidatesFromProducts()`), normal akış (`decideNextStep`) devam eder — tek aday → ürünler, birden fazla aday → liste (soru).
- Hafızada kategori VARSA: renk sadece filtre olarak eklenir, adaylar değişmez.
- **K1 kararı (2026-09-25):** türetme sadece renk mesajda TAM KELİME geçiyorsa çalışır (`colorAppearsAsWholeWord()`) — `matchColor()`'ın kelime-içi substring eşleşmesi ("el kremi" → "Krem") burada YANLIŞ-POZİTİF üretmesin diye. Bu kısıtlama sadece türetme adımı için; `matchColor()`'ın kendisi değişmedi (bkz. "Sonra").
- Listede aynı isimli kategoriler yollarının ilk ayrıldığı düğümle etiketlenir ("Kadın Tişört" / "Erkek Tişört") — Dilim 2'nin soru etiketleriyle AYNI ortak yardımcı fonksiyon (aşağıya bakınız).
- Risk: renkten türetilen adaylar varken kullanıcı etiket dışı bir kategori yazarsa mevcut "yeni kategori → tam sıfırlama" kuralı rengi siler — bkz. "Açık riskler" (güncellendi).

## Ortak etiket kuralı — onaylandı (2026-09-25), madde 6'da uygulandı

**2026-10-17 (Dilim 2):** `buildCandidateOptions`/`groupCandidatesByFirstDivergence`/`findDivergingAncestor` kaldırıldı; etiketler artık `genderQuestion`/`treeQuestion`'da (bkz. "decideNextStep karar sırası — GÜNCEL"). Bu bölümdeki 3 kural korunuyor: ilk ayrışan düğüme göre gruplama (artık cinsiyet kelimeleri atılmış yollar üzerinde), tek adaylı grupta adayın adı + ad çakışırsa ayrışan düğüm öneki, mesajda geçen kelimelerin çıkarılması (artık ekli biçimler dahil).

Dilim 2 testlerini (etiketler "Kadın"/"Erkek") ve renk testlerini ("Kadın Tişört", "Tişört / Spor Ayakkabı") birlikte karşılayan tek kural:
1. Adaylar ata yollarının ilk ayrıldığı düğüme göre gruplanır.
2. Grupta birden fazla aday varsa etiket = ayrışan düğümün adı. Tek aday varsa etiket = adayın adı; başka bir adayla aynı isimdeyse başına ayrışan düğümün adı eklenir, aday adında zaten geçen kelimeler çıkarılır ("Kadın Ayakkabı" + "Spor Ayakkabı" → "Kadın Spor Ayakkabı").
3. Kullanıcının mesajında zaten geçen kelimeler etiketten çıkarılır ("tişört arıyorum" → "Kadın Tişört" → "Kadın"); etiket boş kalırsa tam hali kullanılır — **K2 kararı (2026-09-25): bu adım sadece "aynı isimdeyse başına düğüm adı eklenir" (önekli) etiketlere uygulanır, o da adayın kendi adının TÜM kelimeleri mesajda geçiyorsa.** Farklı isimli (önek almamış) etiketlere dokunulmaz — mevcut testlerin hiçbiri bu ayrımı görünür kılmıyor (K2(a)/(b) hepsinde aynı sonucu veriyor), ama ileride ("ayakkabı getir" gibi kendi adı zaten mesajda geçen ama önek almamış bir etiket) fark yaratabilir.

Değişen: Dilim 2'deki "ayrışan İLK düğüm soru olur" kuralı, farklı dallardaki tekil adaylarda ayrışan düğüm yerine adayların adlarını gösterir. Soru metni kalıbı ve `question` şeması DEĞİŞMİYOR.

**Uygulama:** `ChatTools::buildCandidateOptions()` (+ yardımcıları `findDivergingAncestor`, `ancestorPath`, `prefixLabel`, `allWordsAppearInMessage`, `stripMessageWords`, `wordsPreservingCase`). `decideNextStep()`'in hem çok-adaylı ("gender" tip) hem tek-aday-çocuklu ("subtype" tip) dallarında, ve madde 6'nın renkten türetilen adaylarında aynı fonksiyon kullanılıyor.

**Soru tipi 'gender' sabit kaldı (dördü buldu — 'category'ye geçiş için güncellenmesi gereken assertion'lar):**
- `backend/tests/Unit/ConversationFlowTest.php:112` (`test_decide_next_step_asks_gender_question_for_two_branch_same_name_category`)
- `backend/tests/Unit/ConversationFlowTest.php:339` (`test_decide_next_step_asks_gender_question_in_four_level_tree`)
- `backend/tests/Feature/ChatControllerTest.php:178` (`test_ambiguous_category_message_returns_question_payload_via_api`)
- `backend/tests/Feature/ChatControllerTest.php:208` (`test_gender_reply_after_tisort_question_returns_only_matching_gender_products`)

'category' sabiti `ChatTools::QUESTION_TYPE_GENDER`'da tek yerde tanımlı — değiştirilecekse sadece bu sabit + yukarıdaki 4 assertion güncellenir.

## Sığ/derin ikiz test kararı

T-Soft demo mağazasında Kadın/Erkek/Çocuk en üst kategori (GOAL.md → Genellenebilirlik) — yani sığ `Kadın > Tişört` testleri T-Soft yapısının kendisi. Kod iki yapıda da çalışmalı: sığ testler olduğu gibi kalır, yerel projenin gerçek derinliği için ayrı ikiz testler eklenir (4 seviye `Giyim > Kadın > Üst Giyim > Tişört`, 3 seviye `Ayakkabı & Çanta > Kadın Ayakkabı > Spor Ayakkabı`). Ağaç kurulumu ortak trait'te: `tests/Concerns/CreatesCatalogTrees.php`.

Gözlem (Dilim 2'den, 2026-10-06):

```
│   │   Gözlem (Gizem, 2026-10-06, demo mağaza PRODUCT_DATA — doğrulanmadı):
│   │   T-Soft demo ağacı Kadın > Üst Giyim > Gömlek (3 seviye; cinsiyet
│   │   en üstte). Yerel katalog 4 seviye (Giyim > Kadın > Üst Giyim >
│   │   Tişört). category_path biçimi "Kadın > Üst Giyim >" (sonda
│   │   ayraç). Soru döngüsü çözümü ve sığ/derin ikiz testler bu iki
│   │   derinliği birlikte kapsamalı (GOAL.md → Genellenebilirlik).
```

---

## Marka eşleştirme — v1/v2 (final)

- **v1 (2026-09-23):** TAM eşleşme (`matchBrandExact`) kategori adayı olsa da her zaman öncelikli. Kategori adayı varken bulanık eşleşme tamamen kapatılmıyor (v1'de "min. kelime uzunluğu 5" ile sağlanmıştı). Kategori adayları: `resolveCategoryCandidates()` kendi eşleşme mantığını yazmıyor, `matchCategory()`'nin bulduğu ismi alıp o isimdeki TÜM aktif kategorileri DB'den çekiyor.
- **v2 (final, 2026-09-23) — v1'i günceller:**
  - **Karar 1 — TAM marka artık KELİME olarak aranıyor, substring değil.** `matchBrandExactWord()`: mesajı ve marka adını kelimelere böler (çok kelimeli markalarda ardışık kelime dizisi — "LC Waikiki" mesajda "lc" ve "waikiki" ardışık geçmeli), TAM kelime eşitliği arar. "zarar" → Zara OLMAZ (farklı kelime). `matchBrandExact()` (eski, controller'ın kullandığı) DEĞİŞMEDİ — bu sadece `extractFilters()` için ayrı bir fonksiyon.
  - **Karar 2 — Mavi renk/marka çakışması.** "Mavi" hem DB rengi hem Giyim markası. `matchBrandExactWord()` içinde: sadece mesajda "mavi" kelimesinin hemen ardından `jeans` veya `marka` kelimelerinden biri geliyorsa marka sayılır.
  - **Karar 3 — bulanık marka, HER ZAMAN (kategori adayı olsun olmasın) aynı kurallarla aranıyor:**
    a) Damerau-Levenshtein (OSA — sadece bitişik iki harf yer değiştirmesi 1 hata sayılır), `osaDistance()`.
    b) Mesaj kelimesi TAM 4 harfse: SADECE bitişik-transpozisyon kabul edilir (`isSingleAdjacentTransposition()`), ikame/ekleme/silme reddedilir.
    c) Mesaj kelimesi 5+ harfse: OSA mesafesi ≤ 1 olan her türlü tek hata kabul edilir.
    d) Eşleşen kategori adaylarının isimlerindeki kelimeler marka adayı olamaz.
    e) DB'deki gerçek renkler marka adayı olamaz.
    f) Sonuç `brand_is_fuzzy = true` ile işaretlenir.
    Çok kelimeli markalar (LC Waikiki vb.) bulanık eşleşmeye hiç girmiyor.

## Fiyat virgül kuralı (madde 4, karar 2026-09-25)

`ChatTools::parsePriceNumber()`:
- Virgülden sonra TAM 3 hane → binlik ayraç: "1,500" = 1500, "12,500" = 12500.
- Virgülden sonra 1-2 hane → ondalık: "2,5" = 2.5, "150,50" = 150.5.
- Ondalık + "bin" çarpanı birlikte çalışır: "2,5 bine kadar" = 2500, "1,5 bin" = 1500.
- Noktalı binlik ("1.500"), "bin" çarpanı, "numara" dışlaması davranışları korunuyor.
- "X ile Y TL arasında" kalıbındaki eski capture-group kayması, `matchPriceRange()`'de named group'lara (`?<int1>`, `?<int2>` vb.) geçilerek kalıcı olarak düzeltildi — pozisyonel index kaymasına bir daha açık değil.
- "civarı/civarında/bandında" (ve bariz ekli hâlleri) → ±%20 aralık (`matchApproxPrice()`). Listeye "dolaylarında"/"sularında" gibi başka kelimeler EKLENMEDİ (madde 5, bilinçli sınırlı tutuldu).
- **Konum kuralı (madde 5 ek düzeltme, 2026-09-25):** yaklaşık ifade sadece bir SAYIDAN SONRA geliyorsa sayılır (araya en fazla TL/lira girebilir, ör. "5000 TL civarı"). Sayıdan ÖNCE gelen "civar"/"band" kelimeleri (ör. "koşu bandı", "saç bandı" gibi ürün adı parçaları) yok sayılır — `matchApproxPrice()` tek bir regex'le hem sayıyı hem ardından gelen ipucunu birlikte arar, iki ayrı arama (numaraları bul + en yakın ipucunu bul) yapmaz.
- **Fiyat ipucu kelimeleri TAM KELİME aranır (madde 12, karar 2026-09-25):** `maxCuePattern()`/`minCuePattern()`'daki TÜM ipucu kelimeleri (`kadar`, `altı`, `üstü`, `en fazla`, `max`, `maks`, `maksimum`, `min`, `minimum` vb.) `\b...\b` word-boundary ile aranır, substring/önek olarak DEĞİL — madde 5'teki "bandı" hatasının (ürün adı parçası yanlışlıkla ipucu sayılması) dersi: "mini etek", "minimalist", "maksi etek" gibi kelimeler `min`/`max` ipucu SAYILMAZ.
- **"bin lira altı olanlar" hatası — YAPILDI (sprint 2026-11-22, "Sohbet geçmişi + event SDK…" → Bölüm 1):** yazıyla sayılar ve "1k" `SpokenNumbers`'la rakama çevrilir; birimden önceki sayı fiyat değildir. Eski kayıt: (Gizem, 2026-10-20; çanta kartlarından sonra bot baştan sordu) iki ayrı iş. (1) **Sayı tanıma** — yazıyla sayılar ("bin", "beş yüz" gibi) — ayrı küçük iş. (2) Önceki konunun/sonuçların sohbette tutulmaması **sohbet geçmişi işinin** (event toplama + conversation id + üye bağlama) parçası olarak ele alınır ("Adım 7 → Yeni sıra ve 05 kararları" → sıra güncellemesi 2026-10-20).

## Zarar/nikel istisna listesi ve sistematik tarama

"zarar" (→Zara, silme tipi hata) ve "nikel" (→Nike, ekleme tipi hata) gerçek Türkçe kelimeler — saf edit-mesafesi algoritması bunları anlamsız yazım hatalarından ayıramıyor (bir Türkçe sözlük olmadan bu bilgi algoritmaya yok). **GEÇİCİ olarak `['zarar', 'nikel']` listesi onaylandı (2026-09-23)**, `matchBrandFuzzyOsa()` içinde renk/kategori-kelimesi hariç tutma listelerinin yanında.

**Sistematik tarama (2026-09-23):** Seeder'daki 6 tane 4-harfli markanın (Nike, Zara, Puma, Sony, Mavi, IKEA) her birine, her pozisyona, Türk alfabesindeki her harfin TEK harf olarak eklenmesiyle oluşan tüm kombinasyonlar (846 toplam) tek tek değerlendirildi. Zaten bilinen `nikel`/`zarar` dışında yeni, kesin/yaygın bir çakışma bulunmadı. İki sınır-durum listeye eklenmedi (düşük güven/düşük risk): `zarfa` (zarf'ın çekimli hali, kök değil), `muavi` (arkaik/nadir kullanım).

## Kategori yazım toleransı (madde 9) — mentor kararı, UYGULANDI (2026-09-28)

**Kelime listesi yöntemi İPTAL (2026-09-28, mentor kararı):** Dışarıdan Türkçe kelime listesi (`turkish_words` tablosu, hermitdave/csariyildiz listeleri) kullanılmıyor. Neden: sorun "bu gerçek Türkçe kelime mi" değil, "bu kelime bir kategori adına yeterince yakın mı". Sözlük, kategori listesinin kendisi; gerçek kelime çakışmaları küçük, elle yazılan bir dur-listesiyle kapatılıyor.

Kurallar (`ChatTools::correctCategoryTypos()`, `isCategoryTypo()`):
1. **Önce Türkçe normalizasyon** (`normalizeTurkish`: küçük harf + ş/ç/ğ/ı/ö/ü → s/c/g/i/o/u), hem mesajda hem kategori adında. "tisort" ↔ "tişört" mesafe 0 — bulanık yola hiç girmez, normal eşleşme bulur.
2. **Sadece hiçbir şeyle eşleşmeyen kelimeler:** kategori, marka, renk kelimesiyle TAM eşleşen, ya da fiyat/beden kelimesi olan (`maxCuePattern`/`minCuePattern` + tl/lira/civar/numara/beden) kelimelere dokunulmaz.
3. **Uzunluğa göre eşik** (iki kelimeden KISA olanın uzunluğu): 3 harf ve altı hiç yok (hem mesaj kelimesi hem kategori kelimesi için); **4 harfte sadece bitişik harf yer değiştirmesi**; 5-6 harfte OSA ≤ 1; 7 ve üstünde OSA ≤ 2. Damerau-Levenshtein/OSA (`osaDistance`), bitişik harf yer değiştirmesi tek hata.
4. **Belirsizlikte tahmin yok:** kelime eşik içinde iki veya daha fazla FARKLI kategori kelimesine yakınsa düzeltilmez ("kabak" → Kazak mı Kaban mı?). Aynı kelime birden fazla kategoride geçiyorsa (Kadın/Erkek "Tişört") bu belirsizlik değil, normal çok adaylı akış.
5. **Dur-listesi** (`CATEGORY_TYPO_STOP_WORDS`): gerçek bir kelime yanlışlıkla bir kategoriye kayarsa elle eklenir. SADECE test çalıştırmasında yakalanan gerçek hatalardan oluşur, internetten indirilmez. Şu an: `kazik` (→ Kazak), `durak` (→ Dudak), `kumar` (→ Kumaş).

**Mentor kuralından tek sapma — 4 harf (Gizem kararı, 2026-09-28):** Mentorun kuralı 4-6 harfte her türlü tek hatayı (ikame/ekleme/silme) kabul ediyordu; 4 harfte sadece bitişik harf yer değiştirmesi kabul ediliyor (marka tarafıyla aynı kural). Nedenleri:
- Donmuş test: `CategoryMatchingTest::test_short_category_names_are_not_fuzzy_matched` "emek" → "Etek" (tek ikame) eşleşmemesini bekliyor.
- 4 harfte gerçek kelimeler çok sık yakın çıkıyor; yerel katalogda elle bulunan çakışmalar: emek, etik → Etek; spot → Spor; kaza → Kazak; yasa → Ev & Yaşam; vaat → Saat; baki → Bakım; alet → Şarj Aleti. Dur-listesi sadece testte yakalananlarla dolduğu için bunların çoğu canlıda sessizce yanlış kategoriye giderdi. Mentorun örneklerinin hiçbiri 4 harfli değil (tisort, tişot, kulaklk, pantolan) — sapma bir şey kaybettirmiyor.
- "kaza" ve "spot" bu kuralı kilitleyen testte (`test_four_letter_real_words_are_not_corrected_by_substitution_or_deletion`).

Akış (değişmedi): sadece normal eşleşme (`resolveCategoryCandidates`) HİÇ aday bulamazsa devreye girer; düzeltilen mesaj normal akıştan tekrar geçirilir (Dilim 2 yedek adayı eklenince o da otomatik dahil olur). Aday çıkarsa `extractFilters()` çıktısında `category_is_fuzzy = true` (`brand_is_fuzzy` simetriği; state'e yazılmaz, sadece o turun bayrağı). Controller sadece ürün gösterirken (`show_products` dalı) `"Kulaklık" kategorisini mi demek istedin?` notunu başa ekler; soru sorulurken not eklenmez. Türkçe ekli kelimeler ("tişörtler") normal substring eşleşmesiyle bulunmaya devam ediyor.

## Madde 10 kararı — sepet sorgusu tespiti

Mesajda "sepet" kökü geçiyor VE `ekle`/`cikar`/`sil`/`kaldir` kelimelerinden hiçbiri geçmiyorsa `matchCartIntent()` `true` döner ("sepetim" tek başına da yeterli). Yerleştirme: `ChatController.php`'de `extractFilters` çağrısından hemen sonra, kategori/marka/fiyat dallarından ÖNCE — `true` ise doğrudan `execute('get_cart', [], $user)`, Ollama'ya hiç gidilmez.

## Madde 11 kararı — Ollama zaman aşımı ve hata mesajı

1. Zaman aşımı: 45 saniye (`OllamaClient.php`, `Http::timeout(45)`).
2. Hata mesajı: "Şu an cevap veremiyorum, birazdan tekrar dener misin?"
3. Konuşma geçmişine KAYDEDİLMEZ — `respond()` kullanılmadan doğrudan `response()->json(...)` ile dönülür (sabit fallback cevapları geçmişe girerse bir sonraki turda Ollama'nın kendi cevaplarını bozabiliyor, bkz. Ollama get_cart bulgusu).
