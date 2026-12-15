import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// Kartın beklenmeyen hatasını üretmek için: tsoftPlaceOrder istenirse fırlatır (yoksa gerçeği çalışır).
const fail = vi.hoisted(() => ({ throwOnPlace: false }));
vi.mock('../../src/widget/platforms/tsoft/placeOrder', async (importOriginal) => {
  const mod = await importOriginal<typeof import('../../src/widget/platforms/tsoft/placeOrder')>();
  return {
    ...mod,
    tsoftPlaceOrder: (...args: Parameters<typeof mod.tsoftPlaceOrder>) => {
      if (fail.throwOnPlace) throw new TypeError('Ayşe Deneme için beklenmeyen durum');
      return mod.tsoftPlaceOrder(...args);
    },
  };
});

import { reportOrderFailure, resetOrderDiagnosticsForTest, startOrderAttempt } from '../../src/widget/checkout/orderDiagnostics';
import { resetOrderFailureLogForTest, tsoftPlaceOrder } from '../../src/widget/platforms/tsoft/placeOrder';
import { click, flush, type Rendered } from './support/dom';
import { choiceButton, confirmOrder, openCardToPayment, paymentTypes, storeJson, stubStore } from './support/tsoftOrderStore';

// H7 (2026-12-15, Gizem): havale başarısızlığında ("Sipariş burada tamamlanamadı") konsolda teşhis satırı hiç çıkmadı.
// Kartın "tamamlanamadı" dediği yollardan bazıları teşhis kaydına bağlı değildi (kartın beklenmeyen hatası; sohbette
// onaylanamayan yöntem; havalede hesap bulunamaması; sözleşmeler / listeler / özet okunamadı) ve satır "sayfa başına bir
// kez" yazıldığı için aynı sayfadaki önceki bir hata sonrakini susturuyordu. Artık: her sipariş kartı yeni bir deneme;
// denemenin ilk başarısızlığı tek satır; kartın her başarısız sonu (adaptör yazmadıysa) "kart: …" adımıyla yazar.

const g = globalThis as unknown as Record<string, unknown>;
let rendered: Rendered | null = null;
let error: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
  fail.throwOnPlace = false;
  window.sessionStorage.clear();
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  resetOrderFailureLogForTest();
  resetOrderDiagnosticsForTest();
  g.LANGUAGE = 'tr';
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet', CUSTOMER_ORDER_LIST: 'uye-siparisleri' };
  error = vi.spyOn(console, 'error').mockImplementation(() => {});
  vi.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO', 'CART_COUNT', 'CART_TOTAL']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const lines = () => error.mock.calls.map((call: unknown[]) => String(call[0])).filter((line: string) => line.startsWith('[tsoftchat] sipariş hatası'));

describe('H7 — teşhis satırı her başarısızlıkta', () => {
  it('mağaza siparişi reddederse (havale, status 0, mesajsız): kart "tamamlanamadı" der ve tek satır yazar', async () => {
    stubStore({ answers: { '/srv/service/order-v5/checkout': () => storeJson({ status: 0 }) } });
    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Havale / EFT')!);
    await flush(10);
    await confirmOrder(rendered.container);

    expect(rendered.container.textContent).toContain('Sipariş burada tamamlanamadı; ödeme sayfasında devam edebilirsin.');
    expect(lines()).toEqual(['[tsoftchat] sipariş hatası | adım: checkout | HTTP 200 | status 0 | mesaj: yok | önceki adım: next-order/approve | bu sohbette kaçıncı sipariş: 1']);
  });

  it('kartın beklenmeyen hatası: "kart: sipariş onayı", yalnız hatanın türü (içeriği yazılmaz)', async () => {
    stubStore();
    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Havale / EFT')!);
    await flush(10);
    fail.throwOnPlace = true;
    await confirmOrder(rendered.container);

    expect(rendered.container.textContent).toContain('Sipariş burada tamamlanamadı');
    expect(lines()).toHaveLength(1);
    expect(lines()[0]).toMatch(/^\[tsoftchat\] sipariş hatası \| adım: kart: sipariş onayı \| HTTP yok \| status yok \| mesaj: istisna: TypeError \| önceki adım: .+ \| bu sohbette kaçıncı sipariş: 1$/);
    expect(lines()[0]).not.toContain('Ayşe');
  });

  it('sözleşmeler okunamazsa: "kart: sözleşmeler"', async () => {
    stubStore({ answers: { '/srv/service/order-v5/get-distance-agreement': () => new Response('', { status: 200 }) } });
    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Kapıda Ödeme')!);
    await flush(10);
    await click(choiceButton(rendered.container, 'Nakit')!);
    await flush(10);
    await confirmOrderSafe(rendered.container);

    expect(rendered.container.textContent).toContain('Sözleşmeler şu an okunamadı');
    expect(lines()).toHaveLength(1);
    expect(lines()[0]).toContain('| adım: kart: sözleşmeler | HTTP yok | status yok | mesaj: yok |');
  });

  it('önceden sessiz çıkışlar: havalede hesap yok ("havale hesabı"), sohbette onaylanamayan yöntem ("ödeme yöntemi")', async () => {
    stubStore();
    const noBank = paymentTypes([{ ID: '1' }, { ID: '2' }]);
    expect((await tsoftPlaceOrder({ paymentId: '-1', optionId: null }, noBank)).status).toBe('site');
    expect(lines()[0]).toContain('| adım: havale hesabı | HTTP yok |');

    startOrderAttempt();
    expect((await tsoftPlaceOrder({ paymentId: '-2', optionId: null }, noBank)).status).toBe('site');
    expect(lines()[1]).toContain('| adım: ödeme yöntemi | HTTP yok |');
  });

  it('bir kez = sipariş denemesi başına: aynı denemede ilk hata; yeni kartta yeniden yazılır', () => {
    reportOrderFailure('get-summary', { httpStatus: 500, status: null, message: null });
    reportOrderFailure('kart: sipariş özeti', { httpStatus: null, status: null, message: null });
    expect(lines()).toHaveLength(1);

    startOrderAttempt();
    reportOrderFailure('checkout', { httpStatus: 200, status: '0', message: 'Stok yetersiz.' });
    expect(lines()).toHaveLength(2);
    expect(lines()[1]).toContain('| adım: checkout | HTTP 200 | status 0 | mesaj: Stok yetersiz. | önceki adım: kart: sipariş özeti |');
  });

  it('iki sipariş kartı aynı sayfada: ikinci kartın hatası da yazılır', async () => {
    stubStore({ answers: { '/srv/service/order-v5/checkout': () => storeJson({ status: 0, statusText: 'Ödeme alınamadı.' }) } });
    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Havale / EFT')!);
    await flush(10);
    await confirmOrder(rendered.container);
    expect(lines()).toHaveLength(1);
    rendered.unmount();

    rendered = await openCardToPayment();
    await click(choiceButton(rendered.container, 'Havale / EFT')!);
    await flush(10);
    await confirmOrder(rendered.container);
    expect(lines()).toHaveLength(2);
    expect(lines()[1]).toContain('| adım: checkout | HTTP 200 | status 0 | mesaj: Ödeme alınamadı. |');
  });
});

// Sözleşmeler okunamayınca onay kutusu yok: yalnız beklenir.
async function confirmOrderSafe(container: HTMLElement) {
  await flush(12);
  if (container.querySelector('.tc-agreement-check input')) await confirmOrder(container);
}
