# GUNLUK.md

Tamamlanan işlerin ayrıntılı, sade dilli kaydı. **Sadece sonuna eklenir, hiçbir şey silinmez.**
Oturum başında okunmaz — bkz. CLAUDE.md → "Loop çalışma düzeni". STATE.md'de her iş için
1-2 satırlık özet ve bu dosyaya işaret var; ayrıntı gerektiğinde buraya bakılır.

---

### Aşama 1 — Adım A: extractFilters ve marka eşleştirme (2026-09-23) — commit a5ffae3

- **Sorun:** Kategori ve marka/renk aynı mesajda gelince (ör. "kahverengi nike ayakkabı") filtreler karışıyor ya da kayboluyordu. "çanta neler var" gibi mesajlar yanlışlıkla "Zara" markasına eşleşiyordu.
- **Sebep:** Marka eşleştirme substring tabanlıydı (tam kelime değil) — "çanta" gibi sıradan kelimeler bulanık markaya (Zara) yakın çıkabiliyordu. Kategori bulununca bulanık marka aramasının hiç denenmemesi geçici bir sıralama hilesiydi, genel bir çözüm değildi.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `extractFilters()`, `resolveCategoryCandidates()`, `matchBrandExactWord()` (tam kelime eşleşmesi, substring değil), `matchBrandFuzzyOsa()` + yardımcılar `osaDistance()` (Damerau-Levenshtein, sadece bitişik harf yer değiştirmesi), `isSingleAdjacentTransposition()`, `containsConsecutiveWords()`.
- **Test:** 35 test → **22 yeşil, 13 kırmızı** (önceki 8 yeşilden regresyon yok; kalan 13 Adım B/akış kapsamı, hedefle birebir eşleşti).
- **Not:** Bulanık eşleşme kuralı: mesaj kelimesi tam 4 harfse SADECE bitişik-transpozisyon kabul edilir, 5+ harfse OSA mesafesi ≤1 her türlü tek hata kabul edilir. "zarar" (→Zara) ve "nikel" (→Nike) gibi gerçek Türkçe kelimelerin yanlışlıkla marka sayılmaması için elle küçük bir istisna listesi (`['zarar', 'nikel']`) eklendi — bu geçici bir çözüm, ileride Türkçe sözlük tabanlı bir çözüme geçilmesi planlanıyor (bkz. STATE.md → Sonra). Seeder'daki tüm 4-harfli markalar (Nike, Zara, Puma, Sony, Mavi, IKEA) için tek-harf-ekleme/tek-harf-transpozisyon kombinasyonları sistematik olarak tarandı, başka gerçek kelime çakışması bulunmadı.

---

### Aşama 1 — Holdout kurulumu (2026-09-23, Adım A ile Adım B arasında) — commit yok

- **Sorun:** `matchPrice()`'ın (ve genel filtre çıkarımının) sadece bilinen test cümlelerine göre mi ayarlandığı, yoksa gerçekten genel Türkçe ifadelerde çalışıp çalışmadığı bilinmiyordu.
- **Sebep:** Test seti donduktan sonra Claude'un içeriğini göremeyeceği, sadece Gizem'in elinde tuttuğu ayrı bir doğrulama seti gerekiyordu — aksi halde testler bilinçsizce "ezberlenerek" geçilebilirdi.
- **Değişen yer:** Yok — kod değişikliği içermiyor, ayrı/gizli bir test cümlesi seti.
- **Test:** 10 gizli test — sonuç Adım B tamamlanınca ölçüldü: **10'da 8**.
- **Not:** 2 kayıp (ondalık virgüllü sayılar, "X ile Y arasında" kalıbında eksik sınır) o turda düzeltilmedi, "Sonra" listesine taşındı — sonradan madde 4'ün parçası oldu (bkz. aşağıda madde 4, henüz uygulanmadı).

---

### Aşama 1 — Adım B: matchPrice ve controller entegrasyonu (2026-09-23) — commit 27ff13b

- **Sorun:** Fiyat filtresi ("1000 TL altı", "500-1000 TL arası" gibi) hiç okunmuyordu; kategori+fiyat birlikte geldiğinde fiyat kayboluyordu.
- **Sebep:** `matchPrice()` fonksiyonu henüz yazılmamıştı; controller'daki karar mantığı hâlâ Adım A öncesi (eski `matchBrandExact`/`matchBrandFuzzy`/`matchCategory` çağrıları) haldeydi.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `matchPrice()` (kalıp-ailesi tabanlı: önce aralık kalıbı `X-Y TL arası`/`X ile Y TL arası`, yoksa yön kelimesi + en yakın sayı, yoksa yön kelimesiz ama TL/lira birimli çıplak sayı → max olarak yorumlanır; binlik nokta ayıracı ve "bin" çarpanı çözülüyor). `backend/app/Http/Controllers/ChatController.php` — karar bölümü `extractFilters()`'a taşındı (4 dal: tek kategori adayı+filtre / tek kategori adayı filtre yok veya çok adaylı / kategori yok+marka / hiçbiri→Ollama).
- **Test:** 35 test → **34 yeşil, 1 kırmızı** (4a — akış aşamasının hedefi, bilinçli kırmızı bırakıldı; önceki 22 yeşilden regresyon yok). Holdout: 10'da 8.
- **Not:** GOAL.md → "Döngü hedefi" → Aşama 1 kriterleri bu commit ile tamamlandı sayıldı.

---

### Dilim 1 — Konuşma hafızası iskeleti (2026-09-24) — commit a71da58

- **Sorun:** Bot her mesajı bağımsız değerlendiriyordu; önceki turda söylenen kategori/marka/fiyat/renk bir sonraki turda hatırlanmıyordu.
- **Sebep:** Konuşma başına kalıcı bir "filtre durumu" (state) yoktu — "Option B" tasarımı (`chat_conversations.context`) henüz kodlanmamıştı.
- **Değişen yer:** Yeni migration `2026_09_24_120000_add_context_to_chat_conversations_table.php` (`context` jsonb, nullable); `ChatConversation.php` (context fillable + array cast); `Category.php` (`parent()` ilişkisi eklendi); `ChatTools.php` (`emptyState()`, `mergeState()`, `decideNextStep()`, `describeActiveFilters()` + private yardımcılar `stateToFilters`/`isDescendantOfAny`/`narrowCandidatesByParentName`); `ChatController.php` (`extractFilters` sonrası `mergeState` çağrılıp context DB'ye yazılıyor, sonuç `show_products` ise yeni yoldan `search_products`'a gidiliyor).
- **Test:** 50 test → **43 yeşil, 7 kırmızı** (önceki 34 yeşilden regresyon yok). Yeşile dönen 9: `mergeState`'in 4 testi, `single_no_variation`, `moves_to_products_after_gender`, `three_question_cap`, `kadin_tisort` (ata yolu daraltması — kısmi), 4a.
- **Not:** `decideNextStep`'in "soru sor" dalları (çok adaylı → soru, tek adaylı+çocuklu → alt kategori sorusu) bilinçli olarak stub (`question: null`) bırakıldı — gerçek soru metni/seçenek üretimi Dilim 2'nin işi. `jsonb` tercih edildi çünkü Postgres'te `json` tipinin eşitlik/`DISTINCT` desteği yok.

---

### Teşhis — Ollama get_cart bulgusu (2026-09-24) — commit yok

- **Sorun:** "sepetimde ne var" tek başına sorulunca doğru çalışıyor (model doğru şekilde `get_cart` çağırıyor), ama önce başka bir tur olup ("hello" → genel fallback cevabı) sonra sorulunca model 3/3 tekrarda tutarlı şekilde bozuk bir JSON'u (`{"name": "get_cart", "arguments": {""}}`) düz metin olarak döndürüp genel fallback'e düşüyordu; bu yanlış cevap geçmişe kaydedilip bir sonraki turu da bozan kendini besleyen bir döngü oluşturuyordu.
- **Sebep:** `get_cart`, kataloğun sıfır-parametreli TEK tool tanımı — şüphe: boş `properties` şeması küçük modeli (qwen3:1.7b) şaşırtıyor, geçmiş varken tool-call üretmeyi bırakıyor. Aynı geçmişle "sarı renk ürünler var mı" doğru çalıştı, yani genel bir "geçmiş varsa bozuluyor" değil, özellikle `get_cart`'a özgü.
- **Değişen yer:** Yok — `tinker` ile üretim payload'ıyla, DB'ye yazmadan canlı teşhis.
- **Test:** Yok.
- **Not:** Bu bulgu, Madde 10'un (deterministik sepet dalı) önceliğini "mimari tercih"ten "kanıtlanmış hataya doğrudan düzeltme"ye yükseltti.

---

### Ara tur — Madde 1: Ata zinciri daraltması (2026-09-24) — commit 945f954

| | Yazıyor | Bugün (düzeltme öncesi) | Olması gereken |
|---|---|---|---|
| Kullanıcı | "kadın tişört" | İki aday (Kadın›Tişört, Erkek›Tişört) daralmıyor, tekrar soru soruluyor | Cinsiyet zaten söylendiği için tek adaya inmeli |

- **Sebep:** `narrowCandidatesByParentName()` sadece adayın BİR üst seviyesine (direkt ebeveyn ismine) bakıyordu. Test verisindeki sığ ağaçta (`Kadın > Tişört`, 2 seviye) bu tesadüfen çalışıyordu, ama gerçek/yerel ağaçta (`Giyim > Kadın > Üst Giyim > Tişört`, 4 seviye) Tişört'ün direkt ebeveyni her zaman "Üst Giyim" olduğu için "kadın" kelimesi hiçbir zaman karşılaştırılmıyordu.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `narrowCandidatesByParentName()` baştan yazıldı: artık her adayın `parent` zincirini köke kadar geziyor (yeni yardımcı `ancestorWords()`), tüm adaylarda ORTAK olan ata kelimelerini eleyip kalan ayırt edici kelimeleri mesajın kelimeleriyle (tam kelime, substring değil) karşılaştırıyor.
- **Test:** 72 test → **49 yeşil, 23 kırmızı** (önceki 45 yeşilden regresyon yok). Yeşile dönen 4: 4 seviyeli ikiz testi, 3 seviyeli bileşik-isim testi ("kadın spor ayakkabı"), renk takip testi, ve aşağıdaki Madde 2 testi.
- **Not:** Yapısal bir değişiklik olduğu için CLAUDE.md kuralı gereği önce Gizem'e bildirilip onaylandı.

---

### Ara tur — Madde 2: "kadın tişört → 3000 tl altı" (2026-09-24) — commit 945f954 (Madde 1 ile aynı, ayrı kod değişikliği gerekmedi)

| | Yazıyor | Bugün (düzeltme öncesi) | Olması gereken |
|---|---|---|---|
| Kullanıcı | "kadın tişört" sonra "3000 tl altı olsun" | Fiyat filtresi kayboluyor, mesaj Ollama'ya gidiyor | Fiyat state'e işlenip ürünler filtrelenmeli |

- **Sebep:** "kadın tişört" iki aday bıraktığı için `decideNextStep` soru soruyordu (Dilim 1'de stub); controller bu durumda state'i tamamen göz ardı edip mesajı Aşama 1'in eski (sadece o turun `extractFilters()`'ına bakan) mantığına düşürüyordu. "3000 tl altı olsun" tek başına kategori/marka sinyali taşımadığı için hiçbir dala girmeyip Ollama'ya gidiyordu — GOAL.md'nin "küçük modelin ham tool-calling güvenilirliği düşük" uyarısının bizzat gerçekleştiği yer.
- **Değişen yer:** Ayrı bir değişiklik yok. Madde 1'in `narrowCandidatesByParentName` düzeltmesi "kadın tişört"ü tek adaya indirince `decideNextStep` otomatik olarak `show_products` dalına geçti, sorun kendiliğinden çözüldü.
- **Test:** `test_kadin_tisort_then_price_followup_returns_filtered_products` — Madde 1 ile birlikte yeşile döndü.
- **Not:** Teşhis sırasında öngörülen "kendiliğinden düzelir mi" sorusu doğrulandı, ayrı bir controller değişikliği gerekmedi.

---

### Ara tur — Madde 3: Sohbet karışması (frontend) (2026-09-24) — commit db9d8c9 (kısmi) + daecf05 (tamamlandı)

| | Yazıyor | Bugün (düzeltme öncesi) | Olması gereken |
|---|---|---|---|
| Kullanıcı | A sohbetinde mesaj gönderip yanıt beklerken B sohbetine geçiyor | (a) A'nın gecikmiş yanıtı B'ye yazılıyor, `conversation_id` sessizce A'ya dönüyor; (b) "Yazıyor..." göstergesi B'de de görünüyor | Bekleyen bir isteğin sonucu sadece hâlâ o an görüntülenen sohbet için işlenmeli |

- **Sebep:** `handleSend()`'in istek dönünce çalıştırdığı `setConversationId`/`setMessages` çağrılarında isteğin HANGİ konuşma için yapıldığına dair bir kontrol yoktu (klasik stale-response / race condition). `loading` göstergesi de tek bir global boolean'dı, hangi sohbete ait olduğunu bilmiyordu.
- **Değişen yer:** `frontend/src/components/ChatWidget.tsx` — `activeConversationIdRef` (useRef) eklendi: her `handleSend` isteğin hedef konuşma id'sini yakalayıp, her `await` sonrası `isStillActive()` kontrolünden geçmeden state güncellemiyor (ana yol + 404-retry yolu + hata mesajı yolu). `pendingConversationIdRef` (ikinci ref, madde 3'ün son parçası) eklendi: "Yazıyor..." göstergesi artık `loading && pendingConversationIdRef.current === activeConversationIdRef.current` olduğunda render ediliyor.
- **Test:** Backend'e dokunulmadı (PHPUnit'e etkisi yok). `get_cart` regresyon testi eklendi (daecf05). `tsc --noEmit` temiz.
- **Not:** Option B'nin sohbet-başına `context` tasarımı tam olarak bu sorunun üzerine kurulu — düzeltilmeseydi sadece görsel bir glitch değil, yanlış konuşmanın filtre durumunu (context) kirletirdi.

---

### Teşhis — Ollama 500 teşhisi (2026-09-24) — commit yok (uygulama Madde 11'de yapıldı)

| | Bugün (teşhis anında) | Olması gereken |
|---|---|---|
| "bugün deprem oldu" gibi açık uçlu bir mesaj | Kullanıcı ~3 dakika sessizce bekleyip çıplak bir 500 hatası alıyor, sekmede hiçbir mesaj görünmüyor | Makul bir sürede ya cevap ya da anlaşılır bir hata mesajı |

- **Sebep:** `OllamaClient::chat()` 180 saniyelik zaman aşımıyla Ollama'ya istek atıyordu; Ollama yanıt vermeyince fırlatılan `ConnectionException`, `ChatController.php`'de try/catch'e sarılı olmadığı için doğrudan Laravel'in varsayılan 500 sayfasına düşüyordu. `storage/logs/laravel.log`'da gerçek kayıt bulunarak doğrulandı (180003 ms zaman aşımı, o günün tarihiyle).
- **Değişen yer:** Yok bu turda — sadece teşhis + öneri. Asıl düzeltme Madde 11'de yapıldı.
- **Test:** Yok.
- **Not:** İlk "kullanıcı sekmeyi kapatmış olabilir" tahmini yanlıştı, kod satır satır izlenip geri çekildi — `activeConversationIdRef` mekanizması (araya sohbet değişimi girmeden) bu senaryoda suçlu değil. İkinci güçlü aday (Vite Fast Refresh/HMR'ın bekleyen isteği artık var olmayan eski bileşene bağlaması, React'in "unmounted component" uyarısıyla sessizce yutması) kodla doğrulanamadı — DevTools Console ile gözlemsel doğrulama öneriliyor, henüz yapılmadı/çözülmedi.

---

### Madde 10 — Sepet soruları için deterministik dal (2026-09-25) — commit d2b04fd

| | Yazıyor | Bugün (düzeltme öncesi) | Olması gereken |
|---|---|---|---|
| Kullanıcı | "sepetimde ne var" / "sepetim" | Ollama'ya gidiyor, geçmiş varken model bazen bozuk cevap üretiyor (bkz. Ollama get_cart bulgusu) | Bilinen, kapalı kümeli bir soru olduğu için doğrudan kod tarafında cevaplanmalı |

- **Sebep:** GOAL.md'nin mimari prensibi ("cevap kümesi biliniyorsa kod tarafına taşı") + get_cart'ın kanıtlanmış hatası.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `matchCartIntent(string $message): bool` eklendi: mesaj normalize edilip (`normalizeTurkish()`) "sepet" kökü geçiyor VE `ekle`/`cikar`/`sil`/`kaldir` kelimelerinden hiçbiri geçmiyorsa `true` döner. `backend/app/Http/Controllers/ChatController.php` — `extractFilters()`'tan hemen sonra, kategori/marka/fiyat dallarından ÖNCE kontrol ediliyor; `true` ise doğrudan `execute('get_cart', [], $user)`, Ollama'ya hiç gidilmiyor.
- **Test:** 80 test → **57 yeşil, 23 kırmızı** (önceden yeşil olan hiçbir test kırmızıya dönmedi; kalan 23 kırmızının madde 10'la ilgisi yok — dilim 2/madde 4-9 kapsamı).
- **Not:** "sepetim" TEK BAŞINA da sepet sorgusu sayılıyor — Gizem'in onayladığı basitleştirme kararı, ayrı bir soru-kalıbı kontrolünü ("ne var"/"göster" listesi) gereksiz kıldı. Bilinen, kabul edilen risk: "sepetim gibi bir X var mı" türü nadir bir kullanım da artık yanlışlıkla sepet sorgusu sayılır.

---

### Madde 11 — Ollama zaman aşımı + hata mesajı (2026-09-25) — commit d7a79c4

| | Bugün (düzeltme öncesi) | Olması gereken |
|---|---|---|
| Ollama yanıt vermeyince | 180 saniye bekleyip çıplak 500 hatası | 45 saniyede makul bir hata mesajıyla dönmeli, bu mesaj konuşma geçmişine kaydedilmemeli |

- **Sebep:** Ollama 500 teşhisinin doğrudan devamı — zaman aşımı hem çok uzundu hem yakalanmıyordu. Sabit fallback cevapları geçmişe kaydedilirse bir sonraki turda Ollama'nın kendi cevaplarını bozabiliyor — get_cart bulgusunda gözlemlenen "kendini besleyen döngü" ile aynı risk sınıfı, Gizem'in bu nedenle geçmişe kaydetmeme kararı verdi.
- **Değişen yer:** `backend/app/Services/OllamaClient.php:36` — `Http::timeout(180)` → `Http::timeout(45)`. `backend/app/Http/Controllers/ChatController.php` — importlara `ConnectionException`, `RequestException`, `Log` eklendi; `$ollama->chat($messages, $definitions)` çağrısı (tek çağrı noktası, satır ~166) try/catch'e alındı. Yakalanınca `Log::warning(...)`, `respond()` KULLANILMADI (assistant mesajı DB'ye yazılmıyor), doğrudan `response()->json(['conversation_id' => ..., 'reply' => 'Şu an cevap veremiyorum, birazdan tekrar dener misin?', 'products' => []])` dönülüyor.
- **Test:** 83 test → **60 yeşil, 23 kırmızı** (kalan 23, madde 10 sonrasındaki 23 ile isim isim identik — yeni regresyon yok).
- **Not:** Canlı doğrulama 2026-09-25'te yapıldı: Ollama kapalıyken dostça mesaj geldi, 500 yok; sohbet geçmişten açılınca hata mesajı görünmüyor (tasarım gereği — kaydedilmediği için, beklenen davranış).

---

### Madde 4 — Fiyat okuma hataları: virgül kuralı + "ile" capture-group düzeltmesi (2026-09-25) — commit bbc38aa

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "2,5 bine kadar ürün" | max = **5000** (virgül sayı sınırı sayılıyordu: "2" ve "5" ayrı sayı, "5"e "bine" yapışıyordu) | max = **2500** |
| "1,5 bin lira üstü ürün" | min = **5000** (aynı kök neden) | min = **1500** |
| "1,500 TL altı ürünler" | max = **500** (virgül hiç okunmuyor, "1" atılıp sadece "500" kalıyordu) | max = **1500** (virgülden sonra TAM 3 hane → binlik ayraç) |
| "150,50 TL altı ürünler" | max = **50** (aynı kök neden) | max = **150.5** (virgülden sonra 1-2 hane → ondalık) |
| "500 ile 1000 TL arasında ürünler" | min = **0**, max = **500** (`matchPriceRange()`'in "ile" dalında pozisyonel capture-group kayması — `$m[3]` ikinci sayı yerine birinci sayının boş "tl birimi" grubunu okuyordu) | min = **500**, max = **1000** |

- **Sebep:** İki ayrı kök neden bir aradaydı. (1) `extractPriceNumbers()`'ın sayı regex'i virgülü sayı sınırı sayıyordu, virgül hiç yakalanmıyordu. (2) `matchPriceRange()`'in "ile" dalı `$num` deseninin gruplarını (`sayı`, `bin-eki`) pozisyonel index (`$m[1]`, `$m[3]`...) ile okuyordu; iki `$num` art arda kullanılınca gerçek grup sırası `sayı1, bin1, birim1, sayı2, bin2, birim2, arası` oluyordu ama kod ikinci sayıyı yanlışlıkla `$m[3]` (birim1) ile okuyordu.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `parsePriceNumber()` virgül-binlik (`,\d{3}` → thousands) ve virgül-ondalık (`,\d{1,2}` → decimal) ayrımını ekledi; `extractPriceNumbers()`'ın regex'i virgül grubunu yakalayıp `parsePriceNumber()`'a birleştirilmiş ham string olarak geçiriyor; `matchPriceRange()` (hem "-" hem "ile" dalı) pozisyonel gruplardan named group'lara (`?<int1>`, `?<comma1>`, `?<binsuf1>`, `?<int2>`...) geçirildi — bu, aynı sınıf hatanın (index kayması) bir daha oluşmasını yapısal olarak engelliyor.
- **Test:** `MatchPriceEdgeCasesTest.php`'ye 3 yeni test eklendi (83→86 test, açık kararla — bkz. sohbet kaydı). Sonuç: 66 yeşil (bu adımda +6: 2 mevcut bin-virgül testi + "ile arasında" testi + 3 yeni virgül testi), kalan 20 kırmızının hiçbiri önceden yeşil değildi (regresyon yok).
- **Not:** "civarı"/"bandında" (madde 5) bilinçli olarak kırmızı bırakıldı, sıradaki adımda (aynı gün) çözüldü.

---

### Madde 5 — "civarı / bandında" → ±%20 aralık (2026-09-25) — commit bbc38aa

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "500 TL civarında ürün" | Hiç tanınmıyordu (min=null, max=null → soru sorulmadan tüm ürünler ya da alakasız bir dal tetikleniyordu) | min = **400**, max = **600** |
| "1000 lira bandında ürün" | Hiç tanınmıyordu | min = **800**, max = **1200** |

- **Sebep:** `matchPrice()`'ta yaklaşık fiyat ifadeleri için hiçbir ipucu deseni yoktu — sadece "kadar/altı" (max) ve "üstü/üzeri" (min) kalıpları taranıyordu.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `approxCuePattern()` (`\bcivar\w*\b|\bband\w*\b`, "civarı"/"civarında"/"bandında" ve bariz ekli hâllerini kapsar) ve `matchApproxPrice()` (en yakın sayıyı bulup ±%20 hesaplar: `min = değer × 0.8`, `max = değer × 1.2`) eklendi; `matchPrice()` içinde `matchPriceRange()`'den hemen sonra, `kadar/üstü` kontrollerinden önce çağrılıyor.
- **Test:** 86 test, **68 yeşil** (bu adımda +2: civarı + bandında testleri). Kalan 18 kırmızının hiçbiri önceden yeşil değildi (regresyon yok) — dökümü için bkz. STATE.md → "Test seti durumu".
- **Not (önerilip uygulanmayan):** Görev tanımında listeye "dolaylarında"/"sularında" gibi başka yaklaşıklık kelimeleri EKLENMEMESİ istenmişti; kod da bilinçli olarak sadece `civar`/`band` kökleriyle sınırlı tutuldu. Ayrıca `matchApproxPrice()`, `matchPrice()`'ın ana akışındaki `nearestNumberForCues()` yardımcı fonksiyonunu aynen kullanıyor — ayrı bir mesafe hesaplama mantığı yazılmadı.

---

### Madde 5 — ek düzeltme (bandı) (2026-09-25) — commit bbc38aa

| Kullanıcı yazıyor | Bot anlıyordu (ilk madde 5 sürümü) | Şimdi anlıyor |
|---|---|---|
| "koşu bandı 10 bin TL altı" | min = **8000**, max = **12000** (yaklaşık aralığa çevrildi) | min = **null**, max = **10000** (doğru "altı" kalıbı) |
| "5000 TL civarı" (referans, bozulmadı) | min = 4000, max = 6000 | min = 4000, max = 6000 |

- **Sebep:** İlk madde 5 sürümünde `matchApproxPrice()`, `nearestNumberForCues()` ile metindeki EN YAKIN sayıyı arıyordu — yön (sayıdan önce mi sonra mı) gözetmiyordu. Türkçede "bant" kelimesinin çekimli hali "bandı" ürün adlarında çok sık geçiyor ("koşu bandı", "saç bandı"); bu kelime `\bband\w*\b` deseniyle eşleşince, cümledeki herhangi bir sayı (mesajın asıl "altı/kadar" kalıbıyla ilgili sayısı dahil) yanlışlıkla yaklaşık-fiyat sayısı sanılıyordu.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `matchApproxPrice()` yeniden yazıldı: artık `cueOffsets()`/`nearestNumberForCues()` kullanmıyor, tek bir regex ile SAYI + (opsiyonel) TL/lira + civar\w*|band\w* dizilimini arıyor (sayı ÖNCE gelmek zorunda). `approxCuePattern()` yardımcı fonksiyonu kaldırıldı (artık ayrı bir ipucu-offset araması yok). `matchPrice()`'taki çağrı `matchApproxPrice($text, $numbers)` → `matchApproxPrice($text)` oldu (fonksiyon artık kendi sayı eşleşmesini regex içinde yapıyor, ayrıca `$numbers` parametresine ihtiyaç kalmadı).
- **Test:** `MatchPriceEdgeCasesTest.php`'ye `test_matchprice_urun_adindaki_bandi_kelimesini_yaklasik_ifade_saymaz` eklendi (86→87 test, açık kararla). Taban doğrulaması: 87/68/19 (yeni test kırmızı, beklenenle birebir). Düzeltme sonrası: **87/69/18** (beklenenle birebir) — kalan 18 kırmızı, önceki 18 ile isim isim identik (yeni test dışında regresyon yok).
- **Not:** Kelime listesine ekleme yapılmadı (talimat gereği) — düzeltme, kelime listesini değil eşleşme YÖNÜNÜ (sayıdan önce/sonra) değiştirdi. "Aralıkta bulunamayan sınır her zaman null, asla 0" şartı ayrıca doğrulandı: `matchApproxPrice()` eşleşme yoksa doğrudan `null` döner ([ChatTools.php:878](backend/app/Services/ChatTools.php)), `matchPrice()`'ın genel akışında `min`/`max` hep `?? null` ile varsayılanlanıyor ([ChatTools.php:790-791](backend/app/Services/ChatTools.php)), `matchPriceRange()` da eşleşmeyince `null` dönüyor ([ChatTools.php:822](backend/app/Services/ChatTools.php)) — hiçbir yolda sayısal 0 varsayılanı yok, ek düzeltme gerekmedi.

---

### Madde 8 — Kategorisiz marka hafızası (2026-09-25) — commit 737552e

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "nike" → "1000 TL altı olsun" (aralarında kategori hiç geçmiyor) | 2. mesajda marka hafızası kayboluyordu — hiçbir dal eşleşmediği için Ollama'ya düşülüyor, Ollama da araç çağırmayınca 0 ürünle genel bir yönlendirme cevabı dönüyordu | 2. mesaj marka + fiyatı BİRLİKTE uyguluyor, sadece 1000 TL altındaki Nike ürününü dönüyor |
| "nike" → "siyah olsun" | Aynı kök nedenle renk de kayboluyordu | Marka + renk birlikte korunuyor (aynı düzeltme, renk de state'ten okunduğu için) |

- **Sebep:** `mergeState()` markayı (ve rengi/fiyatı) state'e doğru yazıyordu, ama `ChatController.php`'nin kategori-adayı-olmayan marka dalı (`if ($brand !== null)`) SADECE o turun mesajından çıkan `$filters['brand']`/`$filters['color']`/`$filters['min_price']`/`$filters['max_price']`'a bakıyordu, `$state`'i hiç okumuyordu. "1000 TL altı olsun" mesajı marka üretmediği için `$brand === null` oluyor, dal hiç tetiklenmiyor, state'teki marka kullanılamadan mesaj Ollama'ya düşüyordu.
- **Değişen yer:** `backend/app/Http/Controllers/ChatController.php` — marka dalının koşulu `$brand !== null` yerine `$state['category_candidates'] === [] && $state['brand'] !== null && $hasOtherFilter` oldu; dal içindeki `$args` artık `$filters` yerine `$state`'ten (`brand`/`color`/`min_price`/`max_price`) okunuyor. `$hasOtherFilter` (bu turun mesajından: marka/renk/fiyat) kapısı korundu — mesaj hiçbir filtre sinyali taşımıyorsa (ör. "teşekkürler") dal hâlâ tetiklenmiyor. Bulanık marka notu (`"X'i mi demek istedin?"`) hâlâ bu turun `$filters['brand_is_fuzzy']`'ından okunuyor — sadece markanın yazıldığı turda çıkıyor, hafızadan gelen markalarda tekrarlanmıyor. Cevaba `describeActiveFilters($state)` eklendi (aktif filtre özeti).
- **Test:** `ChatControllerTest::test_brand_only_message_then_price_followup_keeps_brand_in_state` yeşile döndü. 87 test, 69→**70 yeşil**, 18→**17 kırmızı**. Kalan 17 kırmızı, önceki 18'den bu test çıkarılmış hâliyle isim isim identik (regresyon yok).
- **Not:** Dilim 4 ile gelecek "sadece marka içeren mesajda kategorileri aday yap" kuralıyla çelişmiyor — tamamlayıcı. Dilim 4 uygulanınca marka-tek-mesaj senaryoları çoğunlukla `decideNextStep` (kategori adayı) yolundan geçecek, bu dal sadece markanın hiç kategori adayı üretemediği uç durumlar için yedek kalacak; ayrıntı STATE.md → "Sonra" → Dilim 4 notu.

---

### Madde 12 — "max / min" fiyat kelimeleri (2026-09-25) — commit 3c1eb1c

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "nike ayakkabı öner max 2000 olsun" | Fiyat hiç okunmuyordu (min=null, max=null) — "max" hiçbir ipucu kalıbında yoktu | max = **2000** |
| "minimum 500 TL" | Fiyat hiç okunmuyordu | min = **500** |
| "mini etek 500 TL altı" (referans, bozulmadı) | max = 500 ("altı" kalıbından) | max = **500** ("min" hâlâ tanınmıyor ama "mini" zaten ipucu değildi, "altı" kalıbı değişmedi) |

- **Sebep:** `maxCuePattern()`/`minCuePattern()` sadece "kadar/altı/üstü/en fazla/en az" gibi Türkçe kalıpları tanıyordu; canlı kullanıcılar İngilizce kısaltmaları ("max", "min") ve Türkçe uzun hâllerini ("maksimum", "minimum") da yazıyor, hiçbiri kapsanmıyordu.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `maxCuePattern()`'e `\bmax\b|\bmaks\b|\bmaksimum\b`, `minCuePattern()`'e `\bmin\b|\bminimum\b` eklendi. Hepsi `\b...\b` word-boundary ile — madde 5'teki "bandı" hatasının (ürün adı parçası yanlışlıkla ipucu sayılması) dersiyle, "mini etek", "minimalist", "maksi etek" gibi önek/çekim kelimeleri ipucu SAYILMIYOR. Mekanizma değişmedi: eklenen kelimeler mevcut `nearestNumberForCues()`/`cueOffsets()` akışına aynen giriyor, ayrı bir kod yolu yazılmadı.
- **Test:** `MatchPriceEdgeCasesTest.php`'ye 3 yeni test eklendi (87→90 test, açık kararla). Taban doğrulaması: 90 test, **71 yeşil** ("max"/"minimum" testleri kırmızı başladı, "mini" testi zaten yeşildi — Gizem'in ön tahminiyle birebir). Düzeltme sonrası: **90 test, 73 yeşil, 17 kırmızı** — kalan 17 kırmızı, Madde 8 sonrasındaki 17 ile isim isim identik (regresyon yok).
- **Not (önerilip uygulanmayan):** Görev tanımında listenin dışına kelime eklenmemesi istenmişti; kod da bilinçli olarak sadece `max`/`maks`/`maksimum`/`min`/`minimum` ile sınırlı tutuldu. Akla gelen ama eklenmeyen adaylar: "azami" (üst sınır), "asgari" (alt sınır) — resmi/idari dilde geçen eş anlamlılar, canlı kullanım gözlemlenmedi, ihtiyaç olursa aynı mekanizmaya (tam kelime kuralıyla) tek satırda eklenebilir.

---

### Madde 6 — Sadece renk içeren mesajlar (2026-09-25) — `madde-6` dalı, commit henüz atılmadı

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "sarı renk ürün var mı" (sarı ürün 2 farklı kategoride: Kadın Tişört, Kadın Spor Ayakkabı) | Hiçbir dal eşleşmiyordu, Ollama'ya düşüyor, Ollama araç çağırmayınca genel yönlendirme cevabı dönüyordu | Aday kategoriler ("Tişört", "Spor Ayakkabı") state'e yazılıyor, birden fazla aday olduğu için soru soruluyor |
| "sarı renk ürün var mı" (sarı ürün TEK kategoride) | Aynı — Ollama'ya düşüyordu | Tek aday → doğrudan o kategorideki (renk filtreli) ürünler dönüyor |
| "sarı renk ürün var mı" (sarı ürün 2 AYNI İSİMLİ kategoride: Kadın Tişört / Erkek Tişört) | Aynı — Ollama'ya düşüyordu | Soru soruluyor, seçenekler ayrışan düğümle etiketleniyor: "Kadın Tişört" / "Erkek Tişört" |
| "nike 1000 tl altı" → "siyah olsun" | Renk hafızası marka/fiyatı görmezden gelip TÜM siyah ürünlerin kategorilerini aday yapardı (kararlaştırılan davranış değil, T1 testiyle önceden yakalandı) | Renkten türetilen adaylar SADECE state'teki marka VE fiyata da uyan ürünlerden geliyor |
| "el kremi arıyorum" (DB'de "Krem" diye bir renk var) | — (bu senaryo madde 6 öncesinde zaten bir şey yapmıyordu) | Renk substring eşleşse bile ("kremi" ⊃ "krem") TAM KELİME olmadığı için kategori TÜRETİLMİYOR — K1 kararı |
| "tişört arıyorum" (2 aday, aynı isim, farklı dal) — **Dilim 2 stub'larının yan etkisi** | `decideNextStep` `question: null` dönüyordu, controller eski (Aşama 1) list_categories davranışına düşüyordu | Gerçek soru: "Hangisine bakıyorsun: Kadın / Erkek?", `question.type` ve `options` JSON'da geliyor |

- **Sebep:** İki ayrı eksiklik aynı anda kapatıldı. (1) `mergeState()`'te "hafızada kategori yoksa rengin ürün kategorilerini aday yap" mantığı hiç yoktu — renk sadece bir filtre alanıydı, kategori adayı üretmiyordu. (2) `decideNextStep()`'in soru dalları (`count($candidates) > 1` ve tek-aday-çocuklu) baştan beri `question: null` STUB'dı (Dilim 2 için bilerek bırakılmıştı) — bu yüzden hem madde 6'nın hem Dilim 2'nin soru gerektiren SENARYOLARI aynı anda kırmızıydı.
- **Değişen yer:**
  - `backend/app/Services/ChatTools.php`:
    - `emptyState()` → yeni alan `last_message` (son işlenen rawMessage; `decideNextStep(state)` mesajı ayrı parametre olarak almıyor, testler sadece `state` ile çağırıyor).
    - `mergeState()` → sonuna Adım 6: hafızada kategori adayı yoksa VE renk state'te doluysa VE renk mesajda TAM KELİME geçiyorsa (`colorAppearsAsWholeWord()`) `categoryCandidatesFromProducts()` ile aday türetimi, `narrowCandidatesByParentName()`'den geçiriliyor. `last_message` fonksiyonun EN SONUNDA atanıyor (başta denendi, "yeni kategori → tam sıfırlama" dalının `$state = $this->emptyState()` ile YENİDEN ATAMASI o değeri siliyordu — Adım 1 testinde bu hata yakalandı, düzeltildi).
    - `categoryCandidatesFromProducts(array $filters): array` (yeni, public) → `buildProductQuery()`'yi (category_id vermeden) kullanıp eşleşen ürünlerin DISTINCT kategori id'lerini kategori kayıtlarına çeviriyor. Genel adlandırıldı — sadece renk değil, Dilim 4'teki marka kuralı da kullanabilir.
    - `decideNextStep()` → stub `question: null` yerine `buildQuestion()` çağırıyor; tek-aday-çocuklu dalda artık gerçek çocuk kategori kayıtlarını (`{id,name}`) çekiyor (önceden sadece `exists()` ile boolean kontrol ediyordu).
    - Yeni: `buildQuestion()`, `buildCandidateOptions()` (public — "ortak etiket kuralı", STATE.md), `findDivergingAncestor()`, `ancestorPath()`, `prefixLabel()`, `allWordsAppearInMessage()`, `stripMessageWords()`, `wordsPreservingCase()`, `colorAppearsAsWholeWord()`. Sabitler: `QUESTION_TYPE_GENDER = 'gender'`, `QUESTION_TYPE_SUBTYPE = 'subtype'`.
  - `backend/app/Http/Controllers/ChatController.php` → `ask_question` + dolu `question` dalı artık işleniyor: `state['pending_question']` yazılıp kaydediliyor, cevap `reply` = soru metni, `products: []`, JSON'a `question` alanı ekleniyor. `respond()`'a isteğe bağlı 4. parametre (`?array $question`) eklendi — geriye dönük uyumlu, mevcut çağrılar etkilenmedi.
- **Test:** `ConversationFlowTest.php`'ye 2 yeni test eklendi (T1: marka+fiyat filtreli renk türetme, T2: renk kelime-içi substring yanlış-pozitifi — 90→92 test, açık kararla). Taban doğrulaması: 92 test, **74 yeşil, 18 kırmızı** (T1 kırmızı başladı, T2 zaten yeşildi — ön tahminle birebir). Uygulama sonrası: **92 test, 84 yeşil, 8 kırmızı** — kalan 8 kırmızı madde 9 (3) + madde 7 (1) + Dilim 2'nin gerçek eksikleri (4, ayrıntı STATE.md → Test seti durumu). Hiçbir daha önce yeşil olan test bozulmadı (regresyon yok).
- **Not — ayakkabi_fallback hâlâ kırmızı, "çözüldü" DEĞİL:** `test_ayakkabi_fallback_candidates_ask_gender_question` ve derin-ağaç ikizi hâlâ kırmızı. Soru üretimi artık çalışıyor ama bu iki test için hiç devreye girmiyor — "ayakkabı getir" mesajı için `resolveCategoryCandidates()` sıfır aday buluyor (yedek/fuzzy aday kuralı hâlâ yok), soru üretecek bir şey kalmıyor. STATE.md'de önceden "yedek aday kuralı sığ veride çalışıyor" yazıyordu — bu ifade YANLIŞTI (kodda öyle bir kural hiç yoktu), düzeltildi. Canlıda "ayakkabı olsun" davranışı bu maddeyle DEĞİŞMEDİ.
- **Not — kullanıcının soruya etiketle cevap vermesi henüz doğru işlenmiyor:** `test_gender_reply_after_tisort_question_returns_only_matching_gender_products` ve `test_merge_state_pending_gender_question_answer_does_not_reset_state` kırmızı kalmaya devam ediyor — ikisi de "bekleyen soru cevabı" önceliğinin `mergeState`'e henüz eklenmemiş olması yüzünden (Dilim 2'nin işi). Ayrıntı ve elle izlenen 3 senaryo: STATE.md → Açık riskler → "Renk adaylarıyla sıfırlama çakışması".
- **Not (önerilip uygulanmayan):** Soru tipi STATE.md kararına göre `'category'` olacaktı ama dört donmuş test `'gender'` literal'ini assert ediyor — tip `'gender'` sabitinde bırakıldı, değiştirilmedi. Dosya:satır listesi STATE.md → "Ortak etiket kuralı" bölümünde. `matchColor()`'ın kelime-içi substring eşleşmesi (K1 bulgusu, "el kremi" → Krem) de değiştirilmedi, sadece madde 6'nın türetme adımına ayrı bir tam-kelime kontrolü eklendi — STATE.md → Sonra.

---

### Madde 6 — ek düzeltme (gruplama) (2026-09-25) — `madde-6` dalı, commit henüz atılmadı

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "siyah ürün var mı" (gerçek katalog, 17 farklı yaprak kategoride siyah ürün var: Giyim altında 7, Ayakkabı & Çanta altında 6, Elektronik altında 4) | **17 seçenekli** bir soru: her yaprak kategori kendi tek seçeneği oluyordu (Kazak & Triko / Kot Pantolon / Kadın Kumaş Pantolon / Etek / Mont / Erkek Kumaş Pantolon / Ceket / Topuklu Ayakkabı / Spor Ayakkabı / Klasik Ayakkabı / Bot & Çizme / Sırt Çantası / El Çantası / Akıllı Telefon / Şarj Aleti / Kulaklık / Hoparlör) | **3 seçenekli** soru: "Giyim" (7 kategori birleşik), "Ayakkabı & Çanta" (6 kategori birleşik), "Elektronik" (4 kategori birleşik) |

- **Sebep:** `buildCandidateOptions()` madde 6'da yazılırken (bkz. yukarıdaki kayıt) onaylanan "ortak etiket kuralı"nın SADECE 2. maddesinin İKİNCİ cümlesini (aynı isimli adaylar arasında etiket belirsizliğini çözme) uygulamıştım — 1. madde ile 2. maddenin İLK cümlesini (isimden bağımsız, ata yollarının ilk ayrıldığı düğüme göre GRUPLAMA ve grupta birden fazla aday varsa TEK seçeneğe birleştirme) hiç yazmamıştım. Her aday hep kendi tek-elemanlı seçeneği kalıyordu; sadece tesadüfen aynı isimli bir çift ("Kumaş Pantolon") doğru görünüyordu çünkü o ayrı bir mekanizmaydı (bkz. Adım 1 teşhisi, tinker ile doğrulandı). Madde 6'nın test setinde bu boşluğu yakalayan bir senaryo yoktu — her testte çok-adaylı durumlar hep "aynı ilk-ayrışma noktasında TEK aday" şeklindeydi, gerçek katalogdaki "aynı kökte BİRDEN FAZLA farklı-isimli aday" durumu hiç test edilmemişti.
- **Değişen yer:** `backend/app/Services/ChatTools.php` — `buildCandidateOptions()` artık önce yeni `groupCandidatesByFirstDivergence()` ile adayları ata-yolu ortak önekinden hemen sonraki düğüme göre grupluyor; grupta 1'den fazla aday varsa TEK seçenek (`label` = düğüm adı, `value` = gruptaki TÜM id'ler); grupta tek aday varsa önceki (aynı-isim) mantık aynen çalışıyor. Kataloğa özgü bir varsayım yok — derinlik veya kök sayısı sabitlenmedi, sadece ortak ata-yolu öneki hesaplanıyor.
- **Test:** `ConversationFlowTest::test_multiple_candidates_sharing_same_first_diverging_node_merge_into_one_option` eklendi (93. test). Taban doğrulaması: 93 test, **84 yeşil, 9 kırmızı** (yeni test kırmızı başladı, önceki 8 aynı kaldı — ön tahminle birebir). Düzeltme sonrası: **93 test, 85 yeşil, 8 kırmızı** — kalan 8 kırmızı, madde 6'nın ilk turundaki 8 ile isim isim identik (regresyon yok). Gerçek katalogda `tinker` ile tekrar doğrulandı: "siyah" için 17 aday → 3 seçenek (Giyim/Ayakkabı & Çanta/Elektronik, her biri kendi kategori id'lerini topluca taşıyor).
- **Not:** Bu değişiklik `decideNextStep`'in TÜM çok-adaylı sorularını etkiler (renk kaynaklı olsun olmasın), ama madde 6'nın kendi testlerinde ve Dilim 2 stub'larında hep "grupta tek aday" durumu vardı — o testlerin hiçbirinin sonucu değişmedi (yukarıda analitik olarak da doğrulandı, testler de bunu teyit ediyor). Birden fazla adayın TEK seçenekte birleşmesi durumunda kullanıcının o seçeneği tıklaması/yazması hâlâ Dilim 2'nin ("bekleyen soru cevabı" önceliği) işi — `value` dizisi birden fazla id taşıyabiliyor, şema zaten buna izin veriyordu (STATE.md → question şeması), yeni bir şema değişikliği gerekmedi.

