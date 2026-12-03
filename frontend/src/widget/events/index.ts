import type { WidgetConfig } from '../config';
import { eventSource, readMemberId } from '../platforms';
import { getVisitorId } from '../storage';
import { EventCollector, type EventInput } from './collector';

// Sprint Bölüm 3: olay toplayıcıyı başlatır (main.tsx, widget yüklenince bir kez). Platform sayfaya bakarak seçilir
// (platforms/index.ts → eventSource; bugün sadece T-Soft). Platformun izin bilgisi yoksa toplanmaz.

let collector: EventCollector | null = null;

export function startEvents(config: WidgetConfig): void {
  if (collector !== null) return;

  const source = eventSource();
  if (source === null) return;
  const { consent } = source;

  const active = new EventCollector({
    endpoint: `${config.apiBase}/api/widget/events`,
    storeKey: config.storeKey,
    visitorId: getVisitorId,
    memberId: readMemberId,
    consent,
  });
  collector = active;

  const pageEvent = () => {
    const event = source.pageEvent();
    if (event) active.track(event);
  };
  if (consent.granted()) {
    pageEvent();
  } else {
    // Çerez bandında izin sonradan verilirse bu sayfanın olayı o anda sayılır.
    consent.onGrant(pageEvent);
  }

  source.watchCart((event) => active.track(event));

  // Sayfa kapanırken / sekme arka plana geçerken kuyruk boşaltılır.
  window.addEventListener('pagehide', () => active.flushOnExit());
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') active.flushOnExit();
  });
}

// Widget'ın kendi sepet işlemleri (sohbetten ekleme, kart butonu, sepet listesi): mağazanın ucuna doğrudan gittiği
// için temanın kancalarından geçmez; adaptör sarmalayıcısı buradan bildirir (cart/adapters.ts).
export function trackWidgetEvent(event: EventInput): void {
  collector?.track(event);
}

// Gün işi G7b: kuyruktaki olaylar hemen (keepalive fetch / beacon) — sayfa yenilense de kaybolmasın.
export function flushEventsNow(): void {
  collector?.flushOnExit();
}

// Testler için.
export function resetEventsForTest(): void {
  collector = null;
}
