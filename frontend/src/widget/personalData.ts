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
} as const;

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
