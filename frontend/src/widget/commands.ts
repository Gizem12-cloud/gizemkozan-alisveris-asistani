// Widget butonlarının yazılı / sesli karşılıkları (2026-11-23 gece). Saf: React'e ve platforma bağlı değil. Metin önce
// burada yorumlanır; widget'ın kendi işi olan komutlar (sipariş kartının adımları, Geri, Vazgeç, adres / kargo / ödeme
// seçimi, favoriler, geçmiş, sepet satırı) backend'e ve modele gitmez. Ürün arama, sepete ekleme, sepeti gösterme ve
// "siparişi tamamla" (kart yokken) backend'in işi olarak kalır.

export type Command =
  | { type: 'back' }
  | { type: 'cancel' }
  | { type: 'yes' }
  | { type: 'no' }
  | { type: 'continue' }
  | { type: 'complete' }
  | { type: 'history' }
  | { type: 'favorites' }
  | { type: 'favoriteAdd' }
  | { type: 'favoriteRemove' }
  | { type: 'cartRemove' }
  | { type: 'cartQuantity'; quantity: number | 'up' | 'down' }
  | { type: 'undoAdd' }
  | { type: 'goCart' }
  | { type: 'login' }
  | { type: 'register' }
  | { type: 'guest' }
  | { type: 'newAddress' }
  // 2026-11-24: "adreslerim" (kayıtlı adresler, Düzenle ile), selamlaşma ("merhaba", "iyi akşamlar"), ödeme sayfasına
  // geçme (widget içinde onay açıkken "siparişi tamamla"dan ayrı).
  | { type: 'addresses' }
  | { type: 'greeting'; salute: string }
  | { type: 'goOrderPage' };

const NUMBER_WORDS: Record<string, number> = {
  bir: 1, iki: 2, uc: 3, dort: 4, bes: 5, alti: 6, yedi: 7, sekiz: 8, dokuz: 9, on: 10,
};

// Sıra sözleri → 0'dan başlayan sıra (-1 = sonuncu).
const ORDINALS: [string, number][] = [
  ['birinci', 0], ['ilk', 0], ['ikinci', 1], ['ucuncu', 2], ['dorduncu', 3], ['besinci', 4], ['sonuncu', -1],
];

// Seçenek eşleştirmede anlamsız sözler.
const FILLER = new Set([
  'adres', 'adresi', 'adresim', 'adresime', 'adresine', 'adresini', 'sec', 'sectim', 'secelim', 'secer', 'secermisin', 'olsun',
  'istiyorum', 'isterim', 'lutfen', 'ile', 've', 'bu', 'su', 'o', 'olan', 'yap', 'gonder', 'gelsin', 'kullan', 'tercih',
  'ediyorum', 'odeyecegim', 'odeyelim', 'odemek', 'ile', 'mi', 'mu', 'evet', 'tamam',
]);

// Türkçe küçük harf + harf sadeleştirme (ı→i, ş→s…); karşılaştırma için.
export function fold(text: string): string {
  return text
    .toLocaleLowerCase('tr-TR')
    .replace(/ı/g, 'i')
    .replace(/ğ/g, 'g')
    .replace(/ü/g, 'u')
    .replace(/ş/g, 's')
    .replace(/ö/g, 'o')
    .replace(/ç/g, 'c')
    .replace(/\u0307/g, '');
}

export function wordsOf(text: string): string[] {
  return fold(text)
    .split(/[^\p{L}\p{N}]+/u)
    .filter((word) => word !== '');
}

function has(words: string[], ...prefixes: string[]): boolean {
  return words.some((word) => prefixes.some((prefix) => word.startsWith(prefix)));
}

function only(words: string[], allowed: string[]): boolean {
  return words.length > 0 && words.every((word) => allowed.includes(word));
}

