import type { Session } from '../account/types';

// Açılış ve selamlaşma metinleri (2026-11-24: kısa ve sıcak, "sen" diliyle). {Ad} sadece ekranda, sayfadaki üye
// bilgisinden doldurulur (mesaj kaydında ad yok).
export const OPENING_QUESTION = 'Bugün ne bakıyorsun?';

export function welcomeText(session: Session, hasProducts = false): string {
  const hello = session.firstName ? `Merhaba ${session.firstName}!` : 'Merhaba!';
  return `${hello} ${OPENING_QUESTION}${hasProducts ? ' İlgini çekebilecek birkaç ürün:' : ''}`;
}

// "merhaba", "selam", "iyi akşamlar", "günaydın" → aynı selamla karşılık; üyeyse adıyla.
export function greetingText(salute: string, firstName: string | null): string {
  return `${salute}${firstName ? ` ${firstName}` : ''}! ${OPENING_QUESTION}`;
}
