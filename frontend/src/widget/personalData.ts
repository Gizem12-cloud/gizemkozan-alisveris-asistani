// Widget'ın kendi sohbet kaydı (sessionStorage) için kişisel veri maskeleme (birleştirme, 2026-11-22). Kurallar
// backend'deki App\Guardrails\PersonalDataMasker ile AYNI (değişirse ikisi birlikte değişir; testlerde aynı örnekler):
// e-posta; Türkiye telefonu (cep 5XX ve 0'lı sabit hat, ayraçlar serbest); algoritması tutan 11 haneli T.C. kimlik no;
// Luhn'u tutan kart numarası; tek başına yazılmış ya da "kod / şifre" sözünden sonra gelen 4-8 haneli kod. Fiyatlar
// ("1000 tl altı") gizlenmez.
//
// Düzenli ifadelerde "lookbehind" yok: eski Safari'lerde sözdizimi hatası widget'ı tamamen durdururdu; sayı sınırı
// önceki karakteri yakalayıp geri yazarak sağlanır.

export const MASK = {
  email: '[e-posta gizlendi]',
  phone: '[telefon gizlendi]',
  nationalId: '[kimlik no gizlendi]',
  card: '[kart no gizlendi]',
  code: '[kod gizlendi]',
  // Gün işi G6: işaretli adres (backend'le aynı kural) ve bilinen ad soyad / kayıtlı adres parçası.
  address: '[adres bilgisi]',
  name: '[ad]',
} as const;

// G6 — adres işareti (backend App\Guardrails\PersonalDataMasker::ADDRESS_MARKER ile AYNI): mahalle / mah., sokak / sok. /
// sk., cadde / cad. / cd., bulvar / blv., apartman / apt (kelime olarak). "no:", "kat", "daire" ve 5 haneli posta kodu
// adresin parçasıdır ama tek başına işaret sayılmaz ("sipariş no: 123", "daire etek", "3 kat").
const ADDRESS_MARKER =
  /(^|[^\p{L}\p{N}])(mahalle\p{L}*|mah\.|sokak\p{L}*|soka[gğ]\p{L}*|sok\.|sk\.|cadde\p{L}*|cad\.|cd\.|bulvar\p{L}*|blv\.|apartman\p{L}*|apt\b\.?)/iu;

export function hasAddressMarker(text: string): boolean {
  return ADDRESS_MARKER.test(text);
}

// İşaretli adres: işaretin geçtiği cümle parçası (! ? ; ve satır sonuyla ayrılan) bütünüyle "[adres bilgisi]" olur. Nokta
// ayraç değil ("Lale Sok. No: 5" kısaltmaları bölmesin).
export function maskAddress(text: string): string {
  if (!hasAddressMarker(text)) return text;
  return text
    .split(/([!?;\n]+)/u)
    .map((part) => (hasAddressMarker(part) ? part.replace(/^(\s*)[\s\S]*?(\s*)$/u, `$1${MASK.address}$2`) : part))
    .join('');
}