export function parseCommand(text: string): Command | null {
  const words = wordsOf(text);
  const joined = words.join(' ');
  if (words.length === 0 || words.length > 8) return null;

  if (/^(geri al|geri alin|eklemeyi geri al|son eklemeyi geri al)$/.test(joined)) return { type: 'undoAdd' };
  if (/^(geri|geri don|geri gel|geriye don|onceki adim|onceki adima don|bir onceki adim)$/.test(joined)) return { type: 'back' };
  if (/^(vazgec|vazgectim|iptal|iptal et|siparisten vazgec|siparisi iptal et|vazgecmek istiyorum)$/.test(joined)) return { type: 'cancel' };
  if (only(words, ['evet', 'tamam', 'olur', 'aynen', 'dogru', 'kullan', 'kullanilsin', 'bırak', 'birak', 'evet birak'])) return { type: 'yes' };
  if (/^(hayir|hayir devam|hayir devam et|baska numara|hayir baska numara|vazgecme)$/.test(joined)) return { type: 'no' };
  if (/^(devam|devam et|devam edelim|ilerle|ileri|sonraki|sonraki adim|devam et lutfen)$/.test(joined)) return { type: 'continue' };
  if (/^(odeme sayfasina gec|odeme sayfasina git|odeme sayfasinda tamamla|sitede tamamla)$/.test(joined)) return { type: 'goOrderPage' };
  if (/^(siparisi tamamla|siparisimi tamamla|tamamla|siparisi onayla|odemeye gec)$/.test(joined)) {
    return { type: 'complete' };
  }
  if (/^(adreslerim|adreslerimi goster|adreslerimi ac|adreslerimi getir|kayitli adreslerim|adres defterim|adreslerime bak)$/.test(joined)) {
    return { type: 'addresses' };
  }
  const salute = greeting(words);
  if (salute !== null) return { type: 'greeting', salute };
  if (/^(gecmis|gecmisi goster|gecmisi ac|onceki sohbetler|onceki sohbetlerim|sohbet gecmisi|eski sohbetler)$/.test(joined)) return { type: 'history' };

  if (has(words, 'favori', 'begendik')) {
    if (has(words, 'cikar', 'sil', 'kaldir')) return { type: 'favoriteRemove' };
    if (has(words, 'ekle', 'at', 'koy', 'kaydet')) return { type: 'favoriteAdd' };
    if (words.length <= 4) return { type: 'favorites' };
  }

  if (/^(giris yap|giris yapmak istiyorum|oturum ac|uye girisi)$/.test(joined)) return { type: 'login' };
  if (/^(uye ol|uye olmak istiyorum|kayit ol|hesap olustur)$/.test(joined)) return { type: 'register' };
  if (/^(uye olmadan devam|uye olmadan devam et|misafir olarak devam|misafir|uyeliksiz devam)$/.test(joined)) return { type: 'guest' };
  if (/^(yeni adres|yeni adres ekle|adres ekle|baska adres ekle)$/.test(joined)) return { type: 'newAddress' };
  if (/^(sepete git|sepet sayfasina git|sepet sayfasini ac)$/.test(joined)) return { type: 'goCart' };

  // Sepet satırı: "pantolonu sepetten çıkar", "adedini 2 yap", "bir tane daha", "adedini azalt".
  if (has(words, 'sepet') && has(words, 'cikar', 'sil', 'kaldir')) return { type: 'cartRemove' };
  if (has(words, 'adet', 'aded', 'tane')) {
    if (has(words, 'artir', 'arttir', 'daha', 'fazla')) return { type: 'cartQuantity', quantity: 'up' };
    if (has(words, 'azalt', 'eksilt', 'dusur')) return { type: 'cartQuantity', quantity: 'down' };
    if (has(words, 'yap', 'olsun', 'ayarla')) {
      const amount = numberIn(words);
      if (amount !== null) return { type: 'cartQuantity', quantity: amount };
    }
  }

  return null;
}

const GREETING_WORDS = new Set([
  'merhaba', 'merhabalar', 'mrb', 'mrhb', 'selam', 'selamlar', 'slm', 'sa', 'selamun', 'selamunaleykum', 'aleykum',
  'gunaydin', 'iyi', 'gunler', 'aksamlar', 'sabahlar', 'hey', 'hello', 'hi', 'nasilsin', 'nasilsiniz', 'naber', 'efendim',
]);

