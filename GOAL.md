# GOAL.md

## Proje nedir

T-Soft (Tekrom Teknoloji) bünyesinde staj kapsamında geliştirilen, yapay zeka destekli e-ticaret alışveriş asistanı. Laravel backend + React frontend + Ollama LLM (tool-calling).

**Ürün vizyonu (2026-10-05, mentor):** Chatbot bağımsız, **çok mağazalı** bir ürün. Her T-Soft mağazası (A şirketi de B şirketi de) bizden **kendi mağazasına özel bir izleme kodu** alır, kendi paneline ekler ve botu kullanır. Bot T-Soft'un kaynak koduna ihtiyaç duymaz; tek ihtiyacı bir mağaza. İzleme kodu başta mağazaya elle verilir; ileride bizim bir yönetim panelimiz olacak (mağaza ekleme, izleme kodu üretme — bkz. STATE.md → Yol haritası → İleride).

## Şu anki kapsam

Sohbet üzerinden ürün keşfi/arama: marka, kategori, renk, fiyat filtreleriyle ürün bulma. Kullanıcı doğal dilde yazıyor ("siyah nike ayakkabı getir"), sistem bunu ya deterministik eşleştirme ile ya da LLM'in tool-calling'i ile gerçek bir katalog sorgusuna çeviriyor.

**Platform (2026-10-05):** şimdilik sadece T-Soft mağazaları. Başka e-ticaret platformları kapsam dışı.

## Mimari yön (neden böyle kurduk)

İki tür problem var ve ikisine de farklı çözüm gerekiyor:

- **Veri-temelli eşleştirme** (marka, kategori, renk): cevap kümesi DB'den biliniyor, yeni ürün/kategori eklendiğinde otomatik ölçekleniyor, kod değişikliği gerekmiyor. Bunun için deterministik kod (kelime-sınırlı tam eşleşme + OSA/transpozisyon tabanlı bulanık eşleşme) tercih ediliyor — hem daha hızlı hem daha güvenilir, LLM'e hiç gitmiyor.
- **Konuşma-akışı eşleştirmesi** (takip cevapları, "hayır"/"farketmez" gibi bağlama bağlı ifadeler): bu DB'den gelmiyor, kalıp bazlı — ve kalıp listesi yazarak ölçeklenmiyor. Burada hedef, tek tek `isX()` fonksiyonu biriktirmek yerine, konuşma başına yapılandırılmış bir filtre durumu (state) tutup bunu her turda güncellemek. Bu konu aktif olarak tasarlanıyor (bkz. STATE.md).

Ollama'nın asıl değeri, cevap kümesi önceden bilinmeyen, gerçekten açık uçlu isteklerde ("hediye önerisi", "bana uygun bir şey bul" gibi) ortaya çıkıyor — bilinen/kapalı kümeli sorularda deterministik kod tercih ediliyor çünkü küçük/lokal modelin ham tool-calling güvenilirliği düşük.

### Entegrasyon mimarisi (2026-09-28, mentor yol haritası; 2026-10-05 çok mağaza)

```
Mağaza A sayfası (A'ya özel izleme kodu) ─┐
Mağaza B sayfası (B'ye özel izleme kodu) ─┴→ widget.js → ngrok (demo) → Laravel + Ollama
                                              │
                                              └─ sepet aksiyonları: tarayıcıda, mağazanın kendi sepet uçlarıyla
```

