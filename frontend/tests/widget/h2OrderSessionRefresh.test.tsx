import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { orderFailureLine, reportOrderFailure, resetOrderDiagnosticsForTest, setOrderOrdinal } from '../../src/widget/checkout/orderDiagnostics';
import { navigation } from '../../src/widget/flows/navigation';
import { ORDER_PAGE_TEXT, orderOrdinal } from '../../src/widget/flows/useFlows';
import { rememberKnownName } from '../../src/widget/personalData';
import { createTsoftCart } from '../../src/widget/platforms/tsoft/cart';
import { createTsoftCheckout } from '../../src/widget/platforms/tsoft/checkout';
import { markOrderSessionStale } from '../../src/widget/platforms/tsoft/orderSession';
import { resetOrderFailureLogForTest } from '../../src/widget/platforms/tsoft/placeOrder';
import type { WidgetMessage } from '../../src/widget/types';
import WidgetChat from '../../src/widget/WidgetChat';
import { button, click, flush, json, render, type, type Rendered } from './support/dom';

// H2 (2026-12-15, demo mağaza): sohbetten sepete ürün eklendikten sonra sipariş kartında adres bağlanırken POST
// order-v5/set-address iki kez {"status":0,"statusText":"Lütfen sayfayı yenileyiniz.","reason":"sayfayı yenileyin"} döndü
// ve kart kargo / ödeme adımlarını göstermeden son mesaja geçti. Tema set-address'i yalnız sunucunun az önce çizdiği ödeme
// sayfasında (/order) çağırır; sunucu sipariş sürecini o çizimde kurar. Düzeltme (orderSession.ts): widget bu sayfada
// sepeti değiştirdiyse set-address'ten önce temanın açılışı (GET /order → get-summary → get-address-list); mağaza yine
// "sayfayı yenileyin" derse bir kez daha tazelenip yeniden denenir; olmazsa kart mağazanın mesajını ve [Ödeme sayfasında
// devam et]'i gösterir. Teşhis kaydı (orderDiagnostics.ts): başarısız adım konsola sayfa başına bir kez, tek satır.

const g = globalThis as unknown as Record<string, unknown>;
const CONFIG = { apiBase: 'https://bot.test', storeKey: 'st_test' };
const EMPTY = { conversationId: null, messages: [], open: true, platform: null };
const REFRESH = { status: 0, statusText: 'Lütfen sayfayı yenileyiniz.', reason: 'sayfayı yenileyin' };
const ADDRESS = { ID: '11', TITLE: 'Ev', TOWN: 'Kadıköy', CITY: 'İstanbul', FULLNAME: 'Deneme Kişi', ADDRESS: 'Lale Sokak No 7', MOBILE_PHONE: '5321234547', STATUSDELIVERY: '1' };
const CARD = { id: 779, name: 'Örnek Mont', brand: 'Rota', color: null, price: 2700, stock: 3, external_id: '779', variants: [] };

let rendered: Rendered | null = null;
let calls: string[] = [];

function storeJson(body: unknown): Response {
  return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } });
}

