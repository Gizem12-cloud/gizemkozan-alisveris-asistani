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

// Gece işi S (Gizem, 2026-12-01): ödeme yöntemi seçildikten sonra akış açıkken sepet widget'tan değiştirilemez.
export const CART_LOCKED_TEXT = "Ödeme yöntemini seçtin; sepeti değiştirmek için Özet'e dön.";
export const BACK_TO_SUMMARY = "Özet'e dön";

// H2 (2026-12-15): adres mağazanın siparişine tazelemeye rağmen bağlanamadı — mağazanın kendi mesajı ve ödeme sayfası.
export function siteFallbackText(storeMessage: string, hasOrderPage: boolean): string {
  const quoted = storeMessage.trim() === '' ? '' : ` Mağazanın cevabı: „${storeMessage.trim()}”`;
  const next = hasOrderPage
    ? 'Adresini, kargonu ve ödemeni ödeme sayfasında seçerek devam edebilirsin.'
    : 'Siparişe sepet sayfasından devam edebilirsin.';
  return `Adresin siparişe buradan bağlanamadı.${quoted} ${next}`;
}