// Sadece selamlaşmadan oluşan mesaj (en çok 5 kelime): karşılığı aynı selam.
function greeting(words: string[]): string | null {
  if (words.length > 5 || !words.every((word) => GREETING_WORDS.has(word))) return null;
  const joined = words.join(' ');
  if (joined.includes('gunaydin')) return 'Günaydın';
  if (joined.includes('iyi aksamlar')) return 'İyi akşamlar';
  if (joined.includes('iyi gunler')) return 'İyi günler';
  if (joined.includes('iyi sabahlar')) return 'Günaydın';
  if (words.some((word) => word.startsWith('sel') || word === 'slm' || word === 'sa')) return 'Selam';
  if (words.some((word) => word.startsWith('merh') || word === 'mrb' || word === 'mrhb' || word === 'hey' || word === 'hello' || word === 'hi')) return 'Merhaba';
  return null;
}

function numberIn(words: string[]): number | null {
  for (const word of words) {
    if (/^\d{1,2}$/.test(word)) return Number(word);
    if (NUMBER_WORDS[word] !== undefined) return NUMBER_WORDS[word];
  }
  return null;
}

// "birinci", "ikincisini", "2.", "sonuncusu" → sıra (0'dan); yoksa null.
export function ordinalIn(text: string): number | null {
  const words = wordsOf(text);
  if (words.length === 1 && /^\d{1,2}$/.test(words[0])) return Number(words[0]) - 1;
  if (/^\s*\d{1,2}\s*[.)]/.test(text)) return Number(text.trim().match(/^\d{1,2}/)![0]) - 1;

  for (const word of words) {
    for (const [ordinal, index] of ORDINALS) {
      if (word.startsWith(ordinal) && (ordinal !== 'ilk' || /^ilk(i|in|ini|inin|ine)?$/.test(word))) return index;
    }
  }
  return null;
}

// Sözün seçeneklerden hangisine uyduğu: sıra sözü ya da kelimeler (etiket, açıklama, alt seçenekler). Kelime eşleşmesi:
// aynı kelime ya da en az 3 harfli ortak baş ("kapıda" ↔ "kapıda", "havale" ↔ "havaleyle"). Uyan kelimeler sözün
// anlamlı kelimelerinin yarısından fazlası olmalı ("aras kargo ne zaman gelir" bir seçim değil, soru); tek bir seçenek
// en yüksek puanı almalı. Uymuyorsa null.
export function matchChoice(text: string, choices: string[][]): number | null {
  if (choices.length === 0) return null;
  const ordinal = ordinalIn(text);
  if (ordinal !== null) {
    const index = ordinal === -1 ? choices.length - 1 : ordinal;
    return index >= 0 && index < choices.length ? index : null;
  }

  const spoken = wordsOf(text).filter((word) => !FILLER.has(word));
  if (spoken.length === 0) return null;

  let best = -1;
  let bestScore = 0;
  let tie = false;
  let bestMatched = 0;

  choices.forEach((labels, index) => {
    const choiceWords = labels.flatMap(wordsOf);
    const matched = spoken.filter((word) => choiceWords.some((choiceWord) => sameWord(word, choiceWord))).length;
    if (matched > bestScore) {
      best = index;
      bestScore = matched;
      bestMatched = matched;
      tie = false;
    } else if (matched === bestScore && matched > 0) {
      tie = true;
    }
  });

  if (best < 0 || tie || bestMatched * 2 <= spoken.length) return null;
  return best;
}

export function sameWord(spoken: string, label: string): boolean {
  if (spoken === label) return true;
  const n = Math.min(spoken.length, label.length);
  if (n < 3) return false;
  const prefix = Math.min(n, 5);
  return spoken.slice(0, prefix) === label.slice(0, prefix) && (spoken.startsWith(label) || label.startsWith(spoken) || prefix >= 4);
}