// Mağazanın uçları; set-address cevapları sırayla (biterse son cevap tekrarlanır).
function stubStore(setAddress: unknown[], chat?: (message: string) => Record<string, unknown>) {
  const queue = [...setAddress];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init?: RequestInit) => {
      const u = String(url);
      if (u.startsWith(CONFIG.apiBase)) {
        if (u.endsWith('/api/widget/recommendations')) return json({ platform: 'tsoft', products: [] });
        if (u.endsWith('/api/widget/events')) return json({});
        const message = (JSON.parse(String(init?.body)) as { message: string }).message;
        return json({ conversation_id: 1, products: [], actions: [], platform: 'tsoft', ...(chat?.(message) ?? { reply: 'Tamam.' }) });
      }
      calls.push(`${init?.method ?? 'GET'} ${u}`);
      if (u === '/order') return new Response('<html><input type="hidden" id="currentPage" value="address"></html>', { status: 200 });
      if (u.startsWith('/srv/service/cart/add-to-cart/')) return storeJson({ status: 1, statusText: 'Ürün sepete eklendi.', totalQuantity: 1, totalPrice: '2.700,00' });
      if (u.startsWith('/srv/service/cart/load')) return storeJson({ PRODUCTS: [{ ID: '779', CART_ID: 0, TITLE: 'Örnek Mont', COUNT: 1, PRICE_TOTAL: 2700 }], PRICE_CART: 2700, PRICE_GENERAL: 2700 });
      if (u.startsWith('/srv/service/personalization/get')) return storeJson({});
      if (u.startsWith('/srv/service/address/get-list/member')) return storeJson({ ADDRESSES: [ADDRESS] });
      if (u.startsWith('/srv/service/order-v5/get-summary/')) return storeJson({ AMOUNTS: { TOTAL: 2700, CARGO_TOTAL: 0 } });
      if (u.startsWith('/srv/service/order-v5/get-address-list/')) return storeJson({ status: 1, ADDRESS_LIST: [] });
      if (u.startsWith('/srv/service/order-v5/set-address/both/')) return storeJson(queue.length > 1 ? queue.shift() : queue[0]);
      if (u.startsWith('/srv/service/order-v5/get-cargo-companies/')) return storeJson({ CARGO_COMPANY_LIST: [{ ID: '4', TITLE: 'Aras Kargo', RAWISDEFAULT: true, RAWTOTAL: 0 }] });
      if (u.startsWith('/srv/service/order-v5/get-payment-types/')) {
        return storeJson({ PAYMENT_LIST: [{ ID: '-1', NAME: 'Havale / EFT', OPTIONS: [] }, { ID: '-3', NAME: 'Kapıda Ödeme', OPTIONS: [] }] });
      }
      throw new Error(`Beklenmeyen istek: ${u}`);
    }),
  );
}

beforeEach(() => {
  calls = [];
  window.sessionStorage.clear();
  window.localStorage.clear();
  window.history.replaceState(null, '', '/');
  resetOrderFailureLogForTest();
  resetOrderDiagnosticsForTest();
  g.LANGUAGE = 'tr';
  g.PAGE_LINK = { ORDER: 'order', CART: 'sepet' };
});

afterEach(() => {
  rendered?.unmount();
  rendered = null;
  for (const name of ['LANGUAGE', 'PAGE_LINK', 'MEMBER_INFO', 'CART_CSRF_TOKEN', 'CART_COUNT', 'CART_TOTAL']) delete g[name];
  document.body.innerHTML = '';
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

const ORDER_OPENING = ['GET /order', 'GET /srv/service/order-v5/get-summary/?language=tr', 'GET /srv/service/order-v5/get-address-list/?language=tr'];
const BIND = 'POST /srv/service/order-v5/set-address/both/11?language=tr';

describe('H2 — set-address öncesi sipariş sürecinin tazelenmesi (adaptör)', () => {
  it('widget sepeti değiştirdiyse set-address\'ten önce temanın açılışı; tek bağlama', async () => {
    stubStore([{ status: 1 }]);
    g.CART_CSRF_TOKEN = 'tok';
    const checkout = createTsoftCheckout();
    expect((await createTsoftCart().add({ productId: '779', variantId: null, quantity: 1 })).ok).toBe(true);
    calls = [];

    expect(await checkout.setAddress('11')).toEqual({ ok: true });
    expect(calls).toEqual([...ORDER_OPENING, BIND]);

    // Süreç tazelendi: bir sonraki bağlamada yeniden açılmaz.
    calls = [];
    expect(await checkout.setAddress('11')).toEqual({ ok: true });
    expect(calls).toEqual([BIND]);
  });

  it('"sayfayı yenileyin" cevabı → tazele → yeniden dene: ikinci bağlama başarılı', async () => {
    stubStore([REFRESH, { status: 1 }]);
    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: true });
    expect(calls).toEqual([BIND, ...ORDER_OPENING, BIND]);
  });

  it('bayat süreçte tazelemeye rağmen yine "sayfayı yenileyin": bir kez daha tazelenir; olmazsa mağazanın mesajı + siteOnly', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    stubStore([REFRESH]);
    const checkout = createTsoftCheckout();
    markOrderSessionStale();

    expect(await checkout.setAddress('11')).toEqual({ ok: false, message: 'Lütfen sayfayı yenileyiniz.', siteOnly: true });
    expect(calls).toEqual([...ORDER_OPENING, BIND, ...ORDER_OPENING, BIND]);
    expect(error).toHaveBeenCalledTimes(1);
    expect(error).toHaveBeenCalledWith(
      '[tsoftchat] sipariş hatası | adım: set-address | HTTP 200 | status 0 | mesaj: Lütfen sayfayı yenileyiniz. (sayfayı yenileyin) | önceki adım: get-address-list | bu sohbette kaçıncı sipariş: 1',
    );
    // Gün işi G7b'nin satırı olduğu gibi.
    expect(warn).toHaveBeenCalledWith('[tsoftchat] sipariş adımı başarısız: set-address, status 0');
  });

  it('siparişin başarı sayfasında ilk bağlamadan önce tazelenir', async () => {
    stubStore([{ status: 1 }]);
    window.history.replaceState(null, '', '/order/approve');
    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: true });
    expect(calls).toEqual([...ORDER_OPENING, BIND]);
  });

  it('başka bir hata (yenileme istemeyen) bugünkü gibi: adres listesi + bir deneme, siteOnly yok', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    stubStore([{ status: 0, statusText: 'Adres bulunamadı' }]);
    expect(await createTsoftCheckout().setAddress('11')).toEqual({ ok: false, message: 'Adres bulunamadı' });
    expect(calls).toEqual([BIND, 'GET /srv/service/order-v5/get-address-list/?language=tr', BIND]);
  });
});

