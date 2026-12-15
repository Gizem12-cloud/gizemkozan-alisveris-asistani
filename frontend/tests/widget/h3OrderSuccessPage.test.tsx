import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { navigation } from '../../src/widget/flows/navigation';
import { ON_ORDER_PAGE_TEXT, ORDER_PAGE_TEXT } from '../../src/widget/flows/useFlows';
import { createTsoftCheckout } from '../../src/widget/platforms/tsoft/checkout';
import { isTsoftOrderSuccessPage } from '../../src/widget/platforms/tsoft/paymentOption';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// H3 (2026-12-15, demo mağaza): siparişin başarı sayfası (/order/approve, "Siparişiniz Başarıyla Oluşturuldu!") ödeme
// sayfası sayılıyordu — orada sepete ürün eklenip "siparişi tamamla" denince "Zaten ödeme sayfasındasın" çıkıyordu (gün
// işi G7b.4'ün kökü). Temanın ayrımı (block/_order.js): gizli alanlar #currentPage = 'approve' / #orderState = 'completed',
// aynı sayfada tamamlanınca PAGE_TYPE = 'approve' ve adres <sipariş yolu>/approve. Başarı sayfasında "siparişi tamamla"
// yeni sipariş kartını Özet'ten açar; ödeme sayfasındaki davranış aynı kalır.

const g = globalThis as unknown as Record<string, unknown>;
const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };

let rendered: Rendered | null = null;

function orderBlock(fields: Record<string, string> = {}) {
  const block = document.createElement('div');
  block.dataset.toggle = 'order-page';
  for (const [id, value] of Object.entries(fields)) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.id = id;
    input.value = value;
    block.appendChild(input);
  }
  document.body.appendChild(block);
}

beforeEach(() => {
  window.sessionStorage.clear();
  window.localStorage.clear();
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet' };
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  for (const name of ['PAGE_LINK', 'PAGE_TYPE', 'MEMBER_INFO']) delete g[name];
  document.body.innerHTML = '';
  window.history.replaceState(null, '', '/');
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('H3 — başarı sayfası ödeme sayfası değil', () => {
  it('/order/approve adresi başarı sayfası; /order ve /order/payment ödeme sayfası', () => {
    const checkout = createTsoftCheckout();
    window.history.replaceState(null, '', '/order/approve');
    expect(isTsoftOrderSuccessPage()).toBe(true);
    expect(checkout.isOrderPage()).toBe(false);

    window.history.replaceState(null, '', '/order');
    expect(checkout.isOrderPage()).toBe(true);
    window.history.replaceState(null, '', '/order/payment');
    expect(checkout.isOrderPage()).toBe(true);
  });

  it('sipariş bloğu sayfada olsa da temanın gizli alanları onay ekranını söylüyorsa ödeme sayfası değil', () => {
    const checkout = createTsoftCheckout();
    window.history.replaceState(null, '', '/order');

    orderBlock({ currentPage: 'approve', orderState: '' });
    expect(checkout.isOrderPage()).toBe(false);
    document.body.innerHTML = '';

    orderBlock({ currentPage: 'payment', orderState: 'completed' });
    expect(checkout.isOrderPage()).toBe(false);
    document.body.innerHTML = '';

    orderBlock({ currentPage: 'address', orderState: '' });
    expect(checkout.isOrderPage()).toBe(true);
  });

  it('sipariş aynı sayfada tamamlandı (tema PAGE_TYPE = "approve" yaptı): ödeme sayfası değil', () => {
    const checkout = createTsoftCheckout();
    window.history.replaceState(null, '', '/order');
    orderBlock({ currentPage: 'payment' });
    expect(checkout.isOrderPage()).toBe(true);
    g.PAGE_TYPE = 'approve';
    expect(checkout.isOrderPage()).toBe(false);
  });

  it('başarı sayfasında "siparişi tamamla": yeni sipariş kartı Özet\'ten açılır, "Zaten ödeme sayfasındasın" çıkmaz', async () => {
    window.history.replaceState(null, '', '/order/approve');
    orderBlock({ currentPage: 'approve', orderState: 'completed' });
    g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
    vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    vi.spyOn(navigation, 'go').mockImplementation(() => {});
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        const u = String(url);
        if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
        if (u.endsWith('/api/widget/chat')) return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'tsoft' });
        if (u.startsWith('/srv/service/cart/load')) return json({ PRODUCTS: [{ ID: '779', TITLE: 'Yeni Ürün', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
        if (u.startsWith('/srv/service/personalization/get')) return json({});
        throw new Error(`Beklenmeyen istek: ${u}`);
      }),
    );

    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'siparişi tamamla');
    await click(button(container, 'Gönder'));
    await flush(10);

    const texts = [...container.querySelectorAll('.tc-message-assistant')].map((m) => m.textContent ?? '');
    expect(texts.some((text) => text.includes(ON_ORDER_PAGE_TEXT))).toBe(false);
    expect(texts.some((text) => text.includes(ORDER_PAGE_TEXT))).toBe(false);
    expect(texts.some((text) => text.includes('Siparişini birlikte hazırlayalım.'))).toBe(true);
    // Kart Özet adımında: sepetin satırı ve adrese geçiş butonu.
    expect(container.textContent).toContain('Yeni Ürün');
    expect(button(container, 'Devam et')).toBeTruthy();
    expect(navigation.go).not.toHaveBeenCalled();
  });

  it('ödeme sayfasında (/order) bugünkü gibi: tek "Zaten ödeme sayfasındasın", kart açılmaz', async () => {
    window.history.replaceState(null, '', '/order');
    orderBlock({ currentPage: 'address', orderState: '' });
    g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
    vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    vi.spyOn(navigation, 'go').mockImplementation(() => {});
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        const u = String(url);
        if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
        if (u.endsWith('/api/widget/chat')) return json({ conversation_id: 1, reply: 'Siparişini birlikte hazırlayalım.', products: [], actions: [{ type: 'start_checkout' }], platform: 'tsoft' });
        throw new Error(`Beklenmeyen istek: ${u}`);
      }),
    );

    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    await type(container.querySelector<HTMLInputElement>('.tc-input input')!, 'siparişi tamamla');
    await click(button(container, 'Gönder'));
    await flush(10);

    const texts = [...container.querySelectorAll('.tc-message-assistant')].map((m) => m.textContent ?? '');
    expect(texts.filter((text) => text === ON_ORDER_PAGE_TEXT)).toHaveLength(1);
    expect(container.textContent).not.toContain('Siparişini birlikte hazırlayalım.');
  });
});
