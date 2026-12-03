import { act } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// Olay modülü sahte: sipariş olaylarının gönderilme sırası (temanın sayacından önce) ölçülür.
const order = vi.hoisted(() => [] as string[]);
const tracked = vi.hoisted(() => [] as unknown[]);
vi.mock('../../src/widget/events', async (importOriginal) => {
  const mod = await importOriginal<typeof import('../../src/widget/events')>();
  return {
    ...mod,
    trackWidgetEvent: (event: unknown) => {
      tracked.push(event);
      order.push('olay');
    },
    flushEventsNow: () => order.push('gönder'),
  };
});

import { navigation } from '../../src/widget/flows/navigation';
import { ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import { trackChatOrder } from '../../src/widget/platforms/tsoft/events';
import { resetOrderFailureLogForTest, tsoftPlaceOrder } from '../../src/widget/platforms/tsoft/placeOrder';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type } from './support/dom';

// Gün işi G7b (2026-12-01): sohbetten sipariş. (2) başarısız adım konsola sayfa başına bir kez (adım + durum; kişisel veri,
// CSRF, sipariş numarası yok). (3) başarılı siparişte sipariş öncesi sepetin her satırı için order_complete (aynı numara iki
// kez sayılmaz), olaylar gönderildikten sonra temanın sayacı sıfırlanır. (4) başarılı siparişten sonra aynı sohbette yeni
// "siparişi tamamla": kart Özet'ten başlar, "Ödeme sayfasındasın" mesajı çıkmaz.

const g = globalThis as unknown as Record<string, unknown>;
const PAYMENT_TYPES = { PAYMENT_LIST: [{ ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [{ ID: 1, NAME: 'Nakit', DEFAULT_VALUE: '1' }] }], BANK_LIST: [] };
const LINES = [{ productId: '776', variantId: '796', quantity: 2 }, { productId: '779', variantId: null, quantity: 1 }];

function storeJson(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

function stubStore(answers: Record<string, () => Response>) {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const key = Object.keys(answers).find((prefix) => String(url).startsWith(prefix));
    if (!key) throw new Error(`Beklenmeyen istek: ${url}`);
    return answers[key]();
  }));
}

const HAPPY = {
  '/order': () => new Response('<input type="hidden" id="checkoutCSRFToken" value="tok-123">', { status: 200 }),
  '/srv/service/order-v5/next-order/payment': () => storeJson({ status: 1 }),
  '/srv/service/order-v5/next-order/approve': () => storeJson({ status: 1 }),
  '/srv/service/order-v5/checkout': () => storeJson({ status: 1 }),
  '/srv/service/order-v5/step/approve': () => storeJson({ status: 1, orderData: JSON.stringify({ transaction: '100046' }) }),
};

beforeEach(() => {
  order.length = 0;
  tracked.length = 0;
  window.sessionStorage.clear();
  window.localStorage.clear();
  resetOrderFailureLogForTest();
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet', CUSTOMER_ORDER_LIST: 'uye-siparisleri' };
});