const EMAIL = /[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/gu;
const ELEVEN_DIGITS = /(^|\D)(\d{11})(?!\d)/g;
const CARD = /(^|\D)((?:\d[\s-]?){12,18}\d)(?!\d)/g;
const MOBILE = /(^|[^\d+])((?:\+?90[\s.-]?|0[\s.-]?)?\(?5\d{2}\)?[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2})(?!\d)/g;
const LANDLINE = /(^|[^\d+])((?:\+?90[\s.-]?|0[\s.-]?)\(?[2-4]\d{2}\)?[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2})(?!\d)/g;
const KEYWORD_CODE = /((?:kod|şifre|sifre|parola|otp|pin)\p{L}*\s*[:=]?\s*)\d{4,8}(?!\d)/giu;

export function maskPersonalData(text: string): string {
  let masked = text.replace(EMAIL, MASK.email);
  masked = masked.replace(ELEVEN_DIGITS, (_, before: string, digits: string) => before + (isNationalId(digits) ? MASK.nationalId : digits));
  masked = masked.replace(CARD, (whole: string, before: string, number: string) => {
    const digits = number.replace(/\D/g, '');
    return digits.length >= 13 && digits.length <= 19 && passesLuhn(digits) ? before + MASK.card : whole;
  });
  masked = masked.replace(MOBILE, (_, before: string) => before + MASK.phone);
  masked = masked.replace(LANDLINE, (_, before: string) => before + MASK.phone);
  masked = masked.replace(KEYWORD_CODE, (_, keyword: string) => keyword + MASK.code);
  masked = maskAddress(masked);

  // Mesajın tamamı 4-8 haneli bir sayıysa (aralarında boşluk olabilir): doğrulama kodu sayılır.
  if (/^\s*[\d\s-]+\s*$/.test(masked)) {
    const digits = masked.replace(/\D/g, '');
    if (digits.length >= 4 && digits.length <= 8) return MASK.code;
  }

  return masked;
}

// T.C. kimlik no: ilki 0 değil; 10. hane = ((1+3+5+7+9)*7 − (2+4+6+8)) mod 10; 11. hane = ilk 10 hanenin toplamı mod 10.
export function isNationalId(value: string): boolean {
  if (!/^[1-9]\d{10}$/.test(value)) return false;

  const d = [...value].map(Number);
  const odd = d[0] + d[2] + d[4] + d[6] + d[8];
  const even = d[1] + d[3] + d[5] + d[7];
  const tenth = (((odd * 7 - even) % 10) + 10) % 10;
  const eleventh = d.slice(0, 10).reduce((sum, n) => sum + n, 0) % 10;

  return d[9] === tenth && d[10] === eleventh;
}

function passesLuhn(digits: string): boolean {
  let sum = 0;
  let double = false;

  for (let i = digits.length - 1; i >= 0; i--) {
    let n = Number(digits[i]);
    if (double) {
      n *= 2;
      if (n > 9) n -= 9;
    }
    sum += n;
    double = !double;
  }

  return sum % 10 === 0;
}

// --- G6: widget'ın bildiği kişisel ifadeler (yalnız bu sayfanın belleğinde; depolamaya, backend'e, olaylara gitmez) ---
// Üyenin adı soyadı (sayfadaki üye bilgisi) ve bu sayfada yüklenmiş kayıtlı adreslerin en az 2 kelimelik parçaları (virgül /
// eğik çizgiyle ayrılan bölümler ve "… Sokak", "… Mahallesi" gibi sokak / mahalle adları). Tek kelime maskelenmez (il, ilçe
// ya da tek başına ad gibi sözler ürün aramasını bozmasın).

const knownNames = new Set<string>();
const knownAddressParts = new Set<string>();

const STREET_WORD = /^(mahalle\p{L}*|mah\.?|sokak\p{L}*|soka[gğ]\p{L}*|sok\.?|sk\.?|cadde\p{L}*|cad\.?|cd\.?|bulvar\p{L}*|blv\.?)$/iu;

export function rememberKnownName(value: string | null | undefined): void {
  const name = (value ?? '').replace(/\s+/g, ' ').trim();
  if (name.split(' ').length >= 2) knownNames.add(name);
}

export function rememberKnownAddress(value: string | null | undefined): void {
  const clean = (value ?? '').replace(/…$/u, '').replace(/\s+/g, ' ').trim();
  for (const segment of clean.split(/[,;/\n]+/u).map((part) => part.trim().replace(/[.,:;-]+$/u, ''))) {
    const words = segment.split(' ').filter(Boolean);
    if (words.length >= 2) knownAddressParts.add(words.join(' '));
    let start = 0;
    words.forEach((word, index) => {
      if (STREET_WORD.test(word)) {
        if (index - start >= 1) knownAddressParts.add(words.slice(start, index + 1).join(' '));
        start = index + 1;
      }
    });
  }
}

export function forgetKnownPersonalData(): void {
  knownNames.clear();
  knownAddressParts.clear();
}

// Türkçe büyük / küçük harf ve şapka farkı gözetmeden, kelime sınırında; uzun ifade önce.
export function maskKnownPersonalData(text: string): string {
  const phrases = [
    ...[...knownAddressParts].map((phrase) => ({ phrase, mask: MASK.address })),
    ...[...knownNames].map((phrase) => ({ phrase, mask: MASK.name })),
  ].sort((a, b) => b.phrase.length - a.phrase.length);
  let result = text;
  for (const { phrase, mask } of phrases) {
    let folded = fold(result);
    const target = fold(phrase);
    let index = folded.indexOf(target);
    while (index >= 0) {
      const before = index === 0 ? '' : folded[index - 1];
      const after = folded[index + target.length] ?? '';
      if (!/[\p{L}\p{N}]/u.test(before) && !/[\p{L}\p{N}]/u.test(after)) {
        result = result.slice(0, index) + mask + result.slice(index + target.length);
        folded = fold(result);
        index = folded.indexOf(target, index + mask.length);
      } else {
        index = folded.indexOf(target, index + 1);
      }
    }
  }
  return result;
}

// Harf sayısını korur (her harf tek harfe): indeksler özgün metinde de geçerli.
function fold(text: string): string {
  const map: Record<string, string> = { ı: 'i', ğ: 'g', ü: 'u', ş: 's', ö: 'o', ç: 'c', â: 'a', î: 'i', û: 'u' };
  return [...text].map((char) => {
    const lower = char === 'I' ? 'ı' : char === 'İ' ? 'i' : char.toLowerCase();
    const single = lower.length === 1 ? lower : char;
    return map[single] ?? single;
  }).join('');
}