describe('H2 — sipariş kartı (sohbetten sepete ekleme → kart → adres)', () => {
  async function addThenCheckout(): Promise<HTMLElement> {
    g.MEMBER_INFO = { ID: '55', FIRST_NAME: 'Deneme' };
    g.CART_CSRF_TOKEN = 'tok';
    vi.spyOn(navigation, 'reload').mockImplementation(() => {});
    vi.spyOn(navigation, 'go').mockImplementation(() => {});
    rendered = await render(<WidgetChat config={CONFIG} initialSession={EMPTY} />);
    const { container } = rendered;
    await flush(8);
    const send = async (message: string) => {
      await type(container.querySelector<HTMLInputElement>('.tc-input input')!, message);
      await click(button(container, 'Gönder'));
      await flush(10);
    };
    await send('örnek mont ekle');
    expect(container.textContent).toContain('Sepete eklendi');
    await send('siparişi tamamla');
    await click(button(container, 'Devam et'));
    await flush();
    calls = [];
    await click([...container.querySelectorAll<HTMLButtonElement>('.tc-choice')].find((b) => b.textContent?.startsWith('Ev'))!);
    await flush(10);
    return container;
  }

  const chat = (message: string): Record<string, unknown> =>
    message === 'örnek mont ekle'
      ? { reply: 'Örnek Mont ×1 sepetine ekleniyor.', products: [CARD], actions: [{ type: 'cart_add', product_id: 779, variant_id: null, quantity: 1 }] }
      : message === 'siparişi tamamla'
        ? { reply: 'Siparişini birlikte hazırlayalım.', actions: [{ type: 'start_checkout' }] }
        : { reply: 'Tamam.' };

  it('set-address başarılı (önce tazelenir) → telefon → kargo ve ödeme adımları gösterilir', async () => {
    stubStore([{ status: 1 }], chat);
    const container = await addThenCheckout();

    expect(calls.slice(0, 4)).toEqual([...ORDER_OPENING, BIND]);
    expect(calls.filter((c) => c === BIND)).toHaveLength(1);
    expect(container.textContent).toContain('0532 *** ** 47');
    await click(button(container, 'Evet'));
    await flush(10);
    // Tek kargo kendiliğinden seçilir ve söylenir; ödeme yöntemleri sorulur.
    expect(container.textContent).toContain('Kargo: Aras Kargo');
    const choices = [...container.querySelectorAll('.tc-choice')].map((b) => b.textContent ?? '');
    expect(choices.some((text) => text.startsWith('Havale / EFT'))).toBe(true);
    expect(choices.some((text) => text.startsWith('Kapıda Ödeme'))).toBe(true);
    expect(container.textContent).not.toContain('Ödeme sayfasında şu adresi seç');
  });

  it('tazelemeye rağmen "sayfayı yenileyin": kart ilerlemez, mağazanın mesajı ve [Ödeme sayfasında devam et]', async () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    stubStore([REFRESH], chat);
    const container = await addThenCheckout();

    expect(calls.filter((c) => c === BIND)).toHaveLength(2);
    expect(container.textContent).toContain(
      'Adresin siparişe buradan bağlanamadı. Mağazanın cevabı: „Lütfen sayfayı yenileyiniz.” Adresini, kargonu ve ödemeni ödeme sayfasında seçerek devam edebilirsin.',
    );
    // Sessizce son adıma geçmedi: telefon / kargo / hatırlatma yok.
    expect(container.textContent).not.toContain('Ödeme sayfasında şu adresi seç');
    expect(container.textContent).not.toContain('numarası kullanılsın mı');
    expect(error).toHaveBeenCalledTimes(1);
    expect(String(error.mock.calls[0][0])).toContain('| adım: set-address | HTTP 200 | status 0 |');

    await click(button(container, 'Ödeme sayfasında devam et'));
    expect(navigation.go).toHaveBeenCalledWith('/order');
    expect(container.textContent).toContain(ORDER_PAGE_TEXT);
  });
});