afterEach(() => {
  for (const name of ['PAGE_LINK', 'components', 'CART_COUNT', 'CART_TOTAL']) delete g[name];
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('G7b — T-Soft sipariş', () => {
  it('başarılı sipariş: her satır için order_complete, olaylar gönderilir, sonra sayaç "0" / "0,00"', async () => {
    g.components = { cartCountPrice: () => order.push('sayaç') };
    stubStore(HAPPY);

    const result = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1', lines: LINES }, PAYMENT_TYPES);

    expect(result.status).toBe('ok');
    expect(tracked).toEqual([
      { type: 'order_complete', product_id: '776', variant_id: '796', quantity: 2 },
      { type: 'order_complete', product_id: '779', quantity: 1 },
    ]);
    expect(order).toEqual(['olay', 'olay', 'gönder', 'sayaç']);
    expect(g.CART_COUNT).toBe('0');
    expect(g.CART_TOTAL).toBe('0,00');
  });

  it('aynı sipariş numarası iki kez sayılmaz; sipariş numarası depoya düz yazılmaz', () => {
    const track = vi.fn();
    trackChatOrder('100047', LINES, track);
    trackChatOrder('100047', LINES, track);
    expect(track).toHaveBeenCalledTimes(2);
    expect(JSON.stringify({ ...window.sessionStorage })).not.toContain('100047');
  });

  it('başarısız adım konsola sayfa başına bir kez: adım ve durum; CSRF ve sipariş numarası yok', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    stubStore({ ...HAPPY, '/srv/service/order-v5/next-order/approve': () => storeJson({ status: 0, statusText: 'Stok yetersiz.' }) });

    const first = await tsoftPlaceOrder({ paymentId: '-3', optionId: '1', lines: LINES }, PAYMENT_TYPES);
    await tsoftPlaceOrder({ paymentId: '-3', optionId: '1', lines: LINES }, PAYMENT_TYPES);

    expect(first.status).toBe('site');
    expect(warn).toHaveBeenCalledTimes(1);
    expect(warn).toHaveBeenCalledWith('[tsoftchat] sipariş adımı başarısız: next-order/approve, status 0');
    expect(String(warn.mock.calls[0][0])).not.toContain('tok-123');
    expect(tracked).toEqual([]);
  });

  it('checkout CSRF okunamazsa adım adı "checkout CSRF"', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    stubStore({ ...HAPPY, '/order': () => new Response('<html></html>', { status: 200 }) });
    await tsoftPlaceOrder({ paymentId: '-3', optionId: '1' }, PAYMENT_TYPES);
    expect(warn).toHaveBeenCalledWith('[tsoftchat] sipariş adımı başarısız: checkout CSRF, status yok');
  });
});

describe('G7b — başarılı siparişten sonra yeni sipariş kartı', () => {
  it('kart Özet\'ten başlar, "Ödeme sayfasındasın" çıkmaz', async () => {
    vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    vi.spyOn(navigation, 'go').mockImplementation(() => {});
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      if (String(url).endsWith('/api/widget/recommendations')) return json({ platform: 'json', products: [], features: { in_chat_order: true } });
      const body = JSON.parse(String(init?.body)) as { message: string };
      const start = body.message === 'siparişi tamamla';
      return json({ conversation_id: 1, products: [], platform: 'json', reply: start ? 'Siparişini birlikte hazırlayalım.' : 'Tamam.', actions: start ? [{ type: 'start_checkout' }] : [], features: { in_chat_order: true } });
    }));
    window.sessionStorage.setItem('tsoftchat:devaccount', JSON.stringify({ loggedIn: true }));
    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: 'RT-0011', variantId: 'Siyah M', quantity: 2 }]));
    const send = async (container: HTMLElement, message: string) => {
      await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
      await click(button(container, 'Gönder'));
      await flush();
    };

    const { container, unmount } = await render(<WidgetChat config={{ apiBase: 'https://bot.test', storeKey: 'st_test' }} initialSession={{ conversationId: null, messages: [], open: true, platform: null }} />);
    for (const message of ['siparişi tamamla', 'devam et', 'birinci adres', 'evet', 'aras kargo', 'kapıda nakit']) await send(container, message);
    await flush();
    await click(container.querySelector<HTMLInputElement>('.tc-agreement-check input')!);
    const confirm = button(container, 'Siparişi onayla (ödeme yükümlülüğü doğar)');
    await act(async () => confirm.click());
    await flush();
    expect(container.textContent).toContain('Siparişin alındı');

    window.sessionStorage.setItem('tsoftchat:devcart', JSON.stringify([{ productId: 'RT-0011', variantId: 'Siyah M', quantity: 1 }]));
    await send(container, 'siparişi tamamla');
    await flush(10);

    const texts = [...container.querySelectorAll('.tc-message-assistant')].map((element) => element.textContent);
    expect(texts.filter((text) => text === ORDER_PAGE_TEXT)).toHaveLength(0);
    expect(container.querySelector('[aria-label="Sepetindeki ürünler"], .tc-summary, .tc-flow')).not.toBeNull();
    expect(navigation.go).not.toHaveBeenCalled();
    unmount();
  });
});