// İleri sarma (2026-11-24): tek cümlede birkaç adımın cevabı ("siparişi tamamla, birinci adres, evet, aras kargo, kapıda
// nakit"). Her adım cümlenin kendisine ait kısmını alır, kalanı sonraki adımlara geçer. Sonraki adımlarda sıra sözü
// kullanılmaz ("birinci" adrese aitti) ve çoğunluk şartı aranmaz (cümlede başka adımların sözleri de var): en çok sözü
// eşleşen TEK seçenek; eşitlikte (ör. sadece "kargo") null.
export function matchChoiceLoose(text: string, choices: string[][]): number | null {
  const spoken = wordsOf(text).filter((word) => !FILLER.has(word) && !isOrdinalWord(word));
  if (spoken.length === 0 || choices.length === 0) return null;

  let best = -1;
  let bestScore = 0;
  let tie = false;
  choices.forEach((labels, index) => {
    const choiceWords = labels.flatMap(wordsOf);
    const matched = spoken.filter((word) => choiceWords.some((choiceWord) => sameWord(word, choiceWord))).length;
    if (matched > bestScore) {
      best = index;
      bestScore = matched;
      tie = false;
    } else if (matched === bestScore && matched > 0) {
      tie = true;
    }
  });
  return best < 0 || tie ? null : best;
}

// Bir adımın cevabı alındıktan sonra cümleden kalan: o adımın sözleri (etiket kelimeleri), sıra sözleri ve dolgu sözleri
// çıkar. Anlamlı söz kalmadıysa null (ileri sarma biter).
export function restAfter(text: string, labels: string[]): string | null {
  const used = labels.flatMap(wordsOf);
  const rest = wordsOf(text).filter(
    (word) =>
      (!FILLER.has(word) || ANSWER_WORDS.has(word)) && !isOrdinalWord(word) && !used.some((label) => sameWord(word, label)) && !REST_NOISE.has(word),
  );
  return rest.length > 0 ? rest.join(' ') : null;
}

// Telefon adımının cümledeki cevabı: "evet", "aynı numara", "bu numara olsun" → evet; "başka numara" → hayır; yoksa null.
export function phoneAnswer(text: string): boolean | null {
  const joined = ` ${wordsOf(text).join(' ')} `;
  if (/ (baska|farkli|yeni|diger) (numara|telefon)| numarayi degistir| telefonu degistir/.test(joined)) return false;
  if (/ evet | (ayni|bu|kayitli|o) (numara|telefon)| numara(m)? dogru| numaram(i)? kullan/.test(joined)) return true;
  return null;
}

export const PHONE_WORDS = ['evet', 'ayni', 'bu', 'kayitli', 'numara', 'numaram', 'numarami', 'telefon', 'dogru', 'kullan', 'o'];

// Dolgu sayılan ama sonraki adımın (telefon) cevabı olan sözler: cümleden düşmez.
const ANSWER_WORDS = new Set(['evet', 'tamam', 'kullan']);

// İleri sarmada adımlara ait olmayan, cümleyi başlatan sözler ("siparişi tamamla …").
const REST_NOISE = new Set(['siparisi', 'siparisimi', 'siparis', 'tamamla', 'tamamlayalim', 'onayla', 'odemeye', 'gec', 'sonra', 'once', 'da', 'de', 'ki']);

function isOrdinalWord(word: string): boolean {
  if (/^\d{1,2}$/.test(word)) return true;
  return ORDINALS.some(([ordinal]) => word.startsWith(ordinal) && (ordinal !== 'ilk' || /^ilk(i|in|ini|inin|ine)?$/.test(word)));
}

// Soru cümlesi mi ("aras kargo ne zaman gelir", "kapıda ödeme var mı"): soru seçim sayılmaz.
const QUESTION_WORDS = new Set(['ne', 'neden', 'nasil', 'kac', 'zaman', 'nerede', 'nereye', 'mi', 'mu', 'misin', 'musun', 'midir', 'mudur', 'hangisi', 'niye']);
export function looksLikeQuestion(text: string): boolean {
  return text.includes('?') || wordsOf(text).some((word) => QUESTION_WORDS.has(word));
}
