// Sesli okunacak metnin hazırlığı (uygulamadan bağımsız): fiyatlar Türkçe okunur biçimde ("899 lira 90 kuruş"),
// bağlantı / işaret / emoji atılır, cümlelere bölünür. Bir de "duyulan, botun kendi sesi mi" (yankı) denetimi.
//
// Düzenli ifadelerde "lookbehind" yok (personalData.ts'teki gerekçe: eski Safari'de sözdizimi hatası widget'ı durdurur).

// 899.9 → "899 lira 90 kuruş"; 900 → "900 lira"; 0.5 → "50 kuruş". Binlik ayracı yok ("1250 lira"): ses motoru
// "1.250"yi "bir nokta iki yüz elli" diye okuyabiliyor.
export function speakPrice(price: number | string): string {
  const value = Number(price);
  if (!Number.isFinite(value) || value < 0) return '';

  const cents = Math.round(value * 100);
  const lira = Math.floor(cents / 100);
  const kurus = cents % 100;
  if (lira === 0 && kurus > 0) return `${kurus} kuruş`;

  return kurus > 0 ? `${lira} lira ${kurus} kuruş` : `${lira} lira`;
}

// Metindeki fiyatlar: "1.234,50 TL", "899,90 TL", "899.90 TL", "1000 tl", "₺899,90".
const PRICE_AFTER = /(\d{1,3}(?:\.\d{3})+|\d+)(?:[.,](\d{1,2}))?\s?(?:TL|Tl|tl|₺)(?![\p{L}\p{N}])/gu;
const PRICE_BEFORE = /₺\s?(\d{1,3}(?:\.\d{3})+|\d+)(?:[.,](\d{1,2}))?(?![\d])/gu;

export function speakPrices(text: string): string {
  const spell = (_: string, whole: string, fraction: string | undefined) => {
    const lira = whole.replace(/\./g, '');
    const kurus = fraction ? fraction.padEnd(2, '0') : '00';
    return speakPrice(`${lira}.${kurus}`);
  };

  return text.replace(PRICE_AFTER, spell).replace(PRICE_BEFORE, spell);
}