- Her mağaza kendi paneline kendine özel bir izleme kodu ekler; kod `widget.js`'i yükler. Widget bizim React sitemizden ayrı, tek dosyalık gömülü bir chat (Shadow DOM, temanın CSS'iyle çakışmaz).
- Widget her mesajı sayfa bağlamıyla (sayfa tipi, açık ürün, sepet adedi/tutarı) girişsiz `/api/widget/chat` ucuna yollar. Demo için kiralık sunucu yok: lokal backend ngrok ile dışarı açılır, script ve API aynı tünelden sunulur. **Ürün için ngrok + dizüstü yeterli değil, kalıcı sunucu gerekiyor** (hangi sunucu olacağı açık soru; bkz. STATE.md → Açık riskler → Adım 7 h).
- **Çok mağaza (2026-10-05):** widget her mesajla mağaza kimliğini gönderir (koddaki anahtar mı, sayfa adresi mi — STATE.md → Adım 7 → 04'te kararlaştırılacak). Sohbetler, ürünler ve kategoriler bir mağazaya bağlıdır; katalog senkronu mağaza bazında çalışır; CORS izinleri kayıtlı mağaza adreslerine göre verilir. Eşleştirme ve arama sadece o mağazanın verisinde çalışmalı. Demo tek mağazayla yapılır, ama yapı ikinci mağazaya hazır kurulur.
- Ürün araması ve LLM backend'de çalışır; katalog T-Soft vitrin API'sinden lokal DB'ye senkronlanır.
- Sepet aksiyonlarını backend çalıştırmaz, cevapta `actions` olarak önerir; widget bunları müşterinin kendi oturumunda uygular. Aksiyondaki ürün/varyant ID'leri LLM'in serbest metnine bırakılmaz, kodda doğrulanır (mimari prensiple aynı çizgi; bkz. STATE.md → Açık riskler → Adım 7).

**Ana kural:** backend T-Soft'a sepet ya da müşteri için hiç bağlanmaz.

**Kişisel veri:** sayfadaki `MEMBER_INFO`'dan backend'e sadece `logged_in` (true/false) bilgisi gönderilir; e-posta, telefon vb. gönderilmez (KVKK). **Güncelleme (sprint 2026-11-22):** üye kimliği (`MEMBER_INFO.ID`) de gider — sohbet geçmişi ve profil için; doğrulanmamış (KARARLAR.md → "Sohbet geçmişi + event SDK…" → açık sorular).

## Hedef davranış: yönlendirmeli filtreleme

- Kullanıcı bir ürün türü yazınca bot, ürünleri göstermeden önce o kategoriye uygun, değişme ihtimali düşük özellikleri sorar. **Ön soru olarak sadece şunlar sorulabilir: cinsiyet, alt kategori/tür, numara/beden.** En fazla 3 soru.
- **Marka, renk ve fiyat ön soru olarak SORULMAZ.** Önce birkaç ürün gösterilir, sonra bunlar "marka tercihin var mı?" gibi değişebilir filtre önerileri olarak sunulur.
- Belirsiz üst kategori yazılırsa ("çanta") ilk soru alt kategori olur.
- Kullanıcının ilk mesajda zaten söylediği özellikler tekrar sorulmaz.
- Kullanıcı "farketmez/atla" derse doğrudan ürünlere geçilir.
- Sorulacak anlamlı bir özellik yoksa ürünler doğrudan gösterilir.
- Katalogda doğrudan karşılığı olmayan istekler ("sarı hediyelik eşya") uygun kategorilere yönlendirilir.
- Sorular hem seçenek (buton/kart) hem serbest metin olarak cevaplanabilir.
- Sorulacak özellikler kategori bazında elle yazılmamalı, mümkün olduğunca o kategorideki ürün verisinden türetilmeli.

**Sorulabilir özellik kavramı**: Bir özelliğin ön soru olarak sorulabilmesi için iki koşul birlikte gerekir: (1) o kategorideki ürünler arasında gerçekten farklılaşıyor olması (veri varyasyonu var — ör. `numara` değerleri farklı), (2) kullanıcıya doğrudan sorulacak türden olması (`numara` evet, `garanti_suresi` hayır — garanti süresi bir tercih değil, ürünün sabit bir özelliğidir). Hangi özellik TÜRLERİNİN prensipte sorulabilir olduğu ayrı bir listede tanımlanacak; bir kategoride fiilen sorulup sorulmayacağına ise veri (o kategoride gerçekten farklılaşıyor mu) karar verecek. Bu listenin ve mekanizmanın tasarımı akış aşamasında yapılacak, henüz yapılmadı.

## Genellenebilirlik (2026-09-24)

**Hedef:** Bot ileride T-Soft paneline geçip farklı mağazalarda (giyim, yemek, yöresel ürün…) çalışacak. Kod belirli bir kataloğa göre yazılmamalı: kategori ağacının derinliği, özellik adları ve seçenekler veriden okunmalı. Sabit kategori/özellik listeleri, belirli bir derinlik ya da belirli isim kalıpları ("Kadın Ayakkabı" gibi) varsayımı yapılmamalı.

**Gözlem:** T-Soft demo mağazasında Kadın/Erkek/Çocuk en üst kategori; yerel projede `Giyim > Kadın > Üst Giyim > Tişört`. Kod iki yapıda da çalışmalı — testler de iki yapıyı birlikte kapsamalı (sığ ve derin ağaçlar yan yana).

**Üç katmanlı yön:**
1. **Yapılandırılmış filtreler** (şu an): kategori, marka, renk, fiyat, numara/beden — DB alanlarından deterministik eşleştirme.
2. **Metin / semantik arama:** ayrı bir alanda tutulmayan özellikler ("glutensiz", "acılı", "ışıklı") ürün adı/açıklamasından aranır. Aşama 2'den sonra (bkz. STATE.md → Yol haritası).
3. **LLM yorumlayıcı** (Aşama 3): açık uçlu istekleri yukarıdaki iki katmana çeviren yorum katmanı.

**Veri erişimi (2026-09-28, netleşti — 2026-09-25'teki rest1 kararının yerini aldı):** T-Soft **vitrin API'si** (`/api/v3/storefront/…`, token gerektirmeyen herkese açık uç), yedek olarak **ürün feed'i** (`/feed/openai.csv`; gerçek stok adedi ve varyant grupları yok). Veri `tsoft:sync-catalog` komutuyla lokal DB'ye senkronlanır (bkz. STATE.md → Yol haritası → Adım 7 → 05). **rest1 web servisi son çare (2026-10-07):** önce mağazanın kendi uçları (vitrin API'si, tarayıcının attığı istekler) kullanılır; bunlar CSRF ya da bot engeline takılırsa rest1'e geçilir. **T-Soft kaynak koduna erişim yok (2026-10-07):** davranışlar demo mağazada Network sekmesi ve denemeyle doğrulanır; lokal T-Soft kurulumu atlandı. Eşleştirme ve karar mantığı veri kaynağının ayrıntılarına doğrudan bağımlı olmamalı. Ürünün birden fazla kategoriye bağlı olup olamayacağı sorusu hâlâ açık (vitrin API çıktısıyla doğrulanabilir), bkz. STATE.md → Mentora sorulacaklar.

## Uzun vadeli vizyon

**Danışman katmanı (Gizem, 2026-10-17 — repo ayırmadan sonra, öneri adımından önce):** Bot bir filtre menüsü gibi sorgulamak yerine satış danışmanı gibi davranır. Belirli istekte ürünü doğrudan gösterir; belirsiz istekte (yalnız renk/fiyat/marka) gerekirse tek soru (cinsiyet) sorup kategorilerden karışık bir seçki sunar, daraltmayı zorunlu soru değil öneri olarak verir. Katalog klasör adları yerine ürün adları ve ihtiyaç diliyle konuşur; gösterdikten sonra aynı filtrelerle diğer kategorileri önerir. Karar (ürün, fiyat, stok, ne sorulacağı) kodda kalır; cevap metnini model danışman diliyle yazar, ürün/fiyat uyduramaz. Temiz bot reposunda yapılır, çünkü sohbet akışını ve cevap yazımını değiştirir. İlkeler: KARARLAR.md → "Danışman katmanı — ilkeler"; ileride sektörden bağımsız tamamlayıcı öneri modülü (kombin, tarif, aksesuar) — SONRA.md → İleride.

**Öneri adımı (2026-10-07, yol haritasına girdi — 06 ve repo ayırmadan sonra; 2026-10-17: Danışman katmanından sonra):**
- Widget müşteri hareketlerini (baktığı ürünler, sepet anlık görüntüleri) `visitor_id` ile bizim DB'ye kaydeder; kayıt **çerez onayına bağlıdır**.
- Sipariş geçmişi önce mağaza ucuyla, müşterinin kendi oturumunda (tarayıcıda) alınır — ana kuralla uyumlu: backend T-Soft'a müşteri için bağlanmaz.
- Tarayıcıdan gelen müşteri numarasına kimlik olarak güvenilmez.
- (Önceden "bilinçli olarak ertelendi" idi.)

**Aşama 4 — sepet aksiyonları (2026-09-28, yeni entegrasyon mimarisiyle güncellendi):**
- Sepete ekleme / sepeti gösterme / sepetten çıkarma sohbetten tetiklenir, ama **tarayıcıda, widget içinde, müşterinin kendi oturumuyla** çalışır (bkz. "Entegrasyon mimarisi"; STATE.md → Yol haritası → Adım 7 → 04 + 06). Backend aksiyonu sadece önerir (`actions`), çalıştırmaz.
- Sepete eklemeden önce kullanıcıdan onay alınması önerildi; karar mentorda (STATE.md → Mentora sorulacaklar).
- Eski hali (2026-09-25: T-Soft API'siyle sepet yazma, müşteri kaydı/adres, sipariş oluşturma, asistan tarafı profil tablosu) **İPTAL** — ana kural gereği backend T-Soft'a sepet ya da müşteri için bağlanmıyor.
- **Sohbetten sipariş akışı artık planda (yeni görev, hocadan — Gizem 2026-10-20; 06'dan sonra, event toplamadan önce):** sipariş oluşturma, adres ve ödeme sohbetten; akışı kod yönetir, şifre / T.C. kimlik no / kart bilgisi sohbete girmez, geri dönüşsüz her adımdan önce açık onay butonu — para hareketi olan adım asla açık kullanıcı onayı olmadan çalışmaz. Ayrıntı: KARARLAR.md → "Adım 7 → Sohbetten sipariş akışı".

**Kapsam dışı** (bkz. STATE.md → Yol haritası → "ŞİMDİLİK KAPSAM DIŞI"):
- Sesli model (STT/TTS), mobil uygulama.
- (Sendheap bağlantısı — satın alma geçmişine göre öneri — 2026-10-06'da kapsam dışından çıkarıldı, STATE.md → Yol haritası → İleride; 05-06'dan önce başlanmaz.)
- T-Soft dışındaki e-ticaret platformları (2026-10-05; şimdilik sadece T-Soft mağazaları).

## Döngü hedefi (ölçülebilir)

Mevcut odak: Adım 7 — T-Soft entegrasyonu (2026-10-07 sırası: A → 05 → 06 → repo ayırma → öneri adımı; 2026-10-17: 06 → repo ayırma → Danışman katmanı → öneri adımı; bkz. STATE.md). Aşama 2'nin devamı (yönlendirmeli filtreleme, Dilim 2-5) entegrasyon bittikten sonra. Entegrasyon boyunca ölçüt: mevcut taban (2026-10-17: 237 test / 237 yeşil / 0 kırmızı) korunur, yeni adımların testleri yeşile döner.

Başarı ölçütü: PHPUnit test sonucu (`cd backend && ./vendor/bin/sail artisan test`).

**Aşama 1 (Adım A + B — `extractFilters`/`matchPrice` refaktörü):**
- Tüm regresyon testleri (1a-1e, 2 hariç) yeşil kalır.
- `extractFilters` ve `matchPrice` testleri, ve kategori+fiyat controller testi ("1000 TL altı kulaklık") yeşile döner.
- 4a **kırmızı kalır** — bu, sonraki aşamanın hedefi, bu aşamanın kapsamında değil.

**Aşama 2 (yönlendirmeli filtreleme akışı):**
- 4a ve akışın kendi testleri yeşile döner.
- Aşama 1'de yeşil olan hiçbir test bozulmaz.

**Holdout:** Adım A ile Adım B arasında kurulacak — Claude'un içeriğini göremeyeceği ayrı bir test seti. Amacı: `matchPrice`'ın (ve genel filtre çıkarımının) sadece bilinen test cümlelerine göre ayarlanmadığını, gerçekten genel çalıştığını ölçmek. Kurulum yöntemi o aşamada ayrıca tasarlanacak.

**Aşama 2 holdout'u (2026-09-25; 2026-10-17 güncellendi):** İki parçaya ayrıldı.
- **Tek mesajlık kısım — 05 devamında öne çekildi (2026-10-17):** holdout = `backend/storage/app/eval/sinav-*.json` (Gizem yazar; Claude açmaz, sadece `chat:catalog-eval --sadece-skor` ile çalıştırır — CLAUDE.md). Katalog = yerel test mağazasının `database/catalogs/demo-giyim.json` dosyası (T-Soft demo kataloğu değil; kontrol ettiğimiz, plana uyduğu testle doğrulanan bir katalog). Ölçülen, botun ilk mesajdaki gerçek kararı: ✓ doğru / ✗ yanlış / ↷ ertelendi.
- **Çok turlu kısım (soru sonrası cevabın işlenmesi) — 7B'de, Dilim 2 ile kalır:** eval formatı o zaman tek mesaj yerine mesaj dizisi alacak şekilde genişletilir.
- Ayrıntı: STATE.md → Yol haritası → 05 → "05 DEVAMI" ve AŞAMA 2 devamı → 7B.
