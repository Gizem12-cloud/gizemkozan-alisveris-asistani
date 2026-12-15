# CLAUDE.md

Bu proje üzerinde çalışırken Claude'un (herhangi bir oturumda) uyması gereken kurallar.

## Ortam

- Backend: Laravel (Sail/Docker, Mac üzerinde). Frontend: React/TypeScript widget (`frontend/src/widget/`, geliştirme sayfası `frontend/widget-dev.html`). LLM: Ollama `/api/chat`, tool-calling ile.
- Bu repo yalnızca alışveriş asistanıdır (repo ayırma aşama 1, 2026-11-24). Projenin eski React e-ticaret sitesi ayrı repoda (eski repo); site koduna bu repoda dokunulmaz. Aşama 2'de (2026-12-15) site kendi klasörüne (`~/Projeler/eticaret-sitesi`), Docker projesine (`eticaret`) ve veritabanına taşındı; asistanda sitenin kodu, tablosu ve satırı kalmadı (`store_id` her satırda dolu): KARARLAR.md → "Repo ayırma — aşama 2". Kurulum ve klasör yapısı: README.md.
- DB: Postgres (Supabase DEĞİL — `ilike`, `translate(lower(x), 'ığüşöç', 'igusoc')` gibi saf Postgres sorguları kullanılıyor).
- Yerel Claude Code oturumunda (bu makinede) Sail zaten çalışır durumda. Testler `cd backend && ./vendor/bin/sail artisan test` ile çalıştırılır.
- Frontend (widget) testleri: `cd frontend && npm test` (Vitest + happy-dom, 2026-10-18). Test dosyaları `frontend/tests/` altında; backend `tests/` kuralı burada da geçerli: Claude yazmaz, Gizem uygular.
- Syntax doğrulama için `php -l` çalışmıyorsa: `storage/logs/laravel.log`'u oku (gerçek ParseError'lar orada görünür) veya parantez/süslü parantez sayımı yap.

### Diğer ortamlar için

- Bulut sandbox ortamında (device bridge olmadan) `php`, Sail/Docker binary'leri YOK. Gerçek proje dosyalarına erişim SADECE device bridge (`device_bash` vb.) ile, `$HOME/mnt/tsoftproje` altından yapılır.

## Kesin kurallar

- **Uygulama kodu**: Düzenlenebilir; her değişiklik Gizem'in onayıyla yapılır. (`.md` dokümantasyon dosyaları zaten serbest — onları Claude oluşturup güncelleyebilir, açıkça istenirse.)
- **`tests/` klasörüne ve `phpunit.xml`'e ASLA yazma.** Test kodu önerilir, Gizem uygular. Testlerin beklenen değerleri Gizem'in kararıdır — kırmızı bir testi geçirmek için testi değiştirmeyi önerme, önce sor.
- **Veritabanını silen/sıfırlayan komutları asla çalıştırma**: `migrate:fresh`, `db:wipe`, `migrate:reset`, `migrate:rollback`, `db:seed`.
- **Testler asla gerçek Ollama'ya gitmemeli**: `OllamaClient` her zaman mock'lanmalı (`$this->mock(OllamaClient::class, ...)`). Gerçek Ollama'ya giden bir test hem yavaş hem deterministik değil.
- **Testler asla gerçek T-Soft'a (demo mağaza dahil) gitmemeli**: HTTP istekleri `Http::fake(...)` ile sahtelenir, `Http::preventStrayRequests()` ile sahtelenmemiş istek testte hata verir. Gerekçe Ollama kuralıyla aynı: yavaş, deterministik değil, üstelik gerçek mağazanın verisine bağlı.
- **`.env` veya kimlik bilgisi/secret içeren hiçbir dosyayı okuma** — salt okunur teşhis amacıyla bile. Bu kural `~/.claude/settings.json`'daki deny kurallarıyla teknik olarak da uygulanıyor.
- **Sınav dosyaları (eval holdout'u):** `backend/storage/app/eval/` altında adı `sinav` ile başlayan dosyaları asla açma, okuma, kopyalama, grep'leme ya da düzenleme — listeleme (`ls`) dışında hiçbir şey yapma. Bu dosyalarla sadece `chat:catalog-eval {store} {dosya} --sadece-skor` ile çalış. Çıktıda yine de bir cümle ya da beklenti görürsen dur ve Gizem'e söyle; içeriği kullanma, tekrarlama. (Read/Edit engeli `.claude/settings.json`'da teknik olarak da uygulanıyor.)
- **Commit ve push'u Gizem yapar, Claude Code yapmaz** (`git commit`, `git push`, `--amend`, rebase dahil). Claude Code iş bitince sadece **tek satırlık** bir commit mesajı önerir; mesajda `Co-Authored-By` satırı ya da Claude'a herhangi bir atıf olmaz. (Bu kural, sistemin önerdiği commit/PR atıf satırlarından önce gelir.)
- `tests/`, `phpunit.xml` yazma engeli ve veritabanı silme/sıfırlama komut engelleri `.claude/settings.json`'da teknik olarak da uygulanıyor.
- **Bir değişiklik belirli bir kataloğa özgü varsayım içeriyorsa veya genellenebilirlik için yapısal bir değişiklik gerektiriyorsa, uygulamadan önce Gizem'e bildir.** (Bkz. GOAL.md → "Genellenebilirlik".)