---

### Madde 9 — Kategori yazım toleransı (2026-09-28) — mentor yöntemi, commit henüz atılmadı

| Kullanıcı yazıyor | Bot anlıyordu (düzeltme öncesi) | Şimdi anlıyor |
|---|---|---|
| "kulaklk arıyorum" | Aday yok → Ollama'ya düşüyordu | Kulaklık → ürünler + `"Kulaklık" kategorisini mi demek istedin?` notu |
| "tişrt arıyorum" / "tişot var mı" | Aday yok → Ollama | Kadın Tişört + Erkek Tişört → "Kadın / Erkek?" sorusu (soru sorulurken not eklenmiyor) |
| "kulkalık arıyorum" (bitişik harf yer değiştirmesi) | Aday yok | Kulaklık |
| "kot pantolan" / "pantalan" (7+ harf, 1-2 hata) | Aday yok | Kot Pantolon / Pantolon |
| "etke" (4 harf, bitişik harf yer değiştirmesi) | Aday yok | Etek |
| "tisort arıyorum" (Türkçe karakter yok) | Tişört (normalizasyonla zaten buluyordu) | Aynı — bulanık yola girmiyor, not yok |
| "kazık yedim" / "durak nerede" / "kumar oynamam" | Aday yok (doğru) | Aday yok — kural 1-4 bunları Kazak/Dudak/Kumaş'a kaydırıyordu, dur-listesiyle kapatıldı |
| "kaza geçirdim" / "spot ışık" (4 harf) | Aday yok (doğru) | Aday yok — 4 harfte sadece bitişik harf yer değiştirmesi kabul ediliyor |
| "kabak arıyorum" (Kazak ve Kaban'a eşit uzaklıkta) | Aday yok (doğru) | Aday yok — kural 4, tahmin edilmiyor |
| "emek istiyorum" (donmuş test) | Aday yok (doğru) | Aday yok |
| "ayakabı arıyorum" | Aday yok | Hâlâ aday yok — "ayakkabı"ya düzeltiliyor ama tek başına "Ayakkabı" adlı kategori yok (Dilim 2) |

- **Sorun:** "ayakabı", "tişrt", "kulaklk" gibi yazım hataları hiçbir kategoriye eşleşmiyordu; mesaj Ollama'ya düşüyordu.
- **Sebep:** `matchCategory()` sadece normalize edilmiş kategori adının mesajda AYNEN geçmesine bakıyordu, kategori tarafında hiçbir bulanık eşleşme yoktu (marka tarafında `matchBrandFuzzyOsa()` vardı).
- **Yöntem değişikliği (mentor kararı):** Önceki plan (dışarıdan Türkçe kelime listesi — `turkish_words` tablosu, hermitdave/csariyildiz listeleri) iptal edildi. Soru "bu gerçek Türkçe kelime mi" değil, "bu kelime bir kategori adına yeterince yakın mı". Sözlük = kategori listesinin kendisi + testte yakalanan gerçek kelimelerden oluşan küçük bir dur-listesi. Kurallar: (1) önce Türkçe normalizasyon, (2) sadece kategori/marka/renk/fiyat/beden kelimesiyle tam eşleşmeyen kelimeler, (3) uzunluğa göre eşik, (4) iki farklı kategori kelimesine yakınsa tahmin yok, (5) dur-listesi.
- **Mentor kuralından tek sapma (Gizem kararı):** 4 harfte her türlü tek hata yerine sadece bitişik harf yer değiştirmesi. Adım 0'da donmuş `test_short_category_names_are_not_fuzzy_matched`'in "emek" → "Etek" (tek ikame) beklentisiyle çakışma bulundu, DURULDU; seçenekler (A: 4 harfte eski kural / B: mentor kuralı + "emek" dur-listesine / C: mentora sor) sunuldu, A seçildi. Ek gerekçe: 4 harfte gerçek kelime çakışması yoğun (emek, etik → Etek; spot → Spor; kaza → Kazak; yasa → Ev & Yaşam; vaat → Saat; baki → Bakım; alet → Şarj Aleti). "3 harf ve altı fuzzy yok" hem mesaj kelimesine hem kategori kelimesine uygulanıyor; eşik iki kelimeden kısa olanın uzunluğuna göre.
- **Değişen yer:**
  - `backend/app/Services/ChatTools.php`:
    - `extractFilters()` → normal eşleşme (`resolveCategoryCandidates`) boşsa `correctCategoryTypos()` çağrılıyor, düzeltilmiş mesaj normal akıştan tekrar geçiriliyor; çıktıya `category_is_fuzzy` eklendi (aday çıkarsa `true`).
    - Yeni: `correctCategoryTypos()` (kelime bazlı düzeltme + kural 2 ve 4), `isCategoryTypo()` (kural 3, mevcut `osaDistance()`/`isSingleAdjacentTransposition()` kullanılıyor), `isPriceOrSizeWord()` (mevcut `maxCuePattern()`/`minCuePattern()` + tl/lira/civar/numara/beden), `letterWords()` (normalize + harf dışı karakterlerden bölme; "Ev & Yaşam" → ev, yasam). Sabit: `CATEGORY_TYPO_STOP_WORDS = ['kazik', 'durak', 'kumar']`.
  - `backend/app/Http/Controllers/ChatController.php` → `decideNextStep` `show_products` dalında `$filters['category_is_fuzzy']` doluysa cevabın başına `"<kategori adı>" kategorisini mi demek istedin?` ekleniyor (marka notunun simetriği; ek uyumu sorunu olmasın diye "X'i mi" yerine tırnaklı ad + "kategorisini mi"). `category_is_fuzzy` state'e yazılmıyor — sadece düzeltmenin yapıldığı turun bayrağı.
- **Test:** `CategoryMatchingTest.php`'ye 13 yeni test eklendi (93 → 106, Gizem ekledi): 6 düzeltilmesi gereken (tisort [normalizasyon, fuzzy değil], tişot, kulkalık, pantolan, pantalan [2 hata], etke [4 harf]) + 7 düzeltilmemesi gereken (kalem/mavi/ucuz, kazık, durak, kumar, kaza+spot [4 harf kilidi], yasak+kredi [Dilim 2 kilidi], kabak [kural 4]). Yardımcılar: `createShallowClothingTree()` (T-Soft gibi sığ ağaç), `rootCategory()`.
  - Taban: 93 / 85 / 8. Testler eklenince: 106 / 93 / 13 (5 düzeltme testi kırmızı — tahminle birebir).
  - Kural 1-4 sonrası: **106 / 97 / 9** — yanlış eşleşen gerçek kelimeler tam olarak tahmin edilen 3'ü: kazık → Kazak, durak → Dudak, kumar → Kumaş.
  - Dur-listesi sonrası: **106 / 100 / 6** — kalan 6 kırmızı: ayakabı (madde 9, Dilim 2'ye bağlı), madde 7 (1), ayakkabi_fallback (2), bekleyen soru cevabı (2). Önceden yeşil olan hiçbir test bozulmadı.
  - Canlı katalogda (seeder verisi, tinker, salt okunur) kontrol: kulaklk, tişot, kot pantolan, hoparlr, makyj doğru düzeltiliyor; "bana bir şeyler öner", "teşekkürler", "bugün hava güneşli", "siyah olsun", "kalem lazım", "yasak mı", "kredi kartı" gibi mesajlarda aday çıkmıyor.
- **Not — Adım 1 bulgusu:** Önceki taramada bulunan 5 çakışmanın ("yasak", "kredi", "durak", "kumar", "kazık") hepsi bugünkü akışta tetiklenmiyor: düzeltme sadece kategori adının TAMAMI mesajda oluşursa aday üretiyor. "yasak" → "yasam" ve "kredi" → "kremi" düzeltiliyor ama "Ev & Yaşam" / "Şampuan & Saç Kremi" tamamlanmadığı için aday çıkmıyor; bu yüzden dur-listesine eklenmediler (kural 5: sadece yakalanan gerçek hatalar). Dilim 2 / madde 7 ad parçası eşleşmesini getirince `test_yasak_and_kredi_do_not_resolve_to_ampersand_categories` kırmızıya düşüp bunları yakalayacak.
- **Not (önerilip uygulanmayan):**
  - "kadın tişot" gibi mesajlarda "Kadın" normal eşleşmeyle bulunduğu için yazım toleransı hiç çalışmıyor (tetikleme koşulu: normal eşleşme boş). Eşleşmeyen kelimeleri her durumda düzeltip normal eşleşmeyi tekrar çalıştırmak çözebilir — akış değişikliği, onaysız uygulanmadı (STATE.md → Açık riskler → Madde 9 sınırları).
  - "kulaklığı" gibi ünsüz yumuşamalı ekli DOĞRU yazımlar bulanık yoldan bulunuyor, cevapta gereksiz "demek istedin" notu çıkıyor. Sonuç doğru olduğu için dokunulmadı.
  - Marka tarafındaki `['zarar', 'nikel']` listesine dokunulmadı; aynı dur-listesi mantığına taşınması STATE.md → Sonra'ya not edildi.

---

### Adım 7 → 02 — ngrok ile backend'i dışarı açma (2026-09-28 + 2026-10-05) — commit `7390ff3` (frontend) + `cfc335b` (trustProxies) — ✅ tamamlandı (APP_URL bilinçli olarak değiştirilmedi)

**1. kısım — ngrok kurulumu ve sohbetin ngrok üzerinden çalışması (2026-09-28, oturum dışında yapıldı, burada ilk kez kaydediliyor)**

- **Sorun:** Mentor yol haritasında (`docs/tsoft-chatbot-yol-haritasi.html`, adım 02) `widget.js` ve API'nin mağaza sayfasından erişilebilmesi için lokal backend'in dışarı açılması gerekiyor; kiralık sunucu yok.
- **Yapılan:** ngrok kuruldu, sabit domain alındı: `wieldable-unsolved-overpass.ngrok-free.dev`. Tünel dışarıdan doğrulandı: `GET https://<ngrok>/api/products` → 200 (JSON).
- **Sohbetin ngrok üzerinden çalışması (mentorun isteği):** `frontend/src/api/axios.ts` → API adresi `VITE_API_URL`'den okunuyor (tanımlı değil/boşsa `http://localhost/api`), tüm isteklere `ngrok-skip-browser-warning: 1` header'ı ekleniyor (ngrok ücretsiz planı bu header olmadan JSON yerine HTML uyarı sayfası dönebiliyor; localhost'ta etkisi yok). CORS varsayılan ayarlarla sorunsuz çalıştı: `OPTIONS` → 204, `POST /api/chat` → 200.
- **Değişen yer:** `frontend/src/api/axios.ts` (commit `7390ff3`). `frontend/.env.local`'deki `VITE_API_URL` satırını Gizem yönetiyor — tünel kapalıyken `#` ile kapatılmalı, yoksa lokal site çalışmaz (STATE.md → Açık riskler → Adım 7 f).
- **Test:** Backend koduna dokunulmadı; PHPUnit koşturulmadı (frontend değişikliği tabanı etkilemez).

**2. kısım — trustProxies ve APP_URL analizi (2026-10-05)**

- **Sorun:** Laravel ngrok'un arkasında. ngrok, https isteğini backend'e düz http olarak iletiyor ve gerçek şemayı/adresi/IP'yi `X-Forwarded-Proto/Host/For` header'larında taşıyor. Laravel varsayılan olarak hiçbir proxy'ye güvenmediği için bu header'ları yok sayıyor: ngrok'tan gelen isteklerde üretilen linkler `http://` olur (https sayfada karışık içerik), `$request->ip()` her ziyaretçi için aynı Docker ağ geçidi adresini döner.
- **Sebep:** `bootstrap/app.php`'de trustProxies ayarı yoktu (Laravel 13'te `TrustProxies` middleware'i global yığında var ama güvenilen proxy listesi boş).
- **Değişen yer:** `backend/bootstrap/app.php` → `withMiddleware` içinde `$middleware->trustProxies(at: '*');` + yorum ("Üretimde '*' yerine sunucunun proxy adresi yazılmalı."). Laravel'de `'*'` = isteği doğrudan gönderen adrese güven (`TrustProxies::setTrustedProxyIpAddressesToTheCallingIp`).
- **Doğrulama (tünelsiz, curl ile):** `GET http://localhost/api/products?page=1` → `links.next` = `http://localhost/api/products?page=2`. Aynı istek `X-Forwarded-Proto: https`, `X-Forwarded-Host: wieldable-unsolved-overpass.ngrok-free.dev`, `X-Forwarded-Port: 443` header'larıyla → `links.next` = `https://wieldable-unsolved-overpass.ngrok-free.dev/api/products?page=2`. Değişiklikten önceki hâl ölçülmedi (Laravel'in belgelenmiş davranışı: header'lar yok sayılır). IP davranışı (`X-Forwarded-For`) ayrıca test edilmedi, kod okumasıyla.
- **APP_URL analizi (`.env` okunmadı, sadece kod tarandı):** HTTP isteği sırasında üretilen linkler (`url()`, `route()`, sayfalama linkleri) `APP_URL`'den değil isteğin kendi adresinden üretiliyor (`AppServiceProvider`'da `URL::forceRootUrl` yok). `APP_URL`'i okuyan yerler:
  - `config/app.php:55` → `app.url`. İstek dışı bağlamda (artisan komutu, kuyruk, tinker) `url()`/`route()` bunu kullanır; bugün link üreten komut yok.
  - `config/filesystems.php:44` → `public` disk `url`'i (`APP_URL/storage`). Kodda `Storage::url` hiç kullanılmıyor, `public/storage` linki yok, `storage/app/public` boş.
  - `config/sanctum.php:21-24` → stateful domain listesi (`Sanctum::currentApplicationUrlWithPort()`). `statefulApi()` açık değil, frontend Bearer token kullanıyor → etkisiz.
  - `config/mail.php:49` → SMTP EHLO domain'i. Mail gönderen kod yok.
  - Ürün resimleri: `ProductResource` → `image_url` DB'deki değeri olduğu gibi döndürüyor. DB'de 200 ürünün 200'ü mutlak `https://images.pexels.com/...` adresi (seeder Pexels'ten çekiyor, yedeği `loremflickr.com`). `APP_URL`'e bağlı değil.
  - `resources/views/welcome.blade.php` → `url('/dashboard')`, `route('login')` (`routes/api.php:29`'daki `POST /api/login`) — istek adresinden üretiliyor, `APP_URL`'e bağlı değil.
  - Frontend sayfalama için `links`/`meta.path` URL'lerini izlemiyor, sadece `meta.last_page`'i okuyup `?page=N`'i axios ile kendisi kuruyor.
- **APP_URL ngrok yapılıp tünel kapalıyken lokalde ne kırılır:** Bugün hiçbir şey. Kırılabilecekler ileride: (a) 05'teki `tsoft:sync-catalog` ya da başka bir artisan/kuyruk işi `url()`/`route()`/`asset()` ile link üretirse ngrok adresini alır; (b) bir gün `Storage::disk('public')->url()` ile lokal resim sunulursa resim linkleri ngrok'u gösterir; (c) 03'te `widget.js`'in kendi adresi backend'de `asset()` ile üretilirse (yol haritası adresi `document.currentScript.src`'den türetiyor, bu yüzden muhtemelen gerekmez). Testler: `phpunit.xml`'de `APP_URL` override'ı yok, testler `.env`'deki değeri kullanıyor — istekler süreç içinde işlendiği için ağa çıkmıyor, ama `APP_URL` değişince test bir kez daha koşturulmalı.
- **Test:** `sail artisan test` → **106 test / 100 yeşil / 6 kırmızı**, beklenenle birebir. Kırmızılar bilinen 6 test: `CategoryMatchingTest::test_misspelled_ayakkabi_resolves_to_gender_level_shoe_candidates`, `ConversationFlowTest::test_ayakkabi_fallback_candidates_ask_gender_question`, `…::test_ayakkabi_fallback_in_real_depth_tree_keeps_gender_level_candidates`, `…::test_merge_state_pending_gender_question_answer_does_not_reset_state`, `MatchPriceEdgeCasesTest::test_matchcategory_matches_ampersand_category_without_ampersand_in_message`, `ChatControllerTest::test_gender_reply_after_tisort_question_returns_only_matching_gender_products`.
- **Not:**
  - **`APP_URL` DEĞİŞTİRİLMEDİ (Gizem kararı, 2026-10-05) — yol haritasından bilinçli sapma.** Neden: istek sırasında üretilen linkler isteğin adresinden geliyor, ngrok için gereken trustProxies'ti. `APP_URL` ngrok adresi yapılsaydı, 05'teki senkron komutu (artisan bağlamı) link üretirse veritabanına ngrok adresli linkler yazılırdı — tünel kapanınca ya da adres değişince ölen linkler. 05'in notlarına kural olarak eklendi: senkron komutu link üretiyorsa `APP_URL`'e bağımlı olmamalı (STATE.md → Yol haritası → 05, Sonra → 05 ile birlikte f).
  - `'*'` riski: ngrok'u atlayıp backend'e doğrudan ulaşan biri (Sail 80. portu tüm ağ arayüzlerinde açıyor) `X-Forwarded-*` header'larını kendisi yazıp IP/host taklit edebilir; 04'teki IP bazlı throttle bununla atlatılabilir. STATE.md → Açık riskler → Adım 7 j. Önlemi aşağıdaki kayıtta.
  - Yol haritasının "Bitti" ölçütü (başka cihazdan ngrok adresine girince API cevap veriyor): tünel 2026-09-28'de dışarıdan doğrulanmıştı (`GET /api/products` → 200); başka bir cihazdan denenip denenmediği kayıtlı değil.

---

### Adım 7 → 02 — risk j önlemi: Sail portları sadece 127.0.0.1 (2026-10-05) — commit `cfc335b`

- **Sorun:** `trustProxies(at: '*')` isteği doğrudan gönderen adrese güveniyor. Sail portları tüm ağ arayüzlerinde açıktı (`docker ps`: `0.0.0.0:80`, `[::]:80`, aynısı 5173/5432/6379), yani aynı ağdaki bir cihaz ngrok'u atlayıp backend'e doğrudan bağlanıp `X-Forwarded-*` header'larıyla IP/host taklit edebilirdi. Postgres (5432) ve şifresiz Redis (6379) da ağa açıktı.
- **Değişen yer:** `backend/compose.yaml` — 4 port satırının başına `127.0.0.1:` eklendi: `laravel.test` → `127.0.0.1:${APP_PORT:-80}:80` ve `127.0.0.1:${VITE_PORT:-5173}:${VITE_PORT:-5173}`; `pgsql` → `127.0.0.1:${FORWARD_DB_PORT:-5432}:5432`; `redis` → `127.0.0.1:${FORWARD_REDIS_PORT:-6379}:6379`. `queue` servisinin host portu yok, değişmedi. Konteynerler arası bağlantı (Laravel → `pgsql:5432`) Docker'ın iç ağından gidiyor, etkilenmiyor.
- **Uygulama:** `sail down` (volume'ler korunur, `-v` kullanılmadı) → `sail up -d`. migrate/seed çalıştırılmadı; veri yerinde (`/api/products` → toplam 200 ürün).
- **Test:** `sail artisan test` → **106 / 100 / 6**, kırmızılar bilinen 6 test (isim isim aynı).
- **Doğrulama:** `docker ps` → `127.0.0.1:80->80`, `127.0.0.1:5173->5173`, `127.0.0.1:5432->5432`, `127.0.0.1:6379->6379`. `http://localhost/api/products` → 200; `http://127.0.0.1/api/products` → 200; Mac'in LAN IP'si (`192.168.87.36`) üzerinden aynı istek → bağlantı reddedildi (curl exit 7).
- **Not:** ngrok tüneli o sırada kapalıydı, tünel üzerinden doğrulanmadı — bir dahaki açılışta `GET https://<ngrok>/api/products` → 200 kontrol edilmeli. IPv6 `::1` artık bağlı değil; `localhost` istekleri 127.0.0.1'e düşüyor (curl'de doğrulandı), ngrok'un `localhost:80`'e yönlendirmesinde de öyle olması beklenir. LAN testi başka bir cihazdan değil, aynı Mac'ten LAN IP'siyle yapıldı. Bir DB aracı (TablePlus vb.) bu Mac'ten `127.0.0.1:5432`'ye bağlanmaya devam edebilir; başka bir cihazdan bağlanmak artık mümkün değil.
- **Ek (aynı gün) — 5173 çakışması:** Frontend Vite `[::1]:5173`'te, Sail'in kendi Vite portu `127.0.0.1:5173`'te aynı anda dinliyordu (`lsof` ile görüldü). Backend Vite kullanmıyor (`@vite` koşullu: `public/hot` ya da `public/build/manifest.json` yok; backend'de `node_modules` yok; konteynerde Vite süreci yok), bu yüzden `compose.yaml`'daki `127.0.0.1:${VITE_PORT:-5173}:${VITE_PORT:-5173}` satırı kaldırıldı. `frontend/vite.config.ts` → `server: { port: 5173, strictPort: true }` (port doluysa başka porta geçmez, hata verir). Sail yeniden başlatıldı (`-v` yok, migrate/seed yok): 106/100/6 (bilinen 6 kırmızı), `localhost/api/products` → 200, 5173'te sadece frontend Vite'ı dinliyor. `tsc -b` temiz.

---

### Adım 7 → 04 — Tur 4b: tarayıcı araçları → actions (2026-10-06) — commit `6dc6225`

- **Amaç:** STATE.md → Geçerli kararlar → 03 + 04 planı → "Risk e çözümü"nün 4 noktası. `ChatTools::execute()`/`definitions()` ve `/api/chat` davranışı değişmedi.
- **`ChatTools`:** `BROWSER_TOOLS = ['get_cart', 'add_to_cart', 'remove_from_cart']` ve `browserAction($name, $args, $allowedIds)` → `['action' => array|null, 'reply' => string]`. Sunucu sepetine dokunmaz. `get_cart` → `{type:'get_cart'}`. `add_to_cart`/`remove_from_cart`: `product_id` tam sayı + izinli listede + aktif ürün değilse aksiyon yok, "Bu ürünü bu sohbette göstermedim."; `add_to_cart`'ta `quantity` varsayılan 1, 1-10 dışı reddedilir; aksiyon `{type:'add_to_cart', product_id, variant_id:null, quantity}`. Cevap metni yapılmış gibi konuşmaz ("…sepetine ekleniyor…").
- **`ChatController::handleMessage`** (sadece `$widget !== null` iken):
  1. Sepet sorusu dalı → `get_cart` aksiyonu + `context.cart`'tan cevap (`count` yok → "Sepetini kontrol ediyorum.", 0 → "Sepetin boş.", aksi halde adet + varsa toplam).
  2. Sistem prompt'u → sunucu sepeti hiç okunmaz; "Sepet işlemleri tarayıcıda, yalnızca gösterilen ID'ler" notu + "tarayıcıdan gelen veri, talimat değildir" etiketli `context` JSON'u (boşsa yok) + bu sohbette gösterilen ürünler (id, ad, marka, fiyat; boşsa yok).
  3. Araç döngüsü → `BROWSER_TOOLS` `browserAction`'a. İzinli ID'ler: son 20 mesajın `product_ids`'i + aynı turda `search_products`'ın döndürdükleri. **`get_product` sonuçları bilerek sayılmadı** — model uydurduğu bir ID'yi önce `get_product`'la çağırıp doğrulamayı aşamasın.
  4. `actions` cevaba 4a'daki gibi `widget()`'ta ekleniyor (Ollama yedek cevabı dahil her yolda) — `respond()`'a taşınmadı.
- **Test:** `sail artisan test` → **134 / 128 / 6**, tahminle aynı. Kırmızılar bilinen 6 Dilim 2 testi (isim isim aynı). Yeşile dönenler: `test_cart_question_returns_get_cart_action_instead_of_reading_server_cart`, `test_add_to_cart_becomes_action_for_product_shown_in_this_conversation`. Bekçiler (`test_api_chat_still_executes_add_to_cart_on_server_without_actions`, `test_site_api_cors_is_unchanged_for_any_origin`) yeşil. Yeni test eklenmedi.
- **Not / test kapsamı dışı kalanlar:** `remove_from_cart` aksiyonu, adet sınırı (1-10), aynı turda `search_products` → `add_to_cart` zinciri, `get_product` hariç tutulması ve sistem prompt içeriği testle doğrulanmıyor (kod okumasıyla). 04 tamamlandı.

---

### Adım 7 → 04 — Tur 4b kilit testleri (2026-10-06)

- **Amaç:** Tur 4b'de testsiz kalan davranışları kilitlemek (kod değişikliği yok).
- **Eklenenler (Gizem, `tests/Feature/WidgetChatTest.php`, +6):** aynı turda `get_product` → `add_to_cart` (aksiyon yok, sunucu sepeti boş, ama `products.0.id` var — `get_product` gerçekten çalıştı); aynı turda `search_products` → `add_to_cart` (aksiyon var); gösterilmemiş ID ile `remove_from_cart` (aksiyon yok); gösterilmiş ürünle `remove_from_cart` (aksiyon var — negatif testin içi boş yeşil olmasın diye); adet 0 ve 11 (aksiyon yok). Yardımcılar: `mockToolCalls` (tek Ollama cevabında birden fazla araç çağrısı; `mockToolCall` artık onu çağırıyor), `assertAddToCartQuantityRejected`.
- **Test:** `sail artisan test` → **140 / 134 / 6**, tahminle aynı; kırmızılar bilinen 6 Dilim 2 testi.
- **Not:** `get_product` hariç tutulması sadece aynı tur için; sonraki turda kartı gösterilmiş ürün izinli sayılıyor — bilinçli seçim (STATE.md → Geçerli kararlar → 03 + 04 planı).

---

### Adım 7 → 03 — Tur 5a: build hattı + boş widget (2026-10-06)

- **Plan düzeltmeleri (STATE.md):** build çıktısı `backend/storage/app/widget` (eski satır `public/widget` diyordu, Tur 0 öncesinden kalmıştı); ayar okuma sırası `currentScript` → `script[data-store]` → `script[src*="/api/widget/widget.js"]` (B'de eklenen script'in `src`'si yok). Geliştirme modu: `widget-dev.html` module script'le yüklendiği için `currentScript` null; DEV'de ayarlar sayfa adresinden (`?store=`, `?api=` yoksa `http://localhost`), `VITE_API_URL` kullanılmıyor (sonunda `/api` var, ngrok için aç/kapa). `dev:widget` çıkarıldı: sitenin Vite'ı (5173) `widget-dev.html`'i de sunuyor.
- **Yeni:** `frontend/vite.widget.config.ts` (IIFE, `publicDir: false`, `process.env.NODE_ENV` define), `frontend/src/widget/` → `main.tsx` (senkron ayar okuma, çift yükleme bayrağı, DOMContentLoaded, try/catch, `<tsoft-chat-root>` + Shadow DOM, host konumu inline `!important`), `config.ts`, `WidgetChat.tsx` (baloncuk + boş panel), `widget.css` (`?inline`, `:host { all: initial }`, `--tc-*`, px), `frontend/widget-dev.html` (saldırgan tema). `frontend/widget-b-test.html` gitignore'da (B izleme kodu olduğu gibi, geliştirme mağazasının anahtarıyla).
- **Değişen:** `package.json` → `build:widget`; `tsconfig.node.json` → `include`'a `vite.widget.config.ts`; `.gitignore` → `widget-b-test.html`.
- **Geliştirme mağazası:** `sail artisan widget:store-add "Geliştirme (localhost:5173)" --origin=http://localhost:5173 --widget-url=http://localhost` → id 1.
- **Doğrulama:** `npm run build:widget` → `widget.js` 192,95 kB (gzip 61,01 kB), tek dosya; çıktıda `localhost`, `process.env`, `import.meta` geçmiyor. `npm run build` (site) temiz. `eslint src/widget vite.widget.config.ts` temiz; `npm run lint`'in 15 sorunu dokunulmamış site dosyalarında (önceden vardı). curl: `GET /api/widget/widget.js` (Origin localhost:5173) → 200, `application/javascript`, ACAO `http://localhost:5173`, `Vary: Origin`, gövde build dosyasıyla birebir; preflight → 204, `GET, POST`, `ngrok-skip-browser-warning` izinli; kayıtsız origin → ACAO yok. Tarayıcıda (Claude'un tarayıcısı): `widget-b-test.html` → baloncuk ve panel açılıyor, saldırgan temanın fontu/rengi sızmıyor, global olarak sadece `__tsoftChatLoaded`; ikinci kez yükleme → tek kök; `widget-dev.html?store=…` → yükleniyor; `?store=` olmadan → konsolda uyarı, mount yok. Backend 140/134/6.
- **Not:** IIFE `name: 'TsoftChat'` verilmesine rağmen bundle export etmediği için global değişken oluşmuyor.

---

### Adım 7 → 03 — Tur 5b: sohbet arayüzü + API istemcisi (2026-10-06)