// Ekranda anlamlı, seste gürültü: bağlantılar, markdown işaretleri, madde imleri, emoji ve ✓ / × gibi simgeler.
export function cleanForSpeech(text: string): string {
  return speakPrices(text)
    .replace(/https?:\/\/\S+/g, '')
    .replace(/[*_#`]+/g, '')
    .replace(/^\s*[-•]\s+/gm, '')
    .replace(/[\p{Extended_Pictographic}✓✔×✕]/gu, '')
    // Satır sonu cümle sonu sayılır (liste satırları ayrı okunsun).
    .replace(/([^.!?…:\s])[ \t]*\n+/g, '$1. ')
    .replace(/\s+/g, ' ')
    .trim();
}

export function splitSentences(text: string): string[] {
  return (text.match(/[^.!?…]+(?:[.!?…]+|$)/g) ?? []).map((part) => part.trim()).filter((part) => part !== '');
}

// Uzun cevapta ilk birkaç cümle; kesildiyse "Devamı ekranda."
export function firstSentences(text: string, count = 3, maxChars = 320): string {
  const sentences = splitSentences(text);
  const kept: string[] = [];
  let length = 0;

  for (const sentence of sentences) {
    if (kept.length >= count || (kept.length > 0 && length + sentence.length > maxChars)) break;
    kept.push(sentence);
    length += sentence.length + 1;
  }

  const spoken = kept.join(' ');
  return kept.length < sentences.length ? `${spoken} Devamı ekranda.` : spoken;
}

// Karşılaştırma için kelimeler: küçük harf (Türkçe), harf / rakam dışı ayraç.
export function words(text: string): string[] {
  return text
    .toLocaleLowerCase('tr-TR')
    .split(/[^\p{L}\p{N}]+/u)
    .filter((word) => word !== '');
}

// Bot okurken mikrofon hoparlörden kendi sesini duyabilir. Duyulanın kelimelerinin çoğu (en az %75) okunan metinde
// geçiyorsa (ses tanıma ekleri kırpabildiği için 3 harfli ön ek yeter) bu bir yankıdır: söz kesme sayılmaz.
export function isEcho(heard: string, spoken: string): boolean {
  const heardWords = words(heard);
  if (heardWords.length === 0) return true;

  const spokenWords = words(spoken);
  const matches = (word: string) =>
    spokenWords.some(
      (s) => s === word || (word.length >= 3 && s.length >= 3 && (s.startsWith(word) || word.startsWith(s))),
    );
  const found = heardWords.filter(matches).length;

  return found / heardWords.length >= 0.75;
}

// --- Söz kesme / yankı (2026-11-23 gece, yankı hatası) ---
//
// Bot okurken mikrofon hoparlörden kendi sesini duyar. Tanınan metin, o an okunan cümleye (ve yanındakilere — ses
// tanıma gecikmeli gelir) karşılaştırılır:
//   - okunan cümlelerde olmayan en az 2 yeni kelime → gerçek söz kesme (söyleneni mesaj olarak al);
//   - durdurma kelimesi (dur, yeter, sus, bekle, tamam) okunan metinde yoksa → sadece dur ve dinle;
//   - yoksa yankı (ya da tek kelimelik gürültü) → okuma sürer.
// start: duyulan kelimelerden ilk yeni kelimenin sırası (öncesi yankı; gönderilecek metin oradan başlar).

export const STOP_WORDS = ['dur', 'durdur', 'yeter', 'sus', 'bekle', 'tamam', 'kes'];
// Durdurma kelimesinin yanında anlam taşımayan sözler ("bir saniye dur", "tamam yeter artık").
const STOP_FILLER = ['bir', 'saniye', 'dakika', 'lutfen', 'lütfen', 'artik', 'artık', 'ya', 'hadi', 'ama', 'şimdi', 'simdi'];

export type BargeIn = { kind: 'echo' | 'stop' | 'interrupt'; start: number };

export function bargeIn(heard: string, reference: string): BargeIn {
  const heardWords = words(heard);
  const referenceWords = words(reference);
  const inReference = (word: string) =>
    referenceWords.some((r) => r === word || (word.length >= 3 && r.length >= 3 && (r.startsWith(word) || word.startsWith(r))));

  const fresh = heardWords.map((word, index) => ({ word, index })).filter(({ word }) => !inReference(word));
  const freshStops = fresh.filter(({ word }) => STOP_WORDS.includes(word));
  const content = fresh.filter(({ word }) => !STOP_WORDS.includes(word) && !STOP_FILLER.includes(word));

  if (content.length >= 2) return { kind: 'interrupt', start: fresh[0].index };
  if (freshStops.length > 0) return { kind: 'stop', start: freshStops[0].index };
  return { kind: 'echo', start: heardWords.length };
}

// Metnin ilk n kelimesini atar (yazılışı korunur).
export function dropWords(text: string, count: number): string {
  if (count <= 0) return text.trim();
  const tokens = text.trim().split(/\s+/);
  let seen = 0;
  let index = 0;
  while (index < tokens.length && seen < count) {
    if (words(tokens[index]).length > 0) seen += words(tokens[index]).length;
    index += 1;
  }
  return tokens.slice(index).join(' ').trim();
}

// Söz kesme denetiminin karşılaştırma metni: okunan cümle ve iki yanındaki (bilinmiyorsa bütün metin).
export function referenceAround(sentences: string[], current: number): string {
  if (current < 0 || current >= sentences.length) return sentences.join(' ');
  return sentences.slice(Math.max(0, current - 1), current + 2).join(' ');
}

// --- Gece işi C1 (2026-12-01): botun kendi sözü mesaja karışmasın ---
//
// Botun okuduğu cevaptaki numaralı seçenekler ("Ödeme yöntemleri: 1) Havale / EFT, … 2) Kapıda ödeme, …").
export function enumeratedItems(spoken: string): string[] {
  const items: string[] = [];
  // Seçenek bir sonraki "N)"e, cümle sonuna ya da metnin sonuna kadar ("1.099" gibi sayılardaki nokta bölmez).
  const pattern = /(?:^|\s)\d{1,2}\)\s*(.+?)(?=\s\d{1,2}\)|[.](?:\s|$)|$)/gu;
  for (const match of spoken.matchAll(pattern)) items.push(match[1].trim());
  return items;
}

// Seçenek sıralayan cümlenin yankısı: duyulanın çoğu (%75) okunan metinde VE en az iki farklı seçeneğin adı geçiyor.
// Müşterinin tek seçeneği söylemesi ("kapıda ödeme nakit", "aras") yankı değildir.
export function isListEcho(heard: string, spoken: string): boolean {
  const items = enumeratedItems(spoken);
  if (items.length < 2 || !isEcho(heard, spoken)) return false;
  const heardWords = words(heard);
  const named = items.filter((item) => {
    const own = words(item.split(',')[0]).filter((word) => word.length >= 3 && !items.some((other) => other !== item && words(other.split(',')[0]).includes(word)));
    return own.some((word) => heardWords.some((h) => h === word || (h.length >= 3 && (h.startsWith(word) || word.startsWith(h)))));
  });
  return named.length >= 2;
}

