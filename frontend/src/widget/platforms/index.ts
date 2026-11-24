import { tsoftConsent, tsoftPageEvent, watchTsoftCart } from './tsoft/events';
import { readTsoftMemberId } from './tsoft/member';
import { isTsoftPage, readTsoftPageContext } from './tsoft/pageContext';
import { startPaymentOptionCarryOver } from './tsoft/paymentOption';
import type { PageContext, PlatformEventSource } from './types';

export type { PageContext, PlatformEventSource } from './types';

// Bağlam okuyucusu sayfaya bakarak seçilir (06 karar J); sepet adaptörü ise backend'in gönderdiği platformla
// (cart/adapters.ts). Böylece ilk mesaj, platform henüz bilinmeden de sayfa bağlamıyla gider. Tanınan sayfa
// yoksa bağlam boş.
export function readPageContext(): PageContext {
  return isTsoftPage() ? readTsoftPageContext() : {};
}

// Sprint Bölüm 2: giriş yapmış üyenin mağazadaki kimliği (yoksa undefined). Her istekte taze okunur: müşteri
// sayfada giriş/çıkış yapabilir.
export function readMemberId(): string | undefined {
  return isTsoftPage() ? readTsoftMemberId() : undefined;
}

// Sipariş akışı (2026-11-23): widget yüklenince sayfaya özgü hazırlık — T-Soft'ta ödeme sayfasındaysa widget'ta seçilen
// ödeme alt seçeneğini (kapıda nakit / kart) temanın ödeme listesinde işaretler. İstek atmaz.
export function startPlatformPage(): void {
  if (isTsoftPage()) startPaymentOptionCarryOver();
}

// Sprint Bölüm 3: sayfanın olay kaynağı; platform tanınmıyorsa ya da platformun izin bilgisi yoksa null (toplanmaz).
export function eventSource(): PlatformEventSource | null {
  if (!isTsoftPage()) return null;

  const consent = tsoftConsent();
  return consent === null ? null : { consent, pageEvent: tsoftPageEvent, watchCart: watchTsoftCart };
}