describe('teşhis kaydı', () => {
  it('tek satır, sayfa başına bir kez; mağazanın mesajındaki kişisel veri maskeli', () => {
    const error = vi.spyOn(console, 'error').mockImplementation(() => {});
    rememberKnownName('Ayşegül Yıldırımoğlu');
    setOrderOrdinal(2);
    reportOrderFailure('get-payment-types', { httpStatus: 500, status: null, message: 'Ayşegül Yıldırımoğlu | 0532 123 45 47 ile ayse@ornek-posta.com\nadresine ulaşılamadı' });
    reportOrderFailure('setPaymentTitleFromTab', { httpStatus: 200, status: '0', message: 'İkinci hata' });

    expect(error).toHaveBeenCalledTimes(1);
    const line = String(error.mock.calls[0][0]);
    expect(line.split('\n')).toHaveLength(1);
    expect(line).toMatch(/^\[tsoftchat\] sipariş hatası \| adım: get-payment-types \| HTTP 500 \| status yok \| mesaj: .+ \| önceki adım: yok \| bu sohbette kaçıncı sipariş: 2$/);
    for (const secret of ['Ayşegül', 'Yıldırımoğlu', '0532', '45 47', 'ayse@ornek-posta.com']) expect(line).not.toContain(secret);
  });

  it('önceki adım ve ağ hatası', () => {
    expect(orderFailureLine('order sayfası', { httpStatus: null, status: null, message: null })).toBe(
      '[tsoftchat] sipariş hatası | adım: order sayfası | HTTP yok | status yok | mesaj: yok | önceki adım: yok | bu sohbette kaçıncı sipariş: 1',
    );
  });

  it('kaçıncı sipariş: kendisinden önce tamamlanan kartlar + 1 ("Siparişe devam" kartları sayılmaz)', () => {
    const messages = [
      { id: 'a', role: 'assistant', content: '', flow: { type: 'checkout', done: true, completed: true } },
      { id: 'b', role: 'assistant', content: '', flow: { type: 'checkout', done: true } },
      { id: 'c', role: 'assistant', content: '', flow: { type: 'resume', step: 'summary' } },
      { id: 'd', role: 'assistant', content: '', flow: { type: 'checkout' } },
    ] as WidgetMessage[];
    expect(orderOrdinal(messages, 'a')).toBe(1);
    expect(orderOrdinal(messages, 'd')).toBe(2);
  });
});