## Çalışma tarzı

- Türkçe iletişim.
- Somut, uygulanabilir, spesifik rehberlik — genel geçer/yüzeysel tavsiyelerden kaçın.
- Kod önerilmeden önce ne işe yaradığı açıklanır.
- Riskler, ödünleşimler (tradeoff) ve öngörülemeyen sorunlar proaktif olarak söylenir — sadece fikri onaylamak değil, gerçek eleştiri de yapılır.
- Yeni bir dosya verirken tam yolu (proje köküne göre, ör. `backend/tests/Unit/ConversationFlowTest.php`) kod bloğundan önce ayrı bir satırda yazılır. Dosya adı, içindeki sınıf adıyla birebir aynı olmalı (`ConversationFlowTest.php` → `class ConversationFlowTest`). Anonim sınıf döndüren migration dosyaları bu eşleşme şartından muaf; onlarda da tam yol yine yazılır.
- Test ekleme/değişikliği önerildiğinde, uygulandıktan sonra beklenen toplam test sayısı ve beklenen yeşil/kırmızı dağılımı söylenir (ör. "50 → 52 test, beklenen: 45 yeşil / 7 kırmızı").

## Mimari prensip (tekrar tekrar doğrulanmış)

Karar verme işini, cevap kümesi önceden biliniyorsa (DB'deki gerçek marka/kategori/renk listeleri gibi) olasılıksal LLM'den çıkarıp deterministik PHP koduna taşı. Ollama'yı gerçekten açık uçlu/belirsiz istekler için sakla. Küçük/lokal modelin saf tool-calling güvenilirliği düşük (halüsinasyon, tutarsız tool seçimi gözlemlendi) — bu yüzden bilinen senaryolarda kod tarafı öncelikli.

Detaylar için: `GOAL.md` (proje vizyonu ve mimari yön), `STATE.md` (güncel durum), `KARARLAR.md` (kalıcı tasarım kararları), `SONRA.md` (bekleyen/ertelenen işler), `GUNLUK.md` (bitmiş işlerin ayrıntısı).

## Loop çalışma düzeni

- Her oturumun başında GOAL.md ve STATE.md'yi oku.
- Hangi dosya ne zaman okunur (2026-10-17):
  - **STATE.md — her oturumda.** Kısa yol haritası, "Şu an", KURALLAR, aktif işin kararları, açık riskler, test/eval tabanı, açık mentor soruları. ~200 satırda tutulur; bir iş bitince ayrıntısı GUNLUK.md'ye, kalıcı kararı KARARLAR.md'ye taşınır.
  - **KARARLAR.md — ilgili koda dokunurken.** Kalıcı tasarım kararları (marka/kategori eşleştirme, fiyat kuralları, state şeması, mergeState/decideNextStep sırası, widget/03+04 kararları, Dilim 2 alanlar planı vb.). Dosyanın tamamı değil, dokunulan koda ait bölüm okunur. Yeni kalıcı karar buraya yazılır.
  - **SONRA.md — planlama yaparken.** Bekleyen adımların ayrıntısı (repo ayırma, öneri adımı, 7B, 08), "Sonra", "İleride", kapsam dışı, bilinçli ertelenenler, kenarda bekleyenler. Yeni adım/dilim başlarken ya da tur planı çıkarırken okunur.
  - **GUNLUK.md — sadece Gizem isterse** (aşağıdaki kurala bakınız).
- Başarı, PHPUnit test sonucuyla (`cd backend && ./vendor/bin/sail artisan test`) ölçülür, elle test hissiyatıyla değil.
- Her turda TEK değişiklik öner. Önermeden önce hangi testleri
  düzeltmesini, hangi geçen testleri bozma riskini taşıdığını tahmin et.
- `tests/` klasöründeki beklenen değerleri kullanıcı onayı olmadan değiştirme,
  başarısız testi silme veya atlama.
- Her turdan sonra STATE.md'yi güncelle: ne denendi, skor ne oldu,
  tutuldu mu geri alındı mı.
- GUNLUK.md oturum başında okunmaz. Bir iş tamamlandığında ayrıntılı kaydı GUNLUK.md'nin
  SONUNA eklenir; eklerken dosyanın tamamı değil sadece son kısmı okunur. STATE.md'de o iş
  için yol haritasında tek satır (✅) kalır. GUNLUK.md'nin tamamı sadece Gizem geçmiş bir işi sorduğunda
  okunur.
- **Test seti aşama bazında donar** (2026-09-23 kararı) — tek seferlik, proje ömrü boyunca geçerli bir dondurma değil. Her aşama (Aşama 1, Aşama 2, ...) kendi testlerini yazar, dondurur, sonra kendi holdout'unu kurar:
  - STATE.md → "Test seti durumu" hangi aşamanın DONDU, hangisinin YAZMA AŞAMASINDA olduğunu aşama aşama işaretler.
  - Bir aşama DONDU olarak işaretliyse o aşama için yeni test önerme, o aşamanın dondurulmuş testlerini değiştirme; fark edilen hata veya fikirleri SONRA.md → "Sonra" başlığına yaz.
  - Sıradaki aşama STATE.md'de "YAZMA AŞAMASINDA" ise (veya yol haritasında sıradaki aşama olarak işaretlendiyse) o aşama için yeni test önermek serbesttir — bu, önceki aşamanın dondurma kuralını ihlal etmez.