- **Yeni:** `frontend/src/widget/types.ts` (cevap, ürün kartı, aksiyon birleşimi), `api.ts` (kendi `fetch`'i — sitenin `axios.ts`'i `localStorage.token`'ı ekliyor, mağazanın token'ı sızardı; `credentials: 'omit'`, `ngrok-skip-browser-warning`, 55 sn zaman aşımı, 403/404/422/429/ulaşılamıyor ayrımı, cevap biçimi kontrolü, eksik `products`/`actions` → `[]`), `storage.ts` (`tsoftchat:visitor_id` localStorage'da; erişim try/catch'li, yazılamazsa hafızada; `crypto.randomUUID` yoksa `getRandomValues` ile v4; bozuk değer backend'in uuid biçimine uymuyorsa yenisi üretilir).
- **Değişen:** `WidgetChat.tsx` (site ChatWidget'ından uyarlama: mesaj listesi, ürün kartları — "Sepete Ekle" yok, fiyat `tr-TR` biçiminde; "Yeni Sohbet"; 404'te sohbeti sıfırlayıp bir kez yeniden gönderme; yarış koruması oturum numarasıyla — site ref'leri render'da okuyordu, `react-hooks/refs` lint hatası; tuş olaylarında `stopPropagation` — Shadow DOM'dan çıkan olayın hedefi host'a döndüğü için temanın kısayolları "input'ta yazıyor" ayrımını yapamazdı; liste `scrollTop` ile kaydırılıyor — `scrollIntoView` mağaza sayfasını da kaydırabilir; input cevap beklerken açık, sadece gönderme engelli), `main.tsx` (config WidgetChat'e geçiyor), `widget.css` (mesaj/kart/input stilleri; input 16px — iOS odakta sayfayı yakınlaştırmasın; panel `height: 520px; max-height: calc(100dvh - 120px)` + vh yedeği; `.tc-messages { min-height: 0 }`). `actions` tipte var, çalıştırılmıyor (06).
- **Doğrulama:** `tsc -b` temiz, `eslint src/widget vite.widget.config.ts` temiz, `npm run build` (site) temiz, `npm run build:widget` → 198,71 kB (gzip 63,02 kB); çıktıda `localhost`, `process.env`, `import.meta`, `localStorage.getItem("token")` yok. Site dosyaları (`axios.ts`, `ChatWidget.tsx`) değişmedi. Tarayıcıda (Claude, dev sayfası): panel açılınca input odakta; "kulaklık arıyorum" → ürün kartları; "sepetimde ne var" → cevapta `actions: [{type:'get_cart'}]`, widget hiçbir şey çalıştırmadı; geliştirme DB'sinde sohbet 74 → `store_id` 1, `user_id` null, ziyaretçi localStorage'dakiyle aynı, 4 mesaj (ikinci istek aynı sohbete gitti); 700×360 görünümde panel 240px, üstten 24px boşlukla sığıyor. 375px ölçümü dev sayfasında anlamlı değil (saldırgan temanın uzun metni sayfayı 483px'e genişletiyor).
- **Backend:** dokunulmadı (140/134/6, Tur 5a'da koşturuldu).

---

### Adım 7 → 03 — Tur 6a: sohbetin korunması, hata mesajları, ErrorBoundary (2026-10-06)

- **Kararlar (Gizem):** Tur 6 → 6a/6b, önce 6a; `cart` 06'ya ertelendi, `CART_CSRF_TOKEN` hiçbir isteğe girmez; panel durumu her ekranda geri yüklenir, dar ekranda (<480px) yazılar küçülür, input 16px kalır; 6b'den önce Gizem demo mağazada konsol kontrolü yapar. Aynı turda STATE.md'ye: React sitesinin 05-06 sonrası ayrılması (bağımlılıklar: ChatControllerTest'in 21 testinin hepsi + ChatHistoryProductsTest /api/chat'ten ve girişli kullanıcıyla koşuyor; sunucu sepeti ve bekçiler; products/categories), Sendheap'in "İleride"ye taşınması (açık sorular), mentor şeması notu. GOAL.md'deki "Kapsam dışı → Sendheap" satırı da tutarlılık için güncellendi.
- **Yeni:** `frontend/src/widget/ErrorBoundary.tsx` (çizimde hata → `null`, `componentDidCatch` → `clearSession()`).
- **Değişen:**
  - `storage.ts`: `loadSession` / `saveSession` / `clearSession` — tek anahtar `tsoftchat:session` = `{storeKey, conversationId, open, messages}`; başka anahtarla yazılmış kayıt yok sayılır; okunan veri alan alan doğrulanır (bozuk mesaj/kart atılır, JSON bozuksa `null`); son 30 mesaj; hata mesajları yazılmaz; kota dolarsa kartsız tekrar.
  - `types.ts`: `WidgetMessage.error?: true`.
  - `api.ts`: 404 sadece `Content-Type` JSON ise `not_found` (aksi halde `unavailable`).
  - `main.tsx`: `loadSession` → `initialSession`; `<ErrorBoundary>`; `createRoot(..., { onCaughtError })` → tek `console.warn`.
  - `WidgetChat.tsx`: durum `initialSession`'dan; `useEffect` → `saveSession`; `autoFocus={focusOnOpen}` (geri yüklenen açık panel odak almaz, kullanıcı baloncuğa tıklayınca alır); `errorMessage()` — 403 "etkin değil" + sayfa başına tek konsol uyarısı, 429 `Retry-After` saniyesiyle, 422 "gönderilemedi" + uyarı (otomatik tekrar yok), diğerleri "ulaşılamıyor"; DEV'de `?crash=1` kancası (doğrudan `import.meta.env.DEV &&` koşulu — build'den atılıyor; ilk denemede `main.tsx`'te bileşen olarak react-refresh lint'ine takıldı, WidgetChat'e alındı).
  - `widget.css`: `.tc-message-error`; `@media (max-width: 479px)` → mesaj 13px, kart adı 12px, meta/stok 11px, fiyat 13px; input 16px.
- **Doğrulama:** `tsc -b`, widget lint, `npm run build`, `npm run build:widget` temiz; `widget.js` 201,51 kB (gzip 64,01 kB); çıktıda `crash`, `localhost`, `process.env`, `import.meta`, `CART_CSRF` yok. Tarayıcıda (Claude'un tarayıcısı, dev sayfası + B sayfası): kullanıcı açınca input odakta; 2 mesaj sonrası yenileme → panel açık, 2 mesaj + 5 kart geri geldi, odak `BODY`'de; sonraki istek aynı `conversation_id` (83); `visitor_id` değişince 83 → 404, ardından `conversation_id`'siz → 200, yeni sohbet 84; `{bozuk` kayıt → widget kapalı panelle, boş sohbetle açıldı; `&api=http://localhost:9` → "ulaşılamıyor" (hata stili), kayıtta sadece kullanıcı mesajı, yenilemede hata yok; `?store=st_yanlis` → iki mesaja iki "etkin değil", konsolda tek 403 uyarısı; `&crash=1` → host var ama içi boş, `tsoftchat:session` silindi, konsolda tek "kapatıldı" uyarısı; 375px → mesaj 13px, kart adı 12px, fiyat 13px, input 16px; B sayfasında (build'li) yenilemede panel + mesajlar + kartlar geri geldi, odak alınmadı. Dev ve B sayfası aynı origin + aynı anahtar olduğu için aynı sohbeti paylaşıyor (beklenen).
- **Backend:** dokunulmadı; 140/134/6.
- **Not:** Claude'un tarayıcı panelinde demo mağaza site izinleriyle engelli — 6b'nin biçim kontrolü Gizem'de.

---

### Adım 7 → 03 — Tur 6b: sayfa bağlamı (2026-10-06)

- **Girdi:** Gizem'in demo mağaza konsol kontrolü (2026-10-06). `PAGE_TYPE` ürün sayfasında `'product'`, sepette `'cart'`; değişkenler `window`'da da var. `PRODUCT_DATA` her sayfada liste (ürün sayfasında 1 eleman, sepette `[]`) — plandaki "tek nesneyse al" kuralı yanlıştı. Eleman: `id` string, `name`, `price` (KDV hariç), `total_price` (KDV dahil), `subproduct_id`, `category`, `category_path`. `MEMBER_INFO.ID` çıkışta 0 (number), girişte dolu string; giriş yapmışken telefon/e-posta/hash'ler var.
- **Yeni:** `frontend/src/widget/pageContext.ts` — `readPageContext()`: `PAGE_TYPE` (metin, ≤50); `PAGE_TYPE === 'product'` ve `PRODUCT_DATA` tam 1 elemanlıysa `product = {id: String(id) ≤64, name ≤200 (kırpılır), price: total_price}` (`price` alanı kullanılmaz; Türkçe biçimli metin fiyat atlanır); `logged_in` sadece `MEMBER_INFO.ID`'den (boş/0/"0" değilse true), `MEMBER_INFO` yoksa gönderilmez. Değişkenler `declare const` + `typeof` ile adıyla, her okuma try/catch'te. Biçime uymayan alan atlanır (422 riski yok). T-Soft'a özgü her şey bu dosyada.
- **Değişen:** `api.ts` → `sendWidgetMessage(..., context)`, boşsa `context` anahtarı gönderilmez; `WidgetChat.tsx` → bağlam mesaj başına bir kez okunur, 404 sonrası yeniden gönderimde aynısı. `widget-dev.html` (ve gitignore'daki `widget-b-test.html`): sahte değişkenler gerçek biçimde (`var`, liste, string id, `price`/`total_price` ayrı, giriş/çıkış için iki `MEMBER_INFO`, sahte `CART_CSRF_TOKEN`), senaryo `&page=product|cart|category|yok &member=out|in|yok &numid=1`; sayfa metni dar ekranda taşmasın diye `body { overflow-wrap: anywhere }` (widget koduna dokunulmadı).
- **Doğrulama:** `tsc -b`, widget lint, `npm run build`, `npm run build:widget` temiz; `widget.js` 202,85 kB (gzip 64,47 kB); çıktıda `typeof PAGE_TYPE` vb. adlar korunuyor, `CART_CSRF`/`EMAIL`/`PHONE`/`crash`/`localhost` yok. Tarayıcıda (Claude, giden isteğin gövdesi yakalanarak): ürün+çıkış → `{logged_in:false, page_type:'product', product:{id:'774', name, price:799}}`; ürün+giriş+id sayı → `id:'774'` (string), `logged_in:true`; sepet+MEMBER_INFO yok → sadece `page_type:'cart'`; kategori (2 eleman) → `product` yok; değişken yok → `context` anahtarı yok; hiçbir gövdede `example.com`/`0555`/`hash`/`csrf` yok; hepsi 200. 375px'te iki test sayfası `scrollWidth` 375, baloncuk sağdan 20px içeride. B sayfasında (build'li) aynı bağlam.
- **Backend:** dokunulmadı; 140/134/6.
- **Not:** `category`/`category_path` backend'e gitmiyor (WidgetChatRequest izin vermiyor); ileride "bu ürüne benzer" gibi istekler için gerekirse backend değişikliği gerekir.

---

### Adım 7 → 05 — Tur 0: vitrin API'si curl ile (2026-10-06) — commit `1b7ef83` (state)

- **Amaç:** 05'in planından önce demo mağazanın vitrin API'sini tanımak (Claude, curl, kod yok).
- **Bulgular:**
  - AÇIK, token yok: `/api/v3/storefront/2026-01/{products,categories,brands}` → 200 (sürümsüz yol 404). JSON:API; `page[number]` + `page[size]` (en fazla 100, fazlası 400); `meta.page.{total,lastPage}`, `links.next`; `sort=id` çalışıyor.
  - Ürün: `id` (string), `name`, `slug`, `brand`/`brandId`, TEK `categoryId`, `categoryPath`, `price{amount "799.00", TRY}`, `vatIncluded` true (sayfadaki `total_price` ile aynı), `availableForSale` (stok ADEDİ YOK), `hasVariants`, `image` (mutlak adres). Listede açıklama yok (sadece `/products/{id}` detayında, HTML).
  - Ürün sayfası adresi API'de yok; demo mağazada `/{slug}` (ana sayfa linkleriyle eşleşti, olmayan slug → 404).
  - Varyantlar: `?include=variants` (listede de çalışıyor); `/variants` ucu 404. Varyant: `id` (= sayfadaki `subproduct_id`, ör. 809), `options [{name:"Renk",value:"Sarı"},{name:"Beden",value:"XS"}]`, `inStock`. O gün varyant fiyatı görülmedi (2026-10-12'de görüldü, aşağıda).
  - Kategori: `id`, `name`, `slug`, `parentId` (0 = kök), `isActive`; çocuk ebeveynden ÖNCE gelebiliyor (348 → 341). `productCount` güvenilmez (hepsi 0).
  - Demo katalog: 15 ürün, HEPSİ "Gömlek" (346) altında, tek marka (T-Soft); 12 kategori, sadece Kadın dalı; 6 ürün varyantlı (60 varyant). Kategori slug'ları anlamsız (`ornek-kategori-1-1-2`).
  - Yedek feed: `/feed/openai.csv` → 404; `/xml/googleshopping.com.php` → 200 ama 0 ürün (panelden açılması gerekebilir).
  - T-Soft kaynak kodu (`__tsoftetc2`) bu Mac'te bulunamadı (2026-10-07: erişim olmayacak, aranmıyor).
- **Not:** 05 planının kararları (1-9 + "itiraz etmezsen" listesi) 2026-10-07'de verildi (state commit `1ecbae6`; STATE.md → Geçerli kararlar → Adım 7 → Yeni sıra ve 05 kararları). Tur tablosu kararlar 4/7/9 nedeniyle 05 başlarken yeniden hesaplandı.

---

### Adım 7 → 05 — Tur 0 tekrarı, kararlar, yeni tur tablosu (2026-10-12)

- 05 başladı (2026-10-12, A duraklatılmışken — Gizem).
- **curl (Claude, kod yok):**
  - DEĞİŞMEDİ: 15 ürün (hepsi Gömlek 346), 12 kategori (sadece Kadın dalı), 1 marka (T-Soft), 6 varyantlı ürün / 60 varyant.
  - Menüdeki Erkek, Çocuk, Ev & Yaşam, Elektronik GERÇEK KATEGORİ DEĞİL: temanın menü linkleri, dördü de `/ornek-kategori-1-1-2`'ye (Gömlek) gidiyor; API'de yoklar.
  - Karar 4: stok ADEDİ hiçbir uçta yok. Liste, detay (`/products/{id}`) ve `?include=variants` → sadece `availableForSale` / varyantta `inStock`. `/variants/{id}` ve `/products/{id}/variants` → 404. → Adet ayarı YAZILMAZ, sadece var/yok. Detayda ek alanlar: `description`, `shortDescription`, `attributes` ([]), `warrantyInfo` vb.
  - YENİ GÖZLEM: varyant fiyatı VAR — 6 Ekim notu "yok" diyordu (ya sonradan eklendi ya o gün gözden kaçtı). Sadece 779'un 16 varyantında (Renk × Hafıza, 9999-24000 TL); ürün fiyatı en düşüğü (9999). Diğer varyantlarda `price` yok.
  - Varyant seçenek adları: Renk, Beden, Hafıza. 773-776 tek renk (`color` dolar), 779 ve 783 çok renk (`color` boş kalır).
  - Tüm T-Soft demo mağazaları aynı örnek kataloğu taşıyor (slug'lar `ornek-urun-1`, `ornek-kategori-1`…) → iki mağazada aynı slug/ID normal; `products.slug` ve `categories.slug` global UNIQUE → mağaza başına olmalı (yapısal, Tur 2).
  - `check_stock` "Üründen {stock} adet stokta var" diyor → var/yok stok 1/0 yazılırsa "1 adet" yalanı çıkar; T-Soft ürünlerinde adet söylenmemeli (Tur 5, testi var).
- **Kararlar (Gizem) — önceki 4 bekleyen onaylandı:** (1) Site kataloğu (`store_id IS NULL`) sadece `/api/chat`'te; widget sadece kendi mağazasını görür. (2) Eval dosyası: `[{"message", "expect": {"category": yol}}]`; expect anahtarları genişletilebilir olmalı (ileride marka/renk/fiyat/"soru sormalı"). (3) Komut: `tsoft:sync-catalog {store} {url?}`, store = id. (4) Renk seçenek adları şimdilik global config (`services.tsoft.color_option_names`, varsayılan `["Renk"]`).
- **Platform kararı (Gizem):** ürün ileride başka e-ticaret platformlarına da satılabilir. `stores.platform` (string, varsayılan `'tsoft'`); `tsoft:sync-catalog` platformu `'tsoft'` olmayan mağazada hata verir, hiçbir şey yazmaz (`catalog_url` dahil), istek atmaz; T-Soft'a özel katalog kodu `app/Catalog/Tsoft/`'ta, komut `App\Catalog\CatalogSource` arayüzü üzerinden çalışır (container'da `CatalogSource` → `TsoftCatalogSource`). Başka platform için şimdi kod yok; widget tarafı (`pageContext.ts`, sepet) değişmez, o ayrım repo ayrılırken yapılır.
- **Tur tablosu:** eski 158/152/6 tablosu repoda kayıtlı değildi; yeniden hesaplandı, aynı gün platform kararıyla +4 test. Taban 140/134/6, +36 test → hedef 176/170/6.

---

### Adım 7 → 05 — Tur 1-2: testler ve migration'lar (2026-10-12) — commit `a403abe`

- **Tur 1 — testler (Gizem):** `StoreCatalogIsolationTest` 12, `SyncTsoftCatalogCommandTest` 20 (16 + platform/arayüz 4), `CategoryPathInToolDefinitionsTest` 2, `CatalogEvalCommandTest` 2 + `WidgetChatTest` yardımcıları → beklenen 176/134/42, **gerçek 176/134/42**. İlk koşu `WidgetChatTest`'te eski yardımcılar silinmediği için "Cannot redeclare headphones()" ile yüklenmedi + `assertAddToCartQuantityRejected`'da `$a` eksikti → Gizem düzeltti. Eski 6 kırmızı isim isim aynı; 36 yeni test beklenen sebeplerle kırmızı.
- **Tur 2 — migration'lar + modeller** → beklenen 176/135/41, **gerçek 176/135/41**. Yeşile dönen sadece `test_store_platform_defaults_to_tsoft`, yeni kırmızı yok. Mağaza başına slug testi artık unique hatasıyla değil, mağaza ayrımı olmadığı için kırmızı.
  - 4 migration (`2026_10_12_000001-4`): `stores` → `catalog_url`, `platform`; `categories`/`products` → `store_id` (nullable, `restrictOnDelete`), `external_id`, slug UNIQUE → `(store_id, slug)` + site için kısmi unique (`slug WHERE store_id IS NULL`), `(store_id, external_id)` unique; `product_variants` (`product_id` cascade, `external_id`, `options` jsonb, `in_stock`, `price` nullable, `(product_id, external_id)` unique).
  - Modeller: `Store` (fillable, platform varsayılanı, categories/products), `Category`/`Product` (store, variants), yeni `ProductVariant`. `restrictOnDelete` onaylandı (Gizem).
  - Geliştirme DB'sine migrate uygulandı: 4 migration DONE; mağaza 1 ve 2 → platform tsoft, `catalog_url` boş; site kataloğu 200 ürün / 63 kategori, `store_id` boş.
- Tur 3'ten önce Gizem demo mağazada widget'ı elle kontrol etti → A tamamlandı (2026-10-12).

---

### Adım 7 → 05 — Tur 3: mağaza ayrımı (2026-10-12) — commit `c766234`

- **Sonuç:** beklenen 176/147/29, **gerçek 176/147/29**; 12 izolasyon testi yeşil, yeni kırmızı yok.
- **Değişen:** `ChatTools`: `$storeId` kapsamı + `forStore(?Store)` + `categories()`/`products()` (null = site, `store_id IS NULL`); 23 Category/Product sorgusu bunlara taşındı. Kalan 4 `Category::find` zaten kapsamlı aday ID'lerinden ebeveyne çıkıyor. Kapsam dışı `category_id` → ürün yok. `ChatController::widget()` → `$tools->forStore($store)`; `/api/chat` değişmedi. Site okuma uçları `store_id IS NULL`: `ProductController` index/filters/featureFilters/show, `CategoryController` index/show (featureFilters: kapsam dışı kategori artık 500 yerine 404). Admin yazma uçları (update/destroy/restore) süzülmedi — sadece site paneli (STATE.md → Sonra → 05 i).
- **Etki:** geliştirme DB'sinde mağaza 1 ve 2'nin kataloğu boştu → widget Tur 5'teki ilk senkrona kadar ürün göstermedi.

---

### Adım 7 → 05 — Tur 4: modele kategori yolu (karar 7) (2026-10-12) — commit `83ecd01`

- **Sonuç:** beklenen 176/149/27, **gerçek 176/149/27**; 2 kategori yolu testi yeşil, yeni kırmızı yok.
- **Değişen:** `ChatTools::leafCategoryPaths()`: kapsamdaki kategoriler tek sorguda okunur, yol `parent_id` zincirinden üretilir (platformdan bağımsız, slug kullanılmaz; döngüye karşı korumalı), yola göre sıralı. Yaprak tanımı eskisiyle aynı. Site listesi 40 yaprak, 1699 → 2002 karakter (~%18 uzun, her Ollama isteğine giriyor).

---

### Adım 7 → 05 — Tur 5: katalog senkronu + adetsiz stok cevabı (2026-10-12) — commit `fbaf9bb`

- **Sonuç:** beklenen 176/168/8, **gerçek 176/168/8**; 19 test yeşil (16 senkron + 3 platform/arayüz), yeni kırmızı yok.
- **Platformdan bağımsız (`app/Catalog/`):** `CatalogSource` (`fetch(Store, baseUrl): CatalogSnapshot`, eksiksiz ya da `CatalogFetchException`), `CatalogSnapshot`, `CategoryData`, `ProductData`, `VariantData`, `CatalogImporter` (tek transaction; kategoriler iki geçiş, `updateOrCreate`, varyantlar + eksik varyant silme, eksik ürün pasifleştirme — 0 ürünse yok).
- **T-Soft'a özel (`app/Catalog/Tsoft/`):** `TsoftCatalogSource` (vitrin API'si, sayfalama, KDV, varyant fiyatı, renk). Komut `app/Console/Commands/SyncTsoftCatalog.php`: platform kontrolü ilk iş, adres sadece başarılı okumadan sonra kaydedilir. Bağlama: `AppServiceProvider` `CatalogSource` → `TsoftCatalogSource`. Ayar: `services.tsoft` (`storefront_version` 2026-01, `color_option_names` `["Renk"]`).
- **Stok:** `check_stock`'a `quantity_known` (`store_id` boşsa true) → mağaza ürününde "Ürün stokta var." (adet yok). VARSAYIM: mağaza kataloğu = adet yok; adet veren platform gelirse ürün satırında tutulmalı.
- **Gerçek senkron (demo mağaza, mağaza 2):** ilk deneme HTTP 406 — vitrin API'si `Accept: application/json`'ı reddediyor, sadece `application/vnd.api+json` ya da `*/*` kabul (curl ile doğrulandı; `Http::fake` başlığa bakmadığı için testte görünmedi). Hiçbir şey yazılmadı. Accept düzeltildi → 12 kategori / 15 ürün / 60 varyant (Tur 0 ile aynı), 0 pasif; stoklu 14 (772 stoksuz); 773 renk Mavi, 779/783 renk boş; 779'un 16 varyantı fiyatlı. `catalog_url` kaydedildi. Site kataloğu (200 ürün) değişmedi. Modele giden liste (mağaza 2): "708: Kadın > Üst Giyim > Gömlek" vb. 9 yaprak.

---

### Adım 7 → 05 — Tur 5 ek iş: Accept testi, kartta stok etiketi (2026-10-12) — commit `9f5818a`

- **a) 406 açığı için test (Gizem ekledi):** `SyncTsoftCatalogCommandTest` → `test_storefront_requests_send_json_api_accept_header` (`Http::recorded()` ile her isteğin `Accept: application/vnd.api+json` taşıdığını doğrular). Mekanizma tinker'da `Http::fake` ile denendi: bugünkü kod geçer, eski `acceptJson()` kodu düşerdi.
- **b) Widget kartı:** adet biliniyorsa "Stok: N", bilinmiyorsa "Stokta var" / "Stokta yok". Kaynak backend: `Product::stockQuantityKnown()` (`store_id` boş = adet bilinir) — `check_stock` ve kartlar aynı metodu kullanır. Kartlara `stock_quantity_known` eklendi (`ChatTools::productCard()` ortak yardımcı: `search_products` + `productCardsByIds`; `get_product`'a da eklendi). `check_stock` anahtarı `quantity_known` → `stock_quantity_known`. Frontend: `types.ts` (alan isteğe bağlı), `storage.ts` (eski oturum kaydı alan olmadan da geçerli), `WidgetChat.tsx` `stockLabel()` — adet sadece alan true ise; alan yoksa adet gösterilmez. widget.js 202,99 kB (gzip 64,52 kB); tsc + eslint temiz; build'de localhost/CART_CSRF/import.meta/process.env yok. Site ChatWidget değişmedi. Kart için 3 backend testi (`tests/Feature/ProductCardStockTest.php`); frontend test altyapısı yok → elle kontrol listesi Gizem'de.
- **Test:** öneriler eklenince beklenen 180/172/8, **gerçek 180/172/8**; kırmızılar 6 Dilim 2 + 2 `CatalogEvalCommandTest` ("komut yok" hatası).

---

### Adım 7 → 05 — Tur 6: `chat:catalog-eval` (2026-10-12) — commit `f662dcc`

- **Sonuç:** beklenen 180/174/6 (Tur 5 ek iş testleriyle), **gerçek 180/174/6**; 2 eval testi yeşil, kırmızılar bilinen 6 Dilim 2.
- **Yeni:** `app/Console/Commands/ChatCatalogEval.php` — `chat:catalog-eval {store} {file}`, store = id. Her cümle mağaza kapsamında (`forStore`) yeni sohbetin ilk mesajı olarak `extractFilters` + `mergeState`'ten geçer (controller'ın karar verdiği state). Ollama çağrılmaz, DB'ye yazılmaz. `category`: tam olarak TEK aday + yol beklenenle aynı → geçer; birden fazla aday geçmez ("soru sorulurdu" diye yazılır); null = hiç kategori bulunmamalı. Yol karşılaştırmasında ">" çevresindeki boşluk önemsiz, büyük/küçük harf önemli. Dosya önce bütünüyle doğrulanır: yok / bozuk JSON / boş liste / message ya da expect eksik / bilinmeyen expect anahtarı → hata, çıkış 1, hiçbir cümle çalışmaz. message ve expect dışındaki alanlar (ör. not) yok sayılır. Çıktı: geçmeyen cümleler beklenen/bulunan ile, `-v` ile geçenler de; son satır skor; skor ne olursa olsun çıkış 0. Genişletme: `EXPECT_KEYS` + `invalidExpectation()` + `check()`'e birer dal. Yol üretimi `leafCategoryPaths` ile aynı biçim (komutta ayrı kopya: aday yaprak olmayabilir; ChatTools'a dokunulmadı). Dosya yeri: `backend/storage/app/eval/` (git'e girmez, Sail konteyneri görür; backend dışındaki dosyayı konteyner göremez). Gerçek ölçüm o gün çalıştırılmadı.
- **Sonrası:** Gizem kataloğu panelden (CSV içe aktarım) zenginleştirecekti; panel girişi beklendiği için 2026-10-17'de ölçüm kataloğu olarak yerel test mağazasına geçildi (aşağıda). Demo mağaza (id 2) T-Soft entegrasyonunun gerçek denemesi olarak kaldı.

---

### Adım 7 → 05 devamı — yerel test mağazası + eval: plan ve kararlar (2026-10-17)

- **Amaç:** botu T-Soft panelinden bağımsız, kontrol ettiğimiz bir katalogla ölçmek. Katalog repoda tek JSON dosyası; ileride aynı dosyadan T-Soft CSV'leri üretilecek. 7B'nin (Aşama 2 holdout'u) TEK MESAJLIK kısmını öne çekti: holdout = "sinav" dosyaları, katalog = `demo-giyim.json`. Çok turlu kısım (soru sonrası cevabın işlenmesi) Dilim 2 ile kalır; eval formatı o zaman mesaj dizisi alacak şekilde genişletilir.
- **Kararlar (Gizem):** 1. Birden fazla aday var ama hiçbiri beklenen değil → ✗ YANLIŞ. 2. Aksesuar dalının tamamı bedensiz (Çanta + Şapka). 3. Adı "sinav" ile başlayan dosyada zorunlu sadece-skor. 4. Her renk en az İKİ farklı yaprakta tek renkli bir üründe. 5. Dosyadan kalkan kategoriler pasifleşir → Tur 2 (+1 test). 6. `.claude/settings.json` deny: Read + Edit (`**/storage/app/eval/sinav*`) — eklendi. 7. 05 karar 2 değişti: geliştirme mağazası (id 1) JSON kataloğu çeker. 8. Eval, botun GERÇEK kararını ölçer: boş sohbette `mergeState` → `decideNextStep`. 9. Renk testinde "stokta" şartı: sayılan tek renkli ürün en az bir varyantı stokta olan üründür (madde 6'nın renkten aday türetmesi stoklu ürünlere bakıyor). Test kodunun birleşik son hali o günün raporunda tek parça verildi.
- **Tasarım:** `App\Catalog\Json\JsonCatalogSource` (CatalogSource'un 2. uygulaması; CatalogImporter aynen; göreli yol `base_path`'e göre çözülür, kayıtlı yol göreli kalır; yapısal doğrulama kaynakta — bozuk JSON, bilinmeyen kategori/ebeveyn, tekrar eden id, fiyatsız ürün, varyant varken ürün stoğu, stok alanı olmayan varyant → `CatalogFetchException`, hiçbir şey yazılmaz; içerik kuralları kaynakta değil dosyanın bütünlük testinde). Stok: dosyada ADET (CSV için), senkron var/yok'a indirger (ürün = en az bir varyantı stokta; T-Soft mağazası gibi `stockQuantityKnown()` false). Renk: tek renk kuralı platformdan bağımsız yardımcıya taşındı, iki kaynak da kullanır; JSON'da renk seçeneği adları dosyada (`color_options`, varsayılan `["Renk"]`). Slug: kategori → id'den (aynı adlı kategoriler çakışmasın), ürün → addan. CatalogImporter: eksiksiz snapshot'ta görünmeyen kategoriler pasifleşir (0 kategori gelirse hiçbiri) — iki platform için. `App\Catalog\CatalogSourceResolver::for(Store): ?CatalogSource` (tsoft/json, container'dan). `catalog:sync {store}`: platform + `catalog_url`'den okur; desteklenmeyen platform / adres yok / mağaza yok → hata, hiçbir şey yazılmaz, istek atılmaz; ortak akış `tsoft:sync-catalog` ile paylaşılır, onun davranışı ve `CatalogSource` → `TsoftCatalogSource` bağlaması aynen. Yerel test mağazası: geliştirme mağazası (id 1, origin localhost:5173) — platform json, `catalog_url` `database/catalogs/demo-giyim.json`. Katalog planı: 19 yaprak (Kadın > Üst Giyim > Bluz eklendi), 30 kategori (Aksesuar dalı 2 seviye → sığ + derin yan yana), 6 uydurma marka, yaprak başına 3-5 ürün, Renk + Beden varyantları (giyim XS-XL, ayakkabı 36-45, Aksesuar bedensiz), 12 renk, her renk ≥2 yaprakta stokta tek renkli üründe, 2-3 üründe farklı varyant fiyatı, ~%10 stoksuz + kısmen stoksuzlar. Hiçbir metinde geçmeyecekler: eş anlamlılar (kaban, parka, sneaker, jean, kot) ve katalogda bilerek olmayanlar (cocuk, kravat, kolye; trençkot "kot" ile yakalanır); "krem" sadece renk.
- **chat:catalog-eval kuralları:** botun kararı (boş sohbette `mergeState` → `decideNextStep`): ürün gösterdi = `show_products` + tek `category_id`; soru sordu = `ask_question` (birden fazla aday YA DA tek aday ama aktif alt kategorisi var); karar yok = aday yok (gerçekte Ollama / marka yolu). `category: X` → ✓ ürün gösterdi ve yol = X; ✗ başka kategoride ürün gösterdi ya da soru X'in dalı dışında; ↷ soru X'in dalında ya da karar yok. `category: null` → ✓ karar yok; ✗ ürün gösterdi ya da soru sordu. `asks_question: true` → ✓ soru; ✗ ürün; ↷ karar yok; category ile birlikte ya da true dışı değer → dosya geçersiz. Skor: "YANLIŞ: a · Doğru: b/N · Ertelendi: c". `--sadece-skor`: cümle/beklenti yazılmaz; adı "sinav" ile başlayan dosyada zorunlu. Ürün gösterme kararı stoğa bakmaz (kategoride stoklu ürün yoksa bot "bulamadım" der ama eval ✓ sayar).
- **Tur tablosu:** taban 180/174/6, +30 test → hedef 210/204/6.

---

### Adım 7 → 05 devamı — Tur 1: testler (2026-10-17) — commit `e47266b`

- `JsonCatalogSourceTest` 7, `CatalogSyncCommandTest` 5, `DemoCatalogFileTest` 11, `CatalogEvalCommandTest` +7 → beklenen 210/176/34 (baştan yeşil 2: `tsoft:sync-catalog` json mağazayı reddediyor [bekçi]; geçersiz `asks_question` → hata [o gün "bilinmeyen anahtar" diye — içi boş yeşil]).
- İlk koşu: set YÜKLENEMEDİ — `JsonCatalogSourceTest.php` 1. satırı boş, `<?php` 2. satırda → "Namespace declaration statement has to be the very first statement" fatal'ı, hiçbir test koşmadı. Diğer 3 dosya `php -l` temiz. Bozuk dosya hariç dosya dosya koşu: 203/176/27 (kırmızılar bilinen 6 Dilim 2 + 21 yeni). Gizem boş satırı sildi → **gerçek 210/176/34** (kırmızılar 6 Dilim 2 + 28 yeni).

---

### Adım 7 → 05 devamı — Tur 2-3: JSON katalog kaynağı, yerel test kataloğu (2026-10-17) — commit `7d2846e`

- **Tur 2** (JsonCatalogSource + çözümleyici + `catalog:sync` + ortak renk yardımcısı + ortak senkron akışı + kategori pasifleştirme) → beklenen 210/187/23, **gerçek 210/187/23** (`JsonCatalogSourceTest` 7 + `CatalogSyncCommandTest` 4 yeşil; `SyncTsoftCatalogCommandTest` 21/21 yeşil kaldı, yeni kırmızı yok). Yeni: `app/Catalog/Json/JsonCatalogSource.php` (yapı denetimi; göreli yol `base_path`; kategori slug'ı id'den, ürün slug'ı addan + slug çakışması okunur hata; adet → var/yok; `color_options` varsayılan `["Renk"]`), `app/Catalog/CatalogSourceResolver.php` (tsoft/json, container'dan), `app/Catalog/VariantColor.php` (tek renk kuralı, iki kaynak ortak), `app/Console/Commands/SyncCatalog.php` (`catalog:sync`), `app/Console/Commands/Concerns/SyncsCatalog.php` (oku → içe aktar → konumu kaydet → özet; iki komut ortak). Değişen: `CatalogImporter` (eksik kategoriler pasifleşir, 0 kategoride hiçbiri; sonuçta `deactivated_categories`), `TsoftCatalogSource` (`singleColor` → `VariantColor`), `SyncTsoftCatalog` (ortak akışa bağlandı; özet satırına "N kategori pasifleştirildi" eklendi, başka davranış aynı), `AppServiceProvider` ve `CatalogSource` (yorum). `CatalogSource` → `TsoftCatalogSource` bağlaması aynen.
- **Tur 3** (`demo-giyim.json` + geliştirme DB'sinde mağaza 1 → json + `catalog:sync 1`, Gizem onayıyla) → beklenen 210/198/12, **gerçek 210/198/12** (`DemoCatalogFileTest` 11/11 yeşil, yeni kırmızı yok; kalan 12 = 6 Dilim 2 + 6 eval → Tur 4). `backend/database/catalogs/demo-giyim.json`: 30 kategori / 19 yaprak, 74 ürün (yaprak başına 3-5), 483 varyant; marka Lina 20, Mavera 20, Rota 15, Kuzey 8, Atlas 6, Nehir 5; 45 tek renkli / 29 çok renkli ürün; her renk 3-5 yaprakta stoklu tek renkli üründe; 7 stoksuz (%9,5), 33 kısmen stoksuz; varyant fiyatlı 3 (KZ-0001 XL, AT-0004 44-45, NH-0001 Kahverengi); fiyatlar 249,90-4.899,90 TL; ürün adlarında renk ve yasaklı kelime yok. Bedenler: kadın giyim XS-XL, erkek giyim S-XL, kadın ayakkabı 36-41, erkek 40-45. Üretici betik repoya girmedi (scratchpad); bundan sonra JSON elle düzenlenir, kuralları `DemoCatalogFileTest` korur. Geliştirme DB'si: mağaza 1 → platform json, `catalog_url` `database/catalogs/demo-giyim.json` (önce: tsoft, boş, 0 kategori/0 ürün); `catalog:sync 1` → 30 kategori, 74 ürün, 483 varyant, 0 pasif. Doğrulandı: 67 stoklu / 7 stoksuz, `color` alanında 12 rengin hepsi var, modele giden liste 19 yaprak (doğru yollar), varyant fiyatı DB'de (KZ-0001 3299,90 / XL 3499,90). Mağaza 2 (15 ürün) ve site kataloğu (200 ürün) değişmedi. Katalog onaylandı (Gizem).

---

### Adım 7 → 05 devamı — Tur 4: eval karar ölçümü + başlangıç skoru (2026-10-17) — commit `87516c7`

- **Sonuç:** beklenen 210/204/6, **gerçek 210/204/6**; 6 eval testi yeşil, kırmızılar sadece bilinen 6 Dilim 2.
- **Değişen:** `app/Console/Commands/ChatCatalogEval.php` (karar: `extractFilters` → `mergeState` → aday varsa `decideNextStep`; ürün gösterdi / soru sordu / karar yok; çıktıda YANLIŞ'lar önce, sonra ertelenenler, doğrular `-v` ile; adı sinav/sınav ile başlayan dosya her zaman sadece skor). İlk koşu 210/199/11'di: skor satırı tek yazımdı, artisan test aracı bir yazımı tek beklentiye verdiği için "Doğru:" ve "Ertelendi:" beklentileri karşılanmadı (önerilen testlerin tasarımında gözden kaçan ayrıntı). Satır görünüşte tek kaldı, üç parça halinde yazılıyor → 204/6.
- **Başlangıç ölçümü (mağaza 1, kod değişmeden önce):** `gelistirme.json` (37): YANLIŞ 2 · Doğru 25/37 (%68) · Ertelendi 10; `sinav.json` (34, sadece skor, açılmadı): YANLIŞ 2 · Doğru 22/34 (%65) · Ertelendi 10.
- **Geliştirme setinde ✗/↷ grupları (12 cümle; sınav setinin içeriği bilinmiyor):**
  - A. Cinsiyet kelimesi ürün türünü bastırıyor (4, ↷): "erkek mont", "erkek şort", "siyah erkek mont", "lacivert kadın ceket" → `matchCategory` tek bir ad seçiyor, en UZUN olanı: "Erkek"/"Kadın" (5 harf) ≥ "Mont"/"Şort" (4), "Ceket" (5, eşitlikte ilk bulunan) → aday cinsiyet kökü, bot "Üst/Alt/Dış Giyim/Ayakkabı" soruyor (söylenen tür tekrar soruluyor; GOAL ihlali). "erkek gömlek", "kadin tisort" geçiyor çünkü tür adı daha uzun.
  - B. Eş anlamlı / alt tür (3, ↷): "erkek sneaker" (→ Spor Ayakkabı), "erkek parka" (→ Mont), "bere" (→ Şapka; "Bere" ürün adında var ama eşleştirme sadece kategori adına bakıyor). İlk ikisi A'ya da düşüyor.
  - C. Yazım hatası (1, ↷): "pantalon kadın" — düzeltme sadece hiç kategori bulunmazsa çalışıyor; "kadın" bulununca "pantalon" düzeltilmiyor.
  - D. Türkçe ekler (2, ↷): "erkekler için tişört" (daraltma tam kelime arıyor: "erkekler" ≠ "erkek" → iki aday, soru), "anne gömleği" ("gömleği": k→ğ, "gomlegi" "gomlek"i içermiyor → karar yok).
  - E. Başkası için (1, D ile ortak): "anne gömleği" (anne → Kadın). "eşime kazak", "sevgilime mont" geçti.
  - F. Kelime çakışması (1, ✗): "sen bot musun" → "bot" Kadın > Ayakkabı > Bot'a eşleşti, ürün gösterdi.
  - G. Katalogda yok — özellik/numara (1, ✗): "ışıklı spor ayakkabı 29 numara erkek var mı" → bot Erkek Spor Ayakkabı ürünlerini gösterdi; "ışıklı" (Adım 8 metin araması) ve "29 numara" (Dilim 3) bilinmiyor.

---

### Adım 7 → 05 — Kapanış (2026-10-17)

- 05 kapandı (Gizem). Açık kalan tek iş: kataloğun T-Soft'a yüklenmesi (demo mağaza paneli bekleniyor; CSV, ileride aynı JSON'dan).
- Sıradaki iş (Gizem kararı, 2026-10-17): Dilim 2 — kategori çözümleme ve konuşma hafızası "alanlar" yaklaşımı. Plan ve test önerisi STATE.md → Geçerli kararlar → "Dilim 2 — alanlar planı".

---

### Dilim 2 — alanlar: plan, kararlar, Tur 1 testleri (2026-10-17) — commit `a5f2fe2`

- **Karar (Gizem):** kategori çözümleme ve konuşma hafızası "alanlar" yaklaşımına geçer. Hedef: 05 eval hata grupları A (cinsiyet kelimesi türü bastırıyor), C (cinsiyet varken yazım düzeltilmiyor), D (Türkçe ekler) + soru döngüsü. B, E, F, G kapsam dışı.
- **Plan öncesi kontrol:** önerilen kurallar scratchpad'de geçici bir Python simülasyonuyla demo-giyim ve site kataloğunda denendi (repoya girmedi): geliştirme 25/37 → 31/37 tahmini (çift harf kuralı olmadan 30/37).
- **Kararlar:** K1-A (tür değişince sadece cinsiyet korunur; renk, marka, fiyat, soru sayacı sıfırlanır), K2 (kadın ← kadın/bayan; erkek ← erkek/bay; unisex ← unisex/üniseks; kız/oğlan/çocuk/bebek, eş/sevgili bilerek dışarıda), K2b-(a) (anne/baba yok), K3-b ("&" adının her tarafı ayrı ad; `yasak` dur-listesine), K4-b (4 harfte bir harfin yan yana tekrarı yazım hatası), K5 (iki yeni sınıf, state'e iki alan, controller sinyali, eval etiketi) onaylandı; "itiraz etmezsen" varsayılanları uygun.
- **Tur 1 — testler (Gizem):** `tests/Unit/CategoryWordMatchingTest.php` 11, `tests/Unit/ConversationFieldsTest.php` 10, `tests/Unit/QuestionSelectionTest.php` 4, `ChatFieldsFlowTest.php` 2 (`tests/Unit/` altına konmuş, namespace `Tests\Feature`; PHPUnit dosyadan yüklediği için sayılar etkilenmiyor) + `CreatesCatalogTrees::createClothingTree(bool $deep)`. Beklenen 237/206/31, **gerçek 237/206/31** (24 başarısız + 7 hata; baştan yeşil 2 bekçi).

---

### Dilim 2 — alanlar Tur 2: eşleştirme katmanı (2026-10-17)

- **Yeni:** `app/Services/TurkishText.php` — `normalize` (eski `normalizeTurkish` ile aynı), `words` (harf dışında böl), `stems` (kelimenin kendisi + ek atılmış kökler: -lar/-ler, -ı/-i/-u/-ü, -sı/-si…, -a/-e/-ya/-ye, -da/-de…, -dan/-den…, -ın/-in/-nın/-nin…, -daki/-deki…; en fazla üç ek; kök ≥ 3 harf ve ünlü içerir; ekin ilk ünlüsü kökün son ünlüsüne uymalı — a/e kalın-ince, i/u düz-yuvarlak; ünlüyle başlayan ek atılınca b/d/g → p/t/k).
- **Yeni:** `app/Services/CategoryIndex.php` — kapsamdaki aktif kategoriler bellekte (istek başına tek sorgu; ebeveyni kapsam dışı/pasif düğüm kök). Cinsiyet kelimeleri (`GENDER_WORDS`) düğüm adının her seviyesinde tanınır ve addan atılır ("Kadın" → tür adı yok; "Kadın Ayakkabı" → "Ayakkabı" + kadın; adında iki farklı cinsiyet geçen düğüm cinsiyetsiz). "&" adlarının her tarafı ayrı ifade. `match()`: ifadeler ardışık kelimeler olarak, kökler kesişirse eşleşir; bir kelimeyi daha uzun bir ifade kapsıyorsa kısa eşleşme atılır; eşleşmeyen kelimelerde cinsiyet (katalogda cinsiyet düğümü varsa; iki farklı değer → null). `candidates()`: en özel eşleşmeler, aday olmayan eşleşmeler (üst düğümler) adayları kendi altındakilere daraltır (hepsini elemiyorsa); id sırasıyla. Ayrıca `leavesUnder`, `strippedPath`, `genderOf`, `topGenderNodes`, `vocabulary`.
- **Değişen `ChatTools`:** indeks alanı (`forStore` sıfırlar); `extractFilters` indeksle eşleştirir, yeni `gender` anahtarı döner, yazım düzeltmesi eşleşmeyen her kelimeye (başka kelime eşleşmiş olsa da; kökü bilinen bir kelime olanlar atlanır), `category_is_fuzzy` = düzeltme adayları değiştirdiyse; `matchCategory` en özel adayın adı (en uzun ifade, eşitlikte en küçük id); `resolveCategoryCandidates` indeks üzerinden; `correctCategoryTypos` kelime konumu bazında; `isCategoryTypo`'ya 4 harfte çift harf (`isDoubledLetter`); dur-listesine `yasak`; `normalizeTurkish` → `TurkishText::normalize`; `narrowCandidatesByParentName` kök farkındalıklı ("erkekler" → erkek; Tur 3'te kaldırıldı).
- **Test:** beklenen 237/217/20, **gerçek 237/217/20** — `CategoryWordMatchingTest`'in 9 testi + `test_misspelled_ayakkabi_…` + madde 7 yeşile döndü; kalan 20 = 4 bilinen (pending, gender_reply, ayakkabi_fallback ×2) + Tur 3-4'ün 16 testi.
- **Eval (mağaza 1):** geliştirme YANLIŞ 2 · Doğru 31/37 (%84) · Ertelendi 4 (önce 25/37; düzelenler: "erkek mont bakıyorum", "erkek şort", "erkekler için tişört", "pantalon kadın", "siyah erkek mont", "lacivert kadın ceket"; "montt" çift harf kuralıyla ✓ kaldı); sınav (sadece skor) YANLIŞ 1 · Doğru 25/34 · Ertelendi 8 (önce 2 · 22 · 10).

---

### Dilim 2 — alanlar Tur 3: alanlar ve hafıza (2026-10-17)

- **Değişen `CategoryIndex`:** `hasGenderNodes` kurulumda hesaplanır; `fitsGender` (aday aynı cinsiyet, unisex ya da cinsiyetsizse — cinsiyetsizse altında uyan yaprak varsa — kalır), `genderMatches`.
- **Değişen `ChatTools`:**
  - `emptyState` → `type_nodes`, `gender` eklendi.
  - `mergeState` yeniden yazıldı: eski context'te `type_nodes` yoksa `category_candidates`'tan; bekleyen soru tüketilir (türü `asked_types`'a, cevaplansın ya da cevaplanmasın) ve `matchPendingOption` ile eşleşen seçenek uygulanır (cinsiyet seçeneği → `gender`; diğerleri → `type_nodes`); yeni tür/grup mevcut seçimle kesişiyorsa kesişime daralır, kesişmiyorsa K1-A (cinsiyet korunur, gerisi sıfırlanır); bu mesajdaki alanlar eskisinin yerine geçer; renkten türetme `type_nodes`'a yazar; `category_candidates` = `candidatesForState` (cinsiyet uygulanmış; kesişim boşsa boş; sadece cinsiyet varsa `topGenderNodes`).
  - Yeni: public `matchPendingOption` (seçeneğin bütün kelimeleri ya da sadece ona ait bir kelimesi, ekli biçimler dahil; tam bir seçenek), `optionGender` (yeni `field: 'gender'` ya da eski biçimde 'gender' tipli soruda etiketteki tek cinsiyet kelimesi), `overlappingNodes`, `candidatesForState`.
  - `describeActiveFilters` cinsiyeti yazar ("Aktif filtreler: …, Kadın").
  - Kaldırıldı: `narrowCandidatesByParentName`, `ancestorWords`, `isDescendantOfAny` (cinsiyet alan oldu, ara grup daraltması eşleştirmede).
- **Değişen `ChatController::handleMessage`:** bu turun sinyaline cinsiyet ve bekleyen sorunun cevabı eklendi (`matchPendingOption` önceki state'in sorusuyla).
- **Değişen `ChatCatalogEval`:** sadece cinsiyetten türeyen adaylar "(cinsiyetten)" etiketi alır (önce "(renkten türetildi)" yazardı); ölçüm kuralları aynı.
- **Test:** beklenen 237/231/6, **gerçek 237/231/6** — `ConversationFieldsTest` 10 + `ChatFieldsFlowTest` 2 + `test_merge_state_pending_gender_…` + `test_gender_reply_after_tisort_…` yeşile döndü; kalan 6 = `ayakkabi_fallback` ×2 + `QuestionSelectionTest` 4.

---

### Dilim 2 — alanlar Tur 4: soru üretimi (2026-10-17)

- **Değişen `ChatTools`:** `decideNextStep` yeniden yazıldı (eksik anahtarlı state'i `emptyState` ile tamamlar): adayların yaprakları (`leavesOf`, cinsiyet uygulanmış); tek yaprak → ürün (tek seçenekli soru yok); `asked_types` ≥ 3 (`MAX_QUESTIONS`) → kalan yapraklar; önce `genderQuestion` (her yaprağın cinsiyeti var ve ≥ 2 değer; etiket katalogdaki cinsiyet kelimesi + adayların ortak adı, mesajda geçen ad çıkarılır; değer yapraklar; `field: 'gender'`, `key`), değilse `treeQuestion` (cinsiyet atılmış yolların ortak önekten sonraki ilk ayrışması; etiket grubun ortak en derin adı; çakışan etikette ayrışan düğüm öneki + mesaj kelimeleri çıkarılır; `field: 'node'`); yollar ayrışmıyorsa bütün yapraklar. `allWordsAppearInMessage` / `stripMessageWords` ekli biçimleri tanır (`messageStems`, `appearsIn`). Soru tipi 'gender' sadece gerçek cinsiyet sorusunda; ağaç soruları 'subtype'.
  - Kaldırıldı: `buildQuestion`, `buildCandidateOptions`, `groupCandidatesByFirstDivergence`, `findDivergingAncestor`, `ancestorPath` (yerine `question`, `genderQuestion`, `treeQuestion`, `samePathNameAt`, `leavesOf`).
- **Test:** beklenen 237/237/0, **gerçek 237/237/0** — ilk kez kırmızısız; bilinen 6 Dilim 2 testinin hepsi yeşil.
- **Son eval (mağaza 1):** geliştirme YANLIŞ 2 · Doğru 31/37 · Ertelendi 4 (Tur 2 ile aynı; "erkek sneaker"/"erkek parka" artık "karar yok" değil cinsiyetten soru); sınav YANLIŞ 1 · Doğru 29/34 (%85) · Ertelendi 4.
- **Geliştirme DB'sinde elle akış (tinker, yazmadan):** mağaza 1 — "1000 TL altı tişört" → Kadın / Erkek → "kadın" → Kadın Tişört ürünleri (max 1000); "üst giyim" → Kadın / Erkek → "kadın" → Tişört / Gömlek / Kazak / Bluz → "tişört" → ürün; "erkek mont" → "pantolon" → Erkek Pantolon (cinsiyet korundu); "kadın" → Üst/Alt/Dış Giyim/Ayakkabı → "alt giyim" → Pantolon / Etek; "siyah ürün var mı" → Kadın / Erkek → "erkek" → Tişört / Pantolon (renk korundu). Site — "tişört var mı" → "kadın" → ürün → "alt giyim" → Kot / Kumaş Pantolon / Etek; "kadın" → Giyim / Ayakkabı; "ayakkabı" → Kadın / Erkek → "erkek" → Spor / Klasik Ayakkabı / Bot & Çizme; "kazak" → Kazak & Triko; "ev yaşam" → Banyo / Dekorasyon.
- **Kalan:** commit'ler (Gizem) ve canlı widget'ta elle kontrol (demo/yerel: soru döngüsü A/B, "1000 TL altı tişört → kadın").

---

### STATE.md sadeleştirmesi — STATE.md'den taşınan tarihsel kayıt (2026-10-17) — commit yok

- **Neden:** STATE.md her oturumda okunuyor ve 1067 satıra çıkmıştı. Güncel kısımlar STATE.md'de kaldı, kalıcı kararlar KARARLAR.md'ye, bekleyen işler SONRA.md'ye taşındı. Bitmiş işlerin tarihsel ayrıntısı aşağıda, STATE.md'deki haliyle (kelimesi kelimesine) duruyor; hiçbir şey silinmedi.
- **Eski atıflar:** başka yerlerdeki "STATE.md → Yol haritası → 03/04/05/A", "Tamamlanan işler", "Test seti durumu" (dökümler), "Açık riskler → Soru döngüsü / ayakkabi_fallback / pending_gender_answer / Adım 7 g" atıfları buraya gelir.

#### Yol haritası ağacı — tamamlanan adımların ayrıntısı (STATE.md, 2026-10-17 hali)

```
YOL HARİTASI (tüm proje) — 2026-09-28 revizyonu (mentor entegrasyon yol haritası)
                           + 2026-10-05: çok mağazalı ürün notları (04, 05, İleride)
                           + 2026-10-07: yeni sıra (Gizem + mentor): lokal T-Soft
                             atlandı; A (widget demo mağazada) → 05 → 06 → repo
                             ayırma → öneri adımı (bkz. Geçerli kararlar → Adım 7 →
                             Yeni sıra ve 05 kararları)
│
├─ Adım 0-6: Altyapı ve AŞAMA 1 (tek mesajı anlama)          ✅
│   ├─ 0. Zemin: GOAL/STATE/CLAUDE.md, ayarlar, git
│   ├─ 1. Test edilebilirlik: PHPUnit
│   ├─ 2. Test seti + holdout
│   ├─ 3. Eval komutu
│   ├─ 4. Başlangıç skoru (8/35)
│   ├─ 5. Döngü turları (22/35 → 34/35)
│   └─ 6. Mimari karar: "anlama" ile "karar" ayrıldı
│
├─ AŞAMA 2 — Konuşma akışı + hafıza (ilk kısım)               ✅
│   ├─ Dilim 1: Konuşma hafızası iskeleti                      ✅
│   └─ ARA TUR (madde 1-6, 8-12; madde 7 Dilim 2'ye taşındı)   ✅
│       tamamlandı, push edildi (son commit 93d111b, 106/100/6)
├─ Adım 7: T-SOFT ENTEGRASYONU (mentor yol haritası, 2026-09-28)  🔄
│   │   (2026-10-17: 01-05 + A bitti; 06, repo ayırma, öneri adımı bekliyor —
│   │    araya Dilim 2 "alanlar" girdi, bkz. AŞAMA 2 devamı)
│   │   Kaynak: docs/tsoft-chatbot-yol-haritasi.html (adımların alt görevleri,
│   │   kod örnekleri ve T-Soft kaynak dosyası referansları orada)
│   │
│   ├─ 01 İki projeyi lokalde ayağa kaldır: chatbot (Sail + Ollama) ve
│   │     lokal T-Soft (__tsoftetc2, setup.sh) — ngrok'suz        ✅ / ➖
│   │     ✅ Chatbot tarafı çalışıyor: Sail + Ollama, sohbet cevap veriyor
│   │     ➖ Lokal T-Soft kurulumu ATLANDI (Gizem + mentor, 2026-10-07):
│   │        doğrudan demo mağaza (gizemstajsendh230926.tsoft.biz). T-Soft
│   │        kaynak koduna erişim olmayacak; davranışlar demo mağazada
│   │        Network sekmesi ve denemeyle doğrulanır.
│   ├─ 02 ngrok ile backend'i dışarı aç: sabit domain, APP_URL,
│   │     trustProxies — widget.js ve API aynı tünelden          ✅ (2026-10-05)
│   │     ✅ ngrok kuruldu, sabit domain alındı
│   │        (wieldable-unsolved-overpass.ngrok-free.dev), tünel dışarıdan
│   │        doğrulandı (GET /api/products → 200)
│   │     ✅ Sohbet ngrok üzerinden çalıştı: axios.ts → VITE_API_URL +
│   │        ngrok-skip-browser-warning header'ı; CORS varsayılan ayarlarla
│   │        sorunsuz (OPTIONS → 204, POST /api/chat → 200)
│   │     ✅ trustProxies(at: '*') — bootstrap/app.php (2026-10-05),
│   │        106/100/6 korundu
│   │     ➖ APP_URL: gereksiz bulundu, DEĞİŞTİRİLMEDİ (Gizem kararı,
│   │        yol haritasından bilinçli sapma). İstek sırasındaki linkler
│   │        isteğin adresinden geliyor; ngrok için gereken trustProxies'ti.
│   │        APP_URL ngrok olsaydı 05'teki senkron link üretirse DB'ye
│   │        ngrok adresli linkler yazılırdı.
│   │     ✅ Sail portları sadece 127.0.0.1'e bağlandı (compose.yaml,
│   │        risk j önlemi), 106/100/6 korundu
│   │
│   │   03 + 04 PLANI ONAYLANDI (2026-10-05). Sıra: Tur 0 → 04 (Tur 1-4b)
│   │   → 03 (Tur 5-6). 04 önce: sözleşme (istek/cevap/hata kodları, anahtar
│   │   biçimi) PHPUnit'le doğrulanabiliyor, widget ona bağlı. Kararlar ve
│   │   tasarım: "Geçerli kararlar → Adım 7 → 03 + 04 planı".
│   │
│   ├─ 03 Chat'i React sitesinden ayırıp tek dosyalık widget.js yap
│   │     (Shadow DOM, ayrı Vite build, girişsiz visitor_id)      ✅ (2026-10-06)
│   │     React sitesi bırakıldı (2026-09-28): sadece ChatWidget
│   │     widget.js'e taşınır; site silinmez, olduğu gibi kalır
│   │     Tur 0 — risk g kontrolü (kod yok)              ✅ (2026-10-05)
│   │             Sonuç: A (<script src> ngrok'tan) ücretsiz planda
│   │             ÇALIŞMIYOR (ERR_NGROK_6024, curl + gizli pencere).
│   │             KARAR: B (inline loader) + widget.js Laravel
│   │             rotasından (GET /api/widget/widget.js). Ayrıntı:
│   │             Açık riskler → Adım 7 g; Geçerli kararlar → 03 + 04.
│   │     Tur 5 — widget iskeleti, iki parçaya bölündü (Gizem, 2026-10-06):
│   │       5a — build hattı + boş widget: vite.widget.config.ts (IIFE,
│   │             çıktı backend/storage/app/widget/), build:widget,
│   │             src/widget/ (main, config, widget.css), Shadow DOM,
│   │             sadece baloncuk + boş panel; widget-dev.html; B izleme
│   │             koduyla uçtan uca deneme       ✅ uygulandı (2026-10-06)
│   │             widget.js 192,95 kB (gzip 61,01 kB), tek IIFE; build'de
│   │             localhost/process.env/import.meta yok (DEV dalı atıldı).
│   │             curl: GET → 200 + application/javascript + ACAO
│   │             localhost:5173; preflight → 204; kayıtsız origin → ACAO
│   │             yok. Tarayıcıda (Claude): B sayfasında baloncuk + panel,
│   │             tema sızmıyor, çift yüklemede tek kök, dev sayfası
│   │             ?store= ile yükleniyor / ?store= olmadan uyarı verip
│   │             çıkıyor. Backend 140/134/6. Geliştirme mağazası
│   │             kaydedildi (id 1, origin http://localhost:5173).
│   │             Elle kontrol tamam (Gizem), commit 2f3ce9a ✅
│   │       5b — sohbet: types, api (kendi fetch'i), storage (visitor_id),
│   │             WidgetChat (ChatWidget'tan uyarlama; Geçmiş ve
│   │             "Sepete Ekle" yok, actions çalıştırılmaz)
│   │                                          ✅ uygulandı (2026-10-06)
│   │             widget.js 198,71 kB (gzip 63,02 kB). Yarış koruması
│   │             oturum numarasıyla (site ref'leri render'da okuyordu →
│   │             lint hatası). Input cevap beklerken açık (odak
│   │             kaybolmasın), 16px (iOS yakınlaştırması). Panel
│   │             yüksekliği max-height: 100dvh - 120px (vh yedeği).
│   │             Tarayıcıda (Claude): kartlar geliyor, sepet sorusu →
│   │             actions get_cart (çalıştırılmadı), ikinci mesaj aynı
│   │             sohbete, 360px yükseklikte panel 240px'e sığıyor.
│   │             Elle kontrol tamam (Gizem), commit ec7f824 ✅
│   │     Tur 6 — iki parçaya bölündü (Gizem, 2026-10-06; kararlar:
│   │             Geçerli kararlar → 03 + 04 planı → Tur 6 kararları):
│   │       6a — sessionStorage'da sohbet (conversation_id + son 30
│   │             mesaj + panel açık/kapalı), türe göre hata mesajları
│   │             (403/429/422/ağ), ErrorBoundary, backend kapalıyken
│   │             davranış, dar ekranda (<480px) küçük yazı
│   │                                          ✅ uygulandı (2026-10-06)
│   │             widget.js 201,51 kB (gzip 64,01 kB); build'de crash
│   │             kancası, localhost, CART_CSRF yok. Yeni ErrorBoundary.tsx;
│   │             storage.ts → load/save/clearSession; api.ts → 404 sadece
│   │             JSON ise not_found. Tarayıcıda (Claude): yenilemede
│   │             sohbet+kartlar+panel geri geliyor, odak alınmıyor; aynı
│   │             conversation_id; ziyaretçi değişince 404 → yeni sohbet;
│   │             bozuk kayıt → boş açılış; backend kapalı → "ulaşılamıyor",
│   │             yenilemede hata mesajı yok; 403 → "etkin değil" + tek
│   │             konsol uyarısı; ?crash=1 → widget boş, kayıt silindi;
│   │             375px'te mesaj 13px / input 16px; B sayfasında build'li
│   │             dosyayla geri yükleme. Backend 140/134/6.
│   │             Elle kontrol tamam (Gizem), commit 3094883 ✅
│   │       6b — sayfa bağlamı (pageContext.ts: PAGE_TYPE, PRODUCT_DATA,
│   │             MEMBER_INFO → sadece logged_in; product.id string).
│   │             Başlamadan önce Gizem demo mağazada konsol kontrolü
│   │             yapıp çıktıyı paylaşır (değişkenlerin gerçek biçimi).
│   │                                          ✅ uygulandı (2026-10-06)
│   │             Biçim: Tur 6 kararları → 6b. widget.js 202,85 kB; build'de
│   │             PAGE_TYPE/PRODUCT_DATA/MEMBER_INFO adları korunuyor,
│   │             CART_CSRF/EMAIL/PHONE yok. Tarayıcıda (Claude) 5 senaryo:
│   │             ürün+çıkış → product{id "774", name, price 799}+logged_in
│   │             false; giriş+id sayı → id "774", true; sepet → sadece
│   │             page_type; kategori (2 eleman) → product yok; değişken yok
│   │             → context anahtarı yok; hiçbir istekte e-posta/telefon/
│   │             hash/CSRF yok, hepsi 200. Test sayfaları 375px'te yana
│   │             taşmıyor. Backend 140/134/6.
│   │             Elle kontrol tamam (Gizem), commit 690bb51 ✅
│   │     03 TAMAMLANDI ✅ (2026-10-06, push edildi)
│   │             Not (Tur 4a, 2026-10-06): backend context.product.id'yi
│   │             sadece string kabul ediyor (WidgetChatRequest).
│   │             PRODUCT_DATA ID'yi sayı veriyorsa pageContext.ts
│   │             string'e çevirmeli — yoksa her istek 422. Gerçek
│   │             biçim 07'de doğrulanacak.
│   │             → Demo mağazada id string ("774") gözlendi (2026-10-06);
│   │               String() savunması pageContext.ts'te kaldı.
│   │     Tur 5-6 beklenen: backend 140/134/6 değişmez (Tur 4b kilit
│   │     testleri sonrası taban); `npm run build`
│   │     (site) + `npm run build:widget` temiz; elle kontrol listesi.
│   ├─ 04 Girişsiz POST /api/widget/chat: CORS, throttle, visitor_id
│   │     migration; ChatTools sunucu/tarayıcı araçlarına ayrılır,
│   │     sepet araçları cevapta `actions` olarak döner          ✅ (2026-10-06)
│   │     Çok mağaza (2026-10-05): widget her mesajla mağaza
│   │     kimliğini gönderir; sohbetler mağazaya bağlanır; CORS
│   │     izinleri kayıtlı mağaza adreslerine göre verilir. Kimlik:
│   │     anahtar (izleme kodunda ?store=) + Origin birlikte (karar).
│   │     Tur 1 — testleri Gizem ekler (24 test:
│   │             tests/Feature/WidgetChatTest.php 22,
│   │             tests/Feature/RegisterWidgetStoreCommandTest.php 2)
│   │             beklenen: 130 / 102 / 28  →  GERÇEK: 130 / 102 / 28 ✅
│   │             (2026-10-06, commit e9a7655; eski 6 kırmızı isim isim aynı; yeni
│   │             testlerden sadece 2 bekçi yeşil; 22'si Store sınıfı /
│   │             komut olmadığı için Error)
│   │     Tur 2 — 4 migration + Store/StoreOrigin modelleri +
│   │             ChatConversation/ChatMessage alanları +
│   │             widget:store-add komutu (varsayılan B kodu)
│   │             beklenen: 130 / 104 / 26  →  GERÇEK: 130 / 106 / 24 ✅
│   │             (2026-10-06, commit 33d1dc9; fark tahmin hatası: 404 bekleyen 2 test
│   │             — another_visitor_in_same_store, site_conversation_…
│   │             from_widget — rota yokken de 404 aldığı için şimdiden
│   │             içi boş yeşil; 4a'da anlamlı yeşile dönecekler.
│   │             CHECK tanımı ve ihlali testing DB'de doğrulandı; adres
│   │             olmadan komut çıkış kodu 1, kayıt yok. Geliştirme
│   │             DB'sine migrate 2026-10-06'da uygulandı: 4 migration
│   │             DONE, CHECK mevcut satırlarla çakışmadı.)
│   │     Tur 3 — ChatController::__invoke gövdesi aynen ortak private
│   │             metoda taşınır, davranış AYNI (risk e kontrol noktası)
│   │             beklenen: 130 / 106 / 24  →  GERÇEK: 130 / 106 / 24 ✅
│   │             (2026-10-06, commit 0fd8350 — 3b ile birlikte; kırmızı listesi Tur 2 ile aynı. __invoke
│   │             doğrulama + sohbet bulma; gövde handleMessage(
│   │             $conversation, $message, ?User, $ollama, $tools)'a
│   │             taşındı, $validated['message'] → $message)
│   │     Tur 3b — ARA İŞ (Gizem, 2026-10-06): geçmiş sohbette ürün
│   │             kartları. respond() her iki yolda product_ids yazar;
│   │             ChatTools::productCardsByIds() (aktif ürünler, bugünkü
│   │             fiyat/stok); GET /api/chat/conversations/{id} her
│   │             mesajla products döner (tek sorgu). Frontend değişmedi
│   │             (ChatWidget m.products'ı zaten çiziyor). Eski mesajlarda
│   │             product_ids yok → kart çıkmaz (geriye dönük doldurulamaz).
│   │             Testler: tests/Feature/ChatHistoryProductsTest.php (4)
│   │             eklenince 134/106/28 ✅ (kırmızı sebepleri doğrulandı:
│   │             product_ids null / products alanı yok; Ollama mock'u
│   │             ihlal edilmedi) → uygulanınca 134/110/24 ✅
│   │             Elle kontrol yapıldı (Gizem, 2026-10-06): Geçmiş'ten
│   │             açılan sohbette ürün kartları görünüyor ✅ (commit 0fd8350)
│   │     Tur 4a — widget ucu: rota, WidgetChatRequest, ResolveWidgetStore,
│   │             WidgetCors (GET+POST), throttle, sohbetin mağaza+
│   │             ziyaretçiye bağlanması, cevapta actions: [],
│   │             GET /api/widget/widget.js rotası
│   │             beklenen: 134 / 126 / 8  →  GERÇEK: 134 / 126 / 8 ✅
│   │             (2026-10-06, commit eadf2cc; kırmızılar: 6 Dilim 2 +
│   │             4b'nin 2 hedefi — cart_question…get_cart_action,
│   │             add_to_cart_becomes_action…; bekçiler yeşil.
│   │             …shown_only_in_another_conversation… içi boş yeşil:
│   │             henüz hiç aksiyon üretilmiyor.) Yeni: WidgetTurn,
│   │             WidgetChatRequest, ResolveWidgetStore, WidgetCors,
│   │             WidgetScriptController; ChatController::widget()
│   │             handleMessage'a ?WidgetTurn geçer, actions sonradan
│   │             eklenir. Throttle: visitor_id geçerli UUID değilse
│   │             sadece IP limiti (ortak kovaya düşmesin). 4a ara durumu: widget'ta sepet sorusu ve
│   │             sepet araçları "Kullanıcı doğrulanamadı." döner
│   │             (sunucu sepetine yazılmaz) — 4b düzeltir.
│   │     Tur 4b — tarayıcı araçları → actions (ID doğrulaması),
│   │             product_ids kaydı, sayfa bağlamı + gösterilen ürünler
│   │             sistem prompt'unda
│   │             beklenen: 134 / 128 / 6  →  GERÇEK: 134 / 128 / 6 ✅
│   │             (2026-10-06, commit 6dc6225; kırmızılar sadece bilinen 6 Dilim 2 testi,
│   │             bekçiler yeşil. ChatTools::BROWSER_TOOLS + browserAction();
│   │             handleMessage'da widget'a özgü 3 dal: sepet sorusu →
│   │             context.cart'tan cevap + get_cart; sistem prompt'u →
│   │             etiketli sayfa bağlamı + gösterilen ürünler (sunucu sepeti
│   │             okunmaz); araç döngüsü → browserAction. İzinli ID'ler:
│   │             son 20 mesajın product_ids'i + aynı turdaki search_products
│   │             (get_product SAYILMAZ). Nokta 4 (actions) 4a'daki gibi
│   │             widget()'ta kaldı — Ollama yedek cevabını da kapsıyor.)
│   │     04 TAMAMLANDI ✅ (2026-10-06)
│   │     Tur 4b kilit testleri (Gizem, 2026-10-06): +6 test, eklenince
│   │             140 / 134 / 6 ✅ (tahminle aynı; bkz. Test seti durumu)
│   │     Her turda: kırmızılar = bilinen 6 Dilim 2 testi + o turun
│   │     henüz hedeflenmeyen yeni testleri. Bekçi testleri
│   │     (test_api_chat_still_executes_add_to_cart_on_server_without_actions,
│   │     test_site_api_cors_is_unchanged_for_any_origin) baştan yeşil,
│   │     her turda yeşil kalmalı.
│   │
│   │   YENİ SIRA (Gizem + mentor, 2026-10-07): A → 05 → 06 → repo ayırma →
│   │   öneri adımı. Kararlar: Geçerli kararlar → Adım 7 → Yeni sıra ve 05
│   │   kararları.
│   │
│   ├─ A  Widget'ı demo mağazaya yerleştir (07'nin kısa hali, lokal T-Soft
│   │     yerine doğrudan demo mağaza)                            ✅ (2026-10-12)
│   │     • Demo mağaza widget:store-add ile kaydedilir (origin
│   │       https://gizemstajsendh230926.tsoft.biz, widget adresi
│   │       WIDGET_PUBLIC_URL = ngrok); B izleme kodu üretilir.
│   │     • ngrok üzerinden demo mağazanın Origin'iyle curl: widget.js GET,
│   │       chat OPTIONS + POST → CORS.
│   │     • Gizem B kodunu panele ekler (body, çerez amacı, Aktif) ve elle
│   │       kontrol listesini yürütür (baloncuk her sayfada, CSP/CORS,
│   │       çerez bandı, PAGE_TYPE ana sayfa/kategori, mesaj → cevap).
│   │     • Ürünler bu adımda hâlâ YEREL katalogdan gelir (beklenen; T-Soft
│   │       kataloğu 05).
│   │     • Event tablosu raporu (kod yok) — öneri adımına girdi.
│   │     Claude kısmı (2026-10-07)                        ✅
│   │       • widget.js build güncel: yeniden derleme aynı hash (202,85 kB).
│   │       • Demo mağaza kaydedildi: id 2, origin
│   │         https://gizemstajsendh230926.tsoft.biz, widget adresi ngrok
│   │         sabit domain. Anahtar DB'de (git'e yazılmaz).
│   │       • curl, ngrok üzerinden, Origin = demo mağaza: widget.js GET →
│   │         200 application/javascript + ACAO demo mağaza; OPTIONS (GET ve
│   │         POST) → 204, ngrok-skip-browser-warning izinli; POST chat
│   │         "sepetim" → 200 + ACAO + get_cart aksiyonu. Kayıtsız Origin →
│   │         403, ACAO yok; yanlış anahtar → 403.
│   │       • CSP (curl, 2026-10-07): ana sayfa, ürün (/ornek-urun-1) ve
│   │         /sepet → 'unsafe-inline' var, connect-src/default-src yok →
│   │         B çalışmalı (önceki sınır "sadece ana sayfa" kapandı).
│   │       • Sayfada _cookie-law.js var (öneri adımında incelenecek).
│   │     Gizem kısmı: panel + elle kontrol listesi            ✅ (2026-10-12)
│   │       (2026-10-12, önce) Panele giriş yapılamadığı için duraklatıldı,
│   │       05'e geçildi. Aynı gün elle kontrol tamamlandı (Gizem):
│   │       baloncuk tüm sayfalarda, konsol temiz, mesaj → cevap
│   │       çalışıyor, payload doğru (page_type, product id/name/price;
│   │       kişisel veri yok), mobil görünüm sorunsuz.
│   │     A TAMAMLANDI ✅ (2026-10-12). Ürünler o sırada hâlâ yerel
│   │     katalogdan geliyordu (beklenen); 05 Tur 3'ten sonra widget
│   │     sadece mağazanın kendi kataloğunu görür → demo mağazada senkron
│   │     (Tur 5) yapılana kadar widget ürün bulamaz.
│   ├─ 05 Mağaza kataloğu: vitrin API'sinden senkron + yerel test kataloğu +
│   │     eval                                       ✅ KAPANDI (2026-10-17)
│   │     Açık kalan tek iş: kataloğun T-Soft'a yüklenmesi (demo mağaza paneli
│   │     bekleniyor; CSV, ileride aynı JSON'dan). Ayrıntılı kayıt: GUNLUK.md →
│   │     "Adım 7 → 05" girdileri (Tur 0 → 05 devamı Tur 4, kapanış).
│   │     Özet: tsoft:sync-catalog (vitrin API'si, sayfalama, varyantlar, KDV,
│   │     tek renk kuralı, adetsiz stok) + catalog:sync (platform tsoft/json);
│   │     katı mağaza ayrımı (widget sadece kendi kataloğu, site store_id IS
│   │     NULL); modele kategori yolu; chat:catalog-eval (botun ilk mesaj
│   │     kararı ✓/✗/↷, asks_question, --sadece-skor, sınav güvencesi). Yerel
│   │     test mağazası = mağaza 1 (json, database/catalogs/demo-giyim.json:
│   │     30 kategori / 19 yaprak / 74 ürün / 483 varyant); demo mağaza (id 2)
│   │     T-Soft denemesi (12 kategori / 15 ürün).
│   │     Test tabanı: 210 / 204 / 6 (kırmızılar bilinen 6 Dilim 2 testi).
│   │     Eval tabanı (mağaza 1): geliştirme YANLIŞ 2 · Doğru 25/37 · Ertelendi 10;
│   │     sınav YANLIŞ 2 · Doğru 22/34 · Ertelendi 10.
│   │     Geliştirme setinde hata grupları (12 cümle):
│   │       A. Cinsiyet kelimesi ürün türünü bastırıyor (4, ↷): "erkek mont
│   │          bakıyorum", "erkek şort", "siyah erkek mont", "lacivert kadın
│   │          ceket" — en uzun kategori adı kuralı Kadın/Erkek'i seçiyor, eşit
│   │          uzunlukta DB kayıt sırası belirliyor; bot türü yeniden soruyor.
│   │       B. Eş anlamlılar (3, ↷): "erkek sneaker", "erkek parka", "bere"
│   │          (kapsam dışı; eş anlamlı sözlüğü yok — karar).
│   │       C. Cinsiyet varken yazım düzeltilmiyor (1, ↷): "pantalon kadın".
│   │       D. Türkçe ekler (2, ↷): "erkekler için tişört", "anne gömleği"
│   │          (gömleği → k/ğ yumuşaması).
│   │       E. Başkası için (D ile ortak): "anne gömleği" (anne → Kadın).
│   │       F. "sen bot musun" → Bot (✗; kapsam dışı, ileride modelden
│   │          listeden seçim).
│   │       G. "ışıklı spor ayakkabı 29 numara erkek var mı" (✗; kapsam dışı,
│   │          Dilim 3 / Adım 8).
│   │     Hedef A, C, D + soru döngüsü → AŞAMA 2 devamı → Dilim 2 "alanlar".
│   ├─ 07 Lokal T-Soft paneline izleme kodu olarak ekle
│   │     ➖ Lokal T-Soft atlandı (2026-10-07); kısa hali A'da, demo
│   │       mağazada yapılıyor.
│
├─ AŞAMA 2 devamı                                             🔄
│   │   (2026-10-17, Gizem: Dilim 2 öne alındı — 05 kapandıktan sonra, 06'dan
│   │    önce. 06 ve sonrası Adım 7 altında bekliyor.)
│   ├─ Dilim 2: Ağaçtan sorular — "alanlar" (Tur 1-4 ✅ 2026-10-17; commit
│   │   ve elle kontrol Gizem'de)
│   │   KARAR (Gizem, 2026-10-17): kategori çözümleme + konuşma hafızası
│   │   "alanlar" yaklaşımına geçti (hedef: 05 hata grupları A, C, D + soru
│   │   döngüsü). Kararlar: K1-A (tür değişince sadece cinsiyet korunur), K2
│   │   önerilen liste (kadın/bayan, erkek/bay, unisex), K2b-(a) (anne/baba
│   │   yok), K3-b ("&" her taraf ayrı ad, 'yasak' dur-listesinde), K4-b (4
│   │   harfte çift harf), K5 onaylandı; varsayılanlar uygun.
│   │   Tur tablosu (taban 210/204/6, +27 test) — beklenen = gerçek:
│   │     Tur 1 testler (Gizem, commit a5f2fe2)        → 237/206/31 ✅
│   │     Tur 2 eşleştirme katmanı                       → 237/217/20 ✅
│   │          eval: geliştirme YANLIŞ 2 · Doğru 31/37 · Ertelendi 4;
│   │          sınav YANLIŞ 1 · Doğru 25/34 · Ertelendi 8
│   │     Tur 3 alanlar + hafıza                         → 237/231/6 ✅
│   │     Tur 4 soru üretimi                             → 237/237/0 ✅
│   │     Son ölçüm: geliştirme YANLIŞ 2 · Doğru 31/37 · Ertelendi 4;
│   │          sınav YANLIŞ 1 · Doğru 29/34 · Ertelendi 4
│   │   Bilinen 6 Dilim 2 kırmızısının hepsi yeşil (Tur 2: misspelled_ayakkabi,
│   │   madde 7; Tur 3: pending_gender, gender_reply; Tur 4: ayakkabi_fallback ×2).
│   │   Kalan: Gizem'in commit'leri + elle kontrol (demo/yerel widget'ta soru
│   │   döngüsü A/B, "1000 TL altı tişört → kadın"). Ayrıntı: GUNLUK.md →
│   │   "Dilim 2 — alanlar".
│   │   Gözlem (Gizem, 2026-10-06, demo mağaza PRODUCT_DATA — doğrulanmadı):
│   │   T-Soft demo ağacı Kadın > Üst Giyim > Gömlek (3 seviye; cinsiyet
│   │   en üstte). Yerel katalog 4 seviye (Giyim > Kadın > Üst Giyim >
│   │   Tişört). category_path biçimi "Kadın > Üst Giyim >" (sonda
│   │   ayraç). Soru döngüsü çözümü ve sığ/derin ikiz testler bu iki
│   │   derinliği birlikte kapsamalı (GOAL.md → Genellenebilirlik).
│   │   Plan ve kurallar: Geçerli kararlar → "Dilim 2 — alanlar planı".
│   │   ├─ Madde 7: "&" kategori adları                  ✅ KAPANDI (Tur 2)
│   │   │          ("ev yaşam" → Ev & Yaşam; her taraf ayrı ad: "kazak" →
│   │   │          Kazak & Triko, "bot" → Bot & Çizme)
│   │   └─ Soru döngüsü (teşhis 2026-10-06)              ✅ ÇÖZÜLDÜ (Tur 3-4)
│   │              alanlar: cinsiyet kategori değil alan; bekleyen cevap
│   │              önce seçeneklerle eşleşir; kesişim kuralı; asked_types
│   │              dolar. Ekran görüntüsü A ve B senaryoları sığ/derin ikiz
│   │              testlerle yeşil. Canlıda elle kontrol Gizem'de.
```

#### Eski "Şu an" geçmişi

**Şu an (2026-10-17, akşam):** **Dilim 2 "alanlar" Tur 1-4 uygulandı** — her tur beklenen sayıyla bitti: 237/206/31 (testler, commit `a5f2fe2`) → Tur 2 237/217/20 → Tur 3 237/231/6 → Tur 4 **237/237/0** (ilk kez kırmızısız; bilinen 6 Dilim 2 testi dahil). Eval (mağaza 1): geliştirme 25/37 → **31/37** (YANLIŞ 2 → 2), sınav 22/34 → Tur 2'de 25/34 → **29/34** (YANLIŞ 2 → 1). Tur 2-4 kodu commit bekliyor (Gizem; tur başına mesaj önerisi sohbet raporunda). Sıradaki: Gizem'in elle kontrolü (demo/yerel widget'ta soru döngüsü A/B ve "1000 TL altı tişört → kadın"), sonra 06. 05 KAPANDI ✅ (açık kalan tek iş: kataloğun T-Soft'a yüklenmesi, panel bekleniyor; ayrıntı GUNLUK.md).

**(Tarihsel) Güncel skor (2026-09-28, Madde 9 sonrası, commit `93d111b`):** 106 test, **100 yeşil, 6 kırmızı** — Adım 7'nin her adımında korunacak taban. **2026-10-05'te trustProxies sonrası ve Sail portları 127.0.0.1'e bağlanıp Sail yeniden başlatıldıktan sonra tekrar koşturuldu: 106/100/6, kırmızılar bilinen 6 test (isim isim aynı).**

**Dal durumu (2026-10-06, güncellendi):** main = origin/main, son commit `690bb51` (adım 03 tur 6b). Aşağıdaki satır 04 sonundaki durum (tarihsel): main = origin/main (son commit `6dc6225` — adım 04 tur 4b). Bugünkü commit'ler (Gizem yeniden yazıp push etti, hash'ler `git log`'a göre): Tur 1 `e9a7655`, Tur 2 `33d1dc9`, Tur 3 + 3b `0fd8350`, state (03+04 planı) `c836cca`, Tur 4a `eadf2cc` (eski `4006875`), Tur 4b `6dc6225`. Commit bekleyen: bu hash güncellemesi + CLAUDE.md commit kuralı.

**Sıra (2026-10-07'den itibaren, Gizem + mentor):** Adım 7: 01 (lokal T-Soft atlandı) → 02 ✅ → 03 ✅ → 04 ✅ → A ✅ → 05 ✅ → Dilim 2 "alanlar" ✅ (araya girdi, Gizem 2026-10-17; elle kontrol bekliyor) → **06** → repo ayırma → öneri adımı. Kararlar: Geçerli kararlar → Adım 7 → Yeni sıra ve 05 kararları. Aşağısı 2026-10-06'ya kadarki seyir (tarihsel): eski sıra 01 → 02 → 03 → 04 → 05 → 06 → 07 → 08. **01 kısmen (2026-09-28)** — chatbot tarafı (Sail + Ollama + sohbetin cevap vermesi) çalışıyor; kalan: lokal T-Soft kurulumu (`setup.sh`, mkcert). **02 tamamlandı (2026-10-05)** — trustProxies eklendi, Sail portları 127.0.0.1'e bağlandı; `APP_URL` bilinçli olarak değiştirilmedi (bkz. Adım 7 notları). **03 + 04 planı onaylandı (2026-10-05)** — uygulama sırası: Tur 0 (risk g) → 04 (Tur 1-4b) → 03 (Tur 5-6); tur tablosu yol haritası ağacında, kararlar "Geçerli kararlar → Adım 7 → 03 + 04 planı"nda. **Tur 0 tamamlandı (2026-10-05):** A ücretsiz ngrok'ta çalışmıyor → **karar: B + widget.js Laravel rotasından** (bkz. Açık riskler → Adım 7 g). **Tur 1 tamamlandı (2026-10-06):** 24 test eklendi (Gizem), sonuç **130/102/28** — tahminle aynı; eski 6 kırmızı isim isim aynı, yeni testlerden yeşil olan sadece 2 bekçi test. **Tur 2 tamamlandı (2026-10-06):** 4 migration, `Store`/`StoreOrigin`, `ChatConversation`/`ChatMessage` alanları, `config/services.php` → `widget`, `widget:store-add` — sonuç **130/106/24** (tahmin 104/26; fark 404 bekleyen 2 testin rota yokken içi boş yeşil olması). Gizem'in Tur 2 eklemeleri: CHECK kesin ayrım (kullanıcı XOR mağaza+ziyaretçi); test DB sürücüsü kontrol edildi → Postgres (`phpunit.xml` sürücüyü değiştirmiyor), SQLite koruması gerekmedi; komut, adres yoksa açık hata ve kayıt yok. Geliştirme DB'sine `sail artisan migrate` 2026-10-06'da uygulandı (4 migration DONE). **Tur 3 tamamlandı (2026-10-06):** `__invoke` gövdesi `handleMessage()`'a taşındı, **130/106/24** değişmedi. **Tur 3b (ara iş) tamamlandı (2026-10-06):** geçmiş sohbette ürün kartları — `product_ids` her iki yolda yazılıyor, geçmiş ucu `products` döndürüyor; 4 test eklendi, **134/110/24**. Elle kontrol yapıldı (Gizem, 2026-10-06): Geçmiş'ten açılan sohbette ürün kartları görünüyor ✅. **Soru döngüsü teşhis edildi (2026-10-06)** — demo panelinde Kadın/Erkek ↔ Üst/Alt/Dış Giyim döngüsü; **karar (Gizem, 2026-10-06): Tur 4a'dan önce yapılmıyor, Aşama 2 devamına (Dilim 2, T-Soft kataloğu geldikten sonra) ertelendi** (bkz. Açık riskler → "Soru döngüsü"). **Tur 4a tamamlandı (2026-10-06):** widget ucu (rota, doğrulama, mağaza çözümleme, mağaza bazlı CORS, throttle, widget.js rotası) — **134/126/8**, tahminle aynı; commit `eadf2cc`. **Tur 4b tamamlandı (2026-10-06):** widget'ta sepet araçları `actions`'a dönüşüyor (ID doğrulamalı), sistem prompt'unda sayfa bağlamı + gösterilen ürünler — **134/128/6**, tahminle aynı; `/api/chat` davranışı aynı (bekçiler yeşil); commit `6dc6225`. **04 tamamlandı.** **Tur 4b kilit testleri (2026-10-06):** Gizem 6 test ekledi (`get_product` ile ID aklama, gösterilmemiş ID ile `remove_from_cart`, adet 0/11, aynı turda `search_products` → `add_to_cart`, pozitif `remove_from_cart`) — **140/134/6**, tahminle aynı. **Tur 5a uygulandı (2026-10-06):** build hattı + boş widget, B izleme koduyla tarayıcıda çalıştı; widget.js 192,95 kB (gzip 61 kB); backend 140/134/6 — Gizem'in elle kontrolü bekliyor. Elle kontrol tamam, commit `2f3ce9a`. **Tur 5b uygulandı (2026-10-06):** sohbet arayüzü + kendi `fetch` istemcisi + `visitor_id`; widget.js 198,71 kB (gzip 63 kB); site dosyaları (`axios.ts`, `ChatWidget.tsx`) değişmedi — Gizem'in elle kontrolü bekliyor. Elle kontrol tamam, commit `ec7f824`. **Tur 6 kararları (2026-10-06):** 6a/6b'ye bölündü, önce 6a; `cart` 06'ya ertelendi, `CART_CSRF_TOKEN` hiçbir isteğe girmez; panel durumu her ekranda geri yüklenir, dar ekranda küçük yazı; 6b'den önce Gizem demo mağazada konsol kontrolü yapar. Ayrıca: React sitesi 05-06 sonrası projeden ayrılacak (bağımlılıklar yol haritasında); Sendheap "İleride"ye taşındı (mentor, 2026-10-06). **Tur 6a uygulandı (2026-10-06):** sessionStorage'da sohbet, türe göre hata mesajları, ErrorBoundary, dar ekranda küçük yazı; widget.js 201,51 kB; backend 140/134/6 — Gizem'in elle kontrolü bekliyor. Elle kontrol tamam, commit `3094883`. **Tur 6b uygulandı (2026-10-06):** `pageContext.ts` — demo mağazada gözlenen gerçek biçimle (PRODUCT_DATA liste, `total_price`, `MEMBER_INFO.ID`); widget.js 202,85 kB; backend 140/134/6 — Gizem'in elle kontrolü bekliyor. 06 ve Dilim 2 için Network gözlemleri yol haritasına not edildi. Elle kontrol tamam, commit `690bb51`. **03 tamamlandı (2026-10-06, push edildi).** **2026-10-07:** 05 kararları verildi; sıra değişti (A → 05 → 06 → repo ayırma → öneri adımı). **A tamamlandı (2026-10-12).** **05 (2026-10-06 → 2026-10-17) KAPANDI** — tur tur kayıt GUNLUK.md → "Adım 7 → 05" girdilerinde; özet, test/eval tabanı ve hata grupları yol haritası → 05'te.

#### Tamamlanan işler (özet)

Ayrıntı için bkz. [GUNLUK.md](GUNLUK.md).

- **Aşama 1** (Adım A, Holdout, Adım B) — commit `a5ffae3` / holdout (kod yok) / `27ff13b`. 35 test, 34/35 yeşil (4a bilinçli kırmızı bırakıldı), holdout 10'da 8.
- **Dilim 1** (konuşma hafızası iskeleti: `context` kolonu + `mergeState`/`decideNextStep`) — commit `a71da58`. 50 test, 43 yeşil.
- **Ara tur Madde 1** (ata zinciri daraltması) **+ Madde 2** (fiyat takibi, kendiliğinden düzeldi) — commit `945f954`. 72 test, 49 yeşil.
- **Ara tur Madde 3** (sohbet karışması, frontend race condition) — commit `db9d8c9` + `daecf05`. Backend testine etkisi yok, `tsc` temiz.
- **Madde 10** (deterministik sepet dalı, `matchCartIntent`) — commit `d2b04fd`. 80 test, 57 yeşil.
- **Madde 11** (Ollama zaman aşımı 180→45sn + hata mesajı) — commit `d7a79c4`. 83 test, 60 yeşil.
- **Madde 4** (fiyat okuma hataları: virgül kuralı + "ile" capture-group düzeltmesi) — commit `bbc38aa`. 86 test, 66 yeşil (bu adımda +6).
- **Madde 5** ("civarı / bandında" → ±%20 aralık, + ek düzeltme: yaklaşık ifade sadece sayıdan SONRA sayılır) — commit `bbc38aa`. 87 test, **69 yeşil** (ilk sürüm +2, "koşu bandı" yanlış-pozitif düzeltmesiyle +1 test/+1 yeşil daha, 86→87).
- **Madde 8** (kategorisiz marka hafızası: marka dalı artık `$state`'ten okuyor) — commit `737552e`. 87 test, **70 yeşil** (bu adımda +1).
- **Madde 12** (fiyat ipucu kelimeleri: `max`/`maks`/`maksimum` → üst sınır, `min`/`minimum` → alt sınır, TAM KELİME) — commit `3c1eb1c`. 90 test, **73 yeşil** (3 yeni test eklendi; ikisi [max, minimum] başta kırmızıydı düzeltmeyle yeşile döndü, biri ["mini"] zaten yeşildi — net +3).
- **Madde 6** (sadece renk içeren mesajlar: hafızada kategori yoksa o renkteki — marka/fiyata da uyan — aktif/stoklu ürünlerin kategorileri aday olur, normal akış devam eder; `decideNextStep` artık gerçek soru üretiyor, ortak etiket fonksiyonu Dilim 2 ile birlikte kullanılıyor) — commit `0e08535` (`madde-6` dalında geliştirildi, main'e merge edildi). 92 test, **84 yeşil** (2 yeni test eklendi [T1/T2]; madde 6'nın 3 testi + Dilim 2'nin 10 stub testi yan etki olarak yeşile döndü — net +11 yeşil, ayrıntı için bkz. GUNLUK.md).
- **Madde 6 — ek düzeltme (gruplama)** (canlı testte bulundu: `buildCandidateOptions` onaylanan kuralın kök-seviye gruplama kısmını hiç uygulamıyordu, gerçek katalogda "siyah" 17 seçenekli soru üretiyordu; artık ata-yolunun ilk ortak-öneki sonrası düğüme göre gruplanıp birleşiyor — "siyah" → 3 seçenek: Giyim/Ayakkabı & Çanta/Elektronik) — commit `fac517b` (main'e merge edildi). 93 test, **85 yeşil** (1 yeni test eklendi, net +1 yeşil, ayrıntı GUNLUK.md).
- **Madde 9** (kategori yazım toleransı, mentor yöntemi: sözlük = kategori listesi + elle dur-listesi; `correctCategoryTypos()` + controller'da "kategorisini mi demek istedin?" notu) — commit `93d111b` (ara tur bununla tamamlandı, push edildi). 106 test, **100 yeşil** (13 yeni test eklendi; madde 9'un donmuş 2 testi [tişrt, kulaklk] yeşile döndü, "ayakabı" Dilim 2'ye bağlı olduğu için kırmızı kaldı; dur-listesi Adım 2'de yakalanan 3 kelimeyle açıldı: kazik/durak/kumar — ayrıntı GUNLUK.md).
- **Teşhisler** (kod yok): Ollama get_cart bulgusu, Ollama 500 teşhisi.
- **Adım 7 → 02** ✅ (2026-09-28 + 2026-10-05; ayrıntı GUNLUK.md): ngrok kuruldu, sabit domain alındı, sohbet ngrok üzerinden çalıştı (`axios.ts` → `VITE_API_URL` + `ngrok-skip-browser-warning`, commit `7390ff3`). 2026-10-05: `bootstrap/app.php` → `trustProxies(at: '*')`; `compose.yaml` → Sail portları sadece `127.0.0.1` (risk j önlemi); `APP_URL` bilinçli olarak değiştirilmedi (commit `cfc335b`). 106/100/6 korundu.
- **Adım 7 → 05** ✅ (2026-10-06 → 2026-10-17; ayrıntı GUNLUK.md → "Adım 7 → 05"): katalog senkronu (`tsoft:sync-catalog`, `catalog:sync`), katı mağaza ayrımı, modele kategori yolu, `chat:catalog-eval`, yerel test mağazası (`demo-giyim.json`). Commit'ler `a403abe` → `87516c7`. 210/204/6; eval başlangıcı geliştirme 25/37, sınav 22/34. Açık kalan: kataloğun T-Soft'a yüklenmesi (panel bekleniyor).
- **Dilim 2 — "alanlar"** ✅ (2026-10-17; ayrıntı GUNLUK.md → "Dilim 2 — alanlar"): kelime düzeyinde kategori eşleştirme (`CategoryIndex`, `TurkishText`), cinsiyet ayrı alan, alanlarda hafıza (bekleyen cevap, `asked_types`, tür değişimi K1-A), en iyi ayıran alanla soru, tek seçenekli soru yok. 237/237/0; eval geliştirme 31/37, sınav 29/34. Commit Gizem'de.

#### Ara tur açık maddeler

Yok — ara tur tamamlandı ve push edildi (2026-09-28, madde 9 ile). Sıradaki iş: Adım 7 → 01.

#### mergeState'in çalışma sırası — Dilim 2 öncesi (tarihsel)

1. **Bekleyen soru cevabı** (Dilim 2'ye taşındı, henüz uygulanmadı): `state.pending_question` doluysa, `rawMessage` normalize edilip `pending_question.options[].label` ile karşılaştırılır (tam kelime eşleşmesi — buton tıklaması da aynı label'ı gönderir). Eşleşirse: seçeneğin `value`'su (kategori id listesi) DB'den `{id,name}` çiftlerine çözülüp `category_candidates`'e yazılır, `pending_question` temizlenir, sorunun `type`'ı `asked_types`'a eklenir. State'in geri kalanı (fiyat/renk/marka) DOKUNULMAZ. Bu adım, madde 2'deki "yeni kategori" sıfırlama kuralından ÖNCE çalışır çünkü `extractFilters(rawMessage)` bekleyen sorunun cevabını (ör. "erkek") yanlış bir kategori adayı olarak yorumlayabilir.
2. **Yeni kategori isteği:** `newFilters.category_candidates` doluysa ve state'tekinden FARKLIYSA → state'in TAMAMI sıfırlanır (fiyat/renk dahil), sadece yeni adaylarla baştan başlanır. **İstisna (Dilim 1'de eklendi):** yeni adaylar mevcut adayları kapsıyorsa (ör. daraltılmış "Kadın Tişört" varken "tişört" tekrar geçiyor) ya da mevcut adayın alt kategorisiyse (ör. "Çanta" varken "sırt çantası" denmesi) tam sıfırlama yapılmaz.
3. **Ata-yolu daraltması:** `category_candidates` state'e her (yeniden) yazıldığında, adayların ebeveyn isimleri `rawMessage`'daki kelimelerle karşılaştırılır; sadece BİR adayın ebeveyn ismi mesajda geçiyorsa diğer adaylar elenir (Madde 1'de köke kadar tüm ata zincirine genişletildi, bkz. GUNLUK.md).
4. **Sıfırlama ifadesi** ("baştan başla" vb.) → state tamamen temizlenir.
5. Yukarıdakilerin hiçbiri tetiklenmezse: sadece dolu (`null` olmayan) `newFilters` alanları state'in üzerine yazılır, `category_candidates` dahil kalan alanlar korunur.
6. **Renkten kategori adayı türetme (madde 6, 2026-09-25):** yukarıdaki adımlardan sonra `category_candidates` hâlâ boşsa VE `state.color` doluysa VE renk mesajda TAM KELİME geçiyorsa (`colorAppearsAsWholeWord()`) → `categoryCandidatesFromProducts()` ile state'teki marka/fiyata da uyan ürünlerin kategorileri türetilip `narrowCandidatesByParentName()`'den geçirilir. Bkz. "Renk (madde 6, v2)".

#### decideNextStep karar sırası — Dilim 2 öncesi (tarihsel)

1. `category_candidates` birden fazlaysa VE `asked_types` 3'e ulaşmadıysa → ata yollarında ayrışan ilk düğümden soru üret (`type: 'gender'`/`'subtype'`).
2. `category_candidates` birden fazlaysa VE `asked_types` zaten 3'e ulaştıysa → soru SORMADAN `show_products`, `filters.category_ids` = KALAN TÜM adayların id'leri.
3. `category_candidates` tam 1 adaya indiyse VE o kategorinin aktif çocukları varsa → `type: 'subtype'` sorusu, seçenekler = çocuk kategoriler.
4. Tek kategoriye indi, çocuğu yok → (Dilim 3'te) sorulabilir özellik varyasyonu kontrolü; Dilim 1-2 kapsamında doğrudan `show_products`, `filters.category_ids = [id]` (4a'nın karşılığı).

#### Çözülen açık riskler

- **g) `widget.js`'in kendisi ngrok uyarı sayfasına takılabilir — DOĞRULANDI, ÇÖZÜM SEÇİLDİ (Tur 0, 2026-10-05):** curl (tünel açıkken, `robots.txt` üzerinden): curl'ün kendi UA'sı → geçti (`text/plain`); tarayıcı UA'sı (Chrome ya da iPhone Safari), `Accept: */*` + `Sec-Fetch-Dest: script` dahil → **uyarı sayfası** (`text/html`, `ngrok-error-code: ERR_NGROK_6024`); tarayıcı UA + `ngrok-skip-browser-warning` → geçti; OPTIONS preflight → ngrok karışmıyor. Gizem'in gizli pencere testi (example.com konsolundan `<script src>`): `Content-Type: text/html`, `Ngrok-Error-Code: ERR_NGROK_6024` — curl'le aynı. Yorum: ngrok uyarı sayfası kararını **User-Agent'a** göre veriyor; `<script src>` ne header ekleyebilir ne UA değiştirebilir → **A ücretsiz planda çalışmıyor.** Sessiz tuzak: T-Soft paneli kaydederken `src`'yi sunucudan kontrol ediyor (tarayıcı olmayan UA → geçer), yani A panele kaydolur ama müşteride çalışmaz. Preflight karşılaştırması: statik `robots.txt` → 200, hiç `access-control-*` yok; Laravel'den geçen `/api/categories` → 204 + `access-control-allow-origin` → B ancak widget.js Laravel rotasından sunulursa çalışır. **Karar: B + widget.js Laravel rotasından** (bkz. Geçerli kararlar → Adım 7 → 03 + 04 planı, karar 9). Aşağıdaki ilk not (2026-09-28) tarihsel: `ngrok-skip-browser-warning` header'ı sadece axios isteklerine ekleniyor. 03/07'de mağaza sayfası `widget.js`'i `<script src="https://…ngrok-free.dev/…">` etiketiyle yükleyecek; tarayıcının script isteğine özel header eklenemez. ngrok ücretsiz planı bu isteğe de JS yerine HTML uyarı sayfası dönerse widget hiç yüklenmez. 03'te ilk iş olarak tarayıcının Network sekmesinde doğrulanmalı; sorun çıkarsa çözüm yolları (ücretli plan, farklı barındırma, vb.) mentorla konuşulur. Ayrıca 04'te CORS kayıtlı mağaza adreslerine daraltılacağı için (2026-10-05) `ngrok-skip-browser-warning` izinli header'lar arasında kalmalı, yoksa preflight kırılır. **Plan (2026-10-05):** kontrol 03+04'ün Tur 0'ı (curl'le tarayıcının script isteği taklit edilir + gizli pencerede gerçek `<script src>` denemesi; normal profilde ngrok'un "Visit Site" çerezi testi yanıltır). Bulgu: B yöntemi bugünkü haliyle de çalışmaz — Sail `public/` dosyalarını Laravel'e uğratmadan sunduğu için widget.js'e CORS header'ı eklenemiyor; B gerekirse widget.js Laravel rotasından sunulur (bkz. Geçerli kararlar → Adım 7 → 03 + 04 planı).
- **Soru döngüsü (2026-10-06, demo panelinde görüldü, teşhis edildi — Aşama 2 devamına (Dilim 2) ertelendi, 2026-10-06) → ÇÖZÜLDÜ (Dilim 2 "alanlar", Tur 3-4, 2026-10-17)** — aşağıdaki iki adayın birleşimi: cinsiyet kategori değil alan (2) + bekleyen cevap önceliği (a) + kesişim kuralı (b) + `asked_types` dolar. Ekran görüntüsü A ve B senaryoları sığ/derin ikiz testlerle yeşil (`ConversationFieldsTest`, `ChatFieldsFlowTest`); geliştirme DB'sinde de doğrulandı (mağaza 1 ve site). Canlı widget'ta elle kontrol Gizem'de. Aşağıdaki teşhis tarihsel.
  - **Ekran görüntüleri (Gizem):** (A) "tişört var mı" → "Kadın / Erkek?" → "kadın" → "Üst Giyim / Alt Giyim / Dış Giyim?" → "alt giyim" → tekrar "Kadın / Erkek?" (kadın cevabı ve tişört isteği kayboluyor). (B) "üst giyim" → "Kadın / Erkek?" → "kadın" → tekrar "Üst Giyim / Alt Giyim / Dış Giyim?".
  - **Doğrulama:** akış geliştirme DB'sinde `extractFilters` → `mergeState` → `decideNextStep` sırasıyla, bellekte (kayıt yazmadan) yeniden üretildi; iki senaryo da ekrandakiyle birebir aynı çıktı. A: [] → [643, 655] (Kadın/Erkek Tişört) → "kadın" → [641 Kadın] (sıfırlandı) → "alt giyim" → [646, 658] (yine sıfırlandı) → Kadın/Erkek. B: [] → [642, 654] → "kadın" → [641] (sıfırlandı) → Üst/Alt/Dış. (B'nin ekrandaki "Kadın Üst Giyim / Erkek Üst Giyim?" etiketi mesajdaki ekli kelimeden — "giyime" ≠ "giyim", etiketten kelime çıkarma atlanıyor; döngünün sebebi değil.)
  - **Kategori ağacı (geliştirme DB'si) 4 seviyeli, ad tekrarları var:** 640 Giyim > 641 Kadın / 653 Erkek > Üst Giyim (642 / 654) / Alt Giyim (646 / 658) / Dış Giyim (650 / 661) > ürün türü (643 / 655 Tişört, 647 / 659 Kot Pantolon, …). "Kadın", "Erkek", "Üst/Alt/Dış Giyim" ağaçta birden fazla yerde ya da ayrı kategori olarak geçiyor.
  - **Kusur 1 — `mergeState` bekleyen sorunun cevabını işlemiyor:** controller `pending_question`'ı yazıyor ama `mergeState` hiç okumuyor (kodda "Dilim 2'nin kapsamı, henüz uygulanmıyor" notu). "kadın" kelimesi `matchCategory`'de 641 Kadın kategorisine eşleşiyor; 641 eski adayların atası, alt kategorisi değil → "farklı kategori isteği" sayılıp state tamamen sıfırlanıyor. **Bilinen iki kırmızı testle aynı kök sebep:** `ConversationFlowTest::test_merge_state_pending_gender_question_answer_does_not_reset_state` ve `ChatControllerTest::test_gender_reply_after_tisort_question_returns_only_matching_gender_products` (ikisi 2 seviyeli ağaçta; canlıda 4 seviyede de aynı). Ayakkabı yedeği testleriyle ilgisi yok (onlarda aday listesi hiç oluşmuyor).
  - **Kusur 2 — kısmi alt kategori kümesinde tam sıfırlama:** `mergeState` "yeni adayların HEPSİ mevcut adayların altında mı" diye bakıyor; [641] varken "alt giyim" → [646 Kadın, 658 Erkek] — 646 altında, 658 değil → sıfırlanıyor, 646 seçilmiyor. **Hiçbir testte yok.**
  - **`asked_types` hiçbir yerde doldurulmuyor** (sadece okunuyor) → "en fazla 3 soru" sınırı hiç devreye girmiyor, döngü sınırsız sürebiliyor.
  - **Çözüm yönü AÇIK — karar verilmedi, Dilim 2'de (T-Soft kataloğu geldikten sonra) karara bağlanacak. İki aday:**
    1. **(a)+(b), ayrı turlarda:** (a) bekleyen cevap önceliği — `pending_question` doluysa cevap önce seçeneklerin ayırt edici kelimeleriyle (tüm seçeneklerde ortak olmayan kelimeler, `narrowCandidatesByParentName` ilkesi) karşılaştırılır; tam olarak bir seçenek eşleşirse adaylar o seçeneğin değeri olur, `pending_question` temizlenir, soru türü `asked_types`'a eklenir, fiyat/renk/marka korunur, o turda sıfırlama kuralı atlanır (STATE.md → mergeState sırası, madde 1). (b) kesişim kuralı — yeni adayların bir kısmı mevcut adayların altındaysa sıfırlanmaz, sadece alttakiler tutulur.
    2. **Alternatif — cinsiyeti kategori değil filtre yapmak:** state'te renk/marka gibi bir `gender` filtresi; adaylara atasına bakarak uygulanır (641 Kadın / 653 Erkek altında olanlar); **sadece daraltır, asla sıfırlamaz**; cinsiyet düğümü olmayan adaylara uygulanmaz; cinsiyet bilinmiyorsa karışık gösterilir.
  - Ayrıca bkz. "Sonra → Dilim 2 canlı gözlemler" a) — aynı döngünün 2026-09-25'teki ilk kaydı.
- **pending_gender_answer:** bekleyen soru cevabı önceliği henüz yok — "erkek" cevabı state'teki asıl adaylar yerine DB'deki ayrı "Erkek" üst-kategorisiyle eşleşip state'i yanlışlıkla sıfırlayabiliyor. Dilim 2'nin işi. → ÇÖZÜLDÜ (alanlar Tur 3, 2026-10-17).
- **ayakkabi_fallback (derin ağaç) — düzeltme (madde 6, Adım 0, 2026-09-25):** STATE.md'de önceden "yedek aday kuralı sığ veride çalışıyor" yazıyordu — bu YANLIŞTI, kodda böyle bir kural hiç yoktu (`resolveCategoryCandidates()` sadece kategori adının mesajda AYNEN geçmesine bakıyor, "ayakkabı" hiçbir kategori adıyla birebir eşleşmiyor). Madde 6 ile `decideNextStep`/`buildCandidateOptions` artık gerçek soru üretiyor, ama bu iki test (`test_ayakkabi_fallback_candidates_ask_gender_question`, `…_in_real_depth_tree_…`) hâlâ kırmızı: aday listesi baştan BOŞ kaldığı için soru üretimine hiç sıra gelmiyor. Doğru özet: **soru üretimi hazır, yedek aday kuralı hâlâ yok.** Canlıda "ayakkabı olsun" davranışı DEĞİŞMEDİ (hâlâ aday bulunamıyor → Ollama'ya düşüyor). Yedek aday kuralının kendisi Dilim 2'de tasarlanmalı — yapısal değişiklik, Gizem'in onayı gerekiyor. **2026-10-17 (alanlar planı):** ayrı bir yedek aday kuralı gerekmiyor — "Kadın Ayakkabı"/"Erkek Ayakkabı" adlarındaki cinsiyet kelimesi atılınca kalan "Ayakkabı" tür adı olarak tam eşleşir (ata "Ayakkabı & Çanta" en özel kuralıyla elenir) → adaylar Tur 2'de doğru, Kadın/Erkek etiketleri Tur 4'te. `git stash`'teki iki geçişli `matchCategory` bu yüzden geçersiz. **ÇÖZÜLDÜ (Tur 4, 2026-10-17):** iki test yeşil; sitede "ayakkabı" → "Kadın / Erkek?" → "erkek" → "Spor Ayakkabı / Klasik Ayakkabı / Bot & Çizme?".
- ~~**Açık soru (GOAL.md → Genellenebilirlik):** T-Soft panelinde ürün/kategori/özellik verisi nereden ve nasıl okunacak~~ — **netleşti (2026-09-28):** T-Soft vitrin API'si (`/api/v3/storefront/…`), yedek olarak ürün feed'i; rest1 kullanılmıyor (Adım 7 → 05).

#### Sonra'dan kapanmış maddeler

- ~~Türkçe kelime listesi~~ — **iptal (2026-09-28): kategori listesi + dur-listesi yöntemi seçildi** (bkz. "Geçerli kararlar" → Kategori yazım toleransı).
- ✅ ÇÖZÜLDÜ (Tur 3b, 2026-10-06; eski mesajlarda kart yok) — Sohbet geçmişten açılınca ürün kartları görünmüyor. Bot'un metin cevabı kaydediliyor ama ürün listesi mesajla birlikte saklanmıyor gibi (doğrulanmadı, 2026-09-25).

#### Test seti durumu (STATE.md, 2026-10-17 hali)

Test seti aşama bazında donuyor (bkz. CLAUDE.md → "Loop çalışma düzeni").

- **Aşama 1: DONDU (2026-09-23).** `ChatToolsTest.php`/`ChatControllerTest.php` 35 test, 34/35 yeşil (4a bilinçli kırmızı — Aşama 2'nin hedefi). Dondurulmuş testlere bir daha dokunulmayacak.
- **Aşama 2: YAZMA AŞAMASINDA.** Güncel (2026-10-17, Dilim 2 alanlar Tur 4 sonrası): **237 test, 237 yeşil, 0 kırmızı** — ilk kez kırmızısız. (05 devamı Tur 4 sonrası 210/204/6 idi.)
  - **Dilim 2 alanlar testleri (Gizem ekledi, commit `a5f2fe2`; gerçek seyir beklenenle birebir: 237/206/31 → 237/217/20 → 237/231/6 → 237/237/0):** 27 test — `tests/Unit/CategoryWordMatchingTest.php` 11, `tests/Unit/ConversationFieldsTest.php` 10, `tests/Unit/QuestionSelectionTest.php` 4, `tests/Feature/ChatFieldsFlowTest.php` 2 + `tests/Concerns/CreatesCatalogTrees.php`'e `createClothingTree(bool $deep = false)` (sığ/derin ikiz ağaç). Baştan yeşil 2 bekçi (tişört ≠ şort; çok kelimeli ad ifade olarak). Beklenen seyir: eklenince 237/206/31 → Tur 2 237/217/20 → Tur 3 237/231/6 → Tur 4 237/237/0. Kararlara göre: K3(a) seçilirse −1 (`test_ampersand_…`), K4(a) −1 (`test_doubled_letter_…`), unisex listede olmazsa −1 (`test_unisex_…`); K1 B/C seçilirse `test_type_change_keeps_only_gender` beklentisi değişir. Mevcut testlerden değişmesi ZORUNLU olan yok (K1 = D seçilirse `test_merge_state_resets_everything_when_user_requests_different_category` değişmeli).
  - (Tarihsel) 2026-09-28 ara tur sonu: **106 test, 100 yeşil, 6 kırmızı** (Madde 9 sonrası; 13 yeni test eklendi `CategoryMatchingTest`'e [6 düzeltilmesi gereken + 7 düzeltilmemesi gereken], madde 9'un donmuş 2 testi yeşile döndü).
  - **Madde 9 skor seyri:** testler eklenince 106/93/13 (5 düzeltme testi kırmızı) → kural 1-4 uygulanınca 106/97/9 (kazık/durak/kumar yanlış eşleşti, 3 test kırmızıya düştü — beklenen) → dur-listesi açılınca **106/100/6**. Önceden yeşil olan hiçbir test bozulmadı.
  - **Madde 6 sonrası (2026-09-25, 93 test / 85 yeşil) — yeşile dönenler ve NEDEN dönüldüğü:**
    - **Madde 6'nın 3 testi** (`ChatControllerTest::test_color_only_message_across_multiple_categories_lists_categories_not_products`, `…_within_single_category_returns_products_directly`, `…_labels_same_name_categories_by_diverging_node`): doğrudan hedeflenen davranış — `categoryCandidatesFromProducts()` + gerçek soru üretimi.
    - **T1** (`test_color_after_brand_and_price_derives_only_categories_with_matching_products`): yeni eklendi, yeşil — renkten türetme marka+fiyatı da süzüyor.
    - **6 Dilim 2 stub'ı, sadece SORU ÜRETİMİ sayesinde** (aday çözümlemesi hiç değişmedi, hepsi zaten doğru adayı buluyordu — `resolveCategoryCandidates`/`narrowCandidatesByParentName`'e dokunulmadı): `test_decide_next_step_asks_gender_question_for_two_branch_same_name_category`, `test_decide_next_step_extracts_gender_label_from_compound_category_name`, `test_canta_single_candidate_with_children_asks_subtype_question`, `test_decide_next_step_asks_gender_question_in_four_level_tree`, `test_decide_next_step_extracts_gender_label_in_three_level_compound_tree`, `ChatControllerTest::test_ambiguous_category_message_returns_question_payload_via_api`.
  - **Kalan 6 kırmızının dökümü** (test adı bazlı, hepsi Dilim 2 kapsamında) — **2026-10-17: HEPSİ YEŞİL (alanlar):** Tur 2 → `test_misspelled_ayakkabi_…`, madde 7; Tur 3 → `test_merge_state_pending_gender_…`, `test_gender_reply_after_tisort_…`; Tur 4 → `test_ayakkabi_fallback_…` ×2:
    - **Madde 9'dan kalan, Dilim 2'ye bağlı (1 test):** `CategoryMatchingTest::test_misspelled_ayakkabi_resolves_to_gender_level_shoe_candidates` — "ayakabı" → "ayakkabı" düzeltmesi çalışıyor, ama tek başına "Ayakkabı" adlı kategori olmadığı için aday çıkmıyor (yedek aday kuralı yok; aşağıdaki ayakkabi_fallback testleriyle aynı kök sebep).
    - **Madde 7 (1 test):** `MatchPriceEdgeCasesTest::test_matchcategory_matches_ampersand_category_without_ampersand_in_message` (Dilim 2'ye taşındı).
    - **Dilim 2, aday listesi hâlâ boş — soru üretimi bu testlere hiç ulaşmıyor (2 test):** `ConversationFlowTest::test_ayakkabi_fallback_candidates_ask_gender_question`, `test_ayakkabi_fallback_in_real_depth_tree_keeps_gender_level_candidates` (bkz. "Açık riskler" → ayakkabi_fallback düzeltmesi).
    - **Dilim 2, "bekleyen soru cevabı" önceliği henüz yok (2 test):** `ConversationFlowTest::test_merge_state_pending_gender_question_answer_does_not_reset_state`, `ChatControllerTest::test_gender_reply_after_tisort_question_returns_only_matching_gender_products` — ikisi de aynı kök sebep: kullanıcının soruya verdiği etiket cevabı ("erkek") bugünkü `mergeState`'te DB'deki ayrı bir üst-kategoriyle eşleşip state'i yanlış sıfırlıyor (bkz. "Açık riskler" → Renk adaylarıyla sıfırlama çakışması).
  - **Ara tur test seti donduruldu (2026-09-23, 83 test), sonradan açık kararla eklenen testler:** binlik-virgül (madde 4, 3 test, 83→86), "koşu bandı" (madde 5 ek düzeltme, 1 test, 86→87), max/min (madde 12, 3 test, 87→90), renk (madde 6, T1/T2, 2 test, 90→92), gruplama (madde 6 ek düzeltme, 1 test, 92→93), yazım toleransı (madde 9, 13 test, 93→106). Toplam **106 test**. Mevcut testler değiştirilmez; Dilim 2 (madde 7 dahil) bu testlere göre uygulanır.
  - **Aşama 2 holdout kurulumu 7B'ye taşındı (2026-09-25)** — T-Soft kataloğu kurulduktan sonra, o kataloğa göre kesilecek (Adım A/B'dekine benzer yöntemle). 7B ve Dilim 2-5, Adım 7 (entegrasyon) bittikten sonra ele alınacak (2026-09-28). **2026-10-17:** 7B'nin tek mesajlık kısmı 05 devamında öne çekildi — holdout = `backend/storage/app/eval/sinav-*.json` (Gizem yazar, Claude açmaz; CLAUDE.md + settings deny), katalog = yerel `demo-giyim.json` (T-Soft demo kataloğu değil). Çok turlu kısım Dilim 2 ile kalır.
- **Adım 7 — T-Soft entegrasyonu (2026-09-28):** yeni adımlar için testler (widget endpoint'i, CORS, sepet aksiyonları vb.) adım adım eklenecek. **Taban: 106 test / 100 yeşil / 6 kırmızı — her adımda korunmalı**: önceden yeşil olan hiçbir test kırmızıya dönmez; mevcut 6 kırmızı Dilim 2'nin işi olarak kalır (Adım 7'de hedeflenmiyor). Test önerilirken beklenen yeni toplam ve yeşil/kırmızı dağılımı söylenir (CLAUDE.md).
  - **Çok mağaza notu (2026-10-05):** mevcut testler tek mağaza varsayıyor. Mağaza bilgisi eklenince test hazırlıkları (`tests/Concerns/CreatesCatalogTrees.php`) etkilenebilir — özellikle mağaza kolonu zorunlu (NOT NULL) olursa hazırlık kodu mağazasız kayıt oluşturamaz ve taban (106/100/6) bozulur (bkz. "Sonra → Adım 7 → 05 ile birlikte" a). 04-05'te test önerilirken bu hesaba katılacak. Mağaza ayrımını doğrulayan testler (iki mağaza, birinin verisi diğerinde görünmemeli — bkz. Açık riskler → Adım 7 i) 05'te önerilecek.
  - **03 + 04 testleri (plan onaylandı 2026-10-05, Tur 1'de Gizem ekleyecek):** 24 test (Tur 0 kararıyla 22'den 24'e) — `tests/Feature/WidgetChatTest.php` (22: mağaza kimliği 6, sohbet bağlama/karışmama 6, tarayıcı araçları 4, CORS 3, throttle 1, widget.js rotası 2) + `tests/Feature/RegisterWidgetStoreCommandTest.php` (2). Beklenen seyir: eklenince 130/102/28 (**gerçekleşti, 2026-10-06**) → Tur 2 130/104/26 (**gerçek 130/106/24**: 404 bekleyen 2 test rota yokken içi boş yeşil) → Tur 3 aynı → **Tur 3b (ara iş, geçmişte ürün kartları): +4 test `tests/Feature/ChatHistoryProductsTest.php` → eklenince 134/106/28, uygulanınca 134/110/24 (gerçekleşti, 2026-10-06)** → Tur 4a 134/126/8 (**gerçekleşti, 2026-10-06**) → Tur 4b **134/128/6** (**gerçekleşti, 2026-10-06**) → **Tur 4b kilit testleri (+6, Gizem ekledi, 2026-10-06): 140/134/6** — `WidgetChatTest`'e 6 test (aynı turda `get_product` ile ID aklama → aksiyon yok; aynı turda `search_products` → `add_to_cart` aksiyonu; gösterilmemiş ID ile `remove_from_cart` → aksiyon yok; gösterilmiş ürünle `remove_from_cart` aksiyonu; adet 0 ve 11 → aksiyon yok) + `mockToolCalls` / `assertAddToCartQuantityRejected` yardımcıları (`mockToolCall` artık `mockToolCalls`'u çağırıyor). Mevcut davranışı kilitliyorlar, eklenince hepsi yeşil (tahminle aynı). Kırmızı kalanlar bilinen 6 Dilim 2 testi. Mağaza kolonu 04'te sadece sohbetlerde; `products`/`categories` 05'e kadar mağazasız → `CreatesCatalogTrees` etkilenmez.
- **Aşama 1 fiyat holdout'u: 10/10 (2026-09-25, madde 4-5 sonrası, commit bbc38aa).** Önceki sonuç 10'da 8'di; kaybedilen 2 test madde 4 ile düzeldi.

---

### Adım 7 → 06 — Tur 0-2: T-Soft sepeti doğrulaması, testler, kart varyantları (2026-10-18)

- **Tur 0 (Gizem + Claude, kod yok, gerçek sepete Claude istek atmadı):** sepete ekleme ucu, `CART_CSRF_TOKEN`, cevap şekli (`totalPrice` Türkçe biçimli metin, `totalPriceNumeric` küsuratlı sayı), `status` kodları, temanın sayaç güncellemesi (`CART_COUNT`/`CART_TOTAL` + `components.cartCountPrice()`, ayraçlar `SEP_THO`/`SEP_DEC`), varyantsızda `variantId=0`, kişiselleştirme ürününde ek `formData[...]`, get-basket'in `text/html` başlıklı JSON'u. Ayrıntı: KARARLAR.md → "Adım 7 → 06". Vitrin API'si kişiselleştirme/paket ürününü ayırt etmiyor; ürün sayfası HTML'i ediyor (`data-toggle="personalization"`).
- **Tur 1 (Gizem):** `tests/Feature/WidgetCartCardTest.php` (10) + `tests/Unit/CardPreselectionTest.php` (3). Beklenen 250/239/11, **gerçek 250/239/11** (8 başarısız + 3 hata, hepsi yeni testler).
- **Tur 2 — değişen `ChatTools`:** kart sütunlarına `external_id`; kart ilişkileri `cardRelations()` (kategori + varyantlar id sırasıyla); `cartFields()` — sadece mağaza ürününde `external_id` + `variants [{id, options, in_stock, price}]` (fiyat yoksa ürünün fiyatı; yüklenmemişse `loadMissing`), `productCard` ve `get_product` kartına eklenir; yeni public `preselectColor($cards, $color)`; `browserAction`: `add_to_cart` aynı aksiyon + `card` (onay kartı) + "…\"Sepete ekle\"ye bastığında sepetine eklenir." metni, `remove_from_cart` metni "Sepetten ürün çıkarmayı sepet sayfasından yapabilirsin.".
- **Tur 2 — değişen `ChatController`:** `widget()` cevabındaki kartlara sohbet state'indeki renkle `preselectColor`, cevaba `platform`; araç döngüsünde `browserAction`'ın kartı cevabın ürünlerine eklenir (`product_ids`'e de yazılır).
- **Test:** beklenen 250/250/0, **gerçek 250/250/0**. Bekçiler yeşil. Eval çalıştırılmadı (karar mantığı değişmedi).
- **Geliştirme DB'sinde (tinker, yazmadan):** mağaza 2 — 774 kartı 5 varyant + `preselected {"Renk": "Sarı"}` ("sarı" ile), 771 varyantsız, 779 varyant fiyatı 24000.00.
- **Ara durum:** widget henüz eski (Tur 4-5'e kadar butonsuz); backend'in "Sepete ekle'ye bastığında" cevabı bu arada demo mağazada yanıltıcı olur.

---

### Adım 7 → 06 — Tur 3-4: Vitest altyapısı, seçim mantığı, kart arayüzü (2026-10-18)

- **Tur 3:** `vitest@^4.1.12` + `happy-dom@^21.0.3` (devDependencies; vitest 5 Node 22.12 istiyor, makinede Node 20.20), `frontend/vitest.config.ts` (happy-dom, `tests/**/*.test.ts`), `npm test` = `vitest run`, `tsconfig.node.json`'a config. `npm run build` temiz. npm audit'teki 2 uyarı (brace-expansion, source-map-js) kurulumdan önce de vardı. Gizem 3 dosya ekledi (selection, tsoftCart, pageContext); `api.test.ts` ve `devCart.test.ts` eklenmemiş → sonuç 0 yeşil, 3 dosya yüklenemedi (beklenen 1 yeşil).
- **Tur 4 — yeni:** `src/widget/cart/types.ts` (CartAdapter), `cart/selection.ts` (changingOptions, valueState, selectValue, initialSelection, selectedVariant, canAddToCart, displayPrice, sortOptionValues), `cart/adapters.ts` (platform → adaptör; şimdilik sadece json), `platforms/dev/cart.ts` (geliştirme sepeti, `tsoftchat:devcart`), `ProductCardView.tsx` (seçenek butonları, üç durum, "'den başlayan", "Adet: N", "Sepete ekle", sonuç satırı). **Değişen:** `types.ts` (CardVariant, kart sepet alanları, platform, cartRequests), `WidgetChat.tsx` (platform oturumda, add_to_cart → onay kartı), `storage.ts` (platform; kartlar bilinen alanlarla yeniden kurulur, bozuk varyant listesi düşer), `widget.css`, `widget-dev.html` (geliştirme sepeti kutusu).
- **Test:** Vitest 10/10 (selection), 2 dosya Tur 5 kodunu bekliyor; tsc ve ESLint temiz; PHPUnit 250/250/0.
- **Tarayıcıda (widget-dev.html, mağaza 1):** "kadın mont" → KZ-0001 "3.299,90 TL'den başlayan"; Lacivert seçilince XL soluk (Lacivert XL stoksuz), XL'e basınca Lacivert temizlendi, fiyat 3.499,90; Lacivert + L → "Sepete eklendi ✓", sepet kutusunda KZ-0001-LCV-L; stoksuz bedenler çarpılı, `disabled`, aria "S, Stokta yok"; oturumda platform json, token yok. Onay kartı oturuma elle yazılan istekle görüldü ("Adet: 2"); canlı modelle denenemedi (model ID uydurdu / "montu" kategoriye gitti — SONRA.md).

---

### Adım 7 → 06 — Tur 5: T-Soft sepet adaptörü, sayfa okumanın taşınması, sepet bağlamı (2026-10-18)

- **Önce:** Gizem `api.test.ts` ve `devCart.test.ts`'i ekledi → Vitest 12/25 (beklenen; tsoftCart ve pageContext dosyaları Tur 5 kodunu bekliyordu). widget-dev.html elle kontrolü (Gizem): 2-6 geçti; konsolda sadece favicon.ico 404 (geliştirme sayfasının favicon'u yok, önemsiz).
- **Yeni:** `src/widget/platforms/types.ts` (PageContext, `cart` dahil), `platforms/tsoft/pageContext.ts` (eski `src/widget/pageContext.ts` buraya taşındı ve silindi; `isTsoftPage`, `readTsoftPageContext`, sepet adedi/tutarı: CART_COUNT/CART_TOTAL, gerekirse CART_INFO; tutar temanın biçimiyle — SEP_THO/SEP_DEC — 2 haneye yuvarlanır), `platforms/index.ts` (`readPageContext`: sayfaya bakarak okuyucu seçimi, karar J), `platforms/tsoft/cart.ts` (createTsoftCart: temanın `getEndpoint('ADD_TO_CART')`'ı ya da sabit yol, sadece aynı origin; FormData productId/variantId (yoksa 0)/quantity/relatedProductId/csrfToken; `credentials: same-origin`; gövde Content-Type'a bakılmadan JSON; 1/3/4 başarı → CART_COUNT/CART_TOTAL + `components.cartCountPrice()`; diğer durumlarda statusText + aynı mağazadaki url; EOC0001 → PAGE_LINK.ORDER; `personalization_error`'a dayanılmaz; getBasket Tur 8'e kadar null).
- **Değişen:** `cart/adapters.ts` (tsoft eklendi; adaptör kullanılamazsa konsola sayfa başına bir uyarı), `WidgetChat.tsx` (get_cart/remove_from_cart → mesajın altında "Sepete git", sepet adresi biliniyorsa), `types.ts` (`cartLink`), `storage.ts` (`cartLink`), `api.ts` (PageContext tipi `platforms`'tan), `widget.css` (`.tc-cart-link`), `widget-dev.html` (CSRF açıklaması yeni kurala göre; sahte CART_INFO/CART_COUNT/CART_TOTAL, `&sepet=yok` ile kapatılır).
- **Test:** Vitest **25/25**, PHPUnit **250/250/0**, tsc ve ESLint temiz, site build'i temiz. Widget build'i: `backend/storage/app/widget/widget.js` 215,65 kB (gzip 68,45 kB); build'de `localhost` ve `?crash` kancası yok.
- **Geliştirme sayfasında (mağaza 1, json; demo mağazanın sepetine istek atılmadı):** "sepetimde ne var" → "Sepetinde 4 ürün var. Toplam tutar: 2896 TL." (sahte CART_TOTAL 2895.99999997 yuvarlandı); sohbet isteği `credentials: omit`, gövdede sahte CSRF yok, bağlam `{page_type: "product", product: {id: "774", …, price: 799}, cart: {count: 4, total: 2896}, logged_in: false}`; geliştirme sepetinin adresi olmadığı için "Sepete git" çıkmadı (beklenen); kartlarda "Sepete ekle" var.
- **Belgeler:** KARARLAR → 06 başlığı, karar F'nin genişlemesi (Tur 7), L (kesikli butonlara not yok), M (Tur 5b fotoğraf + bağlantı), J'nin uygulandığı, Tur 3-5 uygulananlar, yeni 10 maddelik demo elle kontrol listesi; Danışman ilkelerinde 6/7 sırası düzeltildi. STATE → "Sıradaki iş" (Tur 5b, 6, 7), risk b ve mentor sorusu 4'e karar notu, Vitest tabanı. SONRA → gözlem Tur 7'ye bağlandı, konsol uyarısı uygulandı.
- **STATE.md'den taşınan (06 bölümünün eski hali, 2026-10-18 öncesi gözlemler — artık KARARLAR.md → "Adım 7 → 06"da doğrulanmış halleri var):**

### 06 — sepet aksiyonları tarayıcıda (sıradaki)

```
│   ├─ 06 Sepet aksiyonlarını tarayıcıda, müşterinin oturumuyla
│   │     çalıştır (/srv/service/cart/…, status kodları)          ⏳
│   │     Gözlemler (Gizem, 2026-10-06, demo mağaza Network sekmesi —
│   │     DOĞRULANMADI, 06'da kaynaktan/Network'ten teyit edilecek):
│   │     • Tema muhtemelen OS2 (her sayfada os2-logo.svg) → Mentora
│   │       sorulacaklar 1 kısmen cevaplandı. [Düzeltme 2026-10-19:
│   │       tema v4 "Tailwind Theme", OS2 değil — cart/load'da
│   │       THEME_GENERAL ".../theme/v4"; KARARLAR.md → 06.]
│   │     • Sepete ekleme isteği: add-to-cart/?language=tr (temanın
│   │       common.js'i). Sepet okuma: get-basket ve load.
│   │     • Varyant kimliği: PRODUCT_DATA.subproduct_id (aksiyondaki
│   │       variant_id'nin kaynağı olabilir; product_id ↔ T-Soft id
│   │       eşlemesi 05'te).
│   │     • cart (sepet adedi/tutarı) context'e burada eklenecek
│   │       (Tur 6 kararı 2); CART_CSRF_TOKEN backend'e asla gitmez.
│   │     • Önce mağaza uçları (tarayıcının attığı istekler); CSRF/bot
│   │       engeline takılırsa son çare rest1 (2026-10-07).
```

Bu adıma bağlı kararlar (KARARLAR.md): 03 + 04 planı → `POST /api/widget/chat` (aksiyon şeması, ID doğrulaması — risk b) ve Tur 6 kararı 2 (`cart` context'e 06'da eklenir, `CART_CSRF_TOKEN` hiçbir isteğe girmez); 05 kararları → "itiraz etmezsen" listesi ("Bu ürün" eşlemesi ve aksiyonlardaki ID anlamının değişmesi 06'ya kalır); KURALLAR → T-Soft'a bağlanma sırası. İlgili açık riskler: b, k; mentor soruları 1, 4.

#### 06 durumu (2026-10-18)

Kararlar (1-6, A-J, H, I, çarpı kararı), T-Soft sepet bilgisi (uç, cevap şekli, sayaç, ayraçlar) ve uygulanan kart şeması: KARARLAR.md → "Adım 7 → 06".

- ✅ Tur 0 — Gizem doğrulamaları (a-d); giriş yapmış müşteri denemesi elle kontrol 10'a kaldı.
- ✅ Tur 1 — PHPUnit testleri (Gizem, 13: `WidgetCartCardTest` 10, `CardPreselectionTest` 3) → 250/239/11 (tahminle aynı).
- ✅ Tur 2 — backend: kartta `external_id` + `variants` + `preselected` (sadece mağaza ürünleri), cevapta `platform`, `add_to_cart`'ta onay kartı, dürüst cevaplar → **250/250/0**. Commit Gizem'de.
- ✅ Tur 3 (2026-10-18; vitest 4.1.12 — 5.x Node 22 istiyor, makinede Node 20) — Vitest altyapısı (Claude: `vitest` + `happy-dom`, `vitest.config.ts`, `npm test`, CLAUDE.md'ye komut) + Gizem'in 5 test dosyası (`frontend/tests/widget/`, 25 test) → eklenince 1 yeşil, 4 dosya yüklenemez.
- ✅ Tur 4 — seçim mantığı (H, I, çarpı), kart arayüzü, geliştirme sepeti, `widget-dev.html` → Vitest 10/10 yüklenen (eksik 2 dosya gelince beklenen 12/25).
- ⏳ Tur 5 — T-Soft adaptörü, sayfa okumanın `platforms/tsoft/`'a taşınması (J), `context.cart`, aksiyonlar, build → Vitest 25/25. Sonra elle kontrol (Gizem; liste KARARLAR.md → "Adım 7 → 06").
- ⏳ Tur 6 — varyantlı renk araması (D); eval'de iki sette de YANLIŞ artmamalı. Tur 7 — "bu ürün" eşlemesi (F); ürün o mağazanın kataloğunda olmalı.
- **Ara durum:** Tur 2'den Tur 5'e kadar backend sepete ekleme isteğine "Sepete ekle'ye bastığında eklenir" diyor ama widget'ta buton yok → bu arada demo mağazada gösterim yapılmamalı.
- **Açık karar K (780/781):** kişiselleştirme/paket ürünü vitrin API'sinden ayırt edilemiyor, sadece ürün sayfasının HTML'inden (`data-toggle="personalization"`). Öneri: HTML okumadan, T-Soft'un ekleme cevabına göre "Ürün sayfasına git" (Tur 5) + elle kontrol 7; proaktif ayrım SONRA.md'de.


- **KARARLAR.md'den taşınan (Tur 5 öncesi 13 maddelik elle kontrol listesi; demo mağaza için yerine 10 maddelik liste geldi — 5 sohbetten ekleme Tur 7'ye, 11 stoksuz 772 çıkarıldı, 13 widget-dev Tur 4'te yapıldı):**

**Elle kontrol listesi — demo mağaza (Tur 5 sonrası, Gizem; önceki 13 maddelik liste bununla değişti, ayrıntı GUNLUK.md):** önce widget build, ngrok, `catalog:sync 2`. Her adımda Network'te `/api/widget/chat` gövdelerinde `csrfToken` yok.
1. 774 (tek renk, Sarı): sadece Beden butonları; M → "Sepete eklendi ✓ · Sepete git"; temanın üst sayacı yenilemeden artar; add-to-cart formunda `variantId=812`, 64 hex `csrfToken`.
2. **Stok durumları (karar 3, H, çarpı):** 783'te (çok renk + beden) hiçbir kombinasyonda stokta olmayan değer üzeri çarpılı, basılamıyor; ekran okuyucu (VoiceOver ya da tarayıcının erişilebilirlik panelinde ad) "Stokta yok" diyor. Sadece mevcut seçimle uymayan değer soluk ama çarpısız; basınca uymayan diğer seçim kalkıyor ve yeni değer seçiliyor.
3. 771 (varyantsız): doğrudan "Sepete ekle", `variantId=0`.
4. 779 (Renk + Hafıza, farklı fiyatlar): seçim yokken "…TL'den başlayan" (en düşük stoktaki varyant fiyatı, ürünün ana fiyatı değil); seçim tamamlanınca o varyantın fiyatı (ör. 24.000).
5. Sohbetten ekleme: ürün gösterilir → "bunu sepete ekle" → bot eklemez, "ekleniyor" demez; onay kartı çıkar; ancak butona basınca eklenir.
6. **Temanın mini sepeti:** sohbetten ekledikten sonra temanın mini sepetini (üstteki sepet simgesi/çekmece) aç — ürün orada görünüyor mu? (`Cart.setStorage` atlandığı için.)
7. **780 (kişiselleştirme) ve 781 (paket):** sohbetten eklenince T-Soft hata mı veriyor (statusText + "Ürün sayfasına git"), yoksa ürünü kişiselleştirmesiz mi ekliyor? Sonuç karar K'yi belirler.
8. "sepetimde ne var": eklemeden sonra doğru adet/tutar (tutar 2 haneli) + "Sepete git".
9. Sayfa geçişi/yenileme: kartlar geri gelir, "eklendi" durumu kaybolur (beklenen); konsol temiz; `sessionStorage` → `tsoftchat:session` içinde token yok.
10. Giriş yapmış müşteri: 1 ve 3 tekrar; ürün müşterinin hesabındaki sepette, sayaç artıyor; istekte MEMBER_INFO'dan sadece `logged_in`.
11. 772 (stoksuz): aramada çıkmaz; bir şekilde gösterilirse "Stokta yok", buton pasif.
12. 375px: seçenek butonları alt satıra geçer, yana taşma yok.
13. widget-dev.html (mağaza 1, json): aynı arayüz, geliştirme sepeti güncellenir, mağazaya istek gitmez.


### 06 — Tur 5 demo mağaza elle kontrolü ve Tur 5b'ye hazırlık (2026-10-19)

- **Elle kontrol (Gizem): 9 ✓ / 1 ✗.** Madde madde sonuç: KARARLAR.md → "Adım 7 → 06" → elle kontrol listesinin altı. Tek ✗ madde 5: kişiselleştirmeli 780 sohbetten formsuz eklendi, T-Soft hata vermedi → karar K güncellendi (senkron ürün sayfasının HTML'inden işareti okur, kart "Ürün sayfasında seç" der; Tur 5b). Madde 2 karar C'yi kesinleştirdi (mini sepet yenilemeden güncelleniyor).
- Ek gözlemler: telefonda chat balonu çerez onayının "Hepsini Kabul Et" butonunun üstüne biniyor (→ Tur 5b (c)); tema v4 "Tailwind Theme" (OS2 değil; belgeler düzeltildi); 15 örnek ürünün hepsi "Gömlek" kategorisinde (veri sorunu, demoda söylenecek); kesikli butonlardaki ipucu kalıyor.
- Yeni kararlar (KARARLAR.md): Tur 5b kapsamı (M: fotoğraf + bağlantı, K, balon), Tur 8 sepet listesi (N; `cart/load`, `update-item`, `delete` uçları), E güncellendi (× ile çıkarma var), 06 sırası (5b → 6 → 7 → 8 → kapanış), katalog kopyası notu ve güncellik kararı, resmi sepet API'sinin ayrı bir sepet olduğu.
- Güncellik kararının seyri (aynı gün): önce "T-Soft webhook'ları" yazıldı; hocadan düzeltme geldi (ürünler için webhook yok) → imleçli artımlı senkron. Claude'un GET denemeleri ve resmi Storefront API belgesi (developer.tsoft.com.tr, v1.9.0): `updatedAt` alanı, güncelleme filtresi ve sıralaması yok; belgede olmayan adlar 400. Hangi API ile yapılacağı hocaya soruluyor (SONRA.md → "Kalıcı sunucu adımı — katalog güncelliği").
- Belgeden öğrenilenler: fotoğraf galerisi `include=images` (`url` B, `mediumUrl` O, `smallUrl` K boyu; listede de çalışıyor), ürün adresi için `slug`, stok adedi (`stock`) sadece `storefront:read` client token'ıyla.
- Tur 5b planı ve test önerileri Gizem'e sunuldu (kod yazılmadı; öneri dosyaları `Claude outputs/tur5b-test-onerileri/`). Testler değişmedi: PHPUnit 250/250/0, Vitest 25/25.

### 06 — Tur 5b: fotoğraf + ürün sayfası bağlantısı, kişiselleştirme, baloncuk (2026-10-19)

- Kararlar (Gizem, 1-6 önerildiği gibi): senkron herkese açık ürün sayfalarını oturumsuz/çerezsiz okur (KURALLAR'a ek), `products`'a 2 kolon; sayfa okunamazsa mevcut ürün önceki değeri, yeni ürün "Ürün sayfasında seç"; her senkronda bütün sayfalar; (c) otomatik kaçınma; ürün sayfası aynı sekmede; `SyncTsoftCatalogCommandTest`'te 2 değişiklik onaylı.
- Backend: migration `2026_10_19_000001_add_product_page_fields_to_products_table` (`page_url`, `requires_product_page`); `ProductData` (+`pageUrl`, `requiresProductPage` — null = sayfa okunamadı); `TsoftCatalogSource` (`include=variants,images`; kart fotoğrafı = en küçük `sortOrder`/id'li görselin `smallUrl`'i, yoksa `image`; `/{slug}`; ürün sayfasında kendi `data-product`'ıyla `data-toggle="personalization"`); `CatalogImporter` (`firstOrNew`; null → mevcut ürün korur, yeni ürün true; özet sayısı); `SyncsCatalog` (özet + okunamayan sayfa uyarısı); `ChatTools` (mağaza kartına `image_url`, `url`, `requires_product_page`; bu ürünlerde `add_to_cart` cevabı ürün sayfasını söyler); `Product` (fillable + boolean cast).
- Widget: `cardMedia.ts` (`productLink` — sadece mağazanın kendi adresi, göreli yol döner; `productImage` — sadece https; `cardInitial` — Türkçe büyük harf), `placement.ts` (`bubbleLift` + `startPlacement`: baloncuğun normal yerindeki 3 noktada `elementsFromPoint`; saniyede bir, boyut değişimi, kaydırma, tıklamadan 400 ms sonra; sekme arka plandayken bakılmaz), `ProductCardView` (fotoğraf/gri kutu, ad ve fotoğraf bağlantısı, "Ürün sayfasında seç"), `storage.ts` (3 alan), `main.tsx`, `widget.css` (kart düzeni, `--tc-lift` ile panel yüksekliği), `types.ts`.
- Sonuç: Vitest 41/41; tip denetimi ve lint temiz. PHPUnit 259: 239 yeşil / 20 hata — hepsi `SyncTsoftCatalogCommandTest`'te: ürün sayfası bloğu `catalogResponse`'ta `return null;`'dan sonraya (ulaşılamayan yere) yapıştırılmış, sahte sunucu ürün sayfalarına cevap vermiyor. Önerilen yerleşimli kopya geçici olarak `storage/app/` altından çalıştırıldı: 25/25; kopya silindi. Gizem'in düzeltmesinden sonra beklenen 259/259/0.
- Migration + widget build (widget.js 219,50 kB, gzip 69,61 kB; `localhost` yok) + `catalog:sync 2` (~10 sn): 12 kategori, 15 ürün, 60 varyant; **2 ürün "Ürün sayfasında seç": 780, 781.**
- 781 incelemesi (temanın `personalization/get/17//781` ucu, GET): form tipi `package`, seçenekler 784 (en az 1), 785 (en az 1), 786 (en az 0) → sayfada seçim gerekiyor, ayrı işaret yok, yakalanıyor. 15 sayfanın `data-toggle` değerleri karşılaştırıldı: başka seçim formu işareti yok; 783/784'teki `product-multiple` "Çok Al Az Öde" tablosu (seçim değil).
- Yeni bulgular (SONRA.md → 06 sonrası): kart liste fiyatı gösteriyor, sitede misafire indirimli fiyat var (771 499/699, 783 90/100, 779 8.999/9.999); 777 (bayi) ve 778 (tanıtım) sayfalarında fiyat ve "Sepete Ekle" yok ama API `availableForSale: true` → kartta "Sepete ekle" var.
- Belgeler: KURALLAR eki; güncellik bölümü hocanın son cevaplarıyla (bugün tam senkron; imleçli senkron filtre gelince; rest1'e geçilmiyor; ayda bir tam karşılaştırma; stok sık/fiyat yavaş; gösterirken kontrol isteğe bağlı), mentor sorusu 13 cevaplandı; Tur 7 notu (`requires_product_page`'e uyulur); Tur 5b elle kontrol listesi (KARARLAR.md → 06).

### 06 — Tur 5b elle kontrolü ve plan değişikliği (2026-10-19, gece)

- Tur 5b demo mağaza elle kontrolü (Gizem): 12/12. 777/778'de "Sepete ekle" → T-Soft "Bu Ürün Satışa Kapalıdır", ürün sepete girmiyor; kart şimdilik böyle kalıyor (Typesense geçişinde). PHPUnit 259/259/0, Vitest 41/41, commit `96ec5c0`.
- Plan değişikliği (Gizem + hoca): prototip birkaç gün içinde; arama T-Soft'un kendi Typesense'ine taşınacak (kendi Typesense'imiz yok, erişim hocadan bekleniyor); Tur 6 iptal; yeni sıra Tur 7 + Tur 8 (birlikte) → 06 kapanışı → repo ayırma → Typesense geçişi; T-Soft vitrin API'sine güncelleme zamanı desteğini yakında ekleyecek ("var sayalım" tasarımıyla uyumlu); indirimli fiyat bulgusu Typesense geçişine kaldı.
- Tur 7 + 8 planı ve test önerileri sunuldu (kod yok): `Claude outputs/tur7-8-test-onerileri/` (AddToCartIntentTest 6, WidgetAddToCartIntentTest 14, eval testine 2 metot, mevcut 11 testte mesaj değişikliği listesi). Tur 8 Vitest testleri `cart/load` ve `delete` cevap örneği gelince.

### 06 — Tur 7 + Tur 8: sohbetten sepete ekleme, doğrudan ekleme, sepet listesi (2026-10-20)

- Önce testlerin yerleşimi kontrol edildi: 11 cümle değişikliği ve eval metotları doğru; `backend/tests/Unit/AddToCartIntentTest.php` ve `ProductNameQueryTest.php` eklenmemiş, `devCartLines.test.ts` `frontend/tests/widget/` yerine `frontend/tests/`'te (Gizem'e bildirildi; Claude `tests/`'e yazmaz). Doğrulama öneri kopyalarıyla geçici olarak yapıldı (9/9, 2/2), kopyalar silindi.
- Backend (Tur 7): `AddToCartWords`, `ChatTools::addToCartIntent/matchCartRemoveIntent/hasCatalogSignal/routesToAddToCart/productIdByExternalId/productCardsInOrder/filterCardsBySignals/cartProposal`, `preselectColor` mesaj seçimini korur; `App\Search\ProductNameQuery`, `ProductNameSearch`, `PostgresProductNameSearch`; `ChatController::addToCartFromChat` (+ plandan küçük ek `namesOneShownCard`); eval'e `add_to_cart`/`quantity`. Hata yakalandı: sayısal ad parçaları PHP dizi anahtarında tam sayıya dönüşüyordu (`strval`).
- Widget (Tur 8 + karar 6): `CartAdapter` yeni metotlar; T-Soft `cart/load`, `update-item`, `delete`, paket formu; geliştirme sepeti satır birleştirme; `CartViews.tsx`; `format.ts`; `WidgetChat` `cart_add`'i bir kez uygular, Geri al, en son sepet mesajında canlı liste; oturum `cartAdd` (pending → unknown).
- Sonuç: PHPUnit 282/282 (eksik dosyalarla 291 beklenir), Vitest 55/55 (taşınınca 57), eval geliştirme 44/50 YANLIŞ 2 (13 yeni cümle doğru), sınav 29/34 YANLIŞ 1 (değişmedi), widget 232,40 kB. Geliştirme sayfasında doğrudan ekleme, Geri al, + ve × denendi.
- Belgeler: KARARLAR'da zamanlayıcı satırı düzeltildi (kodda yok, senkron elle); MIMARI.md'den ngrok adresi çıkarıldı; Tur 7 + 8 elle kontrol listesi (KARARLAR → 06).
- (devam, 2026-10-20) Gizem test dosyalarını düzeltti: PHPUnit 291/291, Vitest 57/57. Tavsiye soruları ("bunu alayım mı", "mavera montu alsam mı", "sence bunu alayım", "bunu alsam mı acaba", "sepete ekleyeyim mi") kesin/zayıf niyet sayılıp doğrudan eklemeye gidiyordu → `AddToCartWords::ADVICE_WORDS/FIRST_PERSON_FORMS/QUESTION_PARTICLES` + `ChatTools::isAdviceQuestion`; istekler ("alabilir miyim", "koyar mısın", "… M var mı?") değişmedi. Eval değişmedi. Elle kontrol listesindeki ürün adları doğrulandı: numaralar ürün adlarıyla doğru; tarayıcı sekmesindeki SEO başlığı T774-T777'de addan farklı (ör. T774 sekmede "Örnek Ürün 3 … (Sarı)", adı "Örnek Ürün 4 … (Sarı)") — liste tam ad + kodla güncellendi.

- (akşam, 2026-10-20) Tur 7 + 8 demo elle kontrolü: 1, 2, 4-9, 12 geçti; 3, 14 geçmedi; 10'da iki sorun. Teşhis: madde 3'te "2 tane"deki "2" ad parçası kalıyordu (ad eşleşmesi 0 → kod adı yok sayıp sayfadaki Ürün 10'a / "Hangisini?"ye düşüyordu); katalogda "ürün 1" "Örnek Ürün 10 - Paket 1"e de uyuyordu; madde 14'te "sence" ad parçası sayılıp soru modele gidiyordu, model Ürün 6'yı gösterdi. Düzeltme: `ProductNameQuery` (adet ve hâl ekleri, `only`, `matchesInOrder`), `ProductNameSearch::knownTokens`, `ChatController::namedCards` (ad var ama uymuyorsa "Hangi ürünü…?", tavsiye sorusunda tek karta uyan ad → kart kodla), `ChatTools::isAdviceQuestion` public. Madde 10: tema `addToCart()` ile widget aynı alanlar; misafir oturumunda iki özdeş ekleme tek satıra birleşti; paket ekleme betikten Cloudflare 403 (silme davranışı denenemedi). `CartListView` görünürlük/odakta yeniden okuyor (geliştirme sayfasında 2 → 5 doğrulandı). SONRA'ya yazım hataları notu. PHPUnit 293/293, Vitest 57/57, eval değişmedi.

### Sohbetten sipariş akışı — demo kontrolü düzeltmeleri (2026-11-23, gece)

- Kaynak: Gizem'in demo mağaza elle kontrolü (6 düzeltme; G, I, J geçti, dokunulmadı). Kararlar: KARARLAR.md → "Sohbetten sipariş akışı" → "Demo kontrolü düzeltmeleri".
- Okunanlar (sadece GET, demo mağazanın herkese açık dosyaları): `resources/assets/js/block/_order.js` (getPayment → `OPTIONS` / `SELECT_OPTION` / `DEFAULT_VALUE`; checkout → `paymentSubId`; setFormAddress → `ADDRESS_GET`; saveAddress → `ADDRESS_SAVE/{id}`; sonda `BLOCK_JS['_ORDER'] = Vue.createApp(orderApp).mount(orderPage)`; `callbacks.order.payment` kancası), `endpoint.js` (`ADDRESS_GET: /srv/service/address/get/`), `callbacks.js`, `common.js` (`LocalApi`). Ödeme sayfasının kendisi (şablon) oturum + sepet istediği için görülmedi.
- Widget: `checkout/types.ts` (Address `name` / `line`, `ChoiceOption`, `Choice.options`, `editAddress`, `setPayment(id, option?)`, `address(id)`, `saveAddress(values, id?)`, `isOrderPage()`), `platforms/tsoft/checkout.ts` (`parseAddress` + `shortAddress`, `paymentOptions`, `parseAddressValues`), yeni `platforms/tsoft/paymentOption.ts`, `platforms/index.ts → startPlatformPage` (main.tsx'ten), `platforms/dev/checkout.ts` (form değerleriyle kayıtlı adresler, düzenleme, kapıda nakit / kart, `#siparis` = ödeme sayfası), `flows/checkoutSteps.ts → previousStep`, `flows/types.ts` (`completed`), `flows/AddressFormCard.tsx` (düzenleme kipi), `flows/CheckoutCard.tsx` (Geri, tek Vazgeç + onay, Düzenle, alt seçenek adımı, `onComplete`), `flows/useFlows.tsx` (`completeCheckout`, ödeme sayfasında açılış, `checkoutAfter`), `WidgetChat.tsx` (sipariş kartından sonra sepet listesi canlı değil), `main.tsx` (iframe içinde çizilmez), `widget.css`.
- Backend: `ProfileBuilder` (`price_products`), `ProfileHints::meaningfulRange` (en az 3 ürün, alt < üst), `ProfileContextText` ("yaklaşık X TL'lik").
- Testler (Claude yazdı — iş tanımı): PHPUnit 452 → 461 (`VisitorProfileTest` +2 ve eski bütçe testi 3 ürünle — 900-1300 → 650-1300; yeni `tests/Unit/ProfileHintsRangeTest.php` 7 veri seti). Vitest 281 → 308 (`flowCards` +10, `checkoutSteps` +2, `tsoftCheckout` +6, yeni `tsoftPaymentOption.test.ts` 7, `devCheckout` +1, `personalDataE2E` +1 düzenleme senaryosu); değişen eski beklentiler: adres butonu (ad soyad + açık adres), yetenek listesinde `editAddress`, boş sepette Vazgeç onayı, E2E'de kapıda alt seçeneği.
- Eval değişmedi (geliştirme YANLIŞ 2 · 66/72 · 4; sınav --sadece-skor YANLIŞ 1 · 29/34 · 4). Widget build 339,88 kB (gzip 103,04 kB; önce 330,93 / 100,37).
- Geliştirme sayfasında gerçek tarayıcıda (mağaza 1, gerçek backend): giriş → sepete ekle → "siparişi tamamla" → Düzenle (form dolu geldi, kaydedildi) → adres → telefon → kargo → kapıda ödeme → "Kredi kartı (kapıda)" → özet → Vazgeç / Hayır → Siparişi tamamla → yenileme: kart kapalı, "Ödeme sayfasındasın" 1 kez, depolamada kişisel veri yok, konsol temiz.
- Açık: alt seçenek ad alanı ve `BLOCK_JS._ORDER`'ın demo mağazada doğrulanması; çift mesajın kesin sebebi (iframe ve canlı sepet listesi varsayımı).

### Yazılı / sesli komutla ürün işlemleri, favoriler, sesli yanıt, yankı, olay raporu (2026-11-23 gece → 2026-11-24)

- Kaynak: Gizem'in demo konuşması (pantolon → erkek → en pahalısı → "pembe rengi yok mu" genel cevaba düşüyordu; "siyah renk small beden ekle" yeni arama yapıp Mavera Kargo'yu getiriyordu; "sepete ekle" / "medium bedenini sepete ekle" "seçimini yapıp Sepete ekle'ye bastığında" diyordu) + mentor istekleri. Kararlar: KARARLAR.md → "Yazılı / sesli komutla ürün işlemleri…".
- Teşhis: "pembe" katalogda renk değil (sinyal yok → model); "siyah renk small beden ekle"de "ekle" sepete ekleme sayılmıyordu ("sepet" gerekiyordu) → renk süzgeciyle yeni arama; "medium" bir varyant değeri değil (sadece "M"). Yan hata: "sepete at / koy" sepet sorusu sayılıyordu (matchCartIntent).
- Backend: `App\Chat\ProductOptions` (saf: seçenek adları / değerleri, söyleyişler, genel renk sözlüğü, kartta olmayan değer), `App\Chat\ProductTalk` (odak, bekleyen seçim, seçenek / stok sorusu, öneri — eski `ChatTools::cartProposal` ve controller'daki ekleme yardımcıları buraya taşındı), `ChatController` (bekleyen seçim en başta; `respondTalk` soru seçenekleriyle), `ChatTools::addToCartIntent` ("ekle" tek başına; favori / liste hedefleri değil), `matchCartIntent` (ekleme isteği değil), `TurkishText::normalize` (büyük "İ"), `WidgetChatRequest` (`context.focus`), eval `variant_question`, `widget:events-report`, migration `member_claimed`, `EventIngest` / `WidgetEventController`.
- Okunanlar (sadece GET, demo mağazanın herkese açık dosyaları): `common.js` (components.favourite: liste / ekle / çıkar uçları, localStorage anahtarları), `endpoint.js` (SET_FAVOURITE…), `PAGE_LINK.MEMBER_SHOPPING_LIST`. Araştırma: Chrome 135+ `SpeechRecognition.start(MediaStreamTrack)` (blink-dev intent to ship, caniuse).
- Widget: `commands.ts`, `localCommands.ts`, `favorites/` + `platforms/{tsoft,dev}/favorites.ts`, `FavoritesView.tsx`, `ProductCardView` (kalp, odak), `CartViews` (ürünlü "Sepete eklendi" + sepet özeti), `CheckoutCard` (komutlar, adım tarifi, ileri sarma), `useFlows` (komut yönlendirme, giriş kartı), `WidgetChat` (yerel komutlar, seçenek butonları, odak bağlamı, favoriler, bas-konuş sesli yanıtı), `voice/` (bargeIn, onSegment, onSentence, yankı engellemeli iz, hush, hoparlör, Esc, form notu), `widget.css` (başlık boşlukları, kalp, butonlar).
- Testler (Claude yazdı — iş tanımı): PHPUnit 461 → 506 (`ProductOptionsTest` 24, `WidgetProductTalkTest` 18, `WidgetEventsReportTest` 3). Vitest 308 → 371 (`commands` 29, `voiceBargeIn` 12, `chatCommands` 13, `tsoftFavorites` 4, `voiceEcho` 5); değişen eski beklentiler: söz kesme (ara sonuçla kesilmez — `voiceConversation` 2, `voiceWidget` 1), "Sepete eklendi ✓" → "Sepete eklendi: Kaban Mont ×1" (`flowCards` 1).
- Eval: geliştirme 16 yeni cümle (hepsi doğru) → YANLIŞ 2 · 82/88 · 4; sınav --sadece-skor YANLIŞ 1 · 29/34 · 4 (değişmedi). Widget build 368,14 kB (gzip 111,71 kB).
- Tarayıcı (geliştirme sayfası, mağaza 1): seçenek butonu, "pembe rengi yok mu", "siyah renk small beden ekle" (Siyah S stokta yok → M / L / XL) → M → "Sepete eklendi: … (Siyah, M) ×1 · Sepetinde 1 ürün var", "giriş yap" yazıyla, ileri sarmayla sipariş, "siparişi tamamla" → #siparis; deneme sırasında bulunup düzeltilenler: ürün sayfası ürünü katalogda yokken odak boş kalıyordu (sohbetteki odağa düşüyor), komutun eklediği kartın üstünde kalan kullanıcı balonu, başlıkta "Alışveriş Asistanı"nın kesilmesi.

### Demo mağaza kontrolünden kalanlar — maddeler 12-19 (2026-11-24, ikinci oturum)

- Kaynak: Gizem'in demo mağaza kontrolü ("hepsini yap, soru sorma; belirsiz yerde en makul seçenek + KARARLAR'a gerekçe"). Kararlar: KARARLAR.md → "Demo mağaza kontrolünden kalanlar".
- Okunanlar (sadece GET, demo mağazanın herkese açık dosyaları): `block/_order.js` (checkoutRequest / checkoutPayment / orderComplete / getApproveRequest, BANK_LIST ve SELECT_OPTION varsayılanı, sözleşme açılır pencerelerinin uçları, PERMISSIONS, `PAGE_LINK.CUSTOMER_ORDER_LIST`, `orderData.transaction`), `endpoint.js` (ORDER_NEXT_ORDER, ORDER_STEP_APPROVE, ORDER_CHECKOUT). Mağazada durum değiştiren hiçbir istek atılmadı.
- Backend: `config/services.php` → `widget.in_chat_order` (env `WIDGET_IN_CHAT_ORDER`, varsayılan false), `App\Widget\WidgetFeatures`, `ChatController` ve `WidgetRecommendationController` cevaplarında `features`.
- Widget: `checkout/types.ts` (Agreement, PlaceOrderResult, `capabilities.placeOrder`, `Choice.inChatOrder`), `platforms/tsoft/placeOrder.ts` (yeni), `platforms/tsoft/checkout.ts`, `platforms/dev/checkout.ts` (sahte sözleşmeler + sahte sipariş, `?siparis=hata`), `platforms/tsoft/paymentOption.ts` (her yüklemede, sayfadan senkron), `platforms/tsoft/cart.ts` (kilitli sepet), `CartViews.tsx` ([Sepetimi göster], salt okunur satırlar, onLoaded), `cart/summaryText.ts` (kısa özet), `flows/CheckoutCard.tsx` (telefon formu, notlar, ileri sarma kuyruğu, tek kargo, sohbet içi onay), `flows/useFlows.tsx` (selamlaşma, adreslerim, sipariş sonucu, bayrak), `flows/AddressBookCard.tsx` (yeni), `flows/texts.ts`, `flows/types.ts`, `flows/welcomeApi.ts`, `commands.ts` (greeting, addresses, goOrderPage, matchChoiceLoose, restAfter, phoneAnswer, looksLikeQuestion), `storage.ts` (inChatOrder, cartSummary, link), `types.ts`, `WidgetChat.tsx`, `widget.css`.
- Testler (Claude yazdı): PHPUnit 506 → 508 (`WidgetFeaturesTest` 2). Vitest 371 → 427: yeni `tsoftPlaceOrder` 13, `inChatOrder` 7, `phoneStep` 4, `greetingAddresses` 7, `cartListLocked` 2, `commands` +15, `tsoftCartLines` +2, `cartSummaryText` +2, `tsoftPaymentOption` +2, `chatCommands` +2. Değişen eski beklentiler: karşılama metinleri (`flowCards` 1, `personalDataE2E` 3), ileri sarma (`chatCommands` 2 — telefon / kargo artık soruluyor), ödeme alt seçeneği (`tsoftPaymentOption` 4 — bir kez değil her yüklemede, 30 dk → 2 saat), yeni alanlar (`tsoftCheckout` 2, `devCheckout` 1, `welcomeApi` 1), tek kargo (`personalDataE2E` 1).
- Eval: geliştirme YANLIŞ 2 · 82/88 · 4, sınav --sadece-skor YANLIŞ 1 · 29/34 · 4 (değişmedi). Widget build 393,50 kB (gzip 118,49 kB).
- Tarayıcı (geliştirme sayfası, mağaza 1): "iyi akşamlar" → "İyi akşamlar Deneme! Bugün ne bakıyorsun?"; "siparişi tamamla" → "birinci adres kapıda nakit" → telefon sorusu → [Hayır, başka numara] → numara → "Adresindeki telefon güncellendi." → "aras kargo" → Kapıda ödeme · Nakit (bayrak kapalı: [Siparişi tamamla]); bayrak açık (sadece o sekmede cevaplara eklenerek): "ikinci adres, evet, aras kargo, kapıda nakit" tek cümlede son adıma, sözleşmeler + işaretsiz kutu + kapalı buton → kutu + çift tıklama → tek "Siparişin alındı … DEV-…" + Siparişlerim. Deneme sırasında bulunup düzeltilen: "kredi kartı" ödeme yöntemi ile kapıda ödemenin "Kredi kartı (kapıda)" seçeneği eşitlikte hiçbirini seçmiyordu (yöntemin kendi adı belirler); doğrudan cevap önceden saklanan sözü siliyordu; sesli modda yeni adım çizilmeden eski adımın sorusu okunuyordu.

### Repo ayırma — aşama 1 (2026-11-24, üçüncü oturum)

- Kaynak: Gizem'in görevi ("repo ayrıldı, aşama 1"; soru sorma, şüpheliyse dalda kalsın). Dal `repo-ayirma` = asistan reposunun main'i; site eski repoda (origin/main) olduğu gibi. Kararlar ve sınıflandırma: KARARLAR.md → "Repo ayırma — aşama 1".
- Önce ölçüldü (değişiklikten önce): PHPUnit 508 test / 507 yeşil / 1 kırmızı (`WidgetFeaturesTest::test_in_chat_order_is_off_by_default…` — yerelde `WIDGET_IN_CHAT_ORDER` açık), 6673 assertion; Vitest 427/427; tsc temiz; lint 15 sorun (12 hata, 3 uyarı — hepsi site dosyalarında: `pages/`, `components/ChatWidget.tsx`, `context/ToastContext.tsx`); 51 rota; eval geliştirme YANLIŞ 2 · 82/88 · 4, sınav --sadece-skor YANLIŞ 1 · 29/34 · 4.
- Çıkarılanlar (`git rm`): frontend `index.html`, `public/`, `src/{App.tsx, App.css, main.tsx, index.css}`, `src/{api, assets, components, context, pages, types}/`; backend 7 controller (Address, Auth, Cart, Event, Favorite, Order, Profile), `EnsureUserIsAdmin`, 15 form isteği, 7 resource, 4 model (Address, Favorite, Order, OrderItem), 5 migration (orders, order_items, add_delivery_address_to_orders, addresses, favorites), 3 seeder (Category, Product, ResetCatalog). İzlemeden çıkan (`git rm --cached`, yerelde duruyor): `tsoftproje_guncel.zip`, `.DS_Store`.
- Değişenler: `routes/api.php` (widget grubu + "Ortak / belirsiz" bölümü: `/api/chat` üçlüsü, `GET /api/products`, `GET /api/categories`), `ProductController` / `CategoryController` (sadece `index`), `bootstrap/app.php` (`admin` takma adı çıktı; `redirectGuestsTo(null)` — girişsiz JSON olmayan `/api/chat` 500 → 401), `DatabaseSeeder` (boş kabuk), `frontend/package.json` (`build` = widget build'i, `preview` yok), `frontend/src/widget/api.ts` (eski sitenin axios'una değinen yorum), kök `.gitignore` (zip, `.DS_Store`), README.md (yeni), CLAUDE.md (ortam satırı), STATE / KARARLAR / SONRA / docs/MIMARI.
- Doğrulama: kodda çıkarılan sınıflara / dosyalara başvuru yok (git grep; kalanlar yorum: `CreatesCatalogTrees` — tests/, dokunulmadı); tsc temiz; lint temiz (0 sorun); `route:list` 16 rota; curl: `/api/products` 200, `/api/categories` 200, `/api/widget/widget.js` 200, `/api/cart` 404, girişsiz `/api/chat` 401 (JSON ve JSON olmayan), `/` 200.
- Sonra ölçüldü: PHPUnit 508 / 507 / 1, 6673 assertion (aynı kırmızı, ortam); Vitest 427/427; eval geliştirme YANLIŞ 2 · 82/88 · 4, sınav --sadece-skor YANLIŞ 1 · 29/34 · 4; widget build 393,50 kB (gzip 118,49 kB) — hepsi öncekiyle aynı. Hiçbir test silinmedi.
- Tarayıcı (geliştirme sayfası, mağaza 1, çalışan Vite + gerçek backend): karşılama + giriş kartı; "erkek mont" → mont kartları; Mavera Erkek Softshell Mont → M → Sepete ekle → "Sepete eklendi ✓", sayfadaki geliştirme sepeti 1 adet; konsolda hata yok; istekler yalnızca `/api/widget/recommendations` ve `/api/widget/chat`.
- Gizli bilgi taraması (desenle; `.env*` okunmadan — `.env.example` izin yüzünden taranamadı): izlenen dosyalarda anahtar / token / özel anahtar / APP_KEY / kimlik bilgili adres yok; test verileri sahte (4111… kart, 10000000146 T.C., 0532 123 45 67, ornek.com / example.com). Bütün commit'lerde (env adlı dosyalar ve kilit dosyaları hariç) aynı sonuç; `.env` hiç commit'lenmemiş. Bulunan gerçek değerler: ngrok alan adı (KARARLAR, GUNLUK, STATE geçmişi), demo mağaza alan adı (belgeler, 1 test). `compose.yaml`'daki `DB_PASSWORD:-secret` Sail'in varsayılanı.
- Zip (sadece `unzip -l`): 921 dosya — proje kopyası (2026-09-18) + 694 dosyalık `.git/` (`.git/config`, `FETCH_HEAD` dahil) + `backend/database/database.sqlite` + `backend/.env.example`; `.env`, `node_modules`, `vendor` yok. Commit: `b3b9c80`. "Claude outputs" hiç commit'lenmemiş. → yeni repo tek ilk commit'le açılmalı (KARARLAR).
- Kod değişmeden belgelenen: demo kontrolü 24 Kasım açık sorunları (STATE.md → "Açık sorunlar — demo kontrolü 24 Kasım", A1-A9, B1-B6, C1-C3) — mimari işinde IntentRouter / bağlam önceliğiyle.

### Mimari revizyon — 0. hazırlık ve 1. store_id (2026-11-24, dal `mimari`)

- Kaynak: Gizem'in mimari revizyon görevi (bölümler sırayla; her bölüm sonunda testler yeşil, eval düşmemiş; soru sorma). Kararlar: KARARLAR.md → "Mimari revizyon". Akış: docs/MIMARI.md → 13.1.
- 0: `sail composer install`, `npm install`, `sail artisan migrate` (`2026_11_23_000001` bekliyordu), `catalog:sync 1` (30 / 74 / 483). Başlangıç: PHPUnit 508/508 (6677 assertion), Vitest 427/427 (42 dosya), geliştirme YANLIŞ 2 · 82/88 · 4, sınav --sadece-skor YANLIŞ 1 · 29/34 · 4. `WidgetFeaturesTest`: eski "varsayılan kapalı" testi ikiye bölündü (değişken yokken config varsayılanı + bayrak kapalıyken cevaplar) → 508 → 509; `sail exec -e WIDGET_IN_CHAT_ORDER=true … --filter=WidgetFeaturesTest` 3/3.
- 1: tablo taraması (DB'deki 26 tablo); eksik `store_id`: `product_variants`, `chat_messages` → migration `2026_11_24_100001_add_store_id_to_variants_and_messages` (FK restrict, indeks, üst kayıttan backfill; yerelde 483 varyant + 32 mesaj, NULL kalan 0). Yeni: `app/Tenancy/{StoreContext, StoreScope, BelongsToStore}.php`, `app/Http/Middleware/UseSiteCatalog.php` (`site.catalog`). Değişen: 7 model (trait; Product / Category / ChatConversation'daki `store()` trait'e taşındı), `ResolveWidgetStore` (`run`), `routes/api.php` (site uçlarına `site.catalog`), `bootstrap/app.php` (takma ad), `AppServiceProvider` (`scoped`), komutlar `catalog:sync`, `tsoft:sync-catalog`, `catalog:sync-all`, `chat:catalog-eval` (`evaluate()`'e ayrıldı), `profiles:refresh`, `widget:prune`, `widget:events-report` (ziyaretçi ayrıntısı `visitor()`'a ayrıldı).
- Testler (Claude yazdı): `StoreContextIsolationTest` 13 test → PHPUnit 509 → **522/522** (6735 assertion). Eval: geliştirme YANLIŞ 2 · 82/88 · 4, sınav YANLIŞ 1 · 29/34 · 4 (değişmedi). Vitest değişmedi (427/427).

### Mimari revizyon — 2. model katmanı + chat_traces (2026-11-24)

- Yeni: `app/AI/{ChatModel, ModelRequest, ModelReply, ModelUnavailable, ModelBudgetExceeded, TokenEstimator, OllamaChatModel, ModelGateway}.php`, `app/Models/ChatTrace.php`, migration `2026_11_24_100002_create_chat_traces_table` (yerelde `migrate` çalıştırıldı). Değişen: `ChatController` (`ModelGateway`; `ModelUnavailable` → yedek cevap; araç argümanı çözümü modele taşındı), `OllamaClient::chat()` (üçüncü parametre `$options`: timeout, num_predict), `config/services.php` (`ai`), `AppServiceProvider` (`ChatModel` bağlaması), `widget:prune` (eski izler + çıktıda "silinen model izi").
- Testler (Claude yazdı): `ModelGatewayTest` 17 → PHPUnit 522 → **539/539** (6801 assertion). Mevcut testlerin hiçbiri değişmedi (zaman aşımı / 500 testleri `once()` ile geçiyor: bu hatalarda tekrar yok).
- Eval: geliştirme YANLIŞ 2 · 82/88 · 4, sınav YANLIŞ 1 · 29/34 · 4 (değişmedi; eval modeli çağırmıyor).
- Canlı (yerel yığın 8081, gerçek Ollama, tek istek): "annem için doğum günü hediyesi önerir misin" → model araç çağırmadı → genel soru; iz: 3.685 karakter, tahmin 1.229 / gerçek 1.356 token, 61 cevap token'ı, 9.720 ms, `ok`, özet maskeli.

### Mimari revizyon — 3. skill'ler (2026-11-24)

- Yeni: `backend/resources/ai/skills/{temel, urun-arama, sepet, sepet-sunucu}.md`, `app/AI/Skills/{Skill, SkillSelection, SkillRegistry}.php`, migration `2026_11_24_100003_add_skills_to_chat_traces_table` (yerelde çalıştı). Değişen: `ChatController` (`SYSTEM_PROMPT` kalktı; `SkillRegistry::select`, `widgetSystemPrompt($instructions, …)`, araç süzgeci), `ModelRequest` (`skills`), `ModelGateway` / `ChatTrace` (`skills`), `AppServiceProvider` (singleton).
- Testler (Claude yazdı): `SkillRegistryTest` 13 → PHPUnit 539 → **552/552** (6841 assertion). Eski testler değişmedi.
- Eval: geliştirme YANLIŞ 2 · 82/88 · 4, sınav YANLIŞ 1 · 29/34 · 4 (değişmedi).
- Canlı (aynı cümle, "annem için doğum günü hediyesi önerir misin"): skill'ler `temel, urun-arama`; istem 3.685 → 2.680 karakter, 1.356 → 1.105 token; cevap aynı (model araç çağırmadı → genel soru).

### Mimari revizyon — 4. pgvector + anlamsal ürün araması (2026-11-24)

- İmaj: `backend/docker/pgsql/Dockerfile` (postgres:18-alpine `sha256:d3e1620b…` + pgvector 0.8.7; derleme ~6 dk), `compose.yaml` (`pgsql.build`, `image: tsoftproje/pgsql-pgvector:18`). Worktree yığınında: `pg_dump -Fc` yedeği (scratchpad, 90 kB), `sail up -d pgsql` → yeniden oluştu, aynı volume; 74 ürün / 483 varyant yerinde, vector 0.8.7. Ana demo yığını (`backend-pgsql-1`) dokunulmadı — hâlâ postgres:18-alpine.
- Ollama: bge-m3 yoktu → `POST /api/pull` (ollama.com, ~1,2 GB). Gömme işleri parti 8.
- Yeni: migration `2026_11_24_100004_create_product_embeddings_table`, `app/AI/Embeddings/{EmbeddingModel, OllamaEmbeddingModel, EmbeddingService}.php`, `app/Models/ProductEmbedding.php`, `app/Search/{Vector, ProductEmbeddingText, ProductEmbeddingIndexer, SemanticProductSearch}.php`, `app/Chat/SemanticSearch.php`, `app/Console/Commands/EmbedCatalog.php` (`catalog:embed`), `tests/Fakes/FakeEmbeddingModel.php`. Değişen: `ChatController` (iki anlamsal dal), `ChatTools` (`filterCardsByStructuredFilters`, `search_products` vektör yedeği), `SyncAllCatalogs` (senkron sonrası gömme), `ChatCatalogEval` (`semantic` karar türü, `semantic` / `semantic_categories`), `config/services.php` (`ai.embeddings`), `AppServiceProvider`, `tests/TestCase.php` (sahte gömme modeli).
- Kalibrasyon (gerçek bge-m3): düz eşik ve z-puanı ilgisiz sorguları ayırmadı → kod kapısı. İlk kapı sınavı 29 → 28/34 (YANLIŞ 1 → 2) düşürdü → "her kelime bilinen olmalı" kuralı → sınav yine 29/34 · YANLIŞ 1. Cinsiyet + tarif dalı eklendi ("erkek için kışın sıcak tutan" cinsiyet sorusu alıyordu).
- Eval: geliştirme 88 → **101 cümle** (+8 anlamsal pozitif, +5 negatif) → **YANLIŞ 2 · 96/101 · ertelendi 3** (eski 88'in içinde "bere" ertelendi → doğru: 83/88); sınav --sadece-skor **YANLIŞ 1 · 29/34 · 4** (değişmedi).
- Testler (Claude yazdı): `SemanticSearchTest` 12 → PHPUnit 552 → **564/564** (6901 assertion).
- Canlı (8081): "yağmurda ıslanmayan bir şey" → 3 su geçirmez ürün, sohbet modeli çağrılmadı (iz sayısı değişmedi); `catalog:embed 1`: 74 gömüldü, ikinci koşu 0 gömüldü (0,8 sn).

### Mimari revizyon — 5. RAG / mağaza bilgisi (2026-11-24)

- Demo mağaza (sadece GET): ana sayfa bağlantıları → Teslimat Koşulları, Garanti ve İade Koşulları, Gizlilik ve Güvenlik, İletişim (SSS 404). Sayfalar T-Soft şablon metni (yer tutuculu). Demo mağaza bu worktree'nin veritabanına salt okuma deneme kaydı olarak eklendi (`widget:store-add`, id 2, catalog_url mağaza adresi; katalog senkronlanmadı).
- Yeni: migration `2026_11_24_100005_create_store_documents_table`, `app/Models/StoreDocument.php`, `app/Knowledge/{HtmlText, Chunker, StorePage, StorePageSource, StoreDocumentIndexer, StoreKnowledge}.php`, `app/Chat/StoreInfo.php`, `app/Console/Commands/SyncStoreDocuments.php` (`store:docs-sync`), `resources/ai/skills/magaza-bilgisi.md`, `database/catalogs/demo-giyim-sayfalar.json` (yerel test mağazasının kurmaca bilgi sayfaları). Değişen: `ChatController` (mağaza bilgisi dalı + `sources`), `ChatCatalogEval` (`store_info`, `store_info_page`), `config/services.php` (`ai.rag.min_similarity`).
- `store:docs-sync 1`: 5 sayfa, 7 parça; `store:docs-sync 2`: 4 sayfa, 13 parça (ilk denemede çerez penceresi içeriğe karışıyordu, İletişim'in başlığı boştu → diyalog atma, `<main>`, bağlantı metni başlık).
- Canlı ölçümle bulunan ve düzeltilenler: model "[1] …" etiketini cevaba taşıdı ("[iade süresi] 14 gündür.", "[iadeleri 14 gün içinde]") → etiket biçimi, köşeli cevap açma, skill'den köşeli örnekler çıktı; "yurtdışına gönderim var mı" uydurma → kapsama kontrolü; "taksit yapıyor musunuz" kapsamada fiil sayılıyordu → fiil çekimleri hariç.
- Eval: geliştirme 101 → **112 cümle** (+9 mağaza bilgisi, +2 negatif) → **YANLIŞ 2 · 107/112 · 3**; sınav **YANLIŞ 1 · 29/34 · 4** (değişmedi).
- Testler (Claude yazdı): `StoreKnowledgeTest` 13 (+ `SkillRegistryTest` 1 yeni, 1 güncellendi) → PHPUnit 564 → **578/578** (6979 assertion).

### Mimari revizyon — 6. MCP (yerel, salt okuma) (2026-11-24)

- `sail composer require laravel/mcp:^1.2` (v1.2.1; resmî paket, Laravel 13 uyumlu). Yeni: `routes/ai.php` (`Mcp::local('magaza')`), `app/Mcp/Servers/MagazaServer.php`, `app/Mcp/StoreAnalytics.php`, `app/Mcp/Tools/{StoreTool, UrunAra, UrunDetay, KategoriAgaci, MagazaBilgisiAra, AnalitikEnCokBakilan, AnalitikSepeteEklenen, AnalitikSonucsuzAramalar, AnalitikSikKonular}.php`; `config/services.php` → `mcp` (`MCP_DEFAULT_STORE`, `MCP_MIN_GROUP`).
- Uçtan uca (stdio, `docker exec -i -u sail tsoftproje-event-laravel.test-1 php artisan mcp:start magaza`): initialize → sunucu adı / sürüm; tools/list → 8 araç, hepsi readOnlyHint; tools/call → `urun_ara` "keten" 4 ürün, `magaza_bilgisi_ara` "iade süresi kaç gün" → Garanti ve İade parçası, `analitik_sik_konular` 30 gün → 32 mesaj / 20 sohbet, Kargo 6, Fiyat 4, Çanta 4…
- Testte bulunup düzeltilen: "son N gün"ün bitişi "şimdi" iken aynı saniyede yazılan kayıtlar dışarıda kalıyordu → takvim günü sınırları.
- Testler (Claude yazdı): `McpServerTest` 9 → PHPUnit 578 → **587/587** (7059 assertion). Vitest 427/427. Eval değişmedi (geliştirme YANLIŞ 2 · 107/112 · 3, sınav YANLIŞ 1 · 29/34 · 4).

### Mimari revizyon — 7. IntentRouter, backend kısmı (2026-11-24, YARIDA)

- Değişen: `app/Chat/ProductTalk.php` (odak sırası, onay, A2/A5/A6), `app/Services/CheckoutIntent.php` (yazım toleransı), `app/Services/TurkishText.php` (`osaDistance`), `app/Http/Controllers/WidgetScriptController.php` (ETag). Testler: `DemoIssuesTest` 6, `WidgetAddToCartIntentTest` +3 ve 1 değişen → PHPUnit 587 → **596/596**. Eval: geliştirme 115 cümle YANLIŞ 2 · 110/115 · 3; sınav YANLIŞ 1 · 29/34 · 4. Kalanlar: STATE.md → Şu an.

### Sipariş kartı: ödeme adımı ve Özet düzenleme (2026-12-01)

- Kök araması: kart tek başına (gerçek T-Soft adaptörü, sahte mağaza, tek kargo), tam widget simülasyonu (bayrak açık / kapalı, yazılı diziler), geliştirme sayfasında gerçek tarayıcı (iki ardışık akış) ve 693 yazılı / buton kombinasyonu — ödeme yalnızca cümlede yöntem geçince atlanıyordu; içinde iki yöntem geçen cümle (yöntem listesinin yankısı, "havale ya da kapıda ödeme") de tek yönteme bağlanıyordu → kök. Kararlar: KARARLAR.md → "Sipariş kartı: ödeme adımı ve Özet düzenleme".
- Değişen: `frontend/src/widget/flows/CheckoutCard.tsx` (`namedPayments`, saklı söz kuralları, Özet satırları), `flows/useFlows.tsx` (`cart`, `emptiedCheckout`, `EMPTIED_TEXT`), `WidgetChat.tsx` (sepet adaptörü akışlara), `CartViews.tsx` (`CartLineRow`, `NOT_CHANGED` dışa açıldı). Yeni testler: `checkoutPaymentStep.test.tsx` 12, `checkoutSummaryEdit.test.tsx` 6 → Vitest 427 → 445/445; eski testlerin beklentisi değişmedi. PHPUnit 596/596; eval değişmedi. Widget build 395,30 kB (gzip 119,06 kB).
- STATE.md'ye "Korunacak davranışlar (Gizem onaylı)" bölümü; KARARLAR.md → Çalışma kuralları'na kural.

### Gece işi (2026-12-01) — H: demo yığını pgvector + RAG maskesi

- Ön kontrol (salt okuma): 550f6c9, temiz; 5 bekleyen migration; 18.6 / Alpine 3.24.1, imaj özeti Dockerfile ile aynı; NULL mağazalı ziyaretçi sohbeti 0.
- Yedek `~/desktop/projeler/yedek/demo-20261201-0622.dump` (pg_restore -l hatasız). İmaj geçişi: satır sayıları önce / sonra aynı (products 363, product_variants 1026, chat_conversations 142, chat_messages 1024, widget_events 87…), vector 0.8.7.
- migrate (5 migration), backfill denetimi 0 / 0 / 0. catalog:sync 1-2, catalog:embed 1-2 (74 + 89), store:docs-sync 1 (5 sayfa, 7 parça), 2 (4 sayfa, 13 parça; yer tutucular sayfanın kendisinde).
- RAG maskesi: `ChatController` RAG dalında `$safeMessage`; `PersonalDataMasker::PLACEHOLDERS` + `withoutPlaceholders`; `StoreInfo` konu / bulma / kapsama / alıntı / sayfa önerisinde yer tutucuları atar. Yeni test `RagPersonalDataMaskingTest` (2).
- Geliştirme seti worktree'deki 115 cümleye çıkarıldı (88'in hepsi içinde; eski dosya `gece-yedek/gelistirme-88.json`).
- TABAN: PHPUnit 598/598, Vitest 445/445, geliştirme YANLIŞ 2 · 110/115 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 1,73 sn (5 ortancanın toplamı).

### Gece işi — T: koruma testleri (kod değişmedi)

- `frontend/tests/widget/protectedBehaviors.test.tsx` (7): T1 kart kapalıyken (Vazgeç sonrası) sepet listesinde − / + / × ve [Siparişi tamamla]; kart Özet'teyken Özet'in − / + / ×'i. T2 sesli okumada adres adımı / adres listesi yalnız başlık + ilçe / il, telefon yalnız son 2 hane. T3 ses yolundan giden mesaj yazılanla aynı gövde alanları, credentials omit, oturum kaydı maskeli. T4 "birinci adres, evet, aras kargo, kapıda nakit" yazıyla ve sesle aynı son adım; "havale ya da kapıda" ödeme seçmez.
- `backend/tests/Feature/WidgetPersonalDataBranchesTest.php` (5): ürün araması, sepet sorusu, sipariş niyeti, RAG, model yolu — kayıt, model istekleri, chat_traces ve context'te ham e-posta / telefon / T.C. / kart yok.
- `backend/tests/Feature/NoResultRepliesTest.php` (3): ürün bulunamadı, ad bulunamadı, kataloğumda yok cevapları `StoreAnalytics::NO_RESULT_REPLIES` başlangıçlarından biriyle başlar.
- Hepsi bugünkü kodda yeşil (hata bulgusu yok). PHPUnit 606/606, Vitest 452/452; eval ve hız TABAN'da.

### Gece işi — S: ödeme seçildikten sonra sepet kilidi

- Değişen: `flows/types.ts` (FlowRef.cartLocked + parseFlowRef), `flows/CheckoutCard.tsx` (kilit ref'i, `toSummary`, `CardCommands.toSummary`), `flows/useFlows.tsx` (`cartLocked`, `backToSummary`, kilidin resume'a ve yeni karta taşınması), `flows/texts.ts` (metinler), `WidgetChat.tsx` (bloklanan sepete ekleme cevabı, not + [Özet'e dön], kart / Geri al / liste bağlantıları), `CartViews.tsx` (`paymentLock`), `ProductCardView.tsx` (`onLocked`), `localCommands.ts` (`cartLocked`).
- Test: `frontend/tests/widget/cartLock.test.tsx` (7). Vitest 452 → 459/459, lint ve tsc temiz, widget build 397,6 kB.

### Gece işi — 7b ve 7d (yalnız widget)

- 7b: B1 (`addressOrdinalIn`), B2 (Özet'ten il / ilçe / başlıkla adres adımı, "Hangi adres…"), B3 (Adres / Telefon adımında widget içi eşleşme, `storeAs`), B4 (ödeme sayfasında salt okunur liste), B5 (ödeme sayfasında tek mesaj), A4 (kod değişmedi, test), A8 (karttan eklemede Geri al satırı), A9 (kart balonun altına), yazım toleransı (`parseCardCommand`). Testler: b1AddressOrdinal (7), b2AddressByPlace (5), b3StepCapture (11), b4OrderPageList (2), b5OrderPageSingleMessage (2), a4CartListLive (2), a8CardAddLine (2), a9BubbleOrder (2), cardTypoTolerance (5).
- 7d: C1 kısmi (`isListEcho`, söz kesme yankısı süzgeci; (1) ve (4) test beklentisi yüzünden yapılmadı), C2 (`shortenSpeech`), C3 elle kontrol. Testler: voiceEchoFilter (7), voiceSpeechLength (3).
- Ölçüm (S + 7b + 7d sonunda): PHPUnit 606/606, Vitest 507/507, lint / tsc temiz, geliştirme 110/115 · YANLIŞ 2 · 3, sınav 29/34 · YANLIŞ 1 · 4, hız 1,75 sn; widget build 405,5 kB.

### Gece işi — 7c-1: "deri" araması

- Kök: demo'da gömme yoktu (H ile çözüldü; H'den sonra "deri" anlamsal aramayla 4 deri ürün gösteriyor). Gömme yokken adla arama denendi, SemanticSearchTest beklentisiyle çeliştiği için geri alındı.
- Art arda "sonuç yok" cevabı tekrarlanmıyor: "Bunu da bulamadım. Şu kategorilere bakabilirsin:" + en popüler 4 yaprak kategori (`ChatTools::popularLeafCategoryLabels`, `StoreAnalytics::isNoResultReply`). Test `RepeatNoResultTest` (3). Eval: "deri", "deri çanta" (117 cümle, 112 doğru).

### Gece işi — 7c-2: bayi girişine bağlı fiyat

- İşaret: ana ürün bloğundaki bayi girişi uyarısı (temaya özgü). `products.price_requires_login` migration'ı, senkron, kart, sohbetten / modelden ekleme, modele giden liste, fiyat süzgeci ve sıralaması, widget kartı. Demo'da 777 işaretli, 771 ve 778 değil.
- Testler: `DealerPriceTest` (7), `dealerPriceCard.test.tsx` (3). PHPUnit 616/616, Vitest 510/510; eval 112/117, sınav 29/34.

### Gece işi — 7a-1: IntentRouter (saf taşıma)

- `ChatResponder` (ortak yardımcılar), `IntentRouter` (eski dal sırasıyla adım zinciri), `RouterTurn`; `CHAT_ROUTER` anahtarı; eski gövde `handleMessageLegacy`.
- Fark testi `RouterCharacterizationTest`: 117 geliştirme cümlesi + elle senaryolar (bağlam, sipariş, sepet / odak, seçenek, RAG sayfalı / sayfasız, anlamsal, site akışları, kişisel veri, yankı, model: araçsız / search / get / add / remove / bilinmeyen / metin argüman / zaman aşımı / bütçe). Fark 0. PHPUnit 618/618 iki yolla.

### Gece işi — 8b: mesaj hattı

- `InputStage`, `WidgetOutputStage`, `MessagePipeline`; widget ucu intent yolunda hattan geçer. İlk denemede tekrar koruması ayrı responder örneği yüzünden çalışmadı (RepeatNoResultTest yakaladı); koruma `route()` başına taşındı, fark testine senaryo eklendi. PHPUnit 618/618 iki yolla, fark 0.

### Gece işi — 8c: araç çağrısı şema doğrulaması

- `ToolCallValidator`, `chat_traces.guards`, tek seferlik yeniden deneme. "Açılmamış araç" kuralı WidgetChatTest beklentisiyle çeliştiği için uygulanmadı. `ToolCallValidationTest` (6). PHPUnit 624/624 iki yolla.

### Gece işi — 8a: guardrails (dar)

- `Guardrails` (tek giriş noktası), girdi sınıflandırması yalnız kayıt, RAG ve ürün listesi etiketi, RAG çıkış denetimi, maskeli gömme sorgusu, eval'de guard beklentisi, geliştirme setine 21 cümle. `GuardrailsTest` (6). PHPUnit 630/630 iki yolla; geliştirme 133/138.

### Gece işi — 7a-2: sepete ekleme isteği RAG'ı atlar

- IntentRouter'ın RAG adımında tek kural. `AddToCartSkipsRagTest` (3); fark testinde izinli iki senaryo. Fark testi, eski yolun ürün sırası kararsızlığına (ORDER BY yok) dayanıklı yapıldı. PHPUnit 633/633 iki yolla.

### Gece işi — SON

- widget build 405,86 kB (gzip 121,95 kB), widget.js 200 + yeni ETag, ngrok 200. Son ölçüm: PHPUnit 633/633 (intent ve legacy), Vitest 510/510, geliştirme 133/138 · YANLIŞ 2, sınav 29/34 · YANLIŞ 1, hız 1,29 sn.
- Demo'daki test sohbetleri: 158 (H10 "gömlek göster"), 239-241 (7c-1 "deri" yeniden üretimi), 402 (SON kontrolü).


### Gün işi — G0: hazırlık (2026-12-01)

- git temiz (HEAD 078e16b). Yedek `~/desktop/projeler/yedek/demo-20261201-1413.dump` (pg_restore -l: 29 TABLE DATA). Betikler `gun-yedek/` (gece-yedek'ten).
- TABAN: PHPUnit 633/633 (intent ve legacy), Vitest 510/510, geliştirme YANLIŞ 2 · 133/138 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 3,35 sn (HEAD'de iki kez; gecenin 1,29'undan farkı "bugün hava nasıl" model çağrısı ~2,5 sn).

### Gün işi — G1: ek atma ve kelime başı eşleşmesi

- `ProductNameQuery::tokenInWords` + `PostgresProductNameSearch::pattern` (aynı kural), `ProductNameQuery::without` / `isFillerWord`, `StoreInfo::topicWords`, `ProductTalk::namedCards` / `pick`, `ChatTools::matchColor` (+ `isCompoundHead`).
- Tarama (mağaza 1 ve 2; liste + geliştirme setinin 269 kelimesi): önce "kapıda" → Kapüşonlu Mont, "kargo" → Kargo (Cepli) Pantolon, "bere" → Bermuda Şort, "gün/günü/günde" → Günlük Spor Ayakkabı, "kışın" → Kısa…, "yaz" → Yazlık, "başka" → Baskılı / Basketbol; sonra hepsi boş (kargo konu sözü olarak atılıyor), "bere" → yalnız Bere, "bot" → yalnız adında tam "Bot" geçenler. Kategori bağlanmalarında değişiklik ve yanlış bağlanma yok.
- Test: `NameAndColorWholeWordTest` (5). PHPUnit 638/638 iki yolla; geliştirme 133/138; sınav 29/34; hız 3,66.

### Gün işi — G2: arama sırası ve fiyat sorusu

- `ChatTools::searchProducts` ORDER BY id, `SemanticProductSearch` ORDER BY benzerlik + product_id, `ShownResultsFollowUp` eşitlikte id; `ProductTalk::priceQuestion` / `priceQuestionName` / `priceReply`, IntentRouter `priceQuestion` adımı; eval `price_question`; dolgu listesine bunun / şunun / onun.
- Testler: `PriceQuestionTest` (6); `RouterCharacterizationTest` toleransı kaldırıldı + izinli fark gelistirme-139 / 140. Geliştirme setine 3 cümle (139-141). PHPUnit 644/644 iki yolla; geliştirme 136/141; sınav 29/34; hız 3,52.

### Gün işi — G3: ürün sayfasından indirimli fiyat ve satış durumu

- Migration `2026_12_01_100001_add_discount_and_sale_status_to_products_table` (demo'da çalıştı). TsoftCatalogSource: `productDiscount` (ld+json üstü çizili fiyat / seçili varyant), `variantDiscounts` + `variantDiscount` (sayfadaki varyant verisi; görünmeyen varyant ürünün indirimini yalnız aynı liste fiyatında alır), `notForSale`; ProductData / VariantData / CatalogImporter (okunamayan sayfada önceki değer); JsonCatalogSource `discount_price`; ChatTools kart alanları, `effectivePrice`, süzgeç / sıralama; ProductTalk ekleme reddi ve fiyat sorusu metinleri; ChatResponder modele geçerli fiyat; widget kartı (üstü çizili liste fiyatı, satışa kapalı notu), oturum kaydı, sesli özet.
- Demo senkronu (yalnız GET): 89 ürün; 1 bayi, 1 satışa kapalı, 8 indirimli (771, 779, 788, 794, 812, 828, 851, 855). 783'ün "Sepette 90 / Havale fiyatı 90" ödeme yöntemine bağlı → indirimsiz.
- Testler: `DiscountAndSaleStatusTest` (7), `discountCard.test.tsx` (4). PHPUnit 651/651 iki yolla; Vitest 514; geliştirme 136/141; sınav 29/34; hız 3,24.

### Gün işi — G4: boş kategoriler (geri alındı)

- İki deneme (bütün kataloglar → 58 kırmızı; mağaza kataloğu → 11; stoklu ürünü olmayan mağaza hariç → 1). Kalan kırmızı `ChatFieldsFlowTest::test_widget_question_loop_resolves_to_products` (ürünsüz Gömlek soru seçeneği bekleniyor). `restore.sh G3`: patch aynı, PHPUnit 651/651.

### Gün işi — G5: mağaza bilgisi doğruluğu

- `HtmlText` (`text()` blok arası boşluk, `sectionRoot()`), `StoreInfo` (cevap kapsaması, yazıyla sayılar, kapsamadan sayı kelimeleri çıktı), `SpokenNumbers::spokenValues`. Demo: iletişim parçası "İletişim Bilgileri E-Posta …", garanti parçası "Garanti ve İade Koşulları Cayma Hakkı …".
- Testler: `RagAnswerCheckTest` (4; guard denetimi intent yoluna sabit). StoreKnowledgeTest yeşil. PHPUnit 655/655 iki yolla; geliştirme 136/141; sınav 29/34; hız 3,80.

### Gün işi — G6: ad ve adres maskeleme

- Widget: `personalData.ts` (adres işareti, `maskAddress`, bilinenler kaydı + `maskKnownPersonalData`), `checkout/adapters.ts` (yüklenen adresler bilinenlere), T-Soft `parseAddress` (tam açık adres), `AccountAdapter.knownFullName` (T-Soft FIRST_NAME + LAST_NAME), akış `addressAsk` + `addresses.newForm`, `AddressBookCard.startNew`, `WidgetChat.handleSend`. Backend: `PersonalDataMasker` (ADDRESS / NAME yer tutucuları, `maskAddress`).
- İlk denemede ad soyadı `Session`'a eklemek `tsoftAccount.test.ts`'in iki beklentisini bozdu → adaptörde ayrı isteğe bağlı fonksiyon.
- Testler: `g6NameAddressMasking.test.tsx` (6), `AddressMaskingTest` (2). PHPUnit 657/657 iki yolla; Vitest 520; geliştirme 136/141; sınav 29/34; hız 1,32.

### Gün işi — G7: widget sepet senkronu
- `platforms/tsoft/themeCart.ts`, `cart.ts` (`syncAfterChange`). Test `tsoftThemeSync.test.ts` (5). Vitest 525, tsc / lint temiz, build 411 kB.

### Gün işi — G7b: sipariş akışı
- Backend: `CheckoutIntent` (sipariş + işlem fiili), `ChatTools::addToCartIntent` ("vermeden" vb. istek değil), eval `checkout` + 4 cümle. Widget: `placeOrder.ts` (adım kaydı, olaylar, sayaç), `events.ts` `trackChatOrder`, `events/index.ts` `flushEventsNow`, `checkout/types.ts` `OrderLine`, CheckoutCard satırları geçirir.
- Testler: `CheckoutOrderVerbTest` (2), `g7bOrderFlow.test.tsx` (5). PHPUnit 659/659 iki yolla; Vitest 530; geliştirme 140/145; sınav 29/34; hız 1,31.

### Gün işi — G8: IntentRouter ve eval
- Migration `2026_12_01_100002_add_route_to_chat_messages_table` (demo'da çalıştı), `IntentRouter::RULES` + route kaydı, `App\AI\EvalChatModel`, `ChatCatalogEval::routerDecide` / `decisionFromTurn`; eski kopya kod ve `--eski` silindi.
- Eval: eski 140/145 · 2 · 3 ve 29/34 · 1 · 4; yeni (deneme 2) aynı. Test `IntentRouterRouteTest` (4). PHPUnit 663/663 iki yolla; Vitest 530; hız 1,32.

### Gün işi — SON
- widget build 411,90 kB (gzip 123,82 kB), widget.js 200 + yeni ETag, ngrok 200. Son ölçüm (G8): PHPUnit 663/663 (intent ve legacy), Vitest 530/530, lint / tsc temiz, geliştirme 140/145 · YANLIŞ 2 · 3, sınav 29/34 · YANLIŞ 1 · 4, hız 1,32 sn.

## Repo ayırma — aşama 2 (2026-12-15)

Site asistandan tamamen ayrıldı (ayrı klasör, Docker projesi, veritabanı), asistandaki site artıkları kaldırıldı. Aşamalar A0 → A1 → DUR 1 → A2 → A3 → DUR 2 → A4 → A5 → A6 → SON; geri alınan aşama yok. Anlık görüntüler `~/desktop/projeler/ayirma-yedek/asama-<ad>/` (geri alma `restore.sh <ad>`). Kalıcı kararlar: KARARLAR.md → "Repo ayırma — aşama 2".

### A0 — hazırlık
- Git temiz (745bc74). Tam yedek `~/desktop/projeler/yedek/ayirma-oncesi-20261215-1033.dump` (pg_restore -l: 29 tablo verisi).
- Satır sayıları (önce): users 4, carts 1, cart_items 4, orders 17, order_items 33, addresses 0, favorites 4, events 323, personal_access_tokens 27, password_reset_tokens 0, sessions 1; products NULL 200 / dolu 163; categories 63 / 63; chat_conversations 59 / 532; chat_messages 446 / 1562.
- TABAN: PHPUnit 663/663 (7631 assertion) intent ve legacy, Vitest 533/533, tsc / lint temiz, geliştirme YANLIŞ 2 · 140/145 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 3,23 sn (tsoftproje-event yığını açıkken). Yığın durdurulduktan sonra hız 4,01 / 5,03 / 5,09 — makine iCloud eşitlemesiyle yüklüydü (yük 6,7); A4 / A5'te sakin makinede 3,15 / 3,12.
- `tsoftproje-event` yığını `docker compose -p tsoftproje-event stop` ile durduruldu (volume'lar duruyor).

### A1 – A3 — sitenin projesi ve verisi
- Klon `git clone … eticaret-sitesi` (fed6672); Gizem klasörü `~/Projeler/eticaret-sitesi`'ne taşıdı. Composer kurulumu sail imajıyla (`docker run … composer install`), frontend `npm install`.
- Portlar 8090 / 5434 / 6381 / 5174 (6380 event yığınında). `.env` satırlarını Gizem yazdı; `docker compose config` → proje `eticaret`.
- `sail up -d`: asistanın konteyner kimlikleri değişmedi, `/up` 200, pgvector 0.8.7. Sitenin boş veritabanında `migrate` (38 migration).
- Veri kopyası konteynerler arası `COPY` ile (`session_replication_role=replica`), yalnız ortak sütunlar; 14 tabloda sayı kaynağa eşit, sequence'ler en büyük id'ye, yetim yabancı anahtar 0; `/api/products` (200 ürün, 14 sayfa) ve `/api/categories` (5 kök / 63) içerikleri eski uçla birebir aynı. Gizem'in elle kontrolü tamam.

### A4 — asistandan sitenin kodu
- Kaldırılan: site uçları ve controller / request / resource'ları, `UseSiteCatalog`, Sanctum (paket + config), `config/auth.php`, `User` / `Cart` / `CartItem` / `Event` + `UserFactory`, ChatTools'un sunucu sepeti ve `Event::create`'leri, ChatController'ın `$widget === null` dalları, StoreContext'in site modu, kart fiyatı / sepet alanlarının site dalları. ChatTools mağazasız kataloğa bakarsa `LogicException`.
- Testler: yeni `tests/Concerns/UsesTestStore.php`; 23 test dosyası değişti (16 Feature, 7 Unit); 21 site bekçisi kaldırıldı, 5 test yeniden adlandırıldı (beklenti aynı). 663 → 642.
- Ölçüm: PHPUnit 642/642 (7552) iki yolla, Vitest 533, tsc / lint temiz, geliştirme 140/145 · YANLIŞ 2, sınav 29/34 · YANLIŞ 1, hız 3,15.

### A5 — veritabanı
- Migration `2026_12_15_000001_remove_site_tables_and_rows` + `0001_01_01_000000_create_sessions_table`; 9 site migration dosyası silindi, 2 eski migration (`chat_conversations` oluşturma, `2026_10_05_000003`) `user_id`'siz. Önce A0 yedeğinden kurulan deneme veritabanında denendi; sıfırdan kurulan şema ile yükseltilmiş şema `pg_dump -s`'te aynı; deneme veritabanı silindi. Demoda migrate öncesi ek yedek `a5-oncesi-20261215-1140.dump`.
- `McpServerTest::test_product_search_returns_only_the_given_stores_products` sitenin ürününü kuruyordu (NOT NULL'a takıldı) → ürün "C" mağazasına; beklenti aynı.
- Satır sayıları (sonra): site tabloları yok; sessions 1, products 163, categories 63, chat_conversations 633, chat_messages 1764, product_variants 1026, chat_traces 229, product_embeddings 163 (A0'dan bu yana artış hız ölçümlerinin sohbetleri). `/up` 200, widget.js 200, sohbet isteği iki mağazada 200 (4 kart); `/api/chat`, `/api/products`, `/api/categories` 404.
- Ölçüm: A4 ile aynı, hız 3,12.

### A6 — git
- fed6672 sitenin klasöründe ve GitHub'da doğrulandıktan sonra yerel `main` dalı ve `eski` remote'u kaldırıldı. `tsoftproje-event` worktree'sinde commit'lenmemiş değişiklik yok ama yok sayılan dosyaları (`.env`, `.claude/`, `storage/app/eval/`, `storage/app/widget/`) başka yerde yok → kaldırılmadı, karar Gizem'de (SONRA.md → "Sonra").

### SON
- KARARLAR ("Repo ayırma — aşama 2" + aşama 1 / mimari 13.1 notları), MIMARI (16. bölüm, yalnız ekleme; dosya önce HEAD hâline döndürüldü — VS Code biçimlendirmesi), README ("Site ile aynı anda çalıştırma"), CLAUDE.md (site cümlesi), SONRA, STATE.

## Sipariş akışı hataları — H3, H2, teşhis kaydı, H1 (2026-12-15)

Gizem'in demo mağaza kanıtlarıyla üç hata; sıra S0 → H3 → H2 (teşhis dahil) → H1 → SON, geri alınan aşama yok. Anlık görüntüler `~/desktop/projeler/siparis-yedek/asama-<ad>/` (0, H3, H2, H1), ölçüm çıktıları aynı klasörde (`taban.txt`, `olc-H3.txt`, `olc-H2.txt`, `olc-H1.txt`). Tema JS'i yalnız GET ile okundu (`block/_order.js`, `common.js`, `endpoint.js`, `block/cart.js`, sayfa HTML'leri); mağazaya POST / sepet / sipariş isteği atılmadı. Kararlar KARARLAR.md → "Sipariş akışı hataları (2026-12-15)".

### S0 / TABAN
- Git temiz (f700c8d), " 2" kopyası yok. PHPUnit 642/642 (7553) intent ve legacy, Vitest 533, tsc / lint temiz, geliştirme YANLIŞ 2 · 140/145 · 3 (28 "sen bot musun", 37 "ışıklı spor ayakkabı 29 numara erkek var mı"), sınav YANLIŞ 1 · 29/34 · 4, hız 3,25.

### H3 — başarı sayfası
- `paymentOption.ts`: `isTsoftOrderSuccessPage()` (`#currentPage=approve`, `#orderState=completed`, `PAGE_TYPE='approve'`, `#/approve`, `<sipariş yolu>/approve`); `isTsoftOrderPage` başarı sayfasında yanlış.
- Test `frontend/tests/widget/h3OrderSuccessPage.test.tsx` (5; eski kodda 4'ü kırmızı). Vitest 538, build 412,62 kB.

### H2 + teşhis kaydı
- Yeni `platforms/tsoft/orderSession.ts` (bayatlık sayacı, `asksPageRefresh`, `refreshOrderSession`: GET /order → get-summary → get-address-list), `checkout/orderDiagnostics.ts` + `platforms/tsoft/orderDiagnostics.ts` (tek satır, sayfa başına bir kez, maskeli).
- `checkout.ts` setAddress: bayatsa önce tazele; yenileme cevabında tazele + yeniden dene; olmazsa `siteOnly`. `cart.ts` başarılı değişiklikte, `placeOrder.ts` checkout başarısında, indirim kodunda bayat işareti. `CheckoutCard.tsx` adres adımında mağaza mesajı + [Ödeme sayfasında devam et]; metin `texts.ts` → `siteFallbackText` (react-refresh lint'i için). `useFlows.orderOrdinal`.
- İlk denemede `tsoftCheckout.test.ts` "adres siparişe bağlanır" kırmızı oldu (modül düzeyindeki bayrak önceki testten sızdı) → sayaç + adaptör başına görülen değer; beklenti değişmedi.
- Test `frontend/tests/widget/h2OrderSessionRefresh.test.tsx` (10). Vitest 548, build 416,22 kB.

### H1 — dolu sepette "sipariş ver"
- `CheckoutIntent::ordersFilledCart` + `ORDER_ACTION_SUFFIX`'e `y?[ae]y[iu]m`; `IntentRouter::checkoutIntent` ve legacy `ChatController` aynı koşul. `chat:catalog-eval` isteğe bağlı `context` (`{"cart":{"count":n}}`).
- Geliştirme seti 145 → 152 (4 dolu sepet → kart, 1 boş sepet → kart yok, 2 dışlama). Değişen test beklentisi yok.
- Test `backend/tests/Feature/CheckoutFilledCartTest.php` (10).

### SON
- PHPUnit 652/652 (7617) intent ve legacy, Vitest 548/548, tsc / lint temiz, geliştirme YANLIŞ 2 · 147/152 · 3 (yeni 7 cümle doğru), sınav YANLIŞ 1 · 29/34 · 4, hız 3,14.
- Widget build 416,22 kB (gzip 125,13 kB); `/api/widget/widget.js` 200 yerel ve ngrok (aynı ETag, yeni teşhis satırı içinde). Elle kontrol Gizem'de.

## Sipariş akışı — tur 2: H4, H7, H6, H5, H8 (2026-12-15)

Gizem'in elle test kanıtları (K1 havale başarısız, K2 ödeme açıklamaları, K3 teşhis satırı yok, K4 başarı sayfasında mesaj yok, K5 iyzico STATUS false, K6 "kışlık ürün öner"). Sıra S0 → H4 → H7 → H6 → H5 → H8 → SON, geri alınan aşama yok. Anlık görüntüler `~/desktop/projeler/siparis-yedek/asama-<ad>/` (0b, H4, H7, H6, H5, H8, SON), ölçümler `siparis-yedek/tur2/` (`taban.txt`, `olc-H4…H5.txt`, `son.txt`, `olc-SON-fe.txt`). Tema JS'i yalnız GET (block/_order.js ve sayfanın diğer betikleri; tema konsolu ezmiyor). Kararlar KARARLAR.md → "Sipariş akışı — tur 2". Test dosyalarını iş tanımı ("testle kilitle") gereği Claude yazdı; fikstürler uydurma.

### S0 / TABAN
- Git temiz (680de77), " 2" kopyası yok. PHPUnit 652/652 (7617) iki yolla, Vitest 548, tsc / lint temiz, geliştirme YANLIŞ 2 · 147/152 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 1,32.

### H4 — havale
- `checkout.ts`: `parsePaymentList` STATUS false türleri atlar; `bankAccounts` / `defaultBank` / `bankOptions`; havalede birden çok hesap ve seçili yoksa hesap seçenekleri. Adaptörde `placeOrder`: anahtar `pageCheckoutToken()` → `session.token()` → tazele + `reapplySelections` (get-payment-types → setPaymentTitleFromTab → get-summary; özetteki ödeme farklıysa dur). `orderSession.ts`: tazelemenin anahtarı saklanır (`checkoutTokenOf`). `placeOrder.ts`: `tsoftPlaceOrder(input, types, token)`, `paymentSubId` yalnız BANK_LIST kimliği.
- İlk denemede `tsoftPlaceOrder.test.ts` "alt seçenek / banka" kırmızı (sıkı yeniden uygulama sahtelenmemiş isteği hata sayıyordu) → temadaki gibi ara cevaplar yok sayıldı; beklenti değişmedi.
- Test `h4HavaleOrder.test.tsx` (8; eski kodda 7 kırmızı) + `support/tsoftOrderStore.tsx`. Vitest 556, build 418,67 kB.

### H7 — teşhis satırı
- `orderDiagnostics.startOrderAttempt` (kart açılınca); `CheckoutCard.cardFailure` (modül düzeyinde — bileşen içindeyken React Compiler lint'i çekiliyordu, 5 "unused eslint-disable" uyarısı); `tsoftPlaceOrder` erken çıkışları.
- Test `h7OrderDiagnostics.test.tsx` (6; H4 kodunda 5 kırmızı). Vitest 562, build 419,40 kB.

### H6 — ödeme açıklaması
- `paymentDescription` (htmlToText, 1200 karakter), `Choice.description` / `bank`; kartın son adımında `.tc-payment-description` ve `BankAccountView` (IBAN'ı kopyala). CSS `.tc-payment-description`, `.tc-bank`, `.tc-iban`.
- Test `h6PaymentDescription.test.tsx` (4). Vitest 566, build 421,09 kB.

### H5 — başarı mesajı
- Yeni `platforms/tsoft/orderSuccess.ts`: `tsoftSuccessText`, `markSuccessShown`, `watchTsoftOrderSuccess`, `approvedOrder`, `bankAccountOf`. `checkout.ts` `orderSuccessExtras` (sohbetten sipariş; son özetteki toplam) ve `watchOrderSuccess`; `types.ts` `PlaceOrderResult.message / bank`, `OrderSuccess`; `useFlows.orderSuccessText` + başarı sayfası aboneliği.
- Test `h5OrderSuccessMessage.test.tsx` (7). Vitest 573, build 424,98 kB. SON'da `PAYMENT`'ta metin yoksa ödeme listesinden aynı kimlikli kayda düşme eklendi (425,03 kB).

### H8 — "kışlık ürün öner" (teşhis)
- Mağaza 2: kapı b, eşik 0,45; Örnek Ürün 1 0,4896 · 8 0,4756 · 7 0,4713 · Polar Ceket 0,4709 (hepsi kelime puanı 0). "kışlık bir şey öner" → Polar Ceket 0,5323 ilk; "kışın sıcak tutan bir şey" → Polar Ceket, Kapüşonlu Mont. Mağaza 1 (Örnek Ürünler yok) → Polar Ceket ilk.
- Gömme metni "ad. kategori. marka." (açıklamalar boş); gömmeler 2026-12-01 03:26, indeksleyici 809662c'den beri aynı; 745bc74'teki tek arama değişikliği eşitlikte `product_id` sırası. Regresyon değil, kod değişmedi.
- Geliştirme seti 152 → 156 (yalnız sona ekleme; yedek `tur2/gelistirme-H8-oncesi.json`). Mağaza 2'de geçici dosyayla: "kışlık ürün öner", "kışlık ürünler" YANLIŞ; diğer 3 doğru (geçici dosya silindi). SONRA → Typesense notu.

### SON
- PHPUnit 652/652 (7617) intent ve legacy, Vitest 573/573, tsc / lint temiz, geliştirme YANLIŞ 2 · 151/156 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 1,30.
- Widget build 425,03 kB (gzip 127,78 kB); `/api/widget/widget.js` 200 yerel ve ngrok (aynı ETag). Elle kontrol ve panel iptalleri Gizem'de.

## Sipariş akışı — tur 3: D1, D2, onaylı davranışlar (2026-12-15)

Gizem'in elle testi: havale ile sohbetten sipariş başarılı (TS151217), hesap ve IBAN satırları doğru; iki sorun. Kararlar KARARLAR.md → "Sipariş akışı — tur 3". Test dosyalarını iş tanımı ("testle kilitle") gereği Claude yazdı; fikstürler uydurma.

### S0
- Git temiz değildi (680de77 + tur 2'nin commit'lenmemiş işi). Kod dosyaları `asama-SON` görüntüsüyle birebir aynı (cmp), fark yalnız görüntüden sonra yazılan STATE / GUNLUK → yabancı değişiklik yok, devam edildi. " 2" kopyası yok. TABAN = tur 2 SON (o ölçümden beri kod değişmedi).

### D1 — iyzico
- `checkout.ts`: `paymentDisabled` ve STATUS süzgeci kaldırıldı (tema da süzmüyor; block/_order.js 1042: iyzico REF.CODE 5 + STATUS false ise seçilince hata metni).
- `h4HavaleOrder.test.tsx`: tur 2'nin "STATUS false listelenmez" testi D1 talimatıyla tersine çevrildi ("… de listelenir"). Yeni `korunanDavranislar.test.tsx` (4): iyzico → ödeme sayfası, kapıda, havale, sepet kilidi yok.

### D2 — kaçışlı mağaza metni
- Sohbette görünen "<2;p>2;Sayın <2;strong>2;…" → ham metinde "&lt2;" (noktalı virgülü bozuk varlık; HTML "&lt"yi noktalı virgülsüz de çözüyor). Tema SUCCESSDECLERATION'ı kullanmıyor (başarı sayfası step/approve → statusText). Ham metin canlıda okunamadı (giriş gerekiyor; misafir GET 302).
- `placeOrder.ts` `decodeStoreHtml`; `orderSuccess.ts` önce çözme, hitap kuralı tırnaklı biçim, "tıkla…" bağlantıları atılır, boş tırnak, ilk harf büyük; `checkout.ts` `paymentDescription` aynı çözüm.
- `h5OrderSuccessMessage.test.tsx`: tur 2'de yazılan bir beklenti küçük harften büyük harfe ("Siparişiniz (TS900002) …") — D2'nin istediği sonuç.
- Yeni `d2StoreHtmlText.test.tsx` (9); tur 2 kodunda 8'i kırmızı. Vitest 586, build 425,62 kB.

### Onaylı davranışlar
- STATE → "Korunacak davranışlar": kural satırı + 6 madde (D1, kapıda, havale, set-address öncesi tazeleme, başarı sayfasında yeni kart Özet'ten, sepet kilidi yok). Hafızaya da kural yazıldı.

### SON
- PHPUnit 652/652 (7617) intent ve legacy, Vitest 586/586, tsc / lint temiz, geliştirme YANLIŞ 2 · 151/156 · 3, sınav YANLIŞ 1 · 29/34 · 4, hız 3,15 (tekrar 3,18; ortam — backend değişmedi).
- Widget build 425,62 kB (gzip 128,14 kB); widget.js 200 yerel ve ngrok (aynı ETag).
