// T-Soft üye kimliği (sprint Bölüm 2-4): MEMBER_INFO.ID — sohbet geçmişi üyeyle eşleşsin, profil cihazlar arası
// birleşsin. Sadece ID okunur; MEMBER_INFO'nun diğer alanları (ad, e-posta, telefon, hash'ler — KVKK) okunmaz,
// kopyalanmaz, gönderilmez. Kimlik DOĞRULANMAMIŞTIR (tarayıcıdan gelir; backend: WidgetIdentity, KARARLAR.md).

declare const MEMBER_INFO: unknown;

// Backend kuralıyla aynı (WidgetIdentity::MEMBER_ID_RULE): uymayan değer hiç gönderilmez (422 almasın).
const MEMBER_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

// Giriş yapmışsa kimlik (metin), değilse ya da MEMBER_INFO yoksa undefined. Gözlenen: çıkışta ID 0 (number),
// girişte dolu string (pageContext.ts → readLoggedIn ile aynı kural).
export function readTsoftMemberId(): string | undefined {
  let member: unknown;
  try {
    member = typeof MEMBER_INFO === 'undefined' ? undefined : MEMBER_INFO;
  } catch {
    return undefined;
  }
  if (typeof member !== 'object' || member === null || Array.isArray(member)) return undefined;

  const raw = (member as Record<string, unknown>).ID;
  const id = typeof raw === 'number' && Number.isInteger(raw) ? String(raw) : typeof raw === 'string' ? raw.trim() : '';

  return id !== '' && id !== '0' && MEMBER_ID_PATTERN.test(id) ? id : undefined;
}